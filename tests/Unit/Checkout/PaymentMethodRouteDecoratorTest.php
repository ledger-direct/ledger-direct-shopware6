<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Checkout;

use Hardcastle\LedgerDirect\Checkout\PaymentMethodRouteDecorator;
use Hardcastle\LedgerDirect\Core\Account\Assessment;
use Hardcastle\LedgerDirect\Core\Account\ReceivingAccountCheck;
use Hardcastle\LedgerDirect\Core\ChainCatalog;
use Hardcastle\LedgerDirect\Core\Stellar\AccountInspector;
use Hardcastle\LedgerDirect\Core\Stellar\HorizonClient;
use Hardcastle\LedgerDirect\Core\Testing\FakeHttpClient;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryCache;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
use Hardcastle\LedgerDirect\Port\ShopwareConfigProvider;
use Hardcastle\LedgerDirect\Tests\Fixtures\Fixtures;
use Hardcastle\LedgerDirect\Tests\Mock\LedgerDirect\Service\ConfigurationServiceMock;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Payment\PaymentMethodCollection;
use Shopware\Core\Checkout\Payment\PaymentMethodEntity;
use Shopware\Core\Checkout\Payment\SalesChannel\AbstractPaymentMethodRoute;
use Shopware\Core\Checkout\Payment\SalesChannel\PaymentMethodRouteResponse;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\Currency\CurrencyEntity;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * The checkout offers a LedgerDirect method only while the core would quote
 * it (chain on, account set, asset enabled) and the receiving account can take
 * it (ReceivingAccountCheck::offers()). Other plugins' methods pass.
 */
class PaymentMethodRouteDecoratorTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const OTHER_METHOD = '0190c1d8a0e24c2b9c1e1a7b1d2e3f41';

    private FakeHttpClient $horizon;

    /** What the XRPL check says no to, by asset code; what it was asked. */
    private array $xrplDenies = [];

    /** @var list<array{account: string, asset: string, network: string}> */
    private array $xrplAsked = [];

    /** The currency the shop shows prices in, or the order's when an order is paid again. */
    private string $currency = 'EUR';

    private ?\Throwable $xrplThrows = null;

    /** Leaves the XRPL check out of the wiring. */
    private bool $withoutXrplCheck = false;

    protected function setUp(): void
    {
        $this->horizon = new FakeHttpClient();
    }

    /**
     * K3 (Documentation/Mainnet-Testing.md): an account without an RLUSD trust line was
     * offered RLUSD and the customer's payment failed with tecPATH_DRY. Now the token the
     * account cannot take is left out, the others stay.
     */
    public function testAnXrplTokenTheAccountCannotTakeIsNotOffered(): void
    {
        $this->xrplDenies = ['RLUSD'];

        $this->assertSame([PaymentMethodInstaller::XRP_PAYMENT_ID, self::OTHER_METHOD], array_values($this->load(Fixtures::getStaticConfiguration())->getIds()));
    }

    public function testTheCheckAsksForTheChainsAccountAndNetwork(): void
    {
        $configuration = Fixtures::getStaticConfiguration();
        $this->load($configuration);

        $this->assertSame(['XRP', 'RLUSD'], array_column($this->xrplAsked, 'asset'), 'USDC and EURGH are switched off: not even asked');
        $this->assertSame([$configuration['LedgerDirect.config.xrplTestnetDestinationAccount']], array_values(array_unique(array_column($this->xrplAsked, 'account'))));
        $this->assertSame(['testnet'], array_values(array_unique(array_column($this->xrplAsked, 'network'))));
    }

    /**
     * A shop set to mainnet asks for the mainnet account on the mainnet — the branch the
     * testnet tests never enter (Documentation/Mainnet-Testing.md, K1).
     */
    public function testOnMainnetTheCheckAsksForTheMainnetAccountOnTheMainnet(): void
    {
        $configuration = Fixtures::getStaticConfiguration();
        $configuration['LedgerDirect.config.useXrplTestnet'] = false;
        $this->load($configuration);

        $this->assertSame([$configuration['LedgerDirect.config.xrplMainnetDestinationAccount']], array_values(array_unique(array_column($this->xrplAsked, 'account'))));
        $this->assertSame(['mainnet'], array_values(array_unique(array_column($this->xrplAsked, 'network'))));
    }

    public function testAChainWithoutItsCheckGetsNoTokensOffered(): void
    {
        $this->withoutXrplCheck = true;

        $this->assertSame([PaymentMethodInstaller::XRP_PAYMENT_ID, self::OTHER_METHOD], array_values($this->load(Fixtures::getStaticConfiguration())->getIds()));
    }

    public function testACheckThatBreaksLeavesTokensOutAndKeepsTheNativeAsset(): void
    {
        $this->xrplThrows = new \LogicException('a bug, not an unreachable node');

        $this->assertSame([PaymentMethodInstaller::XRP_PAYMENT_ID, self::OTHER_METHOD], array_values($this->load(Fixtures::getStaticConfiguration())->getIds()));
    }


    public function testADisabledAssetAndAnotherPluginsMethodAreTreatedDifferently(): void
    {
        // Fixture: XRPL on, RLUSD on, USDC off.
        $methods = $this->load(Fixtures::getStaticConfiguration());

        $this->assertSame(
            [PaymentMethodInstaller::XRP_PAYMENT_ID, PaymentMethodInstaller::RLUSD_PAYMENT_ID, self::OTHER_METHOD],
            array_values($methods->getIds())
        );
    }

    /**
     * EURGH has a price in euros only (AssetDescriptor::quotableIn()). In another currency it is
     * left out before the receiving account is asked about it; every other method stays.
     */
    public function testAnAssetWithoutAPriceInTheShopsCurrencyIsNotOffered(): void
    {
        $onXrpl = PaymentMethodInstaller::paymentMethodIdFor('xrpl-eurgh-payment');
        $onXahau = PaymentMethodInstaller::paymentMethodIdFor('xahau-eurgh-payment');
        $xah = PaymentMethodInstaller::paymentMethodIdFor('xahau-xah-payment');
        $others = [PaymentMethodInstaller::XRP_PAYMENT_ID, PaymentMethodInstaller::RLUSD_PAYMENT_ID, $xah, self::OTHER_METHOD];

        $ids = array_values($this->load(Fixtures::getStaticEurghConfiguration())->getIds());
        $this->assertSame([PaymentMethodInstaller::XRP_PAYMENT_ID, PaymentMethodInstaller::RLUSD_PAYMENT_ID, $onXrpl, $xah, $onXahau, self::OTHER_METHOD], $ids);

        foreach (['USD', 'CHF', 'GBP'] as $currency) {
            $this->currency = $currency;
            $this->xrplAsked = [];
            $this->assertSame($others, array_values($this->load(Fixtures::getStaticEurghConfiguration())->getIds()), $currency);
            $this->assertNotContains('EURGH', array_column($this->xrplAsked, 'asset'), $currency);
        }
    }

    /** Each chain has a switch of its own, and an account whose trust line is asked for on that chain. */
    public function testEurghFollowsEachChainsSwitchAndAccount(): void
    {
        $onXrpl = PaymentMethodInstaller::paymentMethodIdFor('xrpl-eurgh-payment');
        $onXahau = PaymentMethodInstaller::paymentMethodIdFor('xahau-eurgh-payment');
        $configuration = Fixtures::getStaticEurghConfiguration();

        $ids = $this->load(['LedgerDirect.config.xrplIsEurghEnabled' => false] + $configuration)->getIds();
        $this->assertNotContains($onXrpl, $ids);
        $this->assertContains($onXahau, $ids);

        $ids = $this->load(['LedgerDirect.config.xahauIsEurghEnabled' => false] + $configuration)->getIds();
        $this->assertContains($onXrpl, $ids);
        $this->assertNotContains($onXahau, $ids);

        $this->xrplAsked = [];
        $this->load($configuration);
        $accounts = array_column(array_filter($this->xrplAsked, static fn (array $asked): bool => $asked['asset'] === 'EURGH'), 'account');
        $this->assertSame([$configuration['LedgerDirect.config.xrplTestnetDestinationAccount'], Fixtures::XAHAU_ACCOUNT], $accounts);

        $this->xrplDenies = ['EURGH'];
        $ids = $this->load($configuration)->getIds();
        $this->assertNotContains($onXrpl, $ids, 'no trust line');
        $this->assertNotContains($onXahau, $ids, 'no trust line');
    }

    public function testAChainSwitchedOffTakesAllItsMethodsOut(): void
    {
        $configuration = Fixtures::getStaticConfiguration();
        $configuration['LedgerDirect.config.xrplEnabled'] = false;

        $this->assertSame([self::OTHER_METHOD], array_values($this->load($configuration)->getIds()));
    }

    public function testWithoutAReceivingAccountNothingOfOursIsOffered(): void
    {
        $configuration = Fixtures::getStaticConfiguration();
        unset($configuration['LedgerDirect.config.xrplTestnetDestinationAccount']);

        $this->assertSame([self::OTHER_METHOD], array_values($this->load($configuration)->getIds()));
    }

    /**
     * Stellar: XLM needs nothing but the chain; an issued asset needs the
     * receiving account's trust line to its issuer, read from Horizon's
     * account record. When Horizon cannot be asked, the issued asset is not
     * offered - fail closed; XLM stays. One Horizon read per checkout (cached).
     */
    public function testAStellarIssuedAssetIsOfferedOnlyWithATrustLine(): void
    {
        $configuration = Fixtures::getStaticMultiChainConfiguration();
        $xlm = PaymentMethodInstaller::paymentMethodIdFor('stellar-xlm-payment');
        $usdc = PaymentMethodInstaller::paymentMethodIdFor('stellar-usdc-payment');
        $usdcIssuer = ChainCatalog::chain('STELLAR')->asset('USDC')->issuer('testnet');

        $this->horizon->queueResponse('/accounts/' . Fixtures::STELLAR_ACCOUNT, self::account([['asset_type' => 'native', 'balance' => '100.0000000']]));
        $this->assertSame([PaymentMethodInstaller::XRP_PAYMENT_ID, PaymentMethodInstaller::RLUSD_PAYMENT_ID, $xlm, self::OTHER_METHOD], array_values($this->load($configuration)->getIds()), 'no trust line: USDC is not offered, XLM is');

        $this->horizon->queueResponse('/accounts/' . Fixtures::STELLAR_ACCOUNT, self::account([
            ['asset_type' => 'native', 'balance' => '100.0000000'],
            ['asset_type' => 'credit_alphanum4', 'asset_code' => 'USDC', 'asset_issuer' => $usdcIssuer, 'balance' => '0.0000000', 'limit' => '922337203685.4775807', 'is_authorized' => true],
        ]));
        $this->assertContains($usdc, $this->load($configuration)->getIds(), 'with the trust line USDC is offered');

        $this->horizon->queueResponse('/accounts/' . Fixtures::STELLAR_ACCOUNT, new \RuntimeException('Horizon 503'));
        $ids = $this->load($configuration)->getIds();
        $this->assertNotContains($usdc, $ids, 'Horizon down: the issued asset is not offered, logged');
        $this->assertContains($xlm, $ids, 'XLM needs no trust line and stays');
    }

    /** @param list<array<string, mixed>> $balances */
    private static function account(array $balances): Response
    {
        return new Response(200, ['Content-Type' => 'application/hal+json'], json_encode(['id' => Fixtures::STELLAR_ACCOUNT, 'account_id' => Fixtures::STELLAR_ACCOUNT, 'balances' => $balances, 'flags' => []], JSON_THROW_ON_ERROR));
    }

    private function load(array $configuration): PaymentMethodCollection
    {
        $collection = new PaymentMethodCollection([
            $this->method(PaymentMethodInstaller::XRP_PAYMENT_ID),
            $this->method(PaymentMethodInstaller::RLUSD_PAYMENT_ID),
            $this->method(PaymentMethodInstaller::USDC_PAYMENT_ID),
            $this->method(PaymentMethodInstaller::paymentMethodIdFor('xrpl-eurgh-payment')),
            $this->method(PaymentMethodInstaller::paymentMethodIdFor('xahau-xah-payment')),
            $this->method(PaymentMethodInstaller::paymentMethodIdFor('xahau-eurgh-payment')),
            $this->method(PaymentMethodInstaller::paymentMethodIdFor('stellar-xlm-payment')),
            $this->method(PaymentMethodInstaller::paymentMethodIdFor('stellar-usdc-payment')),
            $this->method(self::OTHER_METHOD),
        ]);
        $response = new PaymentMethodRouteResponse(new EntitySearchResult('payment_method', $collection->count(), $collection, null, new Criteria(), Context::createDefaultContext()));

        /** @var AbstractPaymentMethodRoute&MockInterface $inner */
        $inner = Mockery::mock(AbstractPaymentMethodRoute::class);
        $inner->shouldReceive('load')->once()->andReturn($response);
        /** @var SalesChannelContext&MockInterface $salesChannelContext */
        $salesChannelContext = Mockery::mock(SalesChannelContext::class);
        $currency = new CurrencyEntity();
        $currency->setIsoCode($this->currency);
        $salesChannelContext->shouldReceive('getCurrency')->andReturn($currency);

        // Stellar: the real inspector over the core's fake HTTP client, with a cache per checkout
        // as in the shop, so XLM and USDC share one Horizon read. XRPL and Xahau: a stub.
        $stellar = new AccountInspector(new HorizonClient($this->horizon, new HttpFactory()), new NullLogger(), new InMemoryCache());
        $checks = ['XRPL' => $this->xrplCheck(), 'XAHAU' => $this->xrplCheck(), 'STELLAR' => $stellar];
        if ($this->withoutXrplCheck) {
            unset($checks['XRPL']);
        }
        $decorator = new PaymentMethodRouteDecorator($inner, new ShopwareConfigProvider(ConfigurationServiceMock::createInstance($configuration)), $checks, new NullLogger());
        $filtered = $decorator->load(new Request(), $salesChannelContext, new Criteria());

        // The Store API serialises the search result, the storefront reads the collection: same answer.
        $this->assertSame(array_values($filtered->getPaymentMethods()->getIds()), array_values($filtered->getObject()->getIds()));
        $this->assertSame($filtered->getPaymentMethods()->count(), $filtered->getObject()->getTotal());

        return $filtered->getPaymentMethods();
    }

    /** Stellar: a payment never creates its destination, so an account that does not exist gets nothing. */
    public function testAStellarAccountThatDoesNotExistIsOfferedNothing(): void
    {
        $this->horizon->queueResponse('/accounts/' . Fixtures::STELLAR_ACCOUNT, new Response(404, [], '{"status":404}'));

        $this->assertSame([PaymentMethodInstaller::XRP_PAYMENT_ID, PaymentMethodInstaller::RLUSD_PAYMENT_ID, self::OTHER_METHOD], array_values($this->load(Fixtures::getStaticMultiChainConfiguration())->getIds()));
    }

    private function xrplCheck(): ReceivingAccountCheck
    {
        $test = $this;

        return new class($test) implements ReceivingAccountCheck {
            public function __construct(private readonly PaymentMethodRouteDecoratorTest $test)
            {
            }

            public function offers(string $account, string $asset, string $network, ?string $amount = null): bool
            {
                return $this->test->xrplOffers($account, $asset, $network);
            }

            public function assess(string $account, string $network, array $assets, bool $fresh = true): Assessment
            {
                return new Assessment($account, $network, []);
            }
        };
    }

    /** @internal for the stub above */
    public function xrplOffers(string $account, string $asset, string $network): bool
    {
        if ($this->xrplThrows !== null) {
            throw $this->xrplThrows;
        }
        $this->xrplAsked[] = ['account' => $account, 'asset' => $asset, 'network' => $network];

        return !in_array($asset, $this->xrplDenies, true);
    }

    private function method(string $id): PaymentMethodEntity
    {
        $method = new PaymentMethodEntity();
        $method->setId($id);
        $method->setUniqueIdentifier($id);

        return $method;
    }
}
