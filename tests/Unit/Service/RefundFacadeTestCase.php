<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Service;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Testing\FrozenClock;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryCache;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use Hardcastle\LedgerDirect\Tests\Mock\Http\RefundNodeStub;
use Hardcastle\LedgerDirect\Tests\Mock\RefundStack;
use Hardcastle\LedgerDirect\Tests\Mock\Repositories\WatchedRefundRepository;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineState\StateMachineStateEntity;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionEntity;
use Shopware\Core\System\StateMachine\StateMachineRegistry;

/**
 * The refund facade as the shop has it, on the core's real refund services:
 * tables in memory, a node of the test, and Shopware's part (the order
 * transaction, its state machine, the notifications) played by this class.
 *
 * The state machine here offers what $transitions lists and moves the order
 * transaction to the state a transition leads to; which transitions Shopware
 * really has is the subject of the integration test, not of these.
 */
abstract class RefundFacadeTestCase extends TestCase
{
    use MockeryPHPUnitIntegration;

    protected const MERCHANT = 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL';

    protected const CUSTOMER = 'rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk';

    protected const TAG = 31337;

    protected const ORDER_TRANSACTION = '0190c1d8a0e24c2b9c1e1a7b1d2e3f51';

    protected const NOW = 1_800_000_000;

    /** The ledger the order's payments are in; the node's newest one is later. */
    protected const PAID_IN_LEDGER = 4000;

    /** What the node says a transaction's `date` is, in Unix time. */
    protected const PAID_AT = 848500511 + 946684800;

    protected InMemoryXrplTransactionRepository $xrplPayments;

    protected InMemoryXrplTransactionRepository $xahauPayments;

    protected WatchedRefundRepository $xrplRefunds;

    protected WatchedRefundRepository $xahauRefunds;

    protected RefundNodeStub $node;

    protected FrozenClock $clock;

    protected RecordingLogger $logger;

    /** The order transaction the shop has; null for a shop in which it is gone. */
    protected ?OrderTransactionEntity $orderTransaction = null;

    /** @var list<string> the actions the state machine offers from where the order transaction is */
    protected array $transitions = ['refund', 'refund_partially'];

    /** How many of the next state changes fail. */
    protected int $failingStateChanges = 0;

    /** @var list<string> the actions the state handler was asked for and carried out */
    protected array $stateChanges = [];

    /** How often the state machine was asked what it offers. */
    protected int $askedForTransitions = 0;

    /** @var list<array<string, array<string, mixed>>> every copy written to the order transaction */
    protected array $copies = [];

    /** @var list<array<string, mixed>> what was written as notifications */
    protected array $notifications = [];

    /** @var list<array{0: string, 1: string, 2: string, 3: bool}> chain, account, network and throttled of every sync of a receiving account */
    protected array $syncs = [];

    /**
     * @var list<array{0: string, 1: XrplTransaction}> payments on the ledger the shop's table does not
     *     have yet, by chain: the next sync of the receiving account stores them
     */
    protected array $unsynced = [];

    /** The node does not answer the sync of a receiving account: nothing is stored, and the sync says so. */
    protected bool $syncFails = false;

    private ?RefundFacade $facade = null;

    protected function setUp(): void
    {
        $this->xrplPayments = new InMemoryXrplTransactionRepository();
        $this->xahauPayments = new InMemoryXrplTransactionRepository();
        $this->xrplRefunds = new WatchedRefundRepository(new InMemoryRefundRepository('XRPL'));
        $this->xahauRefunds = new WatchedRefundRepository(new InMemoryRefundRepository('XAHAU'));
        $this->clock = new FrozenClock(self::NOW);
        $this->logger = new RecordingLogger();
        $this->node = (new RefundNodeStub())->account(self::CUSTOMER)->account(self::MERCHANT);
        $this->orderTransaction = $this->orderTransaction(self::xrpQuote(), 'paid');
    }

