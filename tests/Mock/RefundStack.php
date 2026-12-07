<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Mock;

use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Port\XrplTransactionRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryCache;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\RefundBooking;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use Mockery;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\System\StateMachine\StateMachineRegistry;

/**
 * The refund facade as services.yaml builds it, for tests that bring their
 * own tables and their own node: per chain a client, a reconciler with a
 * cache, a refund service that cancels with that reconciler, a throttle in
 * the key space `refund` and the refund table, and the booking on the same
 * two refund services. The core's classes are the real ones.
 *
 * That the shop's container wires the same is RefundWiringTest's subject,
 * not this class's.
 */
final class RefundStack
{
    /** The interval of the refund throttles built here, in seconds. */
    public const THROTTLE_SECONDS = 5;

    public static function facade(
        ClientInterface $node,
        XrplTransactionRepositoryInterface $xrplPayments,
        XrplTransactionRepositoryInterface $xahauPayments,
        RefundRepositoryInterface $xrplRefunds,
        RefundRepositoryInterface $xahauRefunds,
        RefundNotifier $notifier,
        LoggerInterface $logger,
        ?ClockInterface $clock = null,
        ?CacheInterface $cache = null,
        ?OrderTransactionService $orderTransactions = null,
        ?StateMachineRegistry $stateMachine = null,
        ?OrderTransactionStateHandler $stateHandler = null,
    ): RefundFacade {
        $httpFactory = new HttpFactory();
        $cache ??= new InMemoryCache($clock);

        $xrplClient = new XrplClient($node, $httpFactory, $httpFactory);
        $xahauClient = new XrplClient($node, $httpFactory, $httpFactory, 'XAHAU');

        $xrplReconciler = new RefundReconciler($xrplClient, $xrplRefunds, $logger, $clock, $cache, 'XRPL');
        $xahauReconciler = new RefundReconciler($xahauClient, $xahauRefunds, $logger, $clock, $cache, 'XAHAU');

        $xrplService = new RefundService($xrplClient, $xrplPayments, $xrplRefunds, $logger, $clock, 'XRPL', 'a-secret', $xrplReconciler);
        $xahauService = new RefundService($xahauClient, $xahauPayments, $xahauRefunds, $logger, $clock, 'XAHAU', 'a-secret', $xahauReconciler);
        $orderTransactions ??= self::noOrderTransactions();

        return new RefundFacade(
            $xrplService,
            $xrplReconciler,
            new SyncThrottle($cache, $logger, self::THROTTLE_SECONDS, $clock, 'XRPL', 'refund'),
            $xahauService,
            $xahauReconciler,
            new SyncThrottle($cache, $logger, self::THROTTLE_SECONDS, $clock, 'XAHAU', 'refund'),
            $notifier,
            new RefundBooking(
                $xrplService,
                $xahauService,
                $orderTransactions,
                // Without an order transaction nothing is asked of the state machine: a call fails the test.
                $stateMachine ?? Mockery::mock(StateMachineRegistry::class),
                $stateHandler ?? Mockery::mock(OrderTransactionStateHandler::class),
                $logger,
            ),
            $logger,
            $orderTransactions,
            $xrplRefunds,
            $xahauRefunds,
            $clock,
        );
    }

    /**
     * For a test that is not about refunds: no refund holds an order
     * transaction, and the scheduled pass finds nothing to look after.
     */
    public static function none(): RefundFacade&Mockery\MockInterface
    {
        /** @var RefundFacade&Mockery\MockInterface $facade */
        $facade = Mockery::mock(RefundFacade::class);
        $facade->shouldReceive('holding')->andReturn(null)->byDefault();
        $facade->shouldReceive('holdOn')->andReturn(null)->byDefault();
        $facade->shouldReceive('lookAfterWatched')->andReturn(
            ['accounts' => 0, 'incomplete' => 0, 'executed' => 0, 'findings' => 0, 'unreachable' => 0, 'booked' => 0, 'failed' => 0]
        )->byDefault();
        $facade->shouldReceive('followedUpOrders')->andReturn([])->byDefault();
        $facade->shouldReceive('lookForPaymentsAfter')->andReturn(0)->byDefault();

        return $facade;
    }

    /**
     * A shop whose order transactions are gone: a booking finds none and says so on the refund.
     * Its receiving accounts are synced without a node: the test's tables hold what it gave them.
     */
    private static function noOrderTransactions(): OrderTransactionService
    {
        /** @var OrderTransactionService&Mockery\MockInterface $orderTransactions */
        $orderTransactions = Mockery::mock(OrderTransactionService::class);
        $orderTransactions->shouldReceive('getOrderTransactionById')->andReturn(null)->byDefault();
        $orderTransactions->shouldReceive('syncLedger')->andReturn(OrderTransactionService::SYNC_DONE)->byDefault();

        return $orderTransactions;
    }
}
