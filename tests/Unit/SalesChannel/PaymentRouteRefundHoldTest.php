<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\SalesChannel;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentStatus;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Exception\RefundInProgressException;
use Hardcastle\LedgerDirect\Presentation\PaymentPageView;
use Hardcastle\LedgerDirect\SalesChannel\PaymentRoute;
use Hardcastle\LedgerDirect\Service\HeadlessTargets;
use Hardcastle\LedgerDirect\Service\OrderAccessGuard;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\PaymentRedirect;
use Hardcastle\LedgerDirect\Service\PaymentStateService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Tests\Mock\LedgerDirect\Service\ConfigurationServiceMock;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

/**
 * The Store API routes while a refund of the order's money holds the order
 * transaction: nothing is asked of the customer, and every status answer is
 * the core's `refund` (status schema 2), never `settled` and never a rest
 * that counts money which went back.
 *
 * The transaction, the state handler and the refund facade are the test's;
 * the route, PaymentStateService and PaymentRedirect are the real ones.
 */
class PaymentRouteRefundHoldTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const ORDER_ID = 'order-id';

    private const TX_ID = 'order-transaction-id';

    /** @var OrderTransactionService&Mockery\MockInterface */
    private OrderTransactionService $orderTransactionService;

    /** @var OrderTransactionStateHandler&Mockery\MockInterface */
    private OrderTransactionStateHandler $stateHandler;

    /** @var RefundFacade&Mockery\MockInterface */
    private RefundFacade $refunds;

    private Context $context;

    /** @var array<string, string> the plugin configuration; an external front end's templates where a test has one */
    private array $configuration = [];

    protected function setUp(): void
    {
        /** @var OrderTransactionService&Mockery\MockInterface $orderTransactionService */
        $orderTransactionService = Mockery::mock(OrderTransactionService::class);
        $this->orderTransactionService = $orderTransactionService;
        /** @var OrderTransactionStateHandler&Mockery\MockInterface $stateHandler no state is set in any of these cases */
        $stateHandler = Mockery::mock(OrderTransactionStateHandler::class);
        $this->stateHandler = $stateHandler;
        /** @var RefundFacade&Mockery\MockInterface $refunds */
        $refunds = Mockery::mock(RefundFacade::class);
        $this->refunds = $refunds;
        $this->context = new Context(new SystemSource());
    }

    /**
     * RF-17: a part was paid, it is being refunded, and the customer sends
     * the rest with the page open. The sum says settled. The answer must
     * not: it is the core's `refund`, with what arrived and nothing due, and
     * it sends the page to the notice.
     */
    #[TestWith([PaymentStatus::HOLD_OPEN])]
    #[TestWith([PaymentStatus::HOLD_EXECUTED])]
    public function testAPaymentThatWouldSettleIsAnsweredRefundAndThePageIsSentToTheNotice(string $hold): void
    {
        $partial = $this->xrpQuote()->withFulfillment('FIRST', 16.0, 'CTID');
        $settledBySum = $this->xrpQuote()->withFulfillment('SECOND', 40.0, 'CTID');
        $transaction = $this->transaction('paid_partially', $partial, $settledBySum);

        $this->givenOrder($transaction);
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->once()->andReturn($settledBySum);
        $this->holds($hold);

        $payload = $this->check();

        $this->assertSame(
            ['schema_version', 'state', 'base_asset', 'amount_requested', 'amount_paid', 'shortfall', 'seconds_left', 'refund', 'hash', 'redirect'],
            array_keys($payload),
            'the contract\'s eight fields, all of them, the payment on record, and where to go'
        );
        $this->assertSame(2, $payload['schema_version']);
        $this->assertSame('refund', $payload['state']);
        $this->assertSame($hold, $payload['refund']);
        $this->assertSame(40.0, $payload['amount_paid'], 'what arrived, undiminished: the core\'s rule');
        $this->assertNull($payload['shortfall']);
        $this->assertNull($payload['seconds_left']);
        $this->assertSame(40.0, $payload['amount_requested']);
        $this->assertSame('SECOND', $payload['hash']);
        $this->assertSame('frontend.checkout.ledger-direct.payment?orderId=order-id&deepLinkCode=the-code', $payload['redirect']);
    }

    /** A payment that does not settle is not "partial" on the page either: the rest it names counts what goes back. */
    public function testAPartialPaymentIsAnsweredRefundWithoutARest(): void
    {
        $partial = $this->xrpQuote()->withFulfillment('FIRST', 16.0, 'CTID');
        $this->givenOrder($this->transaction('paid_partially', $partial));
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->once()->andReturn($partial);
        $this->holds(PaymentStatus::HOLD_OPEN);

        $payload = $this->check();

        $this->assertSame('refund', $payload['state']);
        $this->assertSame('open', $payload['refund']);
        $this->assertSame(16.0, $payload['amount_paid']);
        $this->assertNull($payload['shortfall']);
        $this->assertArrayHasKey('redirect', $payload);
    }

    /** The quote's own clock does not tell: past its expiry the state is `refund`, not `expired`, which would say nothing arrived. */
    public function testWithAnExpiredQuoteTheAnswerIsStillRefund(): void
    {
        $settledBySum = $this->xrpQuote(expiry: time() - 60)->withFulfillment('SECOND', 40.0, 'CTID');
        $this->givenOrder($this->transaction('paid_partially', $settledBySum));
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->once()->andReturn($settledBySum);
        $this->holds(PaymentStatus::HOLD_EXECUTED);

        $payload = $this->check();

        $this->assertSame('refund', $payload['state']);
        $this->assertSame('executed', $payload['refund']);
        $this->assertSame(40.0, $payload['amount_paid']);
    }

    /**
     * An external front end is sent to its order page. Its payment page
     * would ask for a quote, be refused, poll, and be sent there again.
     */
    public function testAnExternalFrontEndIsSentToItsOrderPageNotItsPaymentPage(): void
    {
        $this->configuration = [
            'LedgerDirect.config.headlessPaymentPageUrl' => 'https://frontend.example/pay/{orderId}?code={deepLinkCode}&return={returnUrl}',
            'LedgerDirect.config.headlessOrderPageUrl' => 'https://frontend.example/order/{orderId}?code={deepLinkCode}',
        ];
        $partial = $this->xrpQuote()->withFulfillment('FIRST', 16.0, 'CTID');
        $this->givenOrder($this->transaction('paid_partially', $partial));
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->once()->andReturn($partial);
        $this->holds(PaymentStatus::HOLD_OPEN);

        $this->assertSame('https://frontend.example/order/order-id?code=the-code', $this->check()['redirect']);
    }

    /**
     * The refund was booked and the transaction is "refunded": a page that
     * is still open is sent to the order, as for every closed transaction,
     * and is told `refund`, not "paid" with the sum of an order that was
     * paid back.
     */
    public function testAClosedTransactionWithARefundIsSentToTheOrderWithoutBeingCalledPaid(): void
    {
        $paid = $this->xrpQuote()->withFulfillment('FIRST', 40.0, 'CTID');
        $this->givenOrder($this->transaction('refunded', $paid));
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->never();
        $this->holds(PaymentStatus::HOLD_EXECUTED);

        $payload = $this->check();

        $this->assertSame('refund', $payload['state']);
        $this->assertSame('executed', $payload['refund']);
        $this->assertSame(40.0, $payload['amount_paid']);
        $this->assertSame('frontend.account.order.single.page?deepLinkCode=the-code', $payload['redirect'], 'the order page, not the notice: nothing waits any more');
    }

    /** A closed transaction without a refund is answered as it always was, in schema 2. */
    public function testAClosedTransactionWithoutARefundIsAnsweredAsAlways(): void
    {
        $paid = $this->xrpQuote()->withFulfillment('FIRST', 40.0, 'CTID');
        $this->givenOrder($this->transaction('paid', $paid));
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->never();
        $this->holds(null);

        $payload = $this->check();

        $this->assertSame(2, $payload['schema_version']);
        $this->assertSame('settled', $payload['state']);
        $this->assertNull($payload['refund']);
        $this->assertSame('FIRST', $payload['hash']);
        $this->assertSame('frontend.account.order.single.page?deepLinkCode=the-code', $payload['redirect']);
    }

    /**
     * A tab of a replaced attempt is answered from the current attempt's
     * record. When a refund holds that one, the old tab is told `refund`,
     * not "paid", before it is sent on.
     */
    public function testAReplacedAttemptsPageIsNotToldPaidOfAnAttemptARefundHolds(): void
    {
        $settledBySum = $this->xrpQuote()->withFulfillment('SECOND', 40.0, 'CTID');
        $this->givenOrder($this->transaction('paid_partially', $settledBySum));
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->never();
        $this->holds(PaymentStatus::HOLD_OPEN);

        $payload = $this->route()->check(
            self::ORDER_ID,
            new Request(['deepLinkCode' => 'the-code', 'orderTransactionId' => 'a-replaced-attempt']),
            $this->salesChannelContext()
        )->getObject()->getVars();

        $this->assertSame('refund', $payload['state']);
        $this->assertSame('open', $payload['refund']);
        $this->assertSame('frontend.checkout.ledger-direct.payment?orderId=order-id&deepLinkCode=the-code', $payload['redirect']);
    }

    /** Without a refund on the order nothing changes: the answer carries what arrived and no redirect. */
    public function testWithoutARefundThePartialPaymentIsReportedAsItWas(): void
    {
        $partial = $this->xrpQuote()->withFulfillment('FIRST', 16.0, 'CTID');
        $this->givenOrder($this->transaction('paid_partially', $partial));
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->once()->andReturn($partial);
        $this->holds(null);

        $payload = $this->check();

        $this->assertSame('partial', $payload['state']);
        $this->assertSame(16.0, $payload['amount_paid']);
        $this->assertNull($payload['refund']);
        $this->assertArrayNotHasKey('redirect', $payload);
    }

    /**
     * The refund table cannot be read. Nothing is set to paid on a guess,
     * and the answer is that of an order without a refund: a customer who
     * paid in full is told so while the order waits for a look that can
     * read the table.
     */
    public function testWhenTheRefundsCannotBeReadTheAnswerIsThatOfAnOrderWithoutARefund(): void
    {
        $partial = $this->xrpQuote()->withFulfillment('FIRST', 16.0, 'CTID');
        $settledBySum = $this->xrpQuote()->withFulfillment('SECOND', 40.0, 'CTID');
        $this->givenOrder($this->transaction('paid_partially', $partial, $settledBySum));
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->once()->andReturn($settledBySum);
        $this->refunds->shouldReceive('holding')->andThrow(new \RuntimeException('The refund table cannot be read.'));
        $this->refunds->shouldReceive('holdOn')->with(self::TX_ID, Mockery::type(PaymentIntent::class))->andReturn(null);
        $this->stateHandler->shouldReceive('paid')->never();

        $payload = $this->check();

        $this->assertSame('settled', $payload['state']);
        $this->assertNull($payload['refund']);
        $this->assertArrayNotHasKey('redirect', $payload, 'the transaction is still open: not set to paid');
    }

    /**
     * No payment instructions for a front end of its own: 409 with a code
     * of its own and whether the refund is still open, so it can show the
     * notice and stop asking.
     */
    #[TestWith(['quote', PaymentStatus::HOLD_OPEN])]
    #[TestWith(['quote', PaymentStatus::HOLD_EXECUTED])]
    #[TestWith(['refresh', PaymentStatus::HOLD_OPEN])]
    public function testQuoteAndRefreshHandOutNoPaymentInstructions(string $route, string $hold): void
    {
        $expired = $this->xrpQuote(expiry: time() - 60);
        $this->givenOrder($this->transaction('paid_partially', $expired));
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->once()->andReturn(null);
        $this->orderTransactionService->shouldReceive('prepareOrderTransaction')->never();
        $this->holds($hold);

        try {
            $this->route()->{$route}(self::ORDER_ID, new Request(['deepLinkCode' => 'the-code']), $this->salesChannelContext());
            $this->fail('expected a refusal');
        } catch (RefundInProgressException $refused) {
            $this->assertSame(409, $refused->getStatusCode());
            $this->assertSame('LEDGER_DIRECT__REFUND_IN_PROGRESS', $refused->getErrorCode());
            $this->assertSame(['state' => $hold], $refused->getParameters());
        }
    }

    /** What the refund facade says about the order transaction, to the lock and to the routes. */
    private function holds(?string $hold): void
    {
        $refund = $hold === null ? null : Refund::request(
            id: str_repeat('a', 32), chain: 'XRPL', network: 'testnet', purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: self::TX_ID, sourceHash: str_repeat('A', 64), serial: 1,
            payingAccount: 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            destination: new RefundDestination('rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk', 7, RefundDestination::ORIGIN_STATED),
            amount: LedgerAmount::native('16'), reference: str_repeat('D', 64), createdAt: 1_800_000_000, createdLedger: 2000, createdBy: 'm.jansen',
        );

        $this->refunds->shouldReceive('holding')->with(self::TX_ID, Mockery::type(PaymentIntent::class))->andReturn($refund);
        $this->refunds->shouldReceive('holdOn')->with(self::TX_ID, Mockery::type(PaymentIntent::class))->andReturn($hold);
    }

    /**
     * @return array<string, mixed>
     */
    private function check(): array
    {
        return $this->route()->check(self::ORDER_ID, new Request(['deepLinkCode' => 'the-code']), $this->salesChannelContext())->getObject()->getVars();
    }

    private function route(): PaymentRoute
    {
        $settlementPolicy = new SettlementPolicy();

        /** @var RouterInterface&Mockery\MockInterface $router */
        $router = Mockery::mock(RouterInterface::class);
        $router->shouldReceive('generate')->andReturnUsing(
            static fn (string $name, array $parameters = []): string => $name . '?' . http_build_query($parameters)
        );

        return new PaymentRoute(
            $this->orderTransactionService,
            new OrderAccessGuard($this->orderTransactionService),
            $settlementPolicy,
            new PaymentStateService($this->stateHandler, $this->orderTransactionService, $settlementPolicy, new NullLogger(), $this->refunds, \Hardcastle\LedgerDirect\Tests\Mock\PaymentTransitions::over($this->stateHandler)),
            new PaymentRedirect($router, new HeadlessTargets(ConfigurationServiceMock::createInstance($this->configuration))),
            new PaymentPageView($settlementPolicy, ConfigurationServiceMock::createInstance([])),
            $this->refunds
        );
    }

    private function salesChannelContext(): SalesChannelContext
    {
        $salesChannel = new SalesChannelEntity();
        $salesChannel->setId('sales-channel-id');
        $salesChannel->setName('Shop');

        /** @var SalesChannelContext&Mockery\MockInterface $context */
        $context = Mockery::mock(SalesChannelContext::class);
        $context->shouldReceive('getContext')->andReturn($this->context);
        $context->shouldReceive('getCustomer')->andReturn(null);
        $context->shouldReceive('getSalesChannel')->andReturn($salesChannel);

        return $context;
    }

    private function givenOrder(OrderTransactionEntity $orderTransaction): void
    {
        $currency = new CurrencyEntity();
        $currency->setId('currency-id');
        $currency->setSymbol('€');

        $order = new OrderEntity();
        $order->setId(self::ORDER_ID);
        $order->setOrderNumber('10010');
        $order->setDeepLinkCode('the-code');
        $order->setSalesChannelId('sales-channel-id');
        $order->setCurrency($currency);
        $order->setTransactions(new OrderTransactionCollection([$orderTransaction]));

        $this->orderTransactionService->shouldReceive('getOrderWithTransactions')->with(self::ORDER_ID, $this->context)->andReturn($order);
    }

    /**
     * @param PaymentIntent $record the payment record on the transaction when the request arrives
     * @param PaymentIntent|null $afterSync the record once the sync has written what it found; the same when null
     */
    private function transaction(string $state, PaymentIntent $record, ?PaymentIntent $afterSync = null): OrderTransactionEntity
    {
        $stateEntity = new StateMachineStateEntity();
        $stateEntity->setTechnicalName($state);

        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId(self::TX_ID);
        $orderTransaction->setUniqueIdentifier(self::TX_ID);
        $orderTransaction->setStateMachineState($stateEntity);
        $orderTransaction->setAmount(new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        // Read once before the sync writes, by the guard of the attempt; afterwards as the sync left it.
        $reads = 0;
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->with($orderTransaction)->andReturnUsing(
            static function () use (&$reads, $record, $afterSync): PaymentIntent {
                return ++$reads <= 1 || $afterSync === null ? $record : $afterSync;
            }
        );

        return $orderTransaction;
    }

    /** 100.00 EUR quoted as 40 XRP. */
    private function xrpQuote(?int $expiry = null): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment', chain: 'XRPL', network: 'testnet', baseAsset: 'XRP', quoteCurrency: 'EUR',
            pairing: 'XRP/EUR', exchangeRate: 2.5, amountRequested: 40.0,
            destinationAccount: 'rMerchant', destinationTag: 114729, expiry: $expiry ?? time() + 300,
        );
    }
}
