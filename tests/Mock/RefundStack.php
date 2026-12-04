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
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * The refund facade as services.yaml builds it, for tests that bring their
 * own tables and their own node: per chain a client, a reconciler with a
 * cache, a refund service that cancels with that reconciler, and a throttle
 * in the key space `refund`. The core's classes are the real ones.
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
    ): RefundFacade {
        $httpFactory = new HttpFactory();
        $cache ??= new InMemoryCache($clock);

        $xrplClient = new XrplClient($node, $httpFactory, $httpFactory);
        $xahauClient = new XrplClient($node, $httpFactory, $httpFactory, 'XAHAU');

        $xrplReconciler = new RefundReconciler($xrplClient, $xrplRefunds, $logger, $clock, $cache, 'XRPL');
        $xahauReconciler = new RefundReconciler($xahauClient, $xahauRefunds, $logger, $clock, $cache, 'XAHAU');

        return new RefundFacade(
            new RefundService($xrplClient, $xrplPayments, $xrplRefunds, $logger, $clock, 'XRPL', 'a-secret', $xrplReconciler),
            $xrplReconciler,
            new SyncThrottle($cache, $logger, self::THROTTLE_SECONDS, $clock, 'XRPL', 'refund'),
            new RefundService($xahauClient, $xahauPayments, $xahauRefunds, $logger, $clock, 'XAHAU', 'a-secret', $xahauReconciler),
            $xahauReconciler,
            new SyncThrottle($cache, $logger, self::THROTTLE_SECONDS, $clock, 'XAHAU', 'refund'),
            $notifier,
            $logger,
        );
    }
}
