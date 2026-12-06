<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\SettlementPolicy;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Service\PaymentStateService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;

/**
 * The mapping of a settlement onto Shopware's transaction states, and its
 * idempotency: Shopware's state machine has no paid → paid transition, so
 * applying the same result twice must be a no-op, not an exception.
 */
class PaymentStateServiceTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const TX_ID = 'order-transaction-id';

    private OrderTransactionStateHandler $stateHandler;

    private OrderTransactionService $orderTransactionService;

    private Context $context;

    /** @var RefundFacade&Mockery\MockInterface */
    private RefundFacade $refunds;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->stateHandler = Mockery::mock(OrderTransactionStateHandler::class);
        $this->orderTransactionService = Mockery::mock(OrderTransactionService::class);
        // The record on the transaction before the ledger is asked: nothing has arrived yet.
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->andReturn(self::quote())->byDefault();
        $this->context = new Context(new SystemSource());
        /** @var RefundFacade&Mockery\MockInterface $refunds */
        $refunds = Mockery::mock(RefundFacade::class);
        $refunds->shouldReceive('holding')->andReturn(null)->byDefault();
        $this->refunds = $refunds;
        $this->logger = new RecordingLogger();
    }

    #[DataProvider('openStates')]
    public function testASettledIntentMovesAnOpenTransactionToPaid(string $from): void
    {
        $this->stateHandler->shouldReceive('paid')->once()->with(self::TX_ID, $this->context);

        $applied = $this->service()->applyState($this->transaction($from), $this->settled(), $this->context);

        $this->assertSame('paid', $applied);
    }

    public static function openStates(): array
    {
        return [
            'open' => ['open'],
            'in_progress' => ['in_progress'],
            'unconfirmed' => ['unconfirmed'],
            'paid_partially' => ['paid_partially'],
            'reminded' => ['reminded'],
        ];
    }

    public function testAShortPaymentMovesAnOpenTransactionToPaidPartially(): void
    {
        $this->stateHandler->shouldReceive('paidPartially')->once()->with(self::TX_ID, $this->context);

        $applied = $this->service()->applyState($this->transaction('open'), $this->partial(), $this->context);

        $this->assertSame('paid_partially', $applied);
    }

    /**
     * Nothing credited, but money is there — Shopware has no closer state.
     */
    public function testAPaymentInTheWrongAssetMovesTheTransactionToPaidPartially(): void
    {
        $this->stateHandler->shouldReceive('paidPartially')->once()->with(self::TX_ID, $this->context);

        $applied = $this->service()->applyState($this->transaction('open'), $this->wrongAsset(), $this->context);

        $this->assertSame('paid_partially', $applied);
    }

    #[DataProvider('idempotentCases')]
    public function testAStateAlreadySetIsNotSetAgain(string $current, PaymentIntent $intent): void
    {
        $this->stateHandler->shouldReceive('paid')->never();
        $this->stateHandler->shouldReceive('paidPartially')->never();

        $this->assertNull($this->service()->applyState($this->transaction($current), $intent, $this->context));
    }

    public static function idempotentCases(): array
    {
        return [
            'paid stays paid' => ['paid', self::settled()],
            'paid_partially stays paid_partially' => ['paid_partially', self::partial()],
        ];
    }

    #[DataProvider('closedStates')]
    public function testAClosedTransactionKeepsItsState(string $current): void
    {
        $this->stateHandler->shouldReceive('paid')->never();
        $this->stateHandler->shouldReceive('paidPartially')->never();

        $this->assertNull($this->service()->applyState($this->transaction($current), $this->partial(), $this->context));
        $this->assertNull($this->service()->applyState($this->transaction($current), $this->settled(), $this->context));
    }

    public static function closedStates(): array
    {
        return [
            'cancelled' => ['cancelled'],
            'failed' => ['failed'],
            'refunded' => ['refunded'],
            'paid, by hand' => ['paid'],
        ];
    }

    public function testNothingArrivedChangesNothing(): void
    {
        $this->stateHandler->shouldReceive('paid')->never();
        $this->stateHandler->shouldReceive('paidPartially')->never();

        $this->assertNull($this->service()->applyState($this->transaction('open'), $this->quote(), $this->context));
    }

    public function testATransactionLoadedWithoutItsStateIsLeftAlone(): void
    {
        $this->stateHandler->shouldReceive('paid')->never();

        $transaction = Mockery::mock(OrderTransactionEntity::class);
        $transaction->shouldReceive('getId')->andReturn(self::TX_ID);
        $transaction->shouldReceive('getStateMachineState')->andReturn(null);

        $this->assertNull($this->service()->applyState($transaction, $this->settled(), $this->context));
    }

    /**
     * The one step the status endpoint, the payment page and the scheduled
     * task share: sync, apply, and hand back the transaction as it is now.
     */
    public function testSyncAndApplyReloadsTheTransactionAfterAStateChange(): void
    {
        $before = $this->transaction('open');
        $after = $this->transaction('paid');

        $this->orderTransactionService->shouldReceive('syncOrderTransaction')
            ->once()->with($before, $this->context, true)->andReturn($this->settled());
        $this->stateHandler->shouldReceive('paid')->once();
        $this->orderTransactionService->shouldReceive('getOrderTransactionById')
            ->once()->with(self::TX_ID, $this->context)->andReturn($after);

        $this->assertSame($after, $this->service()->syncAndApply($before, $this->context, throttled: true));
    }

    public function testSyncAndApplyHandsBackTheSameTransactionWhileNothingArrived(): void
    {
        $transaction = $this->transaction('open');

        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->once()->andReturn(null);
        $this->orderTransactionService->shouldReceive('getOrderTransactionById')->never();

        $this->assertSame($transaction, $this->service()->syncAndApply($transaction, $this->context, throttled: false));
    }

    public function testSyncAndApplyDoesNotSyncAClosedTransaction(): void
    {
        $transaction = $this->transaction('cancelled');

        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->never();

        $this->assertSame($transaction, $this->service()->syncAndApply($transaction, $this->context, throttled: true));
    }

    /**
     * 60 of 100 paid, 60 refunded, 40 arriving: the sum says 100 and the
     * order is not paid. While a refund of the order's money is open or
     * executed, no payment sets the transaction to paid by itself.
     */
    #[DataProvider('openStates')]
    public function testASettledIntentDoesNotSetATransactionToPaidThatARefundHolds(string $from): void
    {
        $this->refunds->shouldReceive('holding')->once()->with(self::TX_ID, Mockery::type(PaymentIntent::class))->andReturn(self::refund());
        $this->refunds->shouldReceive('paymentOnHeldOrder')->never();
        $this->stateHandler->shouldReceive('paid')->never();
        $this->stateHandler->shouldReceive('paidPartially')->never();

        $this->assertNull($this->service()->applyState($this->transaction($from), self::settled(), $this->context));
    }

    /**
     * Only "paid" is kept back. A payment that falls short is partly paid
     * with or without a refund, and no refund is looked for to say so.
     */
    public function testAShortPaymentIsAppliedWithoutLookingForARefund(): void
    {
        $this->refunds->shouldReceive('holding')->never();
        $this->stateHandler->shouldReceive('paidPartially')->once()->with(self::TX_ID, $this->context);

        $this->assertSame('paid_partially', $this->service()->applyState($this->transaction('open'), self::partial(), $this->context));
    }

    /** The refund table is asked where paid would be set and nowhere else: not for a state that is there, not for a closed one. */
    public function testNoRefundIsLookedForWhereNothingWouldBeSetToPaid(): void
    {
        $this->refunds->shouldReceive('holding')->never();
        $this->stateHandler->shouldReceive('paid')->never();

        $service = $this->service();
        $service->applyState($this->transaction('paid'), self::settled(), $this->context);
        $service->applyState($this->transaction('refunded'), self::settled(), $this->context);
        $service->applyState($this->transaction('paid_partially'), self::partial(), $this->context);
        $service->applyState($this->transaction('open'), self::quote(), $this->context);
    }

    /**
     * The merchant is told that a payment arrived and was not counted, once:
     * by the look that first sees it on the record, not by every look after.
     */
    #[DataProvider('looks')]
    public function testAPaymentThatIsNotCountedIsToldByTheLookThatFirstSeesIt(string $look): void
    {
        $refund = self::refund();
        $transaction = $this->transaction('paid_partially');
        $topUp = self::quote()->withFulfillment('TOP-UP', 100.0, 'CTID');

        // The record names the first payment; the look finds the second and writes it; the next look reads that.
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->with($transaction)->andReturn(self::partial(), $topUp);
        $this->orderTransactionService->shouldReceive('syncOrderTransaction')->andReturn($topUp);
        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->andReturn($topUp);
        $this->orderTransactionService->shouldReceive('getOrderTransactionById')->never();
        $this->refunds->shouldReceive('holding')->twice()->andReturn($refund);
        $this->refunds->shouldReceive('paymentOnHeldOrder')->once()->with($refund, 'TOP-UP');
        $this->stateHandler->shouldReceive('paid')->never();

        $service = $this->service();

        foreach ([1, 2] as $_) {
            $after = $look === 'sync'
                ? $service->syncAndApply($transaction, $this->context, throttled: true)
                : $service->matchAndApply($transaction, $this->context);

            $this->assertSame($transaction, $after, 'nothing changed, so nothing is loaded again');
        }
    }

    public static function looks(): array
    {
        return [
            'the payment page and its poll' => ['sync'],
            'the scheduled task and the refresh button' => ['match'],
        ];
    }

    /**
     * 16 of 40 paid and being refunded, 10 more arrive: still short, and the
     * state is the one that is there. The merchant is told all the same:
     * money comes in on an order they are paying back.
     */
    public function testAPaymentThatStillFallsShortOnAHeldOrderIsToldToo(): void
    {
        $refund = self::refund();
        $transaction = $this->transaction('paid_partially');
        $more = self::quote()->withFulfillment('MORE', 80.0, 'CTID');

        $this->orderTransactionService->shouldReceive('readPaymentIntent')->with($transaction)->andReturn(self::partial(), $more);
        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->andReturn($more);
        $this->refunds->shouldReceive('holding')->once()->with(self::TX_ID, Mockery::type(PaymentIntent::class))->andReturn($refund);
        $this->refunds->shouldReceive('paymentOnHeldOrder')->once()->with($refund, 'MORE');
        $this->stateHandler->shouldReceive('paid')->never();
        $this->stateHandler->shouldReceive('paidPartially')->never();

        $service = $this->service();
        $service->matchAndApply($transaction, $this->context);
        $service->matchAndApply($transaction, $this->context);
    }

    /** A first payment that falls short is applied as always, held or not, and told when it is held. */
    public function testAShortPaymentOnAHeldOrderIsAppliedAndTold(): void
    {
        $refund = self::refund();
        $transaction = $this->transaction('open');

        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->andReturn(self::partial());
        $this->orderTransactionService->shouldReceive('getOrderTransactionById')->andReturn($transaction);
        $this->refunds->shouldReceive('holding')->once()->andReturn($refund);
        $this->refunds->shouldReceive('paymentOnHeldOrder')->once()->with($refund, 'HASH');
        $this->stateHandler->shouldReceive('paidPartially')->once()->with(self::TX_ID, $this->context);

        $this->service()->matchAndApply($transaction, $this->context);
    }

    /**
     * A refund table that cannot be read keeps nothing but "paid" back: a
     * payment that falls short is applied, and the log says that it could
     * not be told.
     */
    public function testAShortPaymentIsAppliedAlsoWhenTheRefundTableCannotBeRead(): void
    {
        $transaction = $this->transaction('open');

        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->andReturn(self::partial());
        $this->orderTransactionService->shouldReceive('getOrderTransactionById')->andReturn($transaction);
        $this->refunds->shouldReceive('holding')->once()->andThrow(new \RuntimeException('The refund table cannot be read.'));
        $this->refunds->shouldReceive('paymentOnHeldOrder')->never();
        $this->stateHandler->shouldReceive('paidPartially')->once()->with(self::TX_ID, $this->context);

        $this->service()->matchAndApply($transaction, $this->context);

        $errors = array_values(array_filter($this->logger->records(), static fn (array $record): bool => $record['level'] === 'error'));
        $this->assertSame(['LedgerDirect: the refunds of an order transaction could not be read, a payment on it may go untold'], array_column($errors, 'message'));
    }

    /** finalize() applies the record as it stands: a payment it did not find itself is not news. */
    public function testApplyingARecordThatWasThereTellsNothing(): void
    {
        $this->refunds->shouldReceive('holding')->once()->andReturn(self::refund());
        $this->refunds->shouldReceive('paymentOnHeldOrder')->never();
        $this->stateHandler->shouldReceive('paid')->never();

        $this->assertNull($this->service()->applyState($this->transaction('paid_partially'), self::settled(), $this->context));
    }

    /**
     * Whether a refund holds the transaction cannot be told. It is not set
     * to paid on a guess; the next look asks again.
     */
    public function testARefundTableThatCannotBeReadSetsNothingToPaid(): void
    {
        $this->refunds->shouldReceive('holding')->once()->andThrow(new \RuntimeException('The refund table cannot be read.'));
        $this->refunds->shouldReceive('paymentOnHeldOrder')->never();
        $this->stateHandler->shouldReceive('paid')->never();

        $this->assertNull($this->service()->applyState($this->transaction('open'), self::settled(), $this->context, arrivedNow: true));

        $errors = array_values(array_filter($this->logger->records(), static fn (array $record): bool => $record['level'] === 'error'));
        $this->assertCount(1, $errors);
        $this->assertSame('LedgerDirect: the refunds of an order transaction could not be read, it is not set to paid', $errors[0]['message']);
    }

    /**
     * The table can be read again. The payment that could not be set to paid
     * is on the record by then and no longer new, and nothing else arrives:
     * the next look sets the order to paid all the same, because the refunds
     * are asked wherever paid would be set, not only for a new payment.
     */
    public function testOnceTheRefundTableCanBeReadAgainTheRecordedPaymentSetsTheOrderToPaid(): void
    {
        $transaction = $this->transaction('open');
        $settled = self::settled();

        // The record holds the settling payment from the first look on: it is new only once.
        $this->orderTransactionService->shouldReceive('readPaymentIntent')->with($transaction)->andReturn(self::quote(), $settled, $settled);
        $this->orderTransactionService->shouldReceive('matchOrderTransaction')->andReturn($settled);
        $this->orderTransactionService->shouldReceive('getOrderTransactionById')->once()->andReturn($this->transaction('paid'));
        $this->refunds->shouldReceive('holding')->times(3)->andReturnUsing(
            static fn () => throw new \RuntimeException('The refund table cannot be read.'),
            static fn () => throw new \RuntimeException('The refund table cannot be read.'),
            static fn () => null,
        );
        $this->refunds->shouldReceive('paymentOnHeldOrder')->never();
        $this->stateHandler->shouldReceive('paid')->once()->with(self::TX_ID, $this->context);

        $service = $this->service();
        $first = $service->matchAndApply($transaction, $this->context);
        $second = $service->matchAndApply($transaction, $this->context);
        $this->assertSame('open', PaymentStateService::stateOf($first));
        $this->assertSame('open', PaymentStateService::stateOf($second), 'still unreadable: still not paid');

        $third = $service->matchAndApply($transaction, $this->context);

        $this->assertSame('paid', PaymentStateService::stateOf($third));
    }

    public function testReopenOnlyFromTheStatesTheCustomerIsAwayIn(): void
    {
        $this->stateHandler->shouldReceive('reopen')->twice()->with(self::TX_ID, $this->context);

        $service = $this->service();
        $service->reopenIfAway($this->transaction('unconfirmed'), $this->context);
        $service->reopenIfAway($this->transaction('in_progress'), $this->context);
        $service->reopenIfAway($this->transaction('open'), $this->context);
        $service->reopenIfAway($this->transaction('cancelled'), $this->context);
        $service->reopenIfAway($this->transaction('paid'), $this->context);
    }

    private function service(): PaymentStateService
    {
        return new PaymentStateService($this->stateHandler, $this->orderTransactionService, new SettlementPolicy(), $this->logger, $this->refunds);
    }

    private function transaction(string $state): OrderTransactionEntity
    {
        $stateEntity = new StateMachineStateEntity();
        $stateEntity->setTechnicalName($state);

        $transaction = Mockery::mock(OrderTransactionEntity::class);
        $transaction->shouldReceive('getId')->andReturn(self::TX_ID);
        $transaction->shouldReceive('getStateMachineState')->andReturn($stateEntity);

        return $transaction;
    }

    /** A refund of the order's money that awaits execution. */
    private static function refund(): Refund
    {
        return Refund::request(
            id: str_repeat('a', 32), chain: 'XRPL', network: 'testnet', purpose: Refund::PURPOSE_ORDER_REFUND,
            platformReference: self::TX_ID, sourceHash: str_repeat('A', 64), serial: 1,
            payingAccount: 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL',
            destination: new RefundDestination('rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk', 7, RefundDestination::ORIGIN_STATED),
            amount: LedgerAmount::native('60'), reference: str_repeat('D', 64), createdAt: 1_800_000_000, createdLedger: 2000, createdBy: 'm.jansen',
        );
    }

    private static function quote(): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'XRP',
            quoteCurrency: 'EUR',
            pairing: 'XRP/EUR',
            exchangeRate: 2.5,
            amountRequested: 100.0,
            destinationAccount: 'rMerchant',
            destinationTag: 114729,
        );
    }

    private static function settled(): PaymentIntent
    {
        return self::quote()->withFulfillment('HASH', 100.0, 'CTID');
    }

    private static function partial(): PaymentIntent
    {
        return self::quote()->withFulfillment('HASH', 60.0, 'CTID');
    }

    private static function wrongAsset(): PaymentIntent
    {
        $quoted = ['currency' => '524C555344000000000000000000000000000000', 'issuer' => 'rQhWct2fv4Vc4KRjRgMrxa8xPN9Zx9iLKV'];

        return PaymentIntent::quote(
            type: 'rlusd-payment',
            chain: 'XRPL',
            network: 'testnet',
            baseAsset: 'RLUSD',
            quoteCurrency: 'USD',
            pairing: 'RLUSD/USD',
            exchangeRate: 1.0,
            amountRequested: $quoted + ['value' => '10.00'],
            destinationAccount: 'rMerchant',
            destinationTag: 114729,
        )->withFulfillment('HASH', ['currency' => $quoted['currency'], 'issuer' => 'rSomeoneElse', 'value' => '10.00'], 'CTID');
    }
}
