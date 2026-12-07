<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Tests\Mock\RefundStack;
use Shopware\Core\Framework\Context;

/**
 * What the shop does so that the core can find a payment on an order after
 * a refund of its money: the receiving account is synced before a refund is
 * created and before the core looks, the orders to look at are those with a
 * refund that is followed up, and every finding the core records is told.
 *
 * Which payment is one after a refund, and on which refund it is recorded,
 * is the core's rule and its own tests' subject; here it is run for real.
 */
class PaymentsAfterRefundTest extends RefundFacadeTestCase
{
    /** The ledger the refunds of these tests are created in: the node's validated one. */
    private const CREATED_IN_LEDGER = 5000;

    /**
     * The payment the refund goes back from is on the ledger, and the shop
     * has not synced it yet. The refund is created all the same: the
     * receiving account is read first, unthrottled, and the core then finds
     * the payment in the table.
     */
    public function testBeforeARefundIsCreatedTheReceivingAccountOfItsPaymentIsSynced(): void
    {
        $this->paid('A', '40000000', synced: false);

        $refund = $this->refund(['amount' => '10']);

        $this->assertSame([['XRPL', self::MERCHANT, 'testnet', false]], $this->syncs);
        $this->assertSame(self::hash('A'), $refund->sourceHash);
    }

    public function testOnXahauTheXahauAccountIsSynced(): void
    {
        $this->orderTransaction = $this->orderTransaction(self::xahQuote(), 'paid');
        $this->paid('A', '40000000', 'XAHAU', synced: false);

        $this->refund(['amount' => '10']);

        $this->assertSame([['XAHAU', self::MERCHANT, 'testnet', false]], $this->syncs);
    }

    /** A sync that fails does not keep the refund of a payment the shop has from being created. */
    public function testASyncThatFailsDoesNotKeepTheRefundBack(): void
    {
        $this->paid('A', '40000000');
        $this->syncFails = true;

        $refund = $this->refund(['amount' => '10']);

        $this->assertTrue($refund->isAwaitingExecution());
        $this->assertCount(1, $this->syncs);
    }

    public function testAnOrderWithAnOpenRefundOfItsMoneyIsFollowedUp(): void
    {
        $this->paid('A', '40000000');
        $this->refund(['amount' => '10']);

        $followedUp = $this->facade()->followedUpOrders(Context::createDefaultContext());

        $this->assertSame([self::ORDER_TRANSACTION], array_keys($followedUp));
        $this->assertSame(self::TAG, $followedUp[self::ORDER_TRANSACTION]->destinationTag);
        $this->assertSame(self::MERCHANT, $followedUp[self::ORDER_TRANSACTION]->destinationAccount);
    }

    /** Paid out, the refund is followed up for the core's grace period, and then no longer. */
    public function testAnExecutedRefundIsFollowedUpForItsGracePeriodAndThenNot(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);
        $this->look($refund);
        $this->assertTrue($this->stored($refund)->isExecuted());

        $this->assertSame([self::ORDER_TRANSACTION], array_keys($this->facade()->followedUpOrders(Context::createDefaultContext())));

        $this->clock->advance(RefundReconciler::GRACE_SECONDS + 1);

