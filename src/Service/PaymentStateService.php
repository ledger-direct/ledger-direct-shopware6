<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Throwable;

/**
 * What a payment found on the ledger means for the order transaction's
 * state — and the one place that decision is made.
 *
 * Until now the state changed only in the payment handler's finalize(),
 * which Shopware calls when the customer comes back over the returnUrl.
 * A customer who paid and closed the tab never came back, and neither did
 * one whose payment token (30 minutes) had expired by the time they paid:
 * the money was on the ledger and the order stayed open. And a partial
 * payment reached the merchant never — the page kept the customer, so
 * finalize() never ran.
 *
 * Now the status endpoint, the payment page and the scheduled task apply
 * the state right after a sync with a hit, and finalize() has become a
 * formality that tolerates having been beaten to it.
 *
 * Every change is idempotent: the target state is compared with the
 * current one first, because Shopware's state machine has no paid → paid
 * and no paid_partially → paid_partially transition, and either throws.
 * The transition itself is the state machine's (TransactionStateMachine):
 * Shopware 6.6 and 6.7 name them differently. Where it has none to the
 * state a payment calls for, the state stays and the log says so.
 *
 * **No payment sets a transaction to paid while a refund of the order's
 * money is open or executed** (RefundFacade::holding(), the core's rule).
 * The sum a payment settles with still contains what went back: 60 of 100
 * paid, 60 refunded, 40 arriving would add up to 100. The transaction is not
 * set to paid, and the merchant decides. If the refund table cannot be read,
 * nothing is set to paid either: not on a guess.
 *
 * A payment that arrives on an order after its refund is not told from
 * here: it is the core's finding on that refund, which the scheduled task
 * looks for and tells (RefundFacade::lookForPaymentsAfter()).
 */
final class PaymentStateService
{
    /**
     * States in which the transaction still waits for money on the ledger.
     * `reminded` is on the list on purpose: a merchant who reminded the
     * customer is still waiting, and the state machine allows paid and
     * paid_partially from there. paid, cancelled, failed and refunded are
     * closed — whatever closed them, the payment page is over.
     */
    public const OPEN_STATES = [
        OrderTransactionStates::STATE_OPEN,
        OrderTransactionStates::STATE_IN_PROGRESS,
        OrderTransactionStates::STATE_UNCONFIRMED,
        OrderTransactionStates::STATE_PARTIALLY_PAID,
        OrderTransactionStates::STATE_REMINDED,
    ];

    /**
     * The states a customer is in while "away at the payment provider".
     * Only from these does a return without a payment reopen the
     * transaction; open → open is not a transition, and a transaction the
     * merchant cancelled must not be reopened by a late click.
     */
    private const AWAY_STATES = [
        OrderTransactionStates::STATE_UNCONFIRMED,
        OrderTransactionStates::STATE_IN_PROGRESS,
    ];

    public function __construct(
        private readonly OrderTransactionStateHandler $stateHandler,
        private readonly OrderTransactionService $orderTransactionService,
        private readonly SettlementPolicy $settlementPolicy,
        private readonly LoggerInterface $logger,
        private readonly RefundFacade $refunds,
        private readonly TransactionStateMachine $transitions,
    ) {
    }

    public function isOpen(OrderTransactionEntity $orderTransaction): bool
    {
        return in_array(self::stateOf($orderTransaction), self::OPEN_STATES, true);
    }

    /**
     * The transaction's state as loaded — the entity has to carry its
     * stateMachineState association, which OrderTransactionService's
     * loaders make sure of.
     */
    public static function stateOf(OrderTransactionEntity $orderTransaction): ?string
    {
        return $orderTransaction->getStateMachineState()?->getTechnicalName();
    }

    /**
     * Syncs the ledger for this transaction's receiving account and, when
     * something pays the order, moves the transaction to the matching
     * state. The one step the status endpoint, the payment page and the
     * scheduled task share.
     *
     * @return OrderTransactionEntity the transaction as it is afterwards —
     *     reloaded when its state changed, and as read again when a move
     *     failed because the state changed since it was loaded, so the
     *     caller decides on the state that actually stuck, not on the
     *     object from before the sync
     */
    public function syncAndApply(OrderTransactionEntity $orderTransaction, Context $context, bool $throttled): OrderTransactionEntity
    {
        if (!$this->isOpen($orderTransaction)) {
            return $orderTransaction;
        }

        return $this->applyAndReload(
            $orderTransaction,
            $this->orderTransactionService->syncOrderTransaction($orderTransaction, $context, $throttled),
            $context
        );
    }

    /**
     * The same, against the local transaction table only — for the
     * scheduled task, which has synced the receiving account once for all
     * open orders beforehand.
     */
    public function matchAndApply(OrderTransactionEntity $orderTransaction, Context $context): OrderTransactionEntity
    {
        if (!$this->isOpen($orderTransaction)) {
            return $orderTransaction;
        }

        return $this->applyAndReload(
            $orderTransaction,
            $this->orderTransactionService->matchOrderTransaction($orderTransaction, $context),
            $context
        );
    }

    private function applyAndReload(OrderTransactionEntity $orderTransaction, ?PaymentIntent $fulfilledIntent, Context $context): OrderTransactionEntity
    {
        if ($fulfilledIntent === null) {
            return $orderTransaction;
        }

        [$set, $readSince] = $this->apply($orderTransaction, $fulfilledIntent, $context);

        // A move that did not happen was followed by a read: that is the transaction as it is now,
        // closed since it was loaded (by the merchant, say) or set by another look, not as it was loaded.
        if ($readSince !== null) {
            return $readSince;
        }

        if ($set === null) {
            return $orderTransaction;
        }

        return $this->orderTransactionService->getOrderTransactionById($orderTransaction->getId(), $context)
            ?? $orderTransaction;
    }

