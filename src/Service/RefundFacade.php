<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\PaymentOverview;
use Hardcastle\LedgerDirect\Core\Refund\ReconcileResult;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundCancellation;
use Hardcastle\LedgerDirect\Core\Refund\RefundPreview;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Core\Refund\RefundRequest;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;

/**
 * The Shopware side of a refund: from an order transaction and what a user
 * typed to the core's request, and from a refund's id to the chain it is on.
 *
 * Which refund may exist, where it may go and what executes it is decided in
 * the core (INVARIANTS.md, "Refund") and not looked at again here. **Nothing
 * here sends money.** A refund is a payment request the merchant signs in
 * their own wallet; the core finds the payment on the ledger afterwards.
 *
 * Four things are this class's own:
 *
 * - **What the shop knows goes into a request from the shop, never from the
 *   caller:** the payment record, the order transaction the refund is filed
 *   under, the value the quote was made for, and who asks.
 * - **A refund's id does not say which chain it is on.** The XRP Ledger and
 *   Xahau have a table each, so an id is looked up in both.
 * - **Every look at the ledger ends in took().** A finding is handed out by
 *   the pass that made it and by no later one, so a result that is dropped
 *   is a finding nobody is told about.
 * - **A destination somebody entered is made known** when the refund is
 *   created, to everybody who may change orders.
 *
 * An execution the ledger shows is stored by the core and logged here. It is
 * not yet written to the order: nothing in this class changes an order
 * transaction's state.
 */
class RefundFacade
{
    /**
     * Pages of 200 of the paying account's transactions a request reads at
     * most: somebody waits for the answer. A look that ends there is
     * incomplete and says so; the next one reads on from where it ended.
     */
    private const INTERACTIVE_MAX_PAGES = 5;

