<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\RefundBooking;
use Hardcastle\LedgerDirect\Tests\Mock\RefundStack;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * What an executed refund does in the shop, and that it does it once.
 *
 * Nothing is booked before the ledger shows the refund's payment: every case
 * here starts with a refund that awaits execution and changes nothing.
 */
class RefundBookingTest extends RefundFacadeTestCase
{
    public function testARefundThatAwaitsExecutionChangesNothingOnTheOrder(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund();

        $looked = $this->look($refund);

        $this->assertTrue($looked->isAwaitingExecution());
        $this->assertSame([], $this->stateChanges);
        $this->assertSame([], $this->copies);
        $this->assertSame(0, $this->askedForTransitions);
    }

    public function testAPartOfTheOrdersMoneyGoingBackSetsTheTransactionToRefundedPartially(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);

        $booked = $this->look($refund);

        $this->assertSame(['refund_partially'], $this->stateChanges);
        $this->assertTrue($booked->isBooked());
        $this->assertSame(RefundBooking::NOTE_REFUNDED_PARTIALLY, $booked->bookingNote);
        $this->assertSame(self::NOW + RefundStack::THROTTLE_SECONDS + 1, $booked->bookedAt);
        $this->assertTrue($this->logged('info', 'LedgerDirect: refund booked'));
    }

    public function testAllOfTheOrdersMoneyGoingBackSetsTheTransactionToRefunded(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => null, 'everything' => true]);
        $this->paysAsAsked($refund);

        $booked = $this->look($refund);

        $this->assertSame(['refund'], $this->stateChanges);
        $this->assertSame(RefundBooking::NOTE_REFUNDED, $booked->bookingNote);
    }

    /**
     * Full or partial is the core's answer over all executed refunds of the
     * order, not what this one refund was: the second of two halves is the
     * one that makes it full.
     */
    public function testTheRefundThatReturnsTheRestMakesItRefunded(): void
    {
        $this->paid('A', '40000000');
        $first = $this->refund(['amount' => '10']);
        $this->paysAsAsked($first, 'FIRST');
        $this->look($first);

        $rest = $this->refund(['amount' => null, 'everything' => true]);
        $this->assertSame('30', $rest->amount->value);
        $this->paysAsAsked($rest, 'REST');
        $booked = $this->look($rest);

        $this->assertSame(['refund_partially', 'refund'], $this->stateChanges);
        $this->assertSame(RefundBooking::NOTE_REFUNDED, $booked->bookingNote);
    }

    /**
     * Shopware has no way from "refunded (partially)" to itself: a second
     * part going back is booked with the state as it is.
     */
    public function testAStateThatIsAlreadySetIsNotSetAgain(): void
    {
        $this->paid('A', '40000000');
        $this->setState('refunded_partially');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);

        $booked = $this->look($refund);

        $this->assertSame([], $this->stateChanges);
        $this->assertSame(0, $this->askedForTransitions, 'nothing is asked of the state machine for a state that is already there');
        $this->assertTrue($booked->isBooked());
        $this->assertSame(RefundBooking::NOTE_ALREADY . 'refunded_partially', $booked->bookingNote);
    }

    /**
     * A merchant set the transaction to "refunded" by hand before paying
     * part back, or the shop's state machine has no such transition from
     * where the transaction is. The state stays, the refund is booked, and
     * the note says so; it is not tried again with every run.
     */
    #[TestWith(['refunded', []])]
    #[TestWith(['open', []])]
    #[TestWith(['paid', ['refund']], 'the other of the two transitions is not this one')]
    public function testWithoutATransitionTheStateStaysAndTheRefundIsBookedOnce(string $state, array $offered): void
    {
        $this->paid('A', '40000000');
        $this->setState($state);
        $this->transitions = $offered;
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);

        $booked = $this->look($refund);

        $this->assertSame([], $this->stateChanges);
        $this->assertTrue($booked->isBooked());
        $this->assertSame(RefundBooking::NOTE_NO_TRANSITION . $state, $booked->bookingNote);
        $this->assertTrue($this->logged('notice', 'LedgerDirect: refund booked without a change of state, the state machine has no such transition'));

        $this->transitions = ['refund', 'refund_partially'];
        $this->look($refund);
        $this->facade()->lookAfterWatched();

        $this->assertSame([], $this->stateChanges, 'booked is booked: a transition that appears later is not taken');
        $this->assertSame(1, $this->askedForTransitions);
    }

    /**
     * Returning a surplus is not a refund of the order's money: the order is
     * as paid as it was.
     */
    public function testReturningASurplusLeavesTheStateAndIsWrittenOnTheOrder(): void
    {
        $this->paid('A', '50000000');
        $refund = $this->refund(['purpose' => Refund::PURPOSE_SURPLUS_RETURN, 'amount' => '10']);
        $this->paysAsAsked($refund);

        $booked = $this->look($refund);

        $this->assertSame([], $this->stateChanges);
        $this->assertSame(0, $this->askedForTransitions);
        $this->assertTrue($booked->isBooked());
        $this->assertSame(RefundBooking::NOTE_NO_STATE_CHANGE . Refund::PURPOSE_SURPLUS_RETURN, $booked->bookingNote);
        $this->assertSame(Refund::PURPOSE_SURPLUS_RETURN, $this->copies[0][$refund->id]['purpose']);
    }

    public function testTheOrderTransactionKeepsACopyOfTheExecutedRefund(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);

        $this->look($refund);

        $this->assertSame([[
            $refund->id => [
                'hash' => self::hash('EXECUTION'),
                'amount' => '10',
                'currency' => 'XRP',
                'issuer' => null,
                'purpose' => Refund::PURPOSE_ORDER_REFUND,
                'executed_at' => gmdate(\DATE_ATOM, self::PAID_AT),
            ],
        ]], $this->copies);
    }

    /**
     * The copy is the list of every executed refund of the order
     * transaction, read from the table with each booking. An open refund and
     * a cancelled one are not in it.
     */
    public function testTheCopyListsEveryExecutedRefundOfTheOrderTransactionAndNoOther(): void
    {
        $this->paid('A', '40000000');
        $first = $this->refund(['amount' => '10']);
        $this->paysAsAsked($first, 'FIRST');
        $this->look($first);

        $cancelled = $this->refund(['amount' => '3']);
        $this->clock->advance(RefundStack::THROTTLE_SECONDS + 1);
        $this->assertTrue($this->facade()->cancel($cancelled)->refund?->isCancelled());
        $open = $this->refund(['amount' => '4']);

        $second = $this->refund(['amount' => '5']);
        $this->paysAsAsked($second, 'SECOND');
        $this->look($second);

        $copy = $this->copies[array_key_last($this->copies)];

        $this->assertSame([$first->id, $second->id], array_keys($copy));
        $this->assertSame(self::hash('FIRST'), $copy[$first->id]['hash']);
        $this->assertSame('5', $copy[$second->id]['amount']);
        $this->assertArrayNotHasKey($open->id, $copy);
    }

    public function testOnXahauTheCopyNamesXah(): void
    {
        $this->orderTransaction = $this->orderTransaction(self::xahQuote(), 'paid');
        $this->paid('A', '40000000', 'XAHAU');
        $refund = $this->refund(['amount' => '10']);
        $this->assertSame('XAHAU', $refund->chain);
        $this->paysAsAsked($refund);

        $booked = $this->look($refund);

        $this->assertTrue($booked->isBooked());
        $this->assertSame('XAH', $this->copies[0][$refund->id]['currency']);
        $this->assertSame(['refund_partially'], $this->stateChanges);
    }

    /** One that looks again finds the execution booked, and so does the scheduled pass. */
    public function testAnExecutionIsBookedOnce(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);

        $this->look($refund);
        $this->look($refund);
        $this->facade()->lookAfterWatched();

        $this->assertSame(['refund_partially'], $this->stateChanges);
        $this->assertCount(1, $this->copies);
        $this->assertCount(1, $this->logs('info', 'LedgerDirect: refund booked'));
    }

    /**
     * A claim is a lease: while another process holds it, the refund is left
     * to that process; once it has run out, whoever looks next books.
     */
    public function testARefundSomebodyElseIsBookingIsLeftToThemUntilTheirClaimRunsOut(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);

        // Found executed, and not booked by the look that found it.
        $this->failingStateChanges = 1;
        $this->look($refund);
        // Another process is at it now.
        $executed = $this->stored($refund);
        $this->assertTrue($this->xrplRefunds->update($executed->withBookingClaim($this->clock->timestamp() + 60), $executed->version));
        $this->copies = [];

        $this->look($refund);
        $this->facade()->lookAfterWatched();

        $this->assertSame([], $this->stateChanges);
        $this->assertSame([], $this->copies);
        $this->assertFalse($this->stored($refund)->isBooked());

        $this->clock->advance(61);
        $this->look($refund);

        $this->assertSame(['refund_partially'], $this->stateChanges);
        $this->assertTrue($this->stored($refund)->isBooked());
    }

    /**
     * The state could not be written. The refund is not booked, the claim is
     * given back, and the next look books it; it does not wait for the claim
     * to run out.
     */
    public function testAStateThatCannotBeWrittenIsTriedAgainByTheNextLook(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);
        $this->failingStateChanges = 1;

        $first = $this->look($refund);

        $this->assertTrue($first->isExecuted());
        $this->assertFalse($first->isBooked());
        $this->assertSame([], $this->stateChanges);
        $this->assertTrue($this->logged('error', 'LedgerDirect: an executed refund could not be booked, the next run tries again'));
        $this->assertLessThanOrEqual($this->clock->timestamp(), (int) $this->stored($refund)->bookingClaimedUntil, 'the claim is given back');

        $second = $this->look($refund);

        $this->assertTrue($second->isBooked());
        $this->assertSame(['refund_partially'], $this->stateChanges);
    }

    /**
     * A look within the throttle's interval asks no node. It still books an
     * executed refund an earlier look did not get to booking.
     */
    public function testALookThatAsksNoNodeStillBooksWhatIsExecuted(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);
        $this->failingStateChanges = 1;
        $this->look($refund);
        $asked = \count($this->node->calls);

        [$again, $sync] = $this->facade()->look($refund);

        $this->assertSame(OrderTransactionService::SYNC_THROTTLED, $sync);
        $this->assertCount($asked, $this->node->calls);
        $this->assertTrue($again->isBooked());
        $this->assertSame(['refund_partially'], $this->stateChanges);
    }

    /**
     * The look that finds an execution and cannot book it does not try a
     * second time in the same breath.
     */
    public function testTheLookThatFoundTheExecutionTriesItsBookingOnce(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);
        $this->failingStateChanges = 2;

        $this->look($refund);

        $this->assertSame(1, $this->failingStateChanges, 'one attempt, one failure');
        $this->assertCount(1, $this->logs('error', 'LedgerDirect: an executed refund could not be booked, the next run tries again'));
    }

    /**
     * A finding is named by the pass that made it and by no later one. A
     * booking that fails in the same pass must not keep it from being told,
     * and must not keep the next refund from being booked.
     */
    public function testABookingThatFailsKeepsNeitherAFindingNorTheNextBookingBack(): void
    {
        $this->paid('A', '40000000');
        $first = $this->refund(['amount' => '10']);
        $second = $this->refund(['amount' => '5']);
        $withFinding = $this->refund(['amount' => '4']);

        $this->paysAsAsked($first, 'FIRST');
        $this->paysAsAsked($second, 'SECOND');
        // The request of the third, paid in another amount: a finding, not an execution.
        $this->pays('SHORT', '1000000', $withFinding->reference);
        $this->failingStateChanges = 1;

        $this->look($first);

        $this->assertCount(1, $this->notifications, 'the finding is told');
        $this->assertStringContainsString('amount_mismatch', $this->notifications[0]['message']);
        $this->assertFalse($this->stored($first)->isBooked());
        $this->assertTrue($this->stored($second)->isBooked(), 'the second execution of the pass is booked although the first could not be');
    }

    /**
     * Naming the transaction executes the refund without a pass over the
     * paying account; no result will ever name it, so it is booked there.
     */
    public function testARefundExecutedByANamedTransactionIsBooked(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        // Paid in another amount, so no pass takes it for the execution.
        $this->pays('BY-HAND', '9000000');

        $attached = $this->facade()->attach($refund, self::hash('BY-HAND'));

        $this->assertTrue($attached->isExecuted());
        $this->assertTrue($attached->isBooked());
        $this->assertSame(['refund_partially'], $this->stateChanges);
        $this->assertSame('9', $this->copies[0][$refund->id]['amount'], 'the copy names what was delivered, not what was asked for');
    }

    /**
     * The order transaction is gone (the order was deleted). There is
     * nothing to write to, and there never will be: the refund is booked
     * with that note, not tried again for a week.
     */
    public function testAnOrderTransactionThatIsGoneEndsTheBooking(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);
        $this->orderTransaction = null;

        $booked = $this->look($refund);

        $this->assertTrue($booked->isBooked());
        $this->assertSame(RefundBooking::NOTE_ORDER_TRANSACTION_GONE, $booked->bookingNote);
        $this->assertSame([], $this->stateChanges);
        $this->assertSame([], $this->copies);
        $this->assertTrue($this->logged('warning', 'LedgerDirect: executed refund of an order transaction that no longer exists'));
    }

    /**
     * Without a readable payment record nobody can say whether the order was
     * refunded in full. The copy is written, the state is left, and that is
     * the end of it: loud once, not every five minutes.
     */
    #[TestWith(['none'])]
    #[TestWith(['unreadable'])]
    #[TestWith(['of another chain'])]
    public function testWithoutAReadablePaymentRecordTheStateIsLeftAndTheCopyWritten(string $record): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);
        $this->orderTransaction?->setCustomFields(match ($record) {
            'none' => [],
            'unreadable' => [OrderTransactionService::CUSTOM_FIELDS_KEY => ['schema_version' => 99]],
            // The transaction was quoted again on Xahau; the refund is the XRP Ledger's.
            default => [OrderTransactionService::CUSTOM_FIELDS_KEY => self::xahQuote()->toArray()],
        });

        $booked = $this->look($refund);

        $this->assertTrue($booked->isBooked());
        $this->assertSame(RefundBooking::NOTE_NO_PAYMENT_RECORD, $booked->bookingNote);
        $this->assertSame([], $this->stateChanges);
        $this->assertCount(1, $this->copies);
        $this->assertTrue($this->logged('error', 'LedgerDirect: executed refund of an order transaction without a readable payment record, state left as it is'));
    }

    /**
     * The payment table was emptied after a reset of the test network, so
     * the order's payments no longer show what the refund paid back. Nobody
     * can say "in full" or "in part" then, and nothing is guessed: the state
     * stays, and the refund is booked with that note.
     */
    public function testARefundTheOrdersPaymentsDoNotShowLeavesTheState(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);
        $this->xrplPayments->truncate();

        $booked = $this->look($refund);

        $this->assertTrue($booked->isBooked());
        $this->assertSame(RefundBooking::NOTE_NOT_COUNTED, $booked->bookingNote);
        $this->assertSame([], $this->stateChanges);
        $this->assertSame(0, $this->askedForTransitions);
        $this->assertCount(1, $this->copies);
        $this->assertTrue($this->logged('error', 'LedgerDirect: executed refund that the order\'s payments do not show, state left as it is'));
    }

    /**
     * RF-15: the administration is closed. The scheduled pass reads the
     * paying account, finds the payment and books it, with no request for
     * the refund's status.
     */
    public function testTheScheduledPassFindsAndBooksWithoutAnybodyAsking(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);

        $summary = $this->facade()->lookAfterWatched();

        $this->assertSame(['accounts' => 1, 'incomplete' => 0, 'executed' => 1, 'findings' => 0, 'unreachable' => 0, 'booked' => 1, 'failed' => 0], $summary);
        $this->assertTrue($this->stored($refund)->isBooked());
        $this->assertSame(['refund_partially'], $this->stateChanges);
        $this->assertTrue($this->logged('info', 'LedgerDirect: refund found executed on the ledger'));
    }

    /**
     * An execution a request found and did not get to booking is picked up
     * by the scheduled pass, although that pass finds nothing new.
     */
    public function testTheScheduledPassBooksWhatARequestLeftUnbooked(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);
        $this->failingStateChanges = 1;
        $this->look($refund);

        $summary = $this->facade()->lookAfterWatched();

        $this->assertSame(0, $summary['executed']);
        $this->assertSame(1, $summary['booked']);
        $this->assertTrue($this->stored($refund)->isBooked());
    }

    public function testTheScheduledPassTellsAFinding(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->pays('SHORT', '1000000', $refund->reference);

        $summary = $this->facade()->lookAfterWatched();

        $this->assertSame(1, $summary['findings']);
        $this->assertCount(1, $this->notifications);
        $this->assertSame([], $this->stateChanges);
    }

    /**
     * Refunds outlive a change of the shop's network: both networks of both
     * chains are asked, and one without refunds costs no request to a node.
     */
    public function testTheScheduledPassAsksBothNetworksOfBothChainsAndNoNodeWithoutRefunds(): void
    {
        $summary = $this->facade()->lookAfterWatched();

        $this->assertSame(['mainnet', 'testnet'], array_values(array_unique($this->xrplRefunds->askedFor)));
        $this->assertSame(['mainnet', 'testnet'], array_values(array_unique($this->xahauRefunds->askedFor)));
        $this->assertSame([], $this->node->calls);
        $this->assertSame(0, $summary['accounts'] + $summary['booked'] + $summary['failed']);
    }

    /**
     * A table that cannot be read on one chain does not keep the other
     * chain's refund from being found and booked, and nothing is thrown at
     * the scheduled task.
     */
    public function testAChainThatFailsDoesNotKeepTheOtherBack(): void
    {
        $this->orderTransaction = $this->orderTransaction(self::xahQuote(), 'paid');
        $this->paid('A', '40000000', 'XAHAU');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);
        $this->xrplRefunds->failsToList = true;

        $summary = $this->facade()->lookAfterWatched();

        $this->assertSame(2, $summary['failed'], 'both networks of the XRP Ledger');
        $this->assertSame(1, $summary['booked']);
        $this->assertTrue($this->stored($refund)->isBooked());
        $this->assertCount(2, $this->logs('error', 'LedgerDirect: the refunds of a network could not be looked after'));
    }

    /**
     * A refund from before a reset of the test network stays until somebody
     * cancels it. The scheduled pass counts it and does not warn about it
     * every five minutes; the look of somebody who asked does warn.
     */
    public function testARefundFromBeforeAResetIsCountedByTheScheduledPassAndNamedToWhoeverAsks(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->node->validatedLedger = 100;

        $summary = $this->facade()->lookAfterWatched();

        $this->assertSame(1, $summary['unreachable']);
        $this->assertFalse($this->logged('warning', 'LedgerDirect: refund from before a reset of the test network, no payment for it can be found'));

        $this->look($refund);

        $this->assertTrue($this->logged('warning', 'LedgerDirect: refund from before a reset of the test network, no payment for it can be found'));
    }
}