    protected function facade(): RefundFacade
    {
        if ($this->facade !== null) {
            return $this->facade;
        }

        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows): EntityWrittenContainerEvent {
            array_push($this->notifications, ...$rows);

            return $this->createStub(EntityWrittenContainerEvent::class);
        });

        $found = new OrderTransactionCollection(array_filter([$this->orderTransaction]));
        $orderTransactionRepository = $this->createStub(EntityRepository::class);
        $orderTransactionRepository->method('search')->willReturn(new EntitySearchResult(
            'order_transaction',
            $found->count(),
            $found,
            null,
            new Criteria(),
            Context::createDefaultContext()
        ));

        /** @var OrderTransactionService&Mockery\MockInterface $orderTransactions reads the payment record itself */
        $orderTransactions = Mockery::mock(OrderTransactionService::class)->makePartial();
        $orderTransactions->shouldReceive('getOrderTransactionById')->andReturnUsing(
            fn (string $id): ?OrderTransactionEntity => $this->orderTransaction?->getId() === $id ? $this->orderTransaction : null
        );
        $orderTransactions->shouldReceive('persistRefundCopy')->andReturnUsing(function (OrderTransactionEntity $orderTransaction, array $copy): void {
            $this->copies[] = $copy;
        });
        $orderTransactions->shouldReceive('syncLedger')->andReturnUsing(function (string $chain, string $account, string $network, bool $throttled): string {
            $this->syncs[] = [$chain, $account, $network, $throttled];

            if ($this->syncFails) {
                return OrderTransactionService::SYNC_FAILED;
            }

            foreach ($this->unsynced as $key => [$onChain, $transaction]) {
                if ($onChain === $chain && $transaction->destination === $account && $transaction->network === $network) {
                    ($chain === 'XAHAU' ? $this->xahauPayments : $this->xrplPayments)->saveTransactions([$transaction]);
                    unset($this->unsynced[$key]);
                }
            }

            return OrderTransactionService::SYNC_DONE;
        });

        /** @var StateMachineRegistry&Mockery\MockInterface $stateMachine */
        $stateMachine = Mockery::mock(StateMachineRegistry::class);
        $stateMachine->shouldReceive('getAvailableTransitions')
            ->with('order_transaction', self::ORDER_TRANSACTION, 'stateId', Mockery::type(Context::class))
            ->andReturnUsing(function (): array {
                ++$this->askedForTransitions;

                return array_map(static function (string $action): StateMachineTransitionEntity {
                    $transition = new StateMachineTransitionEntity();
                    $transition->setActionName($action);

                    return $transition;
                }, $this->transitions);
            });

        /** @var OrderTransactionStateHandler&Mockery\MockInterface $stateHandler */
        $stateHandler = Mockery::mock(OrderTransactionStateHandler::class);
        $stateHandler->shouldReceive('refund')->with(self::ORDER_TRANSACTION, Mockery::type(Context::class))
            ->andReturnUsing(fn () => $this->changeState('refund', 'refunded'));
        $stateHandler->shouldReceive('refundPartially')->with(self::ORDER_TRANSACTION, Mockery::type(Context::class))
            ->andReturnUsing(fn () => $this->changeState('refund_partially', 'refunded_partially'));

        return $this->facade = RefundStack::facade(
            $this->node,
            $this->xrplPayments,
            $this->xahauPayments,
            $this->xrplRefunds,
            $this->xahauRefunds,
            new RefundNotifier($notifications, $orderTransactionRepository, $this->logger),
            $this->logger,
            $this->clock,
            new InMemoryCache($this->clock),
            $orderTransactions,
            $stateMachine,
            $stateHandler,
        );
    }

    private function changeState(string $action, string $to): void
    {
        if ($this->failingStateChanges > 0) {
            --$this->failingStateChanges;

            throw new RuntimeException('The state could not be written.');
        }

        $this->stateChanges[] = $action;
        $this->setState($to);
    }

    protected function setState(string $state): void
    {
        $stateEntity = new StateMachineStateEntity();
        $stateEntity->setTechnicalName($state);

        $this->orderTransaction?->setStateMachineState($stateEntity);
    }

    /**
     * A refund of payment A as a user asked for it: an order refund of 10
     * XRP to the sender unless $typed says otherwise.
     *
     * @param array<string, mixed> $typed replaces what a field would be
     *
     * @phpstan-impure
     */
    protected function refund(array $typed = []): Refund
    {
        $orderTransaction = $this->orderTransaction;
        self::assertNotNull($orderTransaction);

        /** @var PaymentIntent $intent */
        $intent = PaymentIntent::fromArray($orderTransaction->getCustomFields()[OrderTransactionService::CUSTOM_FIELDS_KEY]);

        return $this->facade()->create($this->facade()->request($orderTransaction, $intent, 'm.jansen', $typed + [
            'sourceHash' => self::hash('A'),
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
            'amount' => '10',
            'fiatAmount' => null,
            'everything' => false,
            'destination' => null,
            'destinationTag' => null,
            'destinationTagRepeat' => null,
            'ownWalletConfirmed' => true,
            'reason' => null,
        ]));
    }

    /**
     * A payment the order received: on the ledger, and in the table as the
     * payment sync stores it; with $synced false only on the ledger, until
     * the next sync of the receiving account.
     *
     * @param int $ledger the ledger it is in; the refunds of these tests are created in the node's validated ledger
     * @param array<string, string>|string $drops drops, or an issued amount as the ledger states it
     */
    protected function paid(string $name, array|string $drops, string $chain = 'XRPL', int $ledger = self::PAID_IN_LEDGER, bool $synced = true, string $network = 'testnet'): void
    {
        $hash = self::hash($name);

        if (is_string($drops)) {
            $this->node->payment($hash, self::CUSTOMER, self::MERCHANT, $drops, $ledger, destinationTag: self::TAG);
        }

        $tx = [
            'TransactionType' => 'Payment', 'Account' => self::CUSTOMER, 'Destination' => self::MERCHANT,
            'DestinationTag' => self::TAG, 'Amount' => $drops, 'hash' => $hash, 'ledger_index' => $ledger,
        ];

        $transaction = new XrplTransaction(
            network: $network, ledgerIndex: (string) $ledger, hash: $hash, ctid: 'C0000FA000010001',
            account: self::CUSTOMER, destination: self::MERCHANT, destinationTag: self::TAG, date: 848500511,
            meta: ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => $drops], tx: $tx,
        );

        if (!$synced) {
            $this->unsynced[] = [$chain, $transaction];

            return;
        }

        ($chain === 'XAHAU' ? $this->xahauPayments : $this->xrplPayments)->saveTransactions([$transaction]);
    }

    /**
     * The merchant's account pays the customer, in a ledger after the one
     * the refund was created in.
     */
    protected function pays(string $name, string $drops, ?string $invoiceId = null): void
    {
        $this->node->validatedLedger += 10;
        $this->node->payment(self::hash($name), self::MERCHANT, self::CUSTOMER, $drops, $this->node->validatedLedger - 5, invoiceId: $invoiceId);
    }

    /** The merchant signs the refund's own request: its amount, with its reference. */
    protected function paysAsAsked(Refund $refund, string $name = 'EXECUTION'): void
    {
        $this->pays($name, (string) (int) round((float) $refund->amount->value * 1_000_000), $refund->reference);
    }

    /** A look at the ledger for this refund that is not held back by the throttle. */
    protected function look(Refund $refund): Refund
    {
        $this->clock->advance(RefundStack::THROTTLE_SECONDS + 1);

        return $this->facade()->look($refund)[0];
    }

    protected function stored(Refund $refund): Refund
    {
        $stored = ($refund->chain === 'XAHAU' ? $this->xahauRefunds : $this->xrplRefunds)->find($refund->id);
        self::assertNotNull($stored);

        return $stored;
    }

    protected function orderTransaction(?PaymentIntent $intent, string $state): OrderTransactionEntity
    {
        $order = new OrderEntity();
        $order->setId('0190c1d8a0e24c2b9c1e1a7b1d2e3f50');
        $order->setOrderNumber('10042');

        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId(self::ORDER_TRANSACTION);
        $orderTransaction->setUniqueIdentifier(self::ORDER_TRANSACTION);
        $orderTransaction->setOrder($order);
        $orderTransaction->setAmount(new CalculatedPrice(100.0, 100.0, new CalculatedTaxCollection(), new TaxRuleCollection()));

        $stateEntity = new StateMachineStateEntity();
        $stateEntity->setTechnicalName($state);
        $orderTransaction->setStateMachineState($stateEntity);

        if ($intent !== null) {
            $orderTransaction->setCustomFields([OrderTransactionService::CUSTOM_FIELDS_KEY => $intent->toArray()]);
        }

        return $orderTransaction;
    }

    /** 100.00 EUR quoted as 40 XRP. */
    protected static function xrpQuote(): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment', chain: 'XRPL', network: 'testnet', baseAsset: 'XRP', quoteCurrency: 'EUR',
            pairing: 'XRP/EUR', exchangeRate: 2.5, amountRequested: 40.0,
            destinationAccount: self::MERCHANT, destinationTag: self::TAG,
        );
    }

    /** The same order on Xahau: 100.00 EUR quoted as 40 XAH, to the same address. */
    protected static function xahQuote(): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xahau-xah-payment', chain: 'XAHAU', network: 'testnet', baseAsset: 'XAH', quoteCurrency: 'EUR',
            pairing: 'XAH/EUR', exchangeRate: 2.5, amountRequested: 40.0,
            destinationAccount: self::MERCHANT, destinationTag: self::TAG,
        );
    }

    /** A transaction hash for a name: 64 upper-case hex digits. */
    protected static function hash(string $name): string
    {
        return strtoupper(hash('sha256', $name));
    }

    protected function logged(string $level, string $message): bool
    {
        return $this->logs($level, $message) !== [];
    }

    /**
     * @return list<array<string, mixed>> the contexts of the entries with this level and message
     */
    protected function logs(string $level, string $message): array
    {
        $contexts = [];

        foreach ($this->logger->records() as $record) {
            if ($record['level'] === $level && $record['message'] === $message) {
                $contexts[] = $record['context'];
            }
        }

        return $contexts;
    }
}
