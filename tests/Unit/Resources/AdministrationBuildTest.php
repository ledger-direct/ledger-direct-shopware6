<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Resources;

use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The administration's part of the plugin ships built, under
 * `Resources/public/administration`, twice: Shopware 6.7 reads
 * `.vite/entrypoints.json` there and loads the files it names (the Vite
 * build, in `assets/`); Shopware 6.6 loads `js/ledger-direct.js` and
 * `css/ledger-direct.css` (the webpack build) and nothing else. A build
 * committed without its manifest, a build missing for one of the two, or a
 * snippet changed without a new build fails nowhere — the order card is
 * simply missing, or shows a snippet key. 1.7.0 to 1.9.0 shipped a manifest
 * that named a file the release did not contain: the administration asked
 * for `ledger-direct-rTdLB6k2.js` and got a 404.
 *
 * Every check of the built script against the sources runs over both
 * builds, so a build left stale on either version fails.
 */
class AdministrationBuildTest extends TestCase
{
    private const BUILD = __DIR__ . '/../../../src/Resources/public/administration';

    private const BUNDLE_BASE = '/bundles/ledgerdirect/administration/';

    /** Where Shopware 6.6 looks for the plugin's administration (`administration/{js,css}/<technical name>`). */
    private const WEBPACK_SCRIPT = 'js/ledger-direct.js';

    private const WEBPACK_STYLE = 'css/ledger-direct.css';

    public function testTheEntryPointsNameFilesThatAreShipped(): void
    {
        $entry = self::json('/.vite/entrypoints.json')['entryPoints']['ledger-direct'];
        $files = [...$entry['js'], ...$entry['css']];
        $this->assertNotEmpty($entry['js']);

        foreach ($files as $url) {
            $this->assertStringStartsWith(self::BUNDLE_BASE, $url);
            $this->assertFileExists(self::BUILD . '/' . substr($url, strlen(self::BUNDLE_BASE)), $url);
        }

        $manifest = self::json('/.vite/manifest.json')['main.js'];
        $this->assertFileExists(self::BUILD . '/' . $manifest['file']);
        $this->assertSame(self::BUNDLE_BASE . $manifest['file'], $entry['js'][0], 'manifest and entry points name the same script');
    }

