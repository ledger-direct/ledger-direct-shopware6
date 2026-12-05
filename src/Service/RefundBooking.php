<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Refund\PaymentOverview;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundService;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionDefinition;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionActions;
use Shopware\Core\System\StateMachine\StateMachineRegistry;
use Throwable;

/**
 * What an executed refund does in the shop: the order transaction keeps a
 * copy of it, and a refund of the order's money moves the transaction to
 * "refunded" or "refunded (partially)".
 *
 * **Booked is what the ledger shows, never what was asked for.** Only a
 * refund the core has found executed gets here; a refund that awaits
 * execution changes nothing on an order.
 *
 * - **Once.** The core hands an executed refund to one caller for a limited
 *   time (RefundService::claimBooking()); a status request and the scheduled
 *   task that find the same execution cannot both book it. A claim is a
 *   lease, so everything here is safe to do twice: the copy is written whole
 *   from the refund table, and a state that is already set stays set.
 * - **Only a refund of the order's money changes the state.** Returning a
 *   surplus or a wrong token leaves it alone; the copy is written for every
 *   purpose.
 * - **Full or partial is the core's answer,** in tokens, not a comparison
 *   with the order's value.
 * - **The state machine decides whether the state can change.** Shopware has
 *   no way from "refunded (partially)" to itself and none from "open", and a
 *   merchant may have set a state by hand. Where the transition does not
 *   exist the refund is booked with the state left as it is, and that is
 *   noted on the refund once, not tried again every five minutes.
 * - **What cannot be booked for good is ended, not repeated:** an order
 *   transaction that is gone, a payment record that cannot be read. The note
 *   on the refund and the log say so. Anything else that fails gives the
 *   claim back, and the next run tries again.
 *
 * Written as the system, like every state the ledger brings about: it is the
 * ledger's finding and not an edit of whoever happened to ask.
 */
class RefundBooking
{
    /** The transaction went to "refunded". */
    public const NOTE_REFUNDED = 'refunded';

    /** The transaction went to "refunded (partially)". */
    public const NOTE_REFUNDED_PARTIALLY = 'refunded_partially';

    /** The transaction was in the state the refund calls for; followed by that state. */
    public const NOTE_ALREADY = 'already ';

    /** The state machine has no way there from the transaction's state; followed by that state. */
    public const NOTE_NO_TRANSITION = 'state unchanged, no transition from ';

    /** Not a refund of the order's money; followed by the purpose. */
    public const NOTE_NO_STATE_CHANGE = 'no state change for ';

    public const NOTE_ORDER_TRANSACTION_GONE = 'order transaction not found';

    public const NOTE_NO_PAYMENT_RECORD = 'state unchanged, payment record not readable';

    public const NOTE_NOT_COUNTED = 'state unchanged, the refund is not counted for the order';

