<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Clock\SystemClock;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\PaymentOverview;
use Hardcastle\LedgerDirect\Core\Refund\ReconcileResult;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundCancellation;
use Hardcastle\LedgerDirect\Core\Refund\RefundChange;
use Hardcastle\LedgerDirect\Core\Refund\RefundPreview;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Core\Refund\RefundRequest;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Framework\Context;
use Throwable;

/**
 * The Shopware side of a refund: from an order transaction and what a user
 * typed to the core's request, and from a refund's id to the chain it is on.
 *
 * Which refund may exist, where it may go and what executes it is decided in
 * the core (INVARIANTS.md, "Refund") and not looked at again here. **Nothing
 * here sends money.** A refund is a payment request the merchant signs in
 * their own wallet; the core finds the payment on the ledger afterwards.
 *
 * Seven things are this class's own:
 *
 * - **What the shop knows goes into a request from the shop, never from the
 *   caller:** the payment record, the order transaction the refund is filed
 *   under, the value the quote was made for, and who asks.
 * - **A refund's id does not say which chain it is on.** The XRP Ledger and
 *   Xahau have a table each, so an id is looked up in both.
 * - **Every look at the ledger ends in took().** The core hands a finding
 *   out once: in the look that stored it, or, when that look failed before
 *   it could, in a later look on the same refund. A result that is dropped
 *   is a finding nobody is told about.
 * - **An execution is booked where it is found** (RefundBooking): by the
 *   look that found it, by the one that named its transaction, and by the
 *   scheduled pass for whatever a request left unbooked.
 * - **A destination somebody entered is made known** when the refund is
 *   created, to everybody who may change orders.
 * - **Whether a refund holds an order transaction** is the core's rule
 *   (holding(), holdOn()), asked with the transaction as the reference the
 *   refunds are filed under. While one holds, no payment sets the
 *   transaction to paid by itself, the payment page asks for nothing, and
 *   every status answer is the core's `refund`.
 * - **The receiving account is read before the core looks at it:** before a
 *   refund is created, and in the scheduled pass before the core looks for
 *   payments that arrived on an order after its refund. The core reads the
 *   shop's tables only, so a payment the sync has not stored yet would be
 *   missed, or counted on the wrong side of the refund.
 */
class RefundFacade
{
    /**
     * Pages of 200 of the paying account's transactions a request reads at
     * most: somebody waits for the answer. A look that ends there is
     * incomplete and says so; the next one reads on from where it ended.
     */
    private const INTERACTIVE_MAX_PAGES = 5;

    private readonly ClockInterface $clock;

