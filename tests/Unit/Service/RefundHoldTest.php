<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Tests\Mock\RefundStack;
use RuntimeException;

/**
 * Which refund holds an order transaction, by the core's rule: while it
 * does, no payment sets the transaction to paid by itself, the payment page
 * asks for nothing, and every status answer is `refund`.
 */
class RefundHoldTest extends RefundFacadeTestCase
{
    public function testAnOrderTransactionWithoutARefundIsHeldByNothing(): void
    {
        $this->paid('A', '40000000');

        $this->assertNull($this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote()));
        $this->assertNull($this->facade()->holdOn(self::ORDER_TRANSACTION, self::xrpQuote()));
    }

    public function testARefundOfTheOrdersMoneyHoldsFromItsCreationOn(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);

        $this->assertSame($refund->id, $this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote())?->id);
        $this->assertSame(PaymentStatus::HOLD_OPEN, $this->facade()->holdOn(self::ORDER_TRANSACTION, self::xrpQuote()));
    }

    public function testItStillHoldsOnceItIsExecuted(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->paysAsAsked($refund);
        $this->look($refund);

        $this->assertSame($refund->id, $this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote())?->id);
        $this->assertSame(PaymentStatus::HOLD_EXECUTED, $this->facade()->holdOn(self::ORDER_TRANSACTION, self::xrpQuote()));
    }

    /**
     * One paid out and another on its way: the page says a refund is being
     * processed, and the refund named is the one still open.
     */
    public function testAnOpenRefundComesBeforeAnExecutedOne(): void
    {
        $this->paid('A', '40000000');
        $executed = $this->refund(['amount' => '10']);
        $this->paysAsAsked($executed);
        $this->look($executed);
        $open = $this->refund(['amount' => '5']);

        $this->assertSame($open->id, $this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote())?->id);
        $this->assertSame(PaymentStatus::HOLD_OPEN, $this->facade()->holdOn(self::ORDER_TRANSACTION, self::xrpQuote()));
    }

    /** Also when the open one is the older of the two. */
    public function testAnOpenRefundComesBeforeAnExecutedOneCreatedAfterIt(): void
    {
        $this->paid('A', '40000000');
        $open = $this->refund(['amount' => '5']);
        $executed = $this->refund(['amount' => '10']);
        $this->paysAsAsked($executed);
        $this->look($executed);

        $this->assertTrue($this->stored($executed)->isExecuted());
        $this->assertSame($open->id, $this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote())?->id);
        $this->assertSame(PaymentStatus::HOLD_OPEN, $this->facade()->holdOn(self::ORDER_TRANSACTION, self::xrpQuote()));
    }

    /** Withdrawn, the order can be paid again. */
    public function testACancelledRefundHoldsNothing(): void
    {
        $this->paid('A', '40000000');
        $refund = $this->refund(['amount' => '10']);
        $this->clock->advance(RefundStack::THROTTLE_SECONDS + 1);
        $this->assertTrue($this->facade()->cancel($refund)->refund?->isCancelled());

        $this->assertNull($this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote()));
        $this->assertNull($this->facade()->holdOn(self::ORDER_TRANSACTION, self::xrpQuote()));
    }

    /**
     * Returning a surplus takes nothing from what counts for the order: a
     * payment that settles it still does.
     */
    public function testTheReturnOfASurplusHoldsNothingOpenOrExecuted(): void
    {
        $this->paid('A', '50000000');
        $return = $this->refund(['purpose' => Refund::PURPOSE_SURPLUS_RETURN, 'amount' => '10']);

        $this->assertNull($this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote()));

        $this->paysAsAsked($return);
        $this->look($return);

        $this->assertTrue($this->stored($return)->isExecuted());
        $this->assertNull($this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote()));
    }

    /** A refund is on one order transaction; another attempt of the order has its own tag and its own sum. */
    public function testARefundHoldsItsOwnOrderTransactionOnly(): void
    {
        $this->paid('A', '40000000');
        $this->refund(['amount' => '10']);

        $this->assertNull($this->facade()->holding('0190c1d8a0e24c2b9c1e1a7b1d2e3f99', self::xrpQuote()));
    }

    /** Refunds are looked up on the chain of the payment record, and Stellar has none. */
    public function testAnOrderOnAChainWithoutRefundsIsHeldByNothingAndAsksNoTable(): void
    {
        $this->xrplRefunds->unreadable = true;
        $this->xahauRefunds->unreadable = true;

        $stellar = PaymentIntent::quote(
            type: 'stellar-xlm-payment', chain: 'STELLAR', network: 'testnet', baseAsset: 'XLM', quoteCurrency: 'EUR',
            pairing: 'XLM/EUR', exchangeRate: 0.25, amountRequested: 400.0,
            destinationAccount: 'GDQP2KPQGKIHYJGXNUIYOMHARUARCA7DJT5FO2FFOOKY3B2WSQHG4W37', destinationTag: self::TAG,
        );

        $this->assertNull($this->facade()->holding(self::ORDER_TRANSACTION, $stellar));
        $this->assertNull($this->facade()->holdOn(self::ORDER_TRANSACTION, $stellar));
        $this->assertSame([], $this->logger->records(), 'no table was asked, so none failed');
    }

    /**
     * The same account and tag exist on the test network and the main one.
     * A refund of test money does not hold an order quoted on the other
     * network: the core's rule, not a filter of the plugin's own.
     */
    public function testARefundOnAnotherNetworkHoldsNothing(): void
    {
        $this->xrplRefunds->insert(Refund::request(
            id: str_repeat('b', 32), chain: 'XRPL', network: 'mainnet', purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: self::ORDER_TRANSACTION, sourceHash: self::hash('A'), serial: 1, payingAccount: self::MERCHANT,
            destination: new RefundDestination(self::CUSTOMER, 7, RefundDestination::ORIGIN_STATED),
            amount: LedgerAmount::native('10'), reference: str_repeat('D', 64), createdAt: self::NOW, createdLedger: 5000, createdBy: 'm.jansen',
        ));

        $this->assertNull($this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote()));
        $this->assertNull($this->facade()->holdOn(self::ORDER_TRANSACTION, self::xrpQuote()));
    }

    public function testOnXahauTheXahauTableIsAsked(): void
    {
        $this->orderTransaction = $this->orderTransaction(self::xahQuote(), 'paid_partially');
        $this->paid('A', '40000000', 'XAHAU');
        $refund = $this->refund(['amount' => '10']);

        $this->assertSame($refund->id, $this->facade()->holding(self::ORDER_TRANSACTION, self::xahQuote())?->id);
        $this->assertSame(PaymentStatus::HOLD_OPEN, $this->facade()->holdOn(self::ORDER_TRANSACTION, self::xahQuote()));
        $this->assertNull($this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote()), 'and the XRP Ledger knows nothing of it');
    }

    /**
     * What an unreadable table means is not the same everywhere, so
     * holding() does not decide it. For the payment page and every status
     * answer it holds nothing: a customer is not kept from paying because a
     * table cannot be read.
     */
    public function testATableThatCannotBeReadIsThrownByHoldingAndHoldsNothingForThePage(): void
    {
        $this->paid('A', '40000000');
        $this->refund(['amount' => '10']);
        $this->xrplRefunds->unreadable = true;

        $this->assertNull($this->facade()->holdOn(self::ORDER_TRANSACTION, self::xrpQuote()));
        $this->assertTrue($this->logged('error', 'LedgerDirect: the refunds of an order transaction could not be read for its payment status'));

        $this->expectException(RuntimeException::class);
        $this->facade()->holding(self::ORDER_TRANSACTION, self::xrpQuote());
    }
}