    public function __construct(
        private readonly RefundService $xrplRefunds,
        private readonly RefundReconciler $xrplReconciler,
        private readonly SyncThrottle $xrplThrottle,
        private readonly RefundService $xahauRefunds,
        private readonly RefundReconciler $xahauReconciler,
        private readonly SyncThrottle $xahauThrottle,
        private readonly RefundNotifier $notifier,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Whether payments on this chain can be refunded: the XRP Ledger and Xahau, not Stellar. */
    public static function hasRefunds(string $chain): bool
    {
        return in_array($chain, [ChainCatalog::XRPL, ChainCatalog::XAHAU], true);
    }

    /**
     * What the order transaction received and what can still go back, from
     * the local tables alone: no node is asked. Null on a chain without
     * refunds.
     */
    public function overview(PaymentIntent $intent): ?PaymentOverview
    {
        return self::hasRefunds($intent->chain) ? $this->refundsFor($intent->chain)->overview($intent) : null;
    }

    /**
     * The core's request for what a user typed.
     *
     * The order value is the order transaction's amount: what the quote was
     * made for. Shopware can change it after the quote (a recalculated
     * order, while the transaction is open); the core holds it against the
     * stored quote and asks for the token amount when the two do not belong
     * together.
     *
     * @param array{
     *     sourceHash: string,
     *     purpose: string,
     *     amount: ?string,
     *     fiatAmount: ?string,
     *     everything: bool,
     *     destination: ?string,
     *     destinationTag: ?string,
     *     destinationTagRepeat: ?string,
     *     ownWalletConfirmed: bool,
     *     reason: ?string
     * } $typed as the user typed it; amounts and tags stay text, the core reads them
     * @param string $createdBy the user of the administration who asks
     */
    public function request(
        OrderTransactionEntity $orderTransaction,
        PaymentIntent $intent,
        string $createdBy,
        array $typed
    ): RefundRequest {
        return new RefundRequest(
            intent: $intent,
            platformReference: $orderTransaction->getId(),
            sourceHash: $typed['sourceHash'],
            purpose: $typed['purpose'],
            amount: $typed['amount'],
            fiatAmount: $typed['fiatAmount'],
            orderValue: self::orderValue($orderTransaction),
            everything: $typed['everything'],
            destination: $typed['destination'],
            destinationTag: $typed['destinationTag'],
            destinationTagRepeat: $typed['destinationTagRepeat'],
            ownWalletConfirmed: $typed['ownWalletConfirmed'],
            reason: $typed['reason'],
            createdBy: $createdBy,
        );
    }

    /** What the request would do. Asks the ledger; stores nothing. */
    public function preview(RefundRequest $request): RefundPreview
    {
        return $this->refundsFor($request->intent->chain)->preview($request);
    }

    /**
     * Creates the refund. One that goes to a destination a user entered is
     * made known to everybody who may change orders.
     *
     * @throws RefundRefusedException with the core's reasons
     */
    public function create(RefundRequest $request): Refund
    {
        $refund = $this->refundsFor($request->intent->chain)->create($request);

        $this->notifier->destinationEntered($refund);

        return $refund;
    }

    /** The refund with this id, on whichever chain it is. */
    public function find(string $id): ?Refund
    {
        return $this->xrplRefunds->find($id) ?? $this->xahauRefunds->find($id);
    }

    /**
     * The refund as it is after a look at the ledger, and what that look
     * was: OrderTransactionService::SYNC_DONE, SYNC_THROTTLED (the paying
     * account was read within the last seconds) or SYNC_FAILED (the ledger
     * could not be read to its end; the refund may have news that is not in
     * the answer).
     *
     * Throttled per paying account and network, in a key space of its own:
     * the payment sync of the same account is neither held back by this nor
     * counted as it.
     *
     * @return array{0: Refund, 1: string}
     */
    public function look(Refund $refund): array
    {
        $throttle = $refund->chain === ChainCatalog::XAHAU ? $this->xahauThrottle : $this->xrplThrottle;

        if (!$throttle->shouldSync($refund->network, $refund->payingAccount)) {
            return [$refund, OrderTransactionService::SYNC_THROTTLED];
        }

        // Before the request, like the payment sync: a node that is down is not asked more often.
        $throttle->markSynced($refund->network, $refund->payingAccount);

        $reconciler = $refund->chain === ChainCatalog::XAHAU ? $this->xahauReconciler : $this->xrplReconciler;

        // A node that fails is in the result ("incomplete"), not an exception.
        $result = $reconciler->reconcile($refund->payingAccount, $refund->network, self::INTERACTIVE_MAX_PAGES);

        $this->took($result);

        return [
            $this->refundsFor($refund->chain)->find($refund->id) ?? $refund,
            $result->complete ? OrderTransactionService::SYNC_DONE : OrderTransactionService::SYNC_FAILED,
        ];
    }

    /**
     * Withdraws the refund, after the core has read the ledger once more:
     * what comes back can be cancelled, executed meanwhile, or still
     * awaiting execution because the ledger could not be read to its end.
     */
    public function cancel(Refund $refund): RefundCancellation
    {
        $cancellation = $this->refundsFor($refund->chain)->cancel($refund->id);

        if ($cancellation->reconciled !== null) {
            $this->took($cancellation->reconciled);
        }

        return $cancellation;
    }

    /**
     * The merchant names the transaction that paid the refund.
     *
     * @throws RefundRefusedException when it is not such a payment
     */
    public function attach(Refund $refund, string $hash): Refund
    {
        return $this->refundsFor($refund->chain)->attach($refund->id, $hash);
    }

    /** The request the merchant signs; null for a refund that no longer awaits execution. */
    public function paymentUri(Refund $refund): ?string
    {
        return $this->refundsFor($refund->chain)->paymentUri($refund);
    }

    /**
     * Where the result of every look at the ledger goes.
     *
     * A finding is reported, to the administration and the log. An execution
     * is logged: the core has stored it, and the order is not touched here.
     * A look that did not reach the end of the ledger is logged as that, so
     * "nothing found" in the answer is never read as "nothing there". So is
     * a refund the look could not look for: one from before a reset of the
     * test network, whose payment is on no ledger any more.
     */
    public function took(ReconcileResult $result): void
    {
        foreach ($result->executed as $refund) {
            $this->logger->info('LedgerDirect: refund found executed on the ledger', [
                'refund' => $refund->id,
                'chain' => $refund->chain,
                'network' => $refund->network,
                'order_transaction' => $refund->platformReference,
                'hash' => $refund->executedHash,
                'matched_by' => $refund->matchedBy,
            ]);
        }

        foreach ($result->findings as $change) {
            if ($change->finding !== null) {
                $this->notifier->finding($change->after, $change->finding);
            }
        }

        foreach ($result->unreachable as $refund) {
            $this->logger->warning('LedgerDirect: refund from before a reset of the test network, no payment for it can be found', [
                'refund' => $refund->id,
                'chain' => $refund->chain,
                'network' => $refund->network,
                'order_transaction' => $refund->platformReference,
                'created_ledger' => $refund->createdLedger,
            ]);
        }

        if (!$result->complete) {
            $this->logger->warning('LedgerDirect: the paying account could not be read to the end', [
                'account' => $result->account,
                'network' => $result->network,
                'reason' => $result->error,
            ]);
        }
    }

    private function refundsFor(string $chain): RefundService
    {
        return match ($chain) {
            ChainCatalog::XRPL => $this->xrplRefunds,
            ChainCatalog::XAHAU => $this->xahauRefunds,
            default => throw new \InvalidArgumentException("There are no refunds on chain '{$chain}'."),
        };
    }

    /**
     * The order transaction's amount as PHP writes the number: Shopware
     * keeps it as a float, and writing it rounds the float's noise away
     * (19.99, not 19.989999999999998). The core reads it as a decimal and
     * takes a value it cannot read for one that does not match the quote.
     */
    private static function orderValue(OrderTransactionEntity $orderTransaction): string
    {
        return (string) $orderTransaction->getAmount()->getTotalPrice();
    }
}
