<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Mock\Repositories;

use Hardcastle\LedgerDirect\Core\Port\RefundRepositoryInterface;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use RuntimeException;

/**
 * A refund repository in front of another one that notes which networks
 * were asked for their watched accounts, and can be made to fail: on that
 * question (what a scheduled pass starts with) or on every read.
 */
final class WatchedRefundRepository implements RefundRepositoryInterface
{
    /** @var list<string> the networks watchedAccounts() was asked for, in order */
    public array $askedFor = [];

    /** watchedAccounts() throws. */
    public bool $failsToList = false;

    /** Every read by platform reference throws. */
    public bool $unreadable = false;

    public function __construct(private readonly RefundRepositoryInterface $inner)
    {
    }

    public function insert(Refund $refund): bool
    {
        return $this->inner->insert($refund);
    }

    public function update(Refund $refund, int $expectedVersion): bool
    {
        return $this->inner->update($refund, $expectedVersion);
    }

    public function find(string $id): ?Refund
    {
        return $this->inner->find($id);
    }

    public function findByReference(string $network, string $reference): ?Refund
    {
        return $this->inner->findByReference($network, $reference);
    }

    public function findBySource(string $network, string $sourceHash): array
    {
        return $this->inner->findBySource($network, $sourceHash);
    }

    public function findByPlatformReference(string $platformReference): array
    {
        if ($this->unreadable) {
            throw new RuntimeException('The refund table cannot be read.');
        }

        return $this->inner->findByPlatformReference($platformReference);
    }

    public function findByDestination(string $network, string $payingAccount, string $destination): array
    {
        return $this->inner->findByDestination($network, $payingAccount, $destination);
    }

    public function findWatched(string $network, string $payingAccount, int $closedSince): array
    {
        return $this->inner->findWatched($network, $payingAccount, $closedSince);
    }

    public function watchedAccounts(string $network, int $closedSince): array
    {
        $this->askedFor[] = $network;

        if ($this->failsToList) {
            throw new RuntimeException('The refund table cannot be read.');
        }

        return $this->inner->watchedAccounts($network, $closedSince);
    }
}