        $this->assertSame([], $this->facade()->followedUpOrders(Context::createDefaultContext()));
    }

    /** A withdrawn refund carries no payment after it, nor does a return of a surplus. */
    public function testACancelledRefundAndAReturnAreNotFollowedUpForPayments(): void
    {
        $this->paid('A', '50000000');
        $refund = $this->refund(['amount' => '10']);
        $this->clock->advance(RefundStack::THROTTLE_SECONDS + 1);
        $this->assertTrue($this->facade()->cancel($refund)->refund?->isCancelled());

        $this->assertSame([], $this->facade()->followedUpOrders(Context::createDefaultContext()));

        $return = $this->refund(['purpose' => Refund::PURPOSE_SURPLUS_RETURN, 'amount' => '10']);

        $this->assertSame([], $this->facade()->followedUpOrders(Context::createDefaultContext()));
        $this->assertTrue($this->stored($return)->isAwaitingExecution(), 'the return is still watched, for its own payment');
    }

    /** An order that is gone is left out without a word; one whose record cannot be read is logged. */
    public function testAnOrderThatIsGoneOrCannotBeReadIsLeftOut(): void
    {
        $this->paid('A', '40000000');
        $this->refund(['amount' => '10']);

        $this->orderTransaction?->setCustomFields([OrderTransactionService::CUSTOM_FIELDS_KEY => ['schema_version' => 1, 'chain' => 'XRPL']]);
        $this->assertSame([], $this->facade()->followedUpOrders(Context::createDefaultContext()));
        $this->assertTrue($this->logged('warning', 'LedgerDirect: the payment record of an order with a refund could not be read'));

        $this->orderTransaction = null;
        $this->assertSame([], $this->facade()->followedUpOrders(Context::createDefaultContext()));
    }

    /** A refund in the XRP Ledger's table whose order now holds a Xahau record is not the XRP Ledger's to look at. */
    public function testAnOrderWhoseRecordIsOnAnotherChainThanItsRefundIsLeftOut(): void
    {
        $this->paid('A', '40000000');
        $this->refund(['amount' => '10']);

        $this->orderTransaction = $this->orderTransaction(self::xahQuote(), 'paid');

        $this->assertSame([], $this->facade()->followedUpOrders(Context::createDefaultContext()));
    }

    /** A table that cannot be listed is logged and does not keep the other chain from being asked. */
    public function testATableThatCannotBeReadDoesNotKeepTheOtherChainBack(): void
    {
        $this->xrplRefunds->failsToList = true;

        $this->assertSame([], $this->facade()->followedUpOrders(Context::createDefaultContext()));

        $this->assertCount(2, $this->logs('error', 'LedgerDirect: the refunds of a network could not be read to look for payments after them'));
        $this->assertSame(['mainnet', 'testnet'], $this->sorted($this->xahauRefunds->askedFor));
    }

    /**
     * RF-17 as the core sees it: 40 paid, 10 being refunded, and the
     * customer pays again in a later ledger. It is the core's finding on the
     * refund, told once to whoever may read orders as the customer's
     * payment, and not again by the next look.
     */
    public function testAPaymentAfterTheRefundIsTheCoresFindingAndIsToldOnce(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paid('AGAIN', '24000000', ledger: self::CREATED_IN_LEDGER + 1);

        $this->assertSame(1, $this->facade()->lookForPaymentsAfter($this->facade()->followedUpOrders(Context::createDefaultContext())));

        $findings = $this->stored($refund)->findings;
        $this->assertCount(1, $findings);
        $this->assertSame(RefundFinding::PAYMENT_AFTER_REFUND, $findings[0]->code);
        $this->assertSame(self::hash('AGAIN'), $findings[0]->hash);
        $this->assertSame(self::CUSTOMER, $findings[0]->account, 'the customer sent it');

        $this->assertCount(1, $this->notifications);
        $this->assertSame(
            'LedgerDirect: a payment arrived for order 10042 after a refund of its money was created (payment_after_refund, ' . self::hash('AGAIN') . '). Open the order to see what arrived.',
            $this->notifications[0]['message']
        );
        $this->assertSame(['order:read'], $this->notifications[0]['requiredPrivileges']);

        $this->assertSame(0, $this->facade()->lookForPaymentsAfter($this->facade()->followedUpOrders(Context::createDefaultContext())));
        $this->assertCount(1, $this->notifications, 'told once');
    }

    /** In any asset: a token on an order quoted in XRP is a payment after the refund too. */
    public function testAPaymentInAnotherAssetIsToldToo(): void
    {
        $this->paid('A', '40000000');
        $this->refund(['amount' => '10']);
        $this->paid('TOKEN', ['currency' => 'USD', 'issuer' => 'rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt', 'value' => '5'], ledger: self::CREATED_IN_LEDGER + 1);

        $this->assertSame(1, $this->facade()->lookForPaymentsAfter($this->facade()->followedUpOrders(Context::createDefaultContext())));
        $this->assertStringContainsString(self::hash('TOKEN'), $this->notifications[0]['message']);
    }

    /** A payment from before the refund is none after it, also one the sync stores only now. */
    public function testAPaymentBeforeTheRefundIsNone(): void
    {
        $this->paid('A', '40000000');
        $this->refund(['amount' => '10']);
        $this->paid('EARLIER', '24000000', ledger: self::CREATED_IN_LEDGER - 1);

        $this->assertSame(0, $this->facade()->lookForPaymentsAfter($this->facade()->followedUpOrders(Context::createDefaultContext())));
        $this->assertSame([], $this->notifications);
    }

    /** One order whose refunds cannot be read is logged; the others are looked at all the same. */
    public function testOneOrderThatFailsDoesNotKeepTheOthersBack(): void
    {
        $this->paid('A', '40000000');
        $this->refund(['amount' => '10']);
        $this->paid('AGAIN', '24000000', ledger: self::CREATED_IN_LEDGER + 1);
        $this->xahauRefunds->unreadable = true;

        $orders = ['0190c1d8a0e24c2b9c1e1a7b1d2e3f77' => self::xahQuote()] + $this->facade()->followedUpOrders(Context::createDefaultContext());

        $this->assertSame(1, $this->facade()->lookForPaymentsAfter($orders));
        $this->assertTrue($this->logged('error', 'LedgerDirect: could not look for payments after the refund of an order'));
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }
}