    /**
     * Moves the transaction to the state the intent calls for:
     *
     *   settled                     → paid
     *   a hit that does not settle  → paid_partially — also for a payment
     *                                 in the wrong asset: nothing credited,
     *                                 but money is there, and Shopware has
     *                                 no closer state
     *   nothing arrived             → unchanged
     *
     * Only ever from an open state: a transaction the merchant closed by
     * hand keeps its state. Idempotent, see the class comment. Never to
     * paid while a refund of the order's money holds the transaction.
     *
     * @return string|null the state set, or null when nothing changed
     */
    public function applyState(OrderTransactionEntity $orderTransaction, PaymentIntent $intent, Context $context): ?string
    {
        return $this->apply($orderTransaction, $intent, $context)[0];
    }

    /**
     * applyState(), and the transaction as read after a move that did not
     * happen: Shopware has no compare-and-set, so a move from the state
     * loaded can fail because the state changed since.
     *
     * @return array{0: string|null, 1: OrderTransactionEntity|null} the state
     *     set, or null; and the transaction as read after a failed move, or
     *     null when there was none or it could not be read
     */
    private function apply(OrderTransactionEntity $orderTransaction, PaymentIntent $intent, Context $context): array
    {
        if ($intent->hash === null) {
            return [null, null];
        }

        $current = self::stateOf($orderTransaction);

        if ($current === null) {
            $this->logger->warning('LedgerDirect: order transaction loaded without its state, leaving it as it is', [
                'order_transaction_id' => $orderTransaction->getId(),
            ]);

            return [null, null];
        }

        if (!in_array($current, self::OPEN_STATES, true)) {
            return [null, null];
        }

        $target = $this->settlementPolicy->isSettled($intent)
            ? OrderTransactionStates::STATE_PAID
            : OrderTransactionStates::STATE_PARTIALLY_PAID;

        /*
         * The refunds are asked only where paid would be set; $current is an
         * open state here, so paid is never the state that is already there.
         * Only "paid" is kept back: a payment that falls short is applied as
         * always.
         */
        if ($target === OrderTransactionStates::STATE_PAID && $this->heldByARefund($orderTransaction, $intent)) {
            return [null, null];
        }

        if ($current === $target) {
            return [null, null];
        }

        if ($this->transitions->moveTo($orderTransaction->getId(), $target, self::OPEN_STATES, $context) === null) {
            // Another look at the ledger (the poll, the scheduled task) may have set it since this one
            // loaded it: then it is in the state the payment calls for, as after a move.
            $now = $this->orderTransactionService->getOrderTransactionById($orderTransaction->getId(), $context);
            $nowState = $now !== null ? self::stateOf($now) : null;
            if ($nowState === $target) {
                return [$target, $now];
            }

            // Closed since it was loaded (by the merchant, say): it keeps that state, as any closed one does.
            if ($nowState !== null && !in_array($nowState, self::OPEN_STATES, true)) {
                $this->logger->info('LedgerDirect: order transaction closed since it was loaded, state left as it is', [
                    'order_transaction_id' => $orderTransaction->getId(),
                    'loaded' => $current,
                    'now' => $nowState,
                    'to' => $target,
                    'hash' => $intent->hash,
                ]);

                return [null, $now];
            }

            $this->logger->warning('LedgerDirect: the state machine has no transition to the state a payment calls for, state left as it is', [
                'order_transaction_id' => $orderTransaction->getId(),
                'from' => $current,
                'to' => $target,
                'hash' => $intent->hash,
            ]);

            return [null, $now];
        }

        $this->logger->info('LedgerDirect: order transaction state applied from the ledger', [
            'order_transaction_id' => $orderTransaction->getId(),
            'from' => $current,
            'to' => $target,
            'hash' => $intent->hash,
            'requested' => $intent->amountRequested,
            'paid' => $intent->amountPaid,
            'wrong_asset' => $this->settlementPolicy->isWrongAsset($intent),
        ]);

        return [$target, null];
    }

    /**
     * Whether a refund of the order's money holds the transaction, which
     * would be set to paid if nothing held it; see the class comment. A
     * refund table that cannot be read counts as "holds".
     */
    private function heldByARefund(OrderTransactionEntity $orderTransaction, PaymentIntent $intent): bool
    {
        try {
            $refund = $this->refunds->holding($orderTransaction->getId(), $intent);
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: the refunds of an order transaction could not be read, it is not set to paid', [
                'order_transaction_id' => $orderTransaction->getId(),
                'hash' => $intent->hash,
                'exception' => $error->getMessage(),
            ]);

            return true;
        }

        if ($refund === null) {
            return false;
        }

        // Every look at a settled record ends here for as long as the refund holds: not news, and not a report.
        $this->logger->debug('LedgerDirect: order transaction not set to paid, a refund holds it', [
            'order_transaction_id' => $orderTransaction->getId(),
            'refund' => $refund->id,
            'hash' => $intent->hash,
        ]);

        return true;
    }

    /**
     * For finalize(): the customer came back over the returnUrl and nothing
     * has arrived. Reopens the transaction only from the states Shopware
     * parks it in while the customer is away.
     */
    public function reopenIfAway(OrderTransactionEntity $orderTransaction, Context $context): void
    {
        if (in_array(self::stateOf($orderTransaction), self::AWAY_STATES, true)) {
            $this->stateHandler->reopen($orderTransaction->getId(), $context);
        }
    }
}
