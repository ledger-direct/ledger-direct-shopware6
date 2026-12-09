<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Components\PaymentHandler;

use Hardcastle\LedgerDirect\Components\PaymentHandler\XrplPaymentHandler;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Core\Price\OraclesDisagreeException;
use Hardcastle\LedgerDirect\Exception\PriceTemporarilyUnavailableException;
use Hardcastle\LedgerDirect\Service\HeadlessTargets;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\PaymentStateService;
use Hardcastle\LedgerDirect\Tests\Mock\LedgerDirect\Service\ConfigurationServiceMock;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\HttpException;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

/**
 * The handler reads the stored PaymentIntent and lets the core's SettlementPolicy decide; what
 * is asserted here is the mapping of that decision onto Shopware's transaction states.
 */
class XrplPaymentHandlerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const TX_ID = 'order-transaction-id';

    /** @var RouterInterface&Mockery\MockInterface */
    private RouterInterface $router;

    /** @var OrderTransactionStateHandler&Mockery\MockInterface */
    private OrderTransactionStateHandler $stateHandler;

    /** @var OrderTransactionService&Mockery\MockInterface */
    private OrderTransactionService $transactionService;

    private XrplPaymentHandler $handler;

    private Context $context;

    protected function setUp(): void
    {
        /** @var RouterInterface&Mockery\MockInterface $router */
        $router = Mockery::mock(RouterInterface::class);
        $this->router = $router;
        /** @var OrderTransactionStateHandler&Mockery\MockInterface $stateHandler */
        $stateHandler = Mockery::mock(OrderTransactionStateHandler::class);
        $this->stateHandler = $stateHandler;
        /** @var OrderTransactionService&Mockery\MockInterface $transactionService */
        $transactionService = Mockery::mock(OrderTransactionService::class);
        $this->transactionService = $transactionService;

        $this->handler = new XrplPaymentHandler($this->router, $this->transactionService, $this->paymentStateService(), new HeadlessTargets(ConfigurationServiceMock::createInstance([])));
        $this->context = new Context(new SystemSource());
    }

    public function testSupportsReturnsFalse(): void
    {
        $this->assertFalse($this->handler->supports(PaymentHandlerType::REFUND, 'payment-method-id', $this->context));
        $this->assertFalse($this->handler->supports(PaymentHandlerType::RECURRING, 'payment-method-id', $this->context));
    }

    /**
     * The redirect carries the order's deepLinkCode: it is what lets a guest
     * open the payment page and poll the status without a login. And the
     * transaction this attempt is: the page of an attempt the customer has
     * replaced by another payment method tells from it that it is over.
     */
    public function testPayRedirectsToThePaymentPageWithTheOrderSecret(): void
    {
        $order = new OrderEntity();
        $order->setId('order-id');
        $order->setDeepLinkCode('the-deep-link-code');
        $order->setSalesChannelId('sales-channel-id');

        $orderTransaction = Mockery::mock(OrderTransactionEntity::class);
        $orderTransaction->shouldReceive('getOrder')->andReturn($order);
        $orderTransaction->shouldReceive('getId')->andReturn(self::TX_ID);

        $this->transactionService->shouldReceive('getOrderTransactionById')
            ->with(self::TX_ID, $this->context)
            ->andReturn($orderTransaction);
        $this->transactionService->shouldReceive('prepareOrderTransaction')
            ->once()
            ->with($order, $orderTransaction, $this->context);
        $this->router->shouldReceive('generate')
            ->once()
            ->with('frontend.checkout.ledger-direct.payment', [
                'orderId' => 'order-id',
                'returnUrl' => 'https://shop.example/payment/finalize-transaction?_sw_payment_token=t',
                'deepLinkCode' => 'the-deep-link-code',
                'orderTransactionId' => self::TX_ID,
            ])
            ->andReturn('/ledger-direct/payment/order-id?returnUrl=...&deepLinkCode=the-deep-link-code');

        $response = $this->handler->pay(
            new Request(),
            new PaymentTransactionStruct(self::TX_ID, 'https://shop.example/payment/finalize-transaction?_sw_payment_token=t'),
            $this->context,
            null
        );

        $this->assertNotNull($response);
        $this->assertStringContainsString('deepLinkCode=the-deep-link-code', $response->getTargetUrl());
    }

    /**
     * A sales channel with an external front end: the customer is sent to
     * its payment page, built from the merchant's template with the same
     * three values, URL-encoded; the storefront route is not generated.
     */
    public function testPayRedirectsToTheExternalFrontEndWhereOneIsConfigured(): void
    {
        $order = new OrderEntity();
        $order->setId('order-id');
        $order->setDeepLinkCode('the-deep-link-code');
        $order->setSalesChannelId('headless-channel');

        $orderTransaction = Mockery::mock(OrderTransactionEntity::class);
        $orderTransaction->shouldReceive('getOrder')->andReturn($order);
        $this->transactionService->shouldReceive('getOrderTransactionById')->andReturn($orderTransaction);
        $this->transactionService->shouldReceive('prepareOrderTransaction')->once();
        $this->router->shouldReceive('generate')->never();

        $handler = new XrplPaymentHandler($this->router, $this->transactionService, $this->paymentStateService(), new HeadlessTargets(ConfigurationServiceMock::createInstance([
            'LedgerDirect.config.headlessPaymentPageUrl' => 'https://frontend.example/pay/{orderId}?code={deepLinkCode}&return={returnUrl}',
        ])));

        $response = $handler->pay(new Request(), new PaymentTransactionStruct(self::TX_ID, 'https://shop.example/payment/finalize-transaction?_sw_payment_token=t'), $this->context, null);

        $this->assertSame(
            'https://frontend.example/pay/order-id?code=the-deep-link-code&return=https%3A%2F%2Fshop.example%2Fpayment%2Ffinalize-transaction%3F_sw_payment_token%3Dt',
            $response?->getTargetUrl()
        );
    }

    /**
     * No price at checkout stays a failure — Shopware marks the transaction
     * failed and offers to pay again — but one with a reason: Shopware's
     * payment processor puts the error code of an HttpException on the
     * error URL, and the order's payment page shows the matching text.
     */
    public function testPayWithoutAPriceFailsWithTheErrorCodeForTryingAgain(): void
    {
        $order = new OrderEntity();
        $order->setId('order-id');
        $order->setDeepLinkCode('the-deep-link-code');
        $order->setSalesChannelId('sales-channel-id');

        $orderTransaction = Mockery::mock(OrderTransactionEntity::class);
        $orderTransaction->shouldReceive('getOrder')->andReturn($order);
        $this->transactionService->shouldReceive('getOrderTransactionById')->andReturn($orderTransaction);
        $this->transactionService->shouldReceive('prepareOrderTransaction')->once()
            ->andThrow(new OraclesDisagreeException('No usable price for XRP/EUR: the oracles disagree.'));
        $this->router->shouldReceive('generate')->never();

        try {
            $this->handler->pay(new Request(), new PaymentTransactionStruct(self::TX_ID, 'https://shop.example/return'), $this->context, null);
            $this->fail('expected the payment to fail');
        } catch (PriceTemporarilyUnavailableException $exception) {
            $this->assertInstanceOf(HttpException::class, $exception);
            $this->assertSame('LEDGER_DIRECT__PRICE_UNAVAILABLE', $exception->getErrorCode());
            $this->assertInstanceOf(OraclesDisagreeException::class, $exception->getPrevious());
        }
    }

    /**
     * The order's payment page — where Shopware sends the customer after a
     * failed payment — names the reason for exactly that error code.
     */
    public function testTheOrderPaymentPageExplainsAMissingPrice(): void
    {
        $template = (string) file_get_contents(__DIR__ . '/../../../../src/Resources/views/storefront/page/account/order/index.html.twig');

        $this->assertStringContainsString("page.errorCode == '" . PriceTemporarilyUnavailableException::ERROR_CODE . "'", $template);
        $this->assertStringContainsString("'LedgerDirect.checkout.priceUnavailable'|trans", $template);
        $this->assertStringContainsString('{{ parent() }}', $template, 'every other error code keeps Shopware\'s text');

        foreach (['en-GB', 'de-DE'] as $locale) {
            $snippets = json_decode((string) file_get_contents(__DIR__ . "/../../../../src/Resources/snippet/storefront/ledger-direct.{$locale}.json"), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertNotEmpty($snippets['LedgerDirect']['checkout']['priceUnavailable'] ?? null, $locale);
        }
    }

    public function testFinalizeMarksPaidWhenFullyPaid(): void
    {
        $this->givenStoredIntent($this->xrpQuote(100.0)->withFulfillment('HASH', 100.0, 'CTID'));
        $this->stateHandler->shouldReceive('paid')->once()->with(self::TX_ID, $this->context);

        $this->finalize();
    }

    /**
     * The core tolerates 0.15 % on the native asset; the handler must not add a stricter check.
     */
    public function testFinalizeMarksPaidWithinTheCoreTolerance(): void
    {
        $this->givenStoredIntent($this->xrpQuote(100.0)->withFulfillment('HASH', 99.85, 'CTID'));
        $this->stateHandler->shouldReceive('paid')->once()->with(self::TX_ID, $this->context);

        $this->finalize();
    }

    public function testFinalizeMarksPartiallyPaidWhenUnderpaidBeyondTolerance(): void
    {
        $this->givenStoredIntent($this->xrpQuote(100.0)->withFulfillment('HASH', 90.0, 'CTID'));
        $this->stateHandler->shouldReceive('paidPartially')->once()->with(self::TX_ID, $this->context);

        $this->finalize();
    }

    public function testFinalizeReopensWhenNoTransactionOnLedger(): void
    {
        $this->givenStoredIntent($this->xrpQuote(100.0)); // quoted, nothing arrived
        $this->stateHandler->shouldReceive('reopen')->once()->with(self::TX_ID, $this->context);

        $this->finalize();
    }

    public function testFinalizeReopensWhenTheOrderWasNeverQuoted(): void
    {
        $this->givenStoredIntent(null);
        $this->stateHandler->shouldReceive('reopen')->once()->with(self::TX_ID, $this->context);

        $this->finalize();
    }

    /**
     * The status endpoint set `paid` before the customer came back. Shopware has no paid → paid
     * transition, so a second attempt would throw and Shopware would fail the transaction.
     */
    public function testFinalizeLeavesAnAlreadyPaidTransactionAlone(): void
    {
        $this->givenStoredIntent($this->xrpQuote(100.0)->withFulfillment('HASH', 100.0, 'CTID'), state: 'paid');
        $this->stateHandler->shouldReceive('paid')->never();
        $this->stateHandler->shouldReceive('paidPartially')->never();

        $this->finalize();
    }

    /**
     * A top-up after a partial payment: paid_partially → paid is a transition Shopware allows.
     */
    public function testFinalizeMovesAPartiallyPaidTransactionToPaid(): void
    {
        $this->givenStoredIntent($this->xrpQuote(100.0)->withFulfillment('HASH', 100.0, 'CTID'), state: 'paid_partially');
        $this->stateHandler->shouldReceive('paid')->once()->with(self::TX_ID, $this->context);

        $this->finalize();
    }

    /**
     * open → open is not a transition either: a customer returning to an open transaction
     * without having paid leaves it open.
     */
    public function testFinalizeDoesNotReopenAnOpenTransaction(): void
    {
        $this->givenStoredIntent($this->xrpQuote(100.0), state: 'open');
        $this->stateHandler->shouldReceive('reopen')->never();

        $this->finalize();
    }

    /**
     * A transaction the merchant cancelled is not reopened by a late click on the returnUrl.
     */
    public function testFinalizeDoesNotReopenACancelledTransaction(): void
    {
        $this->givenStoredIntent($this->xrpQuote(100.0), state: 'cancelled');
        $this->stateHandler->shouldReceive('reopen')->never();

        $this->finalize();
    }

    private function finalize(): void
    {
        $this->handler->finalize(new Request(), new PaymentTransactionStruct(self::TX_ID), $this->context);
    }

    /**
     * The real state service over the mocked Shopware state handler: what is
     * asserted is which transition the handler asks Shopware for.
     */
    private function paymentStateService(): PaymentStateService
    {
        return new PaymentStateService($this->stateHandler, $this->transactionService, new SettlementPolicy(), new NullLogger(), \Hardcastle\LedgerDirect\Tests\Mock\RefundStack::none(), \Hardcastle\LedgerDirect\Tests\Mock\PaymentTransitions::over($this->stateHandler));
    }

    /**
     * @param string $state the transaction's state when the customer comes back — Shopware parks
     *     an asynchronous payment in `unconfirmed` while the customer is away
     */
    private function givenStoredIntent(?PaymentIntent $intent, string $state = 'unconfirmed'): void
    {
        $stateEntity = new StateMachineStateEntity();
        $stateEntity->setTechnicalName($state);

        $orderTransaction = Mockery::mock(OrderTransactionEntity::class);
        $orderTransaction->shouldReceive('getId')->andReturn(self::TX_ID);
        $orderTransaction->shouldReceive('getStateMachineState')->andReturn($stateEntity);

        $this->transactionService->shouldReceive('getOrderTransactionById')
            ->with(self::TX_ID, $this->context)
            ->andReturn($orderTransaction);
        $this->transactionService->shouldReceive('readPaymentIntent')
            ->with($orderTransaction)
            ->andReturn($intent);
    }

    private function xrpQuote(float $requested): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'XRP',
            quoteCurrency: 'EUR',
            pairing: 'XRP/EUR',
            exchangeRate: 2.5,
            amountRequested: $requested,
            destinationAccount: 'rMerchant',
            destinationTag: 114729,
        );
    }
}