    public function __construct(
        private readonly RefundService $xrplRefunds,
        private readonly RefundService $xahauRefunds,
        private readonly OrderTransactionService $orderTransactions,
        private readonly StateMachineRegistry $stateMachine,
        private readonly OrderTransactionStateHandler $stateHandler,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Books the refund if it is executed, not booked yet and nobody else is
     * at it. Never throws: a refund that cannot be booked must not keep the
     * caller from the others, or from telling a finding.
     *
     * @return Refund the refund as it is afterwards
     */
    public function book(Refund $refund): Refund
    {
        try {
            $refunds = $this->refundsFor($refund->chain);
            $claimed = $refunds->claimBooking($refund->id);
        } catch (Throwable $error) {
            $this->failed($refund, $error);

            return $refund;
        }

        if ($claimed === null) {
            // Not executed, booked already, or another process holds the claim.
            return $refund;
        }

        try {
            $note = $this->act($refunds, $claimed);
            $booked = $refunds->markBooked($claimed, $note);
        } catch (Throwable $error) {
            $this->failed($claimed, $error);
            $this->release($refunds, $claimed);

            return $claimed;
        }

        if ($booked === null) {
            // The claim ran out while this was at it, and whoever took over books.
            $this->logger->notice('LedgerDirect: the booking of a refund was overtaken', ['refund' => $claimed->id]);

            return $claimed;
        }

        $this->logger->info('LedgerDirect: refund booked', [
            'refund' => $booked->id,
            'chain' => $booked->chain,
            'network' => $booked->network,
            'order_transaction' => $booked->platformReference,
            'purpose' => $booked->purpose,
            'hash' => $booked->executedHash,
            'note' => $note,
        ]);

        return $booked;
    }

    /**
     * @return string what was done, for the refund's booking note
     */
    private function act(RefundService $refunds, Refund $refund): string
    {
        $context = Context::createCLIContext();

        // What a refund is filed under is an order transaction's id; anything else finds none.
        $orderTransaction = Uuid::isValid($refund->platformReference)
            ? $this->orderTransactions->getOrderTransactionById($refund->platformReference, $context)
            : null;

        if ($orderTransaction === null) {
            $this->logger->warning('LedgerDirect: executed refund of an order transaction that no longer exists', [
                'refund' => $refund->id,
                'order_transaction' => $refund->platformReference,
            ]);

            return self::NOTE_ORDER_TRANSACTION_GONE;
        }

        $this->orderTransactions->persistRefundCopy($orderTransaction, self::copy($refunds, $refund->platformReference), $context);

        if ($refund->purpose !== Refund::PURPOSE_ORDER_REFUND) {
            return self::NOTE_NO_STATE_CHANGE . $refund->purpose;
        }

        return $this->applyState($refunds, $refund, $orderTransaction, $context);
    }

    private function applyState(RefundService $refunds, Refund $refund, OrderTransactionEntity $orderTransaction, Context $context): string
    {
        try {
            $intent = $this->orderTransactions->readPaymentIntent($orderTransaction);
        } catch (InvalidArgumentException) {
            $intent = null;
        }

        if ($intent === null || $intent->chain !== $refund->chain) {
            $this->logger->error('LedgerDirect: executed refund of an order transaction without a readable payment record, state left as it is', [
                'refund' => $refund->id,
                'order_transaction' => $orderTransaction->getId(),
            ]);

            return self::NOTE_NO_PAYMENT_RECORD;
        }

        // In tokens, against what counted for the order: the order's value can change after the payment.
        $refunded = $refunds->overview($intent)->orderRefundState;

        if ($refunded === PaymentOverview::ORDER_REFUND_NONE) {
            $this->logger->error('LedgerDirect: executed refund that the order\'s payments do not show, state left as it is', [
                'refund' => $refund->id,
                'order_transaction' => $orderTransaction->getId(),
            ]);

            return self::NOTE_NOT_COUNTED;
        }

        [$action, $target] = $refunded === PaymentOverview::ORDER_REFUND_FULL
            ? [StateMachineTransitionActions::ACTION_REFUND, OrderTransactionStates::STATE_REFUNDED]
            : [StateMachineTransitionActions::ACTION_REFUND_PARTIALLY, OrderTransactionStates::STATE_PARTIALLY_REFUNDED];

        $current = (string) PaymentStateService::stateOf($orderTransaction);

        if ($current === $target) {
            return self::NOTE_ALREADY . $target;
        }

        if (!$this->canDo($action, $orderTransaction, $context)) {
            $this->logger->notice('LedgerDirect: refund booked without a change of state, the state machine has no such transition', [
                'refund' => $refund->id,
                'order_transaction' => $orderTransaction->getId(),
                'from' => $current,
                'action' => $action,
            ]);

            return self::NOTE_NO_TRANSITION . $current;
        }

        if ($action === StateMachineTransitionActions::ACTION_REFUND) {
            $this->stateHandler->refund($orderTransaction->getId(), $context);
        } else {
            $this->stateHandler->refundPartially($orderTransaction->getId(), $context);
        }

        return $target === OrderTransactionStates::STATE_REFUNDED ? self::NOTE_REFUNDED : self::NOTE_REFUNDED_PARTIALLY;
    }

    /**
     * Asked of the state machine, not kept as a list here: a shop can have
     * transitions of its own, and Shopware's differ between versions.
     */
    private function canDo(string $action, OrderTransactionEntity $orderTransaction, Context $context): bool
    {
        $available = $this->stateMachine->getAvailableTransitions(
            OrderTransactionDefinition::ENTITY_NAME,
            $orderTransaction->getId(),
            'stateId',
            $context
        );

        foreach ($available as $transition) {
            if ($transition->getActionName() === $action) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every executed refund filed under the order transaction, by refund id:
     * the hash that paid it, what it delivered, in which asset, for which
     * purpose and when. Read whole from the refund table each time, so two
     * bookings of one order transaction cannot overwrite each other's entry
     * with an older list of their own.
     *
     * @return array<string, array{hash: ?string, amount: string, currency: string, issuer: ?string, purpose: string, executed_at: ?string}>
     */
    private static function copy(RefundService $refunds, string $orderTransactionId): array
    {
        $copy = [];

        foreach ($refunds->findByPlatformReference($orderTransactionId) as $refund) {
            if (!$refund->isExecuted()) {
                continue;
            }

            $delivered = $refund->delivered ?? $refund->amount;

            $copy[$refund->id] = [
                'hash' => $refund->executedHash,
                'amount' => $delivered->value,
                // A token by its code and issuer as the ledger names them; the chain's own asset by its name.
                'currency' => $delivered->currency ?? ChainCatalog::chain($refund->chain)->nativeAsset,
                'issuer' => $delivered->issuer,
                'purpose' => $refund->purpose,
                'executed_at' => $refund->executedAt === null ? null : gmdate(\DATE_ATOM, $refund->executedAt),
            ];
        }

        return $copy;
    }

    private function release(RefundService $refunds, Refund $claimed): void
    {
        try {
            $refunds->releaseBooking($claimed);
        } catch (Throwable $error) {
            // The claim runs out by itself; until then nobody books this refund.
            $this->failed($claimed, $error);
        }
    }

    private function failed(Refund $refund, Throwable $error): void
    {
        $this->logger->error('LedgerDirect: an executed refund could not be booked, the next run tries again', [
            'refund' => $refund->id,
            'chain' => $refund->chain,
            'order_transaction' => $refund->platformReference,
            'exception' => $error->getMessage(),
        ]);
    }

    private function refundsFor(string $chain): RefundService
    {
        return match ($chain) {
            ChainCatalog::XRPL => $this->xrplRefunds,
            ChainCatalog::XAHAU => $this->xahauRefunds,
            default => throw new InvalidArgumentException("There are no refunds on chain '{$chain}'."),
        };
    }
}
