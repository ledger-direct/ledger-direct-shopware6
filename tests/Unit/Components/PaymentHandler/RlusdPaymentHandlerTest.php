<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Components\PaymentHandler;

use Hardcastle\LedgerDirect\Components\PaymentHandler\RlusdPaymentHandler;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Service\HeadlessTargets;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\PaymentStateService;
use Hardcastle\LedgerDirect\Tests\Mock\LedgerDirect\Service\ConfigurationServiceMock;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Payment\Cart\PaymentHandler\PaymentHandlerType;
use Shopware\Core\Checkout\Payment\Cart\PaymentTransactionStruct;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

class RlusdPaymentHandlerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const TX_ID = 'order-transaction-id';

    /** The quoted token: on-ledger currency code and issuer from the core's registry (testnet). */
    private const TOKEN = ['currency' => '524C555344000000000000000000000000000000', 'issuer' => 'rQhWct2fv4Vc4KRjRgMrxa8xPN9Zx9iLKV'];

    /** @var OrderTransactionStateHandler&Mockery\MockInterface */
    private OrderTransactionStateHandler $stateHandler;

    /** @var OrderTransactionService&Mockery\MockInterface */
    private OrderTransactionService $transactionService;

    private RlusdPaymentHandler $handler;

    private Context $context;

    protected function setUp(): void
    {
        /** @var RouterInterface&Mockery\MockInterface $router */
        $router = Mockery::mock(RouterInterface::class);
        /** @var OrderTransactionStateHandler&Mockery\MockInterface $stateHandler */
        $stateHandler = Mockery::mock(OrderTransactionStateHandler::class);
        $this->stateHandler = $stateHandler;
        /** @var OrderTransactionService&Mockery\MockInterface $transactionService */
        $transactionService = Mockery::mock(OrderTransactionService::class);
        $this->transactionService = $transactionService;

        $this->handler = new RlusdPaymentHandler($router, $this->transactionService, $this->paymentStateService(), new HeadlessTargets(ConfigurationServiceMock::createInstance([])));
        $this->context = new Context(new SystemSource());
    }

    public function testSupportsReturnsFalse(): void
    {
        $this->assertFalse($this->handler->supports(PaymentHandlerType::REFUND, 'payment-method-id', $this->context));
        $this->assertFalse($this->handler->supports(PaymentHandlerType::RECURRING, 'payment-method-id', $this->context));
    }

    public function testFinalizeMarksPaidWhenAmountsMatch(): void
    {
        $this->givenStoredIntent($this->quote('1.16')->withFulfillment('HASH', self::TOKEN + ['value' => '1.16'], 'CTID'));
        $this->stateHandler->shouldReceive('paid')->once()->with(self::TX_ID, $this->context);

        $this->finalize();
    }

    public function testFinalizeMarksPaidWhenOverpaid(): void
    {
        $this->givenStoredIntent($this->quote('1.16')->withFulfillment('HASH', self::TOKEN + ['value' => '2'], 'CTID'));
        $this->stateHandler->shouldReceive('paid')->once()->with(self::TX_ID, $this->context);

        $this->finalize();
    }

    public function testFinalizeMarksPartiallyPaidWhenUnderpaid(): void
    {
        $this->givenStoredIntent($this->quote('1.16')->withFulfillment('HASH', self::TOKEN + ['value' => '1.10'], 'CTID'));
        $this->stateHandler->shouldReceive('paidPartially')->once()->with(self::TX_ID, $this->context);

        $this->finalize();
    }

    /**
     * A same-named token from another issuer is a different asset: the old strict array comparison
     * happened to reject it, the core rejects it by rule - it must never count as paid.
     */
    public function testFinalizeDoesNotMarkPaidForATokenFromAnotherIssuer(): void
    {
        $otherToken = ['currency' => '5553444300000000000000000000000000000000', 'issuer' => 'rHuGNhqTG32mfmAvWA8hUyWRLV3tCSwKQt', 'value' => '1.16'];
        $this->givenStoredIntent($this->quote('1.16')->withFulfillment('HASH', $otherToken, 'CTID'));
        $this->stateHandler->shouldReceive('paidPartially')->once()->with(self::TX_ID, $this->context);

        $this->finalize();
    }

    public function testFinalizeReopensWhenNoTransactionOnLedger(): void
    {
        $this->givenStoredIntent($this->quote('1.16')); // quoted, nothing arrived
        $this->stateHandler->shouldReceive('reopen')->once()->with(self::TX_ID, $this->context);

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

    private function quote(string $requested): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'rlusd-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'RLUSD',
            quoteCurrency: 'USD',
            pairing: 'RLUSD/USD',
            exchangeRate: 1.0,
            amountRequested: self::TOKEN + ['value' => $requested],
            destinationAccount: 'rMerchant',
            destinationTag: 114729,
        );
    }
}
