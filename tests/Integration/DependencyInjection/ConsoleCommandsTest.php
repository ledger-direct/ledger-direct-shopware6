<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Integration\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * A command the console builds on every start loads the core with it. During
 * `plugin:update` that is the old core: Composer replaces it a moment later,
 * and the update goes on with the old catalogue in memory, so the payment
 * method of a new asset is never created.
 */
class ConsoleCommandsTest extends TestCase
{
    use KernelTestBehaviour;

    public function testTheConsoleBuildsTheCommandsOnlyWhenTheyAreCalled(): void
    {
        $loader = $this->getContainer()->get('console.command_loader');

        foreach (['ledger-direct:xrp-price:lookup', 'ledger-direct:xrpl-transaction:lookup', 'ledger-direct:xrpl-transaction:sync'] as $name) {
            $this->assertTrue($loader->has($name), $name);
        }

        $builtOnStart = array_filter(
            $this->getContainer()->getParameter('console.command.ids'),
            static fn (string $id): bool => str_contains($id, 'LedgerDirect'),
        );
        $this->assertSame([], array_values($builtOnStart));
    }
}