    /**
     * Without these two files Shopware 6.6 lists no administration for the
     * plugin at all: no payment card, no received payments, no refund, no
     * account check.
     */
    public function testTheShopware66BuildIsWhereShopware66LooksForIt(): void
    {
        $this->assertFileExists(self::BUILD . '/' . self::WEBPACK_SCRIPT, 'build the administration on Shopware 6.6 as well (README)');
        $this->assertFileExists(self::BUILD . '/' . self::WEBPACK_STYLE, 'build the administration on Shopware 6.6 as well (README)');
        $this->assertStringNotContainsString(
            'import.meta',
            (string) file_get_contents(self::BUILD . '/' . self::WEBPACK_SCRIPT),
            'js/ledger-direct.js is a module of the Vite build; Shopware 6.6 loads it as a classic script'
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function builtScripts(): array
    {
        return [
            'Shopware 6.7 (Vite)' => [self::json('/.vite/manifest.json')['main.js']['file']],
            'Shopware 6.6 (webpack)' => [self::WEBPACK_SCRIPT],
        ];
    }

    /**
     * The snippets are compiled into the script. A chain added to the source
     * snippets without a new build would show its key on the order card.
     */
    #[DataProvider('builtScripts')]
    public function testTheBuiltScriptKnowsEveryHandledChainsIdentifier(string $file): void
    {
        $script = self::script($file);

        foreach (['en-GB', 'de-DE'] as $locale) {
            $source = json_decode(
                (string) file_get_contents(__DIR__ . '/../../../src/Resources/app/administration/src/snippet/' . $locale . '.json'),
                true,
                512,
                JSON_THROW_ON_ERROR
            )['ledger-direct']['paymentCard']['identifier'];

            foreach (PaymentMethodInstaller::supportedChains() as $chain) {
                // The build writes a small snippet file as an object and a large one as JSON:
                // the key is bare in the one and quoted in the other.
                $this->assertMatchesRegularExpression(
                    '/"?' . preg_quote($chain->chain, '/') . '"?:"' . preg_quote($source[$chain->chain], '/') . '"/',
                    $script,
                    "{$locale}: identifier.{$chain->chain} is not in {$file}; rebuild the administration"
                );
            }
        }
    }

    /**
     * A component added to the sources without a new build is simply not there in the shop:
     * the order detail renders an unknown tag as nothing, and no test of the server notices.
     */
    #[DataProvider('builtScripts')]
    public function testTheBuiltScriptRegistersEveryComponentOfTheSources(string $file): void
    {
        $script = self::script($file);
        $components = array_map('basename', (array) glob(__DIR__ . '/../../../src/Resources/app/administration/src/component/*', GLOB_ONLYDIR));

        $this->assertContains('ledger-direct-received-payments', $components);

        foreach ($components as $component) {
            $this->assertStringContainsString(
                '.register("' . $component . '"',
                $script,
                "{$component} is not in {$file}; rebuild the administration"
            );
        }
    }

    /**
     * A route added to a service of the sources without a new build is a button that calls
     * nothing: the "Refresh" of the received payments would be missing from the card.
     */
    #[DataProvider('builtScripts')]
    public function testTheBuiltScriptCallsEveryRouteOfTheSources(string $file): void
    {
        $script = self::script($file);
        $routes = [];

        foreach ((array) glob(__DIR__ . '/../../../src/Resources/app/administration/src/service/*.js') as $service) {
            preg_match_all('/`(\/_action\/ledger-direct\/[^`]*)`/', (string) file_get_contents((string) $service), $found);
            $routes = [...$routes, ...$found[1]];
        }

        $this->assertContains('/_action/ledger-direct/order/${orderId}/payments/refresh', $routes);

        foreach ($routes as $route) {
            // The build renames what stands between the fixed parts of a path.
            foreach ((array) preg_split('/\$\{[^}]*\}/', $route, -1, PREG_SPLIT_NO_EMPTY) as $part) {
                $this->assertStringContainsString((string) $part, $script, "{$route} is not in {$file}; rebuild the administration");
            }
        }
    }

    /**
     * The refund texts are compiled into the script like every other. A
     * sentence changed in the sources without a new build would still read
     * the old way in the shop, or show its key.
     */
    #[DataProvider('builtScripts')]
    public function testTheBuiltScriptHasTheRefundTextsOfTheSources(string $file): void
    {
        $script = self::script($file);

        foreach (['en-GB', 'de-DE'] as $locale) {
            $snippets = json_decode(
                (string) file_get_contents(__DIR__ . '/../../../src/Resources/app/administration/src/snippet/' . $locale . '.json'),
                true,
                512,
                JSON_THROW_ON_ERROR
            )['ledger-direct'];
            $refund = $snippets['refund'];

            $texts = [
                $refund['payBack'],
                $refund['dialog']['create'],
                $refund['dialog']['inAsset'],
                $refund['dialog']['choiceQuestion'],
                $refund['dialog']['amountInCurrency'],
                $refund['request']['destination'],
                $refund['request']['linkNotCopied'],
                $refund['status']['awaiting_execution'],
                $refund['notice']['transaction_already_assigned'],
                $refund['finding']['duplicate'],
                $refund['finding']['payment_after_refund'],
                $snippets['paymentCard']['state']['refund']['open'],
                $snippets['paymentCard']['state']['refund']['executed'],
            ];

            foreach ($texts as $text) {
                $this->assertStringContainsString($text, $script, "{$locale}: \"{$text}\" is not in {$file}; rebuild the administration");
            }
        }
    }

    /**
     * The administration draws one QR code and takes the module for it from
     * the payment page's package. Nothing else of that package belongs in
     * this script: its wallet modules are megabytes the order page would load.
     */
    #[DataProvider('builtScripts')]
    public function testTheBuiltScriptCarriesTheQrCodeAndNothingElseOfThePaymentPage(string $file): void
    {
        $script = self::script($file);

        $this->assertStringContainsString('data-ld-payment-uri', $script, "the QR module is not in {$file}");
        $this->assertLessThan(200_000, filesize(self::BUILD . '/' . $file), "{$file} has grown beyond what the cards, the texts and a QR code need");

        foreach (['walletconnect', 'xrpl-connect', 'gemwallet', 'data-ld-poll-url'] as $foreign) {
            $this->assertStringNotContainsString($foreign, $script, "{$foreign} belongs to the payment page, not to the administration");
        }
    }

    /**
     * The built script with the escapes of JavaScript strings read back: the
     * webpack build writes a snippet file as `JSON.parse('…')`, with `\'`
     * for an apostrophe and `\xfc` or `…` for what is not ASCII.
     */
    private static function script(string $file): string
    {
        return (string) preg_replace_callback(
            '/\\\\(?:x([0-9a-fA-F]{2})|u([0-9a-fA-F]{4})|(\'))/',
            static fn (array $escape): string => ($escape[3] ?? '') === "'"
                ? "'"
                : mb_chr((int) hexdec($escape[1] !== '' ? $escape[1] : $escape[2]), 'UTF-8'),
            (string) file_get_contents(self::BUILD . '/' . $file)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $path): array
    {
        return json_decode((string) file_get_contents(self::BUILD . $path), true, 512, JSON_THROW_ON_ERROR);
    }
}