    /**
     * @param RefundRepositoryInterface $xrplRefundTable the table $xrplRefunds is on; read for the
     *     refunds the scheduled pass follows up, which the refund service does not list
     */
    public function __construct(
        private readonly RefundService $xrplRefunds,
        private readonly RefundReconciler $xrplReconciler,
        private readonly SyncThrottle $xrplThrottle,
        private readonly RefundService $xahauRefunds,
        private readonly RefundReconciler $xahauReconciler,
        private readonly SyncThrottle $xahauThrottle,
        private readonly RefundNotifier $notifier,
        private readonly RefundBooking $booking,
        private readonly LoggerInterface $logger,
        private readonly OrderTransactionService $orderTransactions,
        private readonly RefundRepositoryInterface $xrplRefundTable,
        private readonly RefundRepositoryInterface $xahauRefundTable,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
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
     * The receiving account of the payment it refunds is synced first, not
     * held back by the throttle of the payment page: the core counts what
     * the shop's table holds, and a payment that is on the ledger before
     * the refund must be stored before it, or the core would take it for a
     * payment after the refund. A sync that fails is logged and the refund
     * is created all the same; the next sync stores what is missing, in
     * the ledger it arrived in.
     *
     * @throws RefundRefusedException with the core's reasons
     */
    public function create(RefundRequest $request): Refund
    {
        $intent = $request->intent;
        $refunds = $this->refundsFor($intent->chain);

        $this->orderTransactions->syncLedger($intent->chain, $intent->destinationAccount, $intent->network, throttled: false);

        $refund = $refunds->create($request);

        $this->notifier->destinationEntered($refund);

        return $refund;
    }

    /**
     * The refund of the order's money that holds this order transaction, by
     * the core's rule (RefundService::holding()): on the payment record's
     * network, one that awaits execution if there is one, else the newest
     * executed one, else null. A cancelled refund holds nothing, and neither
     * does the return of a surplus or of a wrong token. Null on a chain
     * without refunds, without asking a table.
     *
     * While one holds, the sum of what arrived still contains what went back
     * or is about to: the core does not subtract refunds. So a payment must
     * not settle the order by itself, and the payment page must not ask for
     * "the rest" of that sum.
     *
     * Throws what the refund table throws. What an unreadable table means is
     * the caller's to say, and it is not the same everywhere: nothing is set
     * to paid on a guess (PaymentStateService), and no customer is kept from
     * paying on one (holdOn()).
     */
    public function holding(string $orderTransactionId, PaymentIntent $intent): ?Refund
    {
        if (!self::hasRefunds($intent->chain)) {
            return null;
        }

        return $this->refundsFor($intent->chain)->holding($intent, $orderTransactionId);
    }

    /**
     * The hold as every status answer passes it to the core
     * (RefundService::holdOn()): PaymentStatus::HOLD_OPEN, HOLD_EXECUTED or
     * null. For the payment page, the routes behind it and the
     * administration's payment card.
     *
     * A refund table that cannot be read holds nothing here and is logged:
     * page and status are then those of an order without a refund, and what
     * arrives is still not set to paid on a guess (PaymentStateService).
     */
    public function holdOn(string $orderTransactionId, PaymentIntent $intent): ?string
    {
        if (!self::hasRefunds($intent->chain)) {
            return null;
        }

        try {
            return $this->refundsFor($intent->chain)->holdOn($intent, $orderTransactionId);
        } catch (Throwable $error) {
            $this->logger->error('LedgerDirect: the refunds of an order transaction could not be read for its payment status', [
                'order_transaction' => $orderTransactionId,
                'exception' => $error->getMessage(),
            ]);

            return null;
        }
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
     * An executed refund that is not booked yet is booked by this look,
     * whether it found the execution itself or an earlier one did and did
     * not get to booking it. So the refund is read again in every case,
     * also when the ledger is not asked.
     *
     * @return array{0: Refund, 1: string}
     */
    public function look(Refund $refund): array
    {
        $throttle = $refund->chain === ChainCatalog::XAHAU ? $this->xahauThrottle : $this->xrplThrottle;

        if (!$throttle->shouldSync($refund->network, $refund->payingAccount)) {
            return [$this->booked($refund), OrderTransactionService::SYNC_THROTTLED];
        }

        // Before the request, like the payment sync: a node that is down is not asked more often.
        $throttle->markSynced($refund->network, $refund->payingAccount);

        $reconciler = $refund->chain === ChainCatalog::XAHAU ? $this->xahauReconciler : $this->xrplReconciler;

        // A node that fails is in the result ("incomplete"), not an exception.
        $result = $reconciler->reconcile($refund->payingAccount, $refund->network, self::INTERACTIVE_MAX_PAGES);

        $this->took($result);

        return [
            // What this look found executed, took() has booked or tried to; it is not tried twice.
            $this->booked($refund, tried: $result->executed),
            $result->complete ? OrderTransactionService::SYNC_DONE : OrderTransactionService::SYNC_FAILED,
        ];
    }

    /**
     * The refund as it is stored now, booked if it is executed and was not.
     *
     * @param list<Refund> $tried refunds whose booking was attempted a moment ago
     */
    private function booked(Refund $refund, array $tried = []): Refund
    {
        $now = $this->refundsFor($refund->chain)->find($refund->id) ?? $refund;

        if (!$now->isExecuted() || $now->isBooked()) {
            return $now;
        }

        foreach ($tried as $other) {
            if ($other->id === $now->id) {
                return $now;
            }
        }

        return $this->booking->book($now);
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
     * The merchant names the transaction that paid the refund. That executes
     * it without a look at the paying account, so it is booked here: no
     * result of a pass will name it.
     *
     * @throws RefundRefusedException when it is not such a payment
     */
    public function attach(Refund $refund, string $hash): Refund
    {
        return $this->booking->book($this->refundsFor($refund->chain)->attach($refund->id, $hash));
    }

    /** The request the merchant signs; null for a refund that no longer awaits execution. */
    public function paymentUri(Refund $refund): ?string
    {
        return $this->refundsFor($refund->chain)->paymentUri($refund);
    }

    /**
     * Where the result of every look at the ledger goes.
     *
     * A finding is reported, to the administration and the log, before
     * anything else is done with the result: the core hands it out once,
     * and a result that arrives here is the only time. An execution is
     * logged and booked. A look that did not reach the end of the ledger is
     * logged as that, so "nothing found" in the answer is never read as
     * "nothing there". So is a refund the look could not look for: one from
     * before a reset of the test network, whose payment is on no ledger any
     * more.
     */
    public function took(ReconcileResult $result): void
    {
        $this->report($result);

        foreach ($result->unreachable as $refund) {
            $this->logger->warning('LedgerDirect: refund from before a reset of the test network, no payment for it can be found', [
                'refund' => $refund->id,
                'chain' => $refund->chain,
                'network' => $refund->network,
                'order_transaction' => $refund->platformReference,
                'created_ledger' => $refund->createdLedger,
            ]);
        }

        foreach ($result->executed as $refund) {
            $this->booking->book($refund);
        }
    }

    /**
     * What the scheduled task does before it looks at open orders: reads the
     * paying account of every refund that is looked after, on both chains
     * and on both networks, and books what is executed.
     *
     * Both networks, whatever the shop is set to now: a refund created
     * during a test phase is still looked after when the shop has gone
     * live. A network without such refunds costs one query and no request
     * to a node. The core reads an account with an open refund on every
     * call and one with closed refunds only once an hour.
     *
     * Booked is every executed refund the core still lists as unbooked, not
     * only what this pass found: an execution found by a request that did
     * not get to booking it is picked up here.
     *
     * One chain or network that fails is logged and does not keep the
     * others back, and nothing here keeps the task from the open orders.
     *
     * @return array{accounts: int, incomplete: int, executed: int, findings: int, unreachable: int, booked: int, failed: int}
     */
    public function lookAfterWatched(): array
    {
        $summary = ['accounts' => 0, 'incomplete' => 0, 'executed' => 0, 'findings' => 0, 'unreachable' => 0, 'booked' => 0, 'failed' => 0];

        $stacks = [
            ChainCatalog::XRPL => [$this->xrplReconciler, $this->xrplRefunds],
            ChainCatalog::XAHAU => [$this->xahauReconciler, $this->xahauRefunds],
        ];

        foreach ($stacks as $chain => [$reconciler, $refunds]) {
            foreach (ChainCatalog::chain($chain)->networks as $network) {
                try {
                    foreach ($reconciler->reconcileWatched($network) as $result) {
                        $this->report($result);

                        ++$summary['accounts'];
                        $summary['incomplete'] += $result->complete ? 0 : 1;
                        $summary['executed'] += count($result->executed);
                        $summary['findings'] += count($result->findings);
                        // Counted, not logged one by one: such a refund stays until it is cancelled,
                        // and a line per refund every five minutes says nothing new.
                        $summary['unreachable'] += count($result->unreachable);
                    }

                    foreach ($refunds->awaitingBooking($network) as $refund) {
                        $summary['booked'] += $this->booking->book($refund)->isBooked() ? 1 : 0;
                    }
                } catch (Throwable $error) {
                    ++$summary['failed'];

                    $this->logger->error('LedgerDirect: the refunds of a network could not be looked after', [
                        'chain' => $chain,
                        'network' => $network,
                        'exception' => $error->getMessage(),
                    ]);
                }
            }
        }

        return $summary;
    }

    /**
     * The order transactions with a refund of the order's money that is
     * followed up (open, or closed within the core's grace period), each
     * with its payment record: what the scheduled pass syncs the receiving
     * accounts of and then hands to lookForPaymentsAfter().
     *
     * Both chains and both networks, as lookAfterWatched(). Which refund
     * carries a payment, and whether it is still followed up, the core
     * decides again when it looks; this only names the orders to ask about.
     * A cancelled refund is not followed up for payments, nor is a return.
     *
     * A table that cannot be read, an order transaction that is gone and a
     * payment record that cannot be read are logged and left out; none
     * keeps the others back.
     *
     * @return array<string, PaymentIntent> by order transaction id
     */
    public function followedUpOrders(Context $context): array
    {
        $closedSince = $this->clock->now()->getTimestamp() - RefundReconciler::GRACE_SECONDS;
        $references = [];

        foreach ([ChainCatalog::XRPL => $this->xrplRefundTable, ChainCatalog::XAHAU => $this->xahauRefundTable] as $chain => $table) {
            foreach (ChainCatalog::chain($chain)->networks as $network) {
                try {
                    foreach ($table->watchedAccounts($network, $closedSince) as $account) {
                        foreach ($table->findWatched($network, $account, $closedSince) as $refund) {
                            if ($refund->purpose === Refund::PURPOSE_ORDER_REFUND && !$refund->isCancelled()) {
                                $references[$refund->platformReference] = $chain;
                            }
                        }
                    }
                } catch (Throwable $error) {
                    $this->logger->error('LedgerDirect: the refunds of a network could not be read to look for payments after them', [
                        'chain' => $chain,
                        'network' => $network,
                        'exception' => $error->getMessage(),
                    ]);
                }
            }
        }

        $intents = [];

        foreach ($references as $orderTransactionId => $chain) {
            $orderTransactionId = (string) $orderTransactionId;

            try {
                $orderTransaction = $this->orderTransactions->getOrderTransactionById($orderTransactionId, $context);
                $intent = $orderTransaction === null ? null : $this->orderTransactions->readPaymentIntent($orderTransaction);
            } catch (Throwable $error) {
                $intent = null;
                $this->logger->warning('LedgerDirect: the payment record of an order with a refund could not be read', [
                    'order_transaction' => $orderTransactionId,
                    'exception' => $error->getMessage(),
                ]);
            }

            // A record on another chain than its refund's table is not this table's to ask about.
            if ($intent !== null && $intent->chain === $chain) {
                $intents[$orderTransactionId] = $intent;
            }
        }

        return $intents;
    }

    /**
     * Asks the core for payments that arrived on these orders after a
     * refund of their money (RefundService::lookForPaymentsAfter()) and
     * tells every finding it records, as every other finding is told. The
     * core reads the shop's tables only: the caller has synced the receiving
     * accounts first.
     *
     * One order that fails is logged and does not keep the others back.
     *
     * @param array<string, PaymentIntent> $orders by order transaction id, as followedUpOrders() gives them
     * @return int the findings told
     */
    public function lookForPaymentsAfter(array $orders): int
    {
        $told = 0;

        foreach ($orders as $orderTransactionId => $intent) {
            try {
                $changes = $this->refundsFor($intent->chain)->lookForPaymentsAfter($intent, (string) $orderTransactionId);
            } catch (Throwable $error) {
                $this->logger->error('LedgerDirect: could not look for payments after the refund of an order', [
                    'order_transaction' => (string) $orderTransactionId,
                    'exception' => $error->getMessage(),
                ]);

                continue;
            }

            foreach ($changes as $change) {
                $this->tell($change);
                ++$told;
            }
        }

        return $told;
    }

    /**
     * Findings to the administration and the log, executions and an
     * unfinished look to the log. Books nothing.
     */
    private function report(ReconcileResult $result): void
    {
        foreach ($result->findings as $change) {
            $this->tell($change);
        }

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

        if (!$result->complete) {
            $this->logger->warning('LedgerDirect: the paying account could not be read to the end', [
                'account' => $result->account,
                'network' => $result->network,
                'reason' => $result->error,
            ]);
        }
    }

    /** A finding to the administration and the log; a change without one tells nothing. */
    private function tell(RefundChange $change): void
    {
        if ($change->finding !== null) {
            $this->notifier->finding($change->after, $change->finding);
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
