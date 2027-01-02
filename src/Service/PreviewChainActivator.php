<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Service;

use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\System\SystemConfig\Event\SystemConfigChangedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Brings a preview chain's payment methods into being the moment the
 * merchant switches the chain on.
 *
 * A chain in PaymentMethodInstaller::PREVIEW_CHAINS has no payment methods
 * after install or update: nothing of it shows in Settings > Payment methods
 * for a merchant who never touched its card. When the card's switch
 * (`LedgerDirect.config.<chain>Enabled`) is saved as on, this creates and
 * activates the chain's methods - once; later saves find them in place and
 * change nothing. Switching the chain off leaves the methods alone, as it
 * does for a released chain: the checkout filter already hides them, and
 * orders may reference them.
 *
 * A released chain's methods come with install and update, but for one case:
 * `plugin:update` on the console may have the old core in memory and then
 * does not know a new asset. Its method is created here, when the merchant
 * switches the asset on.
 */
class PreviewChainActivator implements EventSubscriberInterface
{
    private const DOMAIN = 'LedgerDirect.config.';

    public function __construct(
        private readonly PaymentMethodInstaller $installer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [SystemConfigChangedEvent::class => 'onChanged'];
    }

    public function onChanged(SystemConfigChangedEvent $event): void
    {
        $asset = self::releasedAssetSwitchedOn($event->getKey(), $event->getValue());
        if ($asset !== null && $this->installer->installMissing($asset[0], $asset[1], Context::createCLIContext())) {
            $this->logger->info('LedgerDirect: asset switched on, its payment method was missing and is in place', ['chain' => $asset[0], 'asset' => $asset[1]]);
        }

        $chain = self::previewChainSwitchedOn($event->getKey(), $event->getValue());
        if ($chain === null) {
            return;
        }

        // The event carries no context, and the write is the system's, not a user's:
        // the installer wraps it in SYSTEM_SCOPE as plugin:install does.
        $this->installer->installChain($chain, Context::createCLIContext());
        $this->logger->info('LedgerDirect: preview chain switched on, its payment methods are in place', ['chain' => $chain]);
    }

    /**
     * `LedgerDirect.config.stellarEnabled` with a truthy value -> 'STELLAR';
     * null for every other key, value or chain.
     */
    public static function previewChainSwitchedOn(string $key, mixed $value): ?string
    {
        if (!str_starts_with($key, self::DOMAIN) || !$value) {
            return null;
        }

        $short = substr($key, strlen(self::DOMAIN));
        foreach (ChainCatalog::chains() as $chain) {
            if ($short === strtolower($chain->chain) . 'Enabled' && PaymentMethodInstaller::isPreviewChain($chain->chain)) {
                return $chain->chain;
            }
        }

        return null;
    }

    /**
     * `LedgerDirect.config.xrplIsEurghEnabled` with a truthy value -> ['XRPL',
     * 'EURGH']; null for every other key or value and for a preview chain.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function releasedAssetSwitchedOn(string $key, mixed $value): ?array
    {
        if (!$value) {
            return null;
        }

        foreach (PaymentMethodInstaller::supportedChains() as $chain) {
            foreach ($chain->assets as $asset) {
                $switch = self::DOMAIN . strtolower($chain->chain) . 'Is' . ucfirst(strtolower($asset->code)) . 'Enabled';
                if (!$asset->native && $key === $switch && !PaymentMethodInstaller::isPreviewChain($chain->chain)) {
                    return [$chain->chain, $asset->code];
                }
            }
        }

        return null;
    }
}
