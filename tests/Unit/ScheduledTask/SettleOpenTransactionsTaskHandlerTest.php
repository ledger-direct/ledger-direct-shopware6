<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\ScheduledTask;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\ScheduledTask\SettleOpenTransactionsTask;
use Hardcastle\LedgerDirect\ScheduledTask\SettleOpenTransactionsTaskHandler;
use Hardcastle\LedgerDirect\Port\ShopwareConfigProvider;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\PaymentStateService;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Tests\Mock\RefundStack;

/**
 * One node request per receiving account and network, every open order
 * matched against the table, the ones that settle moved to paid.
 */
class SettleOpenTransactionsTaskHandlerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    /** @var OrderTransactionService&Mockery\MockInterface */
    private OrderTransactionService $orderTransactionService;

    /** @var OrderTransactionStateHandler&Mockery\MockInterface */
    private OrderTransactionStateHandler $stateHandler;

    /** The configured receiving account; empty means none. */
    private string $configuredAccount = '';

    private string $configuredStellarAccount = '';

    private string $configuredXahauAccount = '';

    /** @var RefundFacade&Mockery\MockInterface no refund is looked after unless a test says so */
    private RefundFacade $refunds;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        /** @var OrderTransactionService&Mockery\MockInterface $orderTransactionService */
        $orderTransactionService = Mockery::mock(OrderTransactionService::class);
        $this->orderTransactionService = $orderTransactionService;
        /** @var OrderTransactionStateHandler&Mockery\MockInterface $stateHandler */
        $stateHandler = Mockery::mock(OrderTransactionStateHandler::class);
        $this->stateHandler = $stateHandler;
        $this->refunds = RefundStack::none();
        $this->logger = new RecordingLogger();
    }

    /**
     * The refunds come first: the paying accounts are read and executed
     * refunds booked before any open order is looked at, once per run. What
     * the pass did is in the run's log line.
     */
    public function testTheRefundsAreLookedAfterBeforeTheOpenOrders(): void
    {
        $summary = ['accounts' => 2, 'incomplete' => 1, 'executed' => 1, 'findings' => 1, 'unreachable' => 0, 'booked' => 1, 'failed' => 0];

        $this->refunds->shouldReceive('lookAfterWatched')->once()->globally()->ordered()->andReturn($summary);
        $this->orderTransactionService->shouldReceive('findOpenLedgerDirectTransactions')
            ->once()->globally()->ordered()->andReturn(new OrderTransactionCollection([]));

        $this->handler()->run();

        $run = array_values(array_filter($this->logger->records(), static fn (array $record): bool => $record['message'] === 'LedgerDirect: scheduled settlement run'));
        $this->assertCount(1, $run);
        $this->assertSame($summary + ['payments_after_refund' => 0], $run[0]['context']['refunds']);
    }

    /**
     * The core looks for payments after a refund in the shop's table only.
     * So the receiving account of every order with a refund that is followed
     * up is synced first, also an order that is closed and so not among the
     * open ones, and each account once, with the open orders' and the
     * configured one. The number of findings is in the run's log line.
     */
    public function testTheReceivingAccountsOfOrdersWithARefundAreSyncedBeforeThePaymentsAfterItAreLookedFor(): void
    {
        $this->configuredAccount = 'rMerchant';
        $refunded = $this->quote('testnet');
        $onMainnet = $this->quote('mainnet');
        $onXahau = PaymentIntent::quote(
            type: 'xahau-xah-payment', chain: 'XAHAU', network: 'testnet', baseAsset: 'XAH', quoteCurrency: 'EUR',
            pairing: 'XAH/EUR', exchangeRate: 2.5, amountRequested: 40.0, destinationAccount: 'rXahauMerchant', destinationTag: 7,
        );
        $followedUp = ['tx-refunded' => $refunded, 'tx-mainnet' => $onMainnet, 'tx-xahau' => $onXahau];

        $this->refunds->shouldReceive('followedUpOrders')->once()->with(Mockery::type(Context::class))->andReturn($followedUp);
        $this->orderTransactionService->shouldReceive('findOpenLedgerDirectTransactions')->once()->andReturn(new OrderTransactionCollection([]));

        // The testnet account is the configured one: synced once, not twice.
        $this->orderTransactionService->shouldReceive('syncLedger')->once()->globally()->ordered('sync')->with('XRPL', 'rMerchant', 'testnet', false);
        $this->orderTransactionService->shouldReceive('syncLedger')->once()->globally()->ordered('sync')->with('XRPL', 'rMerchant', 'mainnet', false);
        $this->orderTransactionService->shouldReceive('syncLedger')->once()->globally()->ordered('sync')->with('XAHAU', 'rXahauMerchant', 'testnet', false);
        $this->refunds->shouldReceive('lookForPaymentsAfter')->once()->globally()->ordered()->with($followedUp)->andReturn(2);

        $this->handler()->run();

        $run = array_values(array_filter($this->logger->records(), static fn (array $record): bool => $record['message'] === 'LedgerDirect: scheduled settlement run'));
        $this->assertSame(2, $run[0]['context']['refunds']['payments_after_refund']);
    }

    /**
     * A refund holds an order that a payment would settle: the run leaves
     * the order as it is, reports nothing of its own about it, and goes on
     * to the next one.
     */
    public function testAnOrderHeldByARefundIsNotSettledAndTheNextOneIs(): void
    {
        $held = $this->transaction('tx-held', 'paid_partially');
        $free = $this->transaction('tx-free', 'open');

        $this->orderTransactionService->shouldReceive('findOpenLedgerDirectTransactions')
            ->once()->andReturn(new OrderTransactionCollection([$held, $free]));
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->andReturn($this->quote('testnet'));
        $this->orderTransactionService->shouldReceive('syncLedger')->once();
        $this->orderTransactionService->shouldReceive('matchOrderTransaction')
            ->andReturn($this->quote('testnet')->withFulfillment('HASH', 40.0, 'CTID'));

        $refund = Refund::request(
            id: str_repeat('a', 32), chain: 'XRPL', network: 'testnet', purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: 'tx-held', sourceHash: str_repeat('A', 64), serial: 1,
            payingAccount: 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            destination: new RefundDestination('rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk', 7, RefundDestination::ORIGIN_STATED),
            amount: LedgerAmount::native('16'), reference: str_repeat('D', 64), createdAt: 1_800_000_000, createdLedger: 2000, createdBy: 'm.jansen',
        );
        $this->refunds->shouldReceive('holding')->with('tx-held', Mockery::any())->andReturn($refund);
        $this->refunds->shouldReceive('holding')->with('tx-free', Mockery::any())->andReturn(null);

        $this->stateHandler->shouldReceive('paid')->once()->with('tx-free', Mockery::any());
        $this->orderTransactionService->shouldReceive('getOrderTransactionById')->andReturn($this->transaction('tx-free', 'paid'));

        $this->handler()->run();
    }

    public function testTheTaskRunsEveryFiveMinutes(): void
    {
        $this->assertSame('ledger_direct.settle_open_transactions', SettleOpenTransactionsTask::getTaskName());
        $this->assertSame(300, SettleOpenTransactionsTask::getDefaultInterval());
    }

    public function testOneSyncPerAccountThenEveryOpenOrderIsMatched(): void
    {
        $first = $this->transaction('tx-1', 'open');
        $second = $this->transaction('tx-2', 'paid_partially');
        $onMainnet = $this->transaction('tx-3', 'open');

        $this->orderTransactionService->shouldReceive('findOpenLedgerDirectTransactions')
            ->once()->andReturn(new OrderTransactionCollection([$first, $second, $onMainnet]));
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->with($first)->andReturn($this->quote('testnet'));
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->with($second)->andReturn($this->quote('testnet'));
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->with($onMainnet)->andReturn($this->quote('mainnet'));

        // Two orders on the testnet account, one on the mainnet account: two syncs, both unthrottled.
        $this->orderTransactionService->shouldReceive('syncLedger')->once()->with('XRPL', 'rMerchant', 'testnet', false);
        $this->orderTransactionService->shouldReceive('syncLedger')->once()->with('XRPL', 'rMerchant', 'mainnet', false);
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->never();

        // The first settles, the second is topped up to paid, the third is still waiting.
        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->with($first, Mockery::type(Context::class))
            ->andReturn($this->quote('testnet')->withFulfillment('HASH1', 40.0, 'CTID'));
        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->with($second, Mockery::type(Context::class))
            ->andReturn($this->quote('testnet')->withFulfillment('HASH2', 40.0, 'CTID'));
        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->with($onMainnet, Mockery::type(Context::class))
            ->andReturn(null);

        $this->stateHandler->shouldReceive('paid')->once()->with('tx-1', Mockery::type(Context::class));
        $this->stateHandler->shouldReceive('paid')->once()->with('tx-2', Mockery::type(Context::class));
        $this->orderTransactionService->shouldReceive('getOrderTransactionById')->with('tx-1', Mockery::type(Context::class))->andReturn($this->transaction('tx-1', 'paid'));
        $this->orderTransactionService->shouldReceive('getOrderTransactionById')->with('tx-2', Mockery::type(Context::class))->andReturn($this->transaction('tx-2', 'paid'));

        $this->handler()->run();
    }

    public function testAnOrderThatThrowsDoesNotStopTheOthers(): void
    {
        $broken = $this->transaction('tx-broken', 'open');
        $fine = $this->transaction('tx-fine', 'open');

        $this->orderTransactionService->shouldReceive('findOpenLedgerDirectTransactions')
            ->once()->andReturn(new OrderTransactionCollection([$broken, $fine]));
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->with($broken)->andReturn($this->quote('testnet'));
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->with($fine)->andReturn($this->quote('testnet'));
        $this->orderTransactionService->shouldReceive('syncLedger')->once();
        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->with($broken, Mockery::any())
            ->andThrow(new \RuntimeException('node hiccup'));
        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->with($fine, Mockery::any())
            ->andReturn($this->quote('testnet')->withFulfillment('HASH', 40.0, 'CTID'));
        $this->stateHandler->shouldReceive('paid')->once()->with('tx-fine', Mockery::any());
        $this->orderTransactionService->shouldReceive('getOrderTransactionById')->andReturn($this->transaction('tx-fine', 'paid'));

        $this->handler()->run();
    }

    public function testNothingOpenAndNoAccountConfiguredMeansNoNodeRequest(): void
    {
        $this->orderTransactionService->shouldReceive('findOpenLedgerDirectTransactions')
            ->once()->andReturn(new OrderTransactionCollection([]));
        $this->orderTransactionService->shouldReceive('syncLedger')->never();

        $this->handler()->run();
    }

    /**
     * A payment on an order the merchant cancelled, with nothing else open,
     * must still reach the transaction table: the configured account is
     * synced on every run, whether or not an order points at it.
     */
    public function testTheConfiguredAccountIsSyncedEvenWithNothingOpen(): void
    {
        $this->configuredAccount = 'rConfiguredAccount';
        $this->orderTransactionService->shouldReceive('findOpenLedgerDirectTransactions')
            ->once()->andReturn(new OrderTransactionCollection([]));
        $this->orderTransactionService->shouldReceive('syncLedger')
            ->once()->with('XRPL', 'rConfiguredAccount', 'testnet', false);

        $this->handler()->run();
    }

    /**
     * Two chains, two syncs: the configured Stellar account and an open Stellar
     * order's account are synced through the Stellar sync, keyed by chain.
     */
    public function testEveryEnabledChainIsSyncedWithItsOwnSync(): void
    {
        $this->configuredAccount = 'rConfiguredAccount';
        $this->configuredStellarAccount = 'GCONFIGURED';
        $stellarOrder = $this->transaction('tx-stellar', 'open');

        $this->orderTransactionService->shouldReceive('findOpenLedgerDirectTransactions')
            ->once()->andReturn(new OrderTransactionCollection([$stellarOrder]));
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->with($stellarOrder)->andReturn($this->stellarQuote('GORDERACCOUNT'));

        $this->orderTransactionService->shouldReceive('syncLedger')->once()->with('XRPL', 'rConfiguredAccount', 'testnet', false);
        $this->orderTransactionService->shouldReceive('syncLedger')->once()->with('STELLAR', 'GCONFIGURED', 'testnet', false);
        $this->orderTransactionService->shouldReceive('syncLedger')->once()->with('STELLAR', 'GORDERACCOUNT', 'testnet', false);
        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->with($stellarOrder, Mockery::any())->andReturn(null);

        $this->handler()->run();
    }

    /**
     * An `r…` address is valid on the XRP Ledger and on Xahau. Configured on
     * both, the account is synced on both: the chain is part of what makes a
     * sync target, not the address alone.
     */
    public function testTheSameAccountOnTheXrpLedgerAndXahauIsSyncedOnBoth(): void
    {
        $this->configuredAccount = 'rSharedAccount';
        $this->configuredXahauAccount = 'rSharedAccount';

        $this->orderTransactionService->shouldReceive('findOpenLedgerDirectTransactions')
            ->once()->andReturn(new OrderTransactionCollection([]));

        $this->orderTransactionService->shouldReceive('syncLedger')->once()->with('XRPL', 'rSharedAccount', 'testnet', false);
        $this->orderTransactionService->shouldReceive('syncLedger')->once()->with('XAHAU', 'rSharedAccount', 'testnet', false);

        $this->handler()->run();
    }

    private function stellarQuote(string $account): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'stellar-xlm-payment',
            chain: 'STELLAR',
            network: 'testnet',
            baseAsset: 'XLM',
            quoteCurrency: 'EUR',
            pairing: 'XLM/EUR',
            exchangeRate: 0.4,
            amountRequested: 250.0,
            destinationAccount: $account,
            destinationTag: 123456,
            expiry: time() + 300,
        );
    }

    private function handler(): SettleOpenTransactionsTaskHandler
    {
        return new SettleOpenTransactionsTaskHandler(
            Mockery::mock(EntityRepository::class),
            $this->logger,
            $this->orderTransactionService,
            new PaymentStateService($this->stateHandler, $this->orderTransactionService, new SettlementPolicy(), new NullLogger(), $this->refunds, \Hardcastle\LedgerDirect\Tests\Mock\PaymentTransitions::over($this->stateHandler)),
            $this->configuration(),
            $this->refunds
        );
    }

    private function configuration(): ShopwareConfigProvider
    {
        /** @var ShopwareConfigProvider&Mockery\MockInterface $configuration */
        $configuration = Mockery::mock(ShopwareConfigProvider::class);
        $configuration->shouldReceive('getDestinationAccount')->with('XRPL')->andReturn($this->configuredAccount);
        $configuration->shouldReceive('getNetwork')->with('XRPL')->andReturn('testnet');
        $configuration->shouldReceive('getDestinationAccount')->with('STELLAR')->andReturn($this->configuredStellarAccount);
        $configuration->shouldReceive('getNetwork')->with('STELLAR')->andReturn('testnet');
        $configuration->shouldReceive('getDestinationAccount')->with('XAHAU')->andReturn($this->configuredXahauAccount);
        $configuration->shouldReceive('getNetwork')->with('XAHAU')->andReturn('testnet');

        return $configuration;
    }

    private function transaction(string $id, string $state): OrderTransactionEntity
    {
        $stateEntity = new StateMachineStateEntity();
        $stateEntity->setTechnicalName($state);

        $transaction = new OrderTransactionEntity();
        $transaction->setId($id);
        $transaction->setUniqueIdentifier($id);
        $transaction->setStateMachineState($stateEntity);

        return $transaction;
    }

    private function quote(string $network): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment',
            chain: 'XRPL',
            network: $network,
            baseAsset: 'XRP',
            quoteCurrency: 'EUR',
            pairing: 'XRP/EUR',
            exchangeRate: 2.5,
            amountRequested: 40.0,
            destinationAccount: 'rMerchant',
            destinationTag: 114729,
            expiry: time() + 300,
        );
    }
}
