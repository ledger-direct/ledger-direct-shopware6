<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use Hardcastle\LedgerDirect\Api\RefundController;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntentService;
use Hardcastle\LedgerDirect\Core\Price\PriceService;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Core\Stellar\HorizonClient;
use Hardcastle\LedgerDirect\Core\Stellar\MemoIdService;
use Hardcastle\LedgerDirect\Core\Stellar\PaymentIntentService as StellarPaymentIntentService;
use Hardcastle\LedgerDirect\Core\Stellar\SyncService as StellarSyncService;
use Hardcastle\LedgerDirect\Core\Testing\FakeConfigProvider;
use Hardcastle\LedgerDirect\Core\Testing\FrozenClock;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryCache;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryRefundRepository;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryStellarPaymentRepository;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Testing\RecordingLogger;
use Hardcastle\LedgerDirect\Core\Xrpl\DestinationTagService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncService;
use Hardcastle\LedgerDirect\Core\Xrpl\SyncThrottle;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplClient;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use Hardcastle\LedgerDirect\Tests\Mock\Http\RefundNodeStub;
use Hardcastle\LedgerDirect\Tests\Mock\RefundStack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Api\Context\SystemSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\System\User\UserCollection;
use Shopware\Core\System\User\UserEntity;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Hardcastle\LedgerDirect\Service\RefundBooking;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStateHandler;
use Shopware\Core\System\StateMachine\Aggregation\StateMachineTransition\StateMachineTransitionEntity;
use Shopware\Core\System\StateMachine\StateMachineRegistry;

/**
 * The admin routes for refunds, over the real facade and the core's real
 * refund services: the chain a refund is stored on, the node that is asked
 * and what the core answers are the ones production has. In memory are the
 * tables; a stub are Shopware's repositories and the node.
 *
 * What these tests are about is the routes' own part: what comes from the
 * shop and not from the caller, that typed values reach the core as typed,
 * who is refused before the core is asked, and what becomes of every look
 * at the ledger.
 */
class RefundControllerTest extends TestCase
{
    private const MERCHANT = 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL';

    private const CUSTOMER = 'rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk';

    /** An address the customer names instead of the one they paid from. */
    private const NAMED = 'rB2CxqjRjUkbebPZ6MgnXEaoSUFrmfsC9';

    private const TAG = 31337;

    private const ORDER_TRANSACTION = '0190c1d8a0e24c2b9c1e1a7b1d2e3f51';

    private const USER = '0190c1d8a0e24c2b9c1e1a7b1d2e3f52';

    private const NOW = 1_800_000_000;

    /** The ledger the order's payment is in; the node's newest one is later. */
    private const PAID_IN_LEDGER = 4000;

    private const XRPL_NODE = 's.altnet.rippletest.net';

    private const XAHAU_NODE = 'xahau-test.net';

    private InMemoryXrplTransactionRepository $xrplPayments;

    private InMemoryXrplTransactionRepository $xahauPayments;

    private InMemoryRefundRepository $xrplRefunds;

    private InMemoryRefundRepository $xahauRefunds;

    private RefundNodeStub $node;

    private FrozenClock $clock;

    private RecordingLogger $logger;

    /** @var list<array<string, mixed>> what was written as notifications */
    private array $notifications = [];

    /** The order transaction the shop has; null for a shop that has none with the id asked for. */
    private ?OrderTransactionEntity $orderTransaction = null;

    /** The login name of the user behind the context; null for a user the shop does not know. */
    private ?string $userName = 'm.jansen';

    /** @var list<string> the changes of state a booking asked the state handler for */
    private array $stateChanges = [];

    protected function setUp(): void
    {
        $this->xrplPayments = new InMemoryXrplTransactionRepository();
        $this->xahauPayments = new InMemoryXrplTransactionRepository();
        $this->xrplRefunds = new InMemoryRefundRepository('XRPL');
        $this->xahauRefunds = new InMemoryRefundRepository('XAHAU');
        $this->clock = new FrozenClock(self::NOW);
        $this->logger = new RecordingLogger();
        $this->node = (new RefundNodeStub())->account(self::CUSTOMER)->account(self::NAMED)->account(self::MERCHANT);
        $this->orderTransaction = $this->orderTransaction(self::xrpQuote(), 100.0);
    }

    #[TestWith(['preview', '/api/_action/ledger-direct/refund/preview', 'POST', 'order:update'])]
    #[TestWith(['create', '/api/_action/ledger-direct/refund', 'POST', 'order:update'])]
    #[TestWith(['status', '/api/_action/ledger-direct/refund/{refundId}', 'GET', 'order:read'])]
    #[TestWith(['cancel', '/api/_action/ledger-direct/refund/{refundId}/cancel', 'POST', 'order:update'])]
    #[TestWith(['attach', '/api/_action/ledger-direct/refund/{refundId}/attach', 'POST', 'order:update'])]
    public function testReadingAsksForReadingAndEverythingElseForChangingTheOrder(string $action, string $path, string $method, string $privilege): void
    {
        $controller = new \ReflectionClass(RefundController::class);
        $route = $controller->getMethod($action)->getAttributes(Route::class)[0]->newInstance();

        $this->assertSame($path, $route->getPath());
        $this->assertSame([$method], $route->getMethods());
        $this->assertSame([$privilege], $route->getDefaults()['_acl']);
        $this->assertSame(['api'], $controller->getAttributes(Route::class)[0]->newInstance()->getDefaults()['_routeScope']);
    }

    /* ---------- preview and create ---------- */

    public function testAPreviewSaysWhatStandsInTheWayAndStoresNothing(): void
    {
        $this->paid('A', '40000000');

        $response = $this->controller()->preview($this->body(['amount' => '10']), $this->asUser());
        $preview = self::json($response)['preview'];

        $this->assertSame(200, $response->getStatusCode(), 'a preview that says no is still the answer that was asked for');
        $this->assertFalse($preview['allowed']);
        $this->assertSame([RefundNotice::CONFIRMATION_REQUIRED], self::blocking($preview['notices']));
        $this->assertTrue($preview['needs_own_wallet_confirmation']);
        $this->assertSame(self::CUSTOMER, $preview['destination']);
        $this->assertSame(self::MERCHANT, $preview['paying_account']);
        $this->assertSame('10', $preview['amount']['value']);
        $this->assertSame('40', $preview['limit']);
        $this->assertSame([], $this->xrplRefunds->storedRows());
    }

    public function testACreatedRefundAwaitsExecutionAndCarriesItsPaymentRequest(): void
    {
        $this->paid('A', '40000000');

        $response = $this->controller()->create($this->body(['amount' => '10', 'ownWalletConfirmed' => true, 'reason' => 'Goods returned']), $this->asUser());
        $answer = self::json($response);
        $refund = $answer['refund'];

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(Refund::STATUS_AWAITING_EXECUTION, $refund['status']);
        $this->assertSame('XRPL', $refund['chain']);
        $this->assertSame('testnet', $refund['network']);
        $this->assertSame(self::MERCHANT, $refund['paying_account']);
        $this->assertSame(self::CUSTOMER, $refund['destination']['account']);
        $this->assertSame('10', $refund['amount']);
        $this->assertSame('Goods returned', $refund['reason']);
        $this->assertNull($refund['execution'], 'nothing is paid by creating a refund');

        parse_str((string) parse_url((string) $answer['paymentUri'], \PHP_URL_QUERY), $query);
        $this->assertSame(self::CUSTOMER, $query['to']);
        $this->assertSame('10', $query['amount']);
        $this->assertSame($refund['reference'], $query['invoiceid']);
        $this->assertSame('TESTNET', $query['network'], 'the network, so that a wallet on mainnet does not pay a testnet refund');
        $this->assertArrayNotHasKey('dt', $query, 'a refund without a tag asks for none');

        $this->assertCount(1, $this->xrplRefunds->storedRows());
        $this->assertSame([], $this->xahauRefunds->storedRows(), "nothing of it on the other chain's table");
    }

    /**
     * What the shop knows is taken from the shop. A caller that sends it
     * along is not believed: the refund is filed under the order transaction
     * that was loaded, names the user of the request and is paid from the
     * account the order's payment went to.
     */
    public function testWhatTheShopKnowsIsNeverTakenFromTheBody(): void
    {
        $this->paid('A', '40000000');

        $response = $this->controller()->create($this->body([
            'amount' => '10',
            'ownWalletConfirmed' => true,
            'createdBy' => 'somebody.else',
            'created_by' => 'somebody.else',
            'platformReference' => 'another-order',
            'platform_reference' => 'another-order',
            'payingAccount' => self::NAMED,
            'orderValue' => '1',
            'intent' => ['destinationAccount' => self::NAMED, 'network' => 'mainnet', 'chain' => 'XAHAU'],
            'network' => 'mainnet',
            'chain' => 'XAHAU',
        ]), $this->asUser());
        $refund = self::json($response)['refund'];

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('m.jansen', $refund['created_by']);
        $this->assertSame(self::ORDER_TRANSACTION, $refund['platform_reference']);
        $this->assertSame(self::MERCHANT, $refund['paying_account']);
        $this->assertSame('XRPL', $refund['chain']);
        $this->assertSame('testnet', $refund['network']);
    }

    /**
     * An amount in the shop's currency is converted by the core from the
     * value the quote was made for, and that value is the order
     * transaction's amount: 100.00 EUR were quoted as 40 XRP, so 25 EUR are
     * 10 XRP.
     */
    public function testAnAmountInShopCurrencyIsConvertedFromTheOrderTransactionsAmount(): void
    {
        $this->paid('A', '40000000');

        $preview = self::json($this->controller()->preview($this->body(['fiatAmount' => '25']), $this->asUser()))['preview'];

        $this->assertSame('10', $preview['amount']['value']);
        $this->assertNotContains(RefundNotice::FIAT_BASIS_MISMATCH, array_column($preview['notices'], 'code'));
    }

    /**
     * Shopware can change the order transaction's amount after the quote. It
     * is then no basis for a conversion, and the core says so instead of
     * computing a share of the wrong sum.
     */
    public function testAnOrderTransactionAmountThatIsNotTheQuotesRefusesTheShopCurrencyAmount(): void
    {
        $this->orderTransaction = $this->orderTransaction(self::xrpQuote(), 80.0);
        $this->paid('A', '40000000');

        $response = $this->controller()->create($this->body(['fiatAmount' => '25', 'ownWalletConfirmed' => true]), $this->asUser());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('refund_refused', self::json($response)['error']);
        $this->assertContains(RefundNotice::FIAT_BASIS_MISMATCH, array_column(self::json($response)['notices'], 'code'));
        $this->assertSame([], $this->xrplRefunds->storedRows());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function bodiesThatAreNotAsDescribed(): iterable
    {
        yield 'an amount as a number' => [['amount' => 10], 'amount'];
        yield 'an amount as a float' => [['amount' => 10.5], 'amount'];
        yield 'an amount in shop currency as a number' => [['amount' => null, 'fiatAmount' => 25], 'fiatAmount'];
        yield 'a tag as a number' => [['destination' => self::NAMED, 'destinationTag' => 12345, 'destinationTagRepeat' => '12345'], 'destinationTag'];
        yield 'a repeated tag as a number' => [['destination' => self::NAMED, 'destinationTag' => '12345', 'destinationTagRepeat' => 12345], 'destinationTagRepeat'];
        yield 'a destination that is no text' => [['destination' => [self::NAMED]], 'destination'];
        yield 'a confirmation as text' => [['ownWalletConfirmed' => 'true'], 'ownWalletConfirmed'];
        yield 'a confirmation as a number' => [['ownWalletConfirmed' => 1], 'ownWalletConfirmed'];
        yield '"everything" as text' => [['amount' => null, 'everything' => 'yes'], 'everything'];
        yield 'a reason that is no text' => [['reason' => ['a']], 'reason'];
        yield 'no payment named' => [['sourceHash' => null], 'sourceHash'];
        yield 'an empty payment' => [['sourceHash' => '  '], 'sourceHash'];
        yield 'no purpose' => [['purpose' => null], 'purpose'];
        yield 'a purpose the core does not know' => [['purpose' => 'goodwill'], 'purpose'];
        yield 'no order transaction' => [['orderTransactionId' => null], 'orderTransactionId'];
        yield 'an order transaction id that is none' => [['orderTransactionId' => 'order-1'], 'orderTransactionId'];
    }

    /**
     * A tag or an amount a JSON parser has read as a number is no longer
     * what was typed, and a confirmation is a yes, not something that looks
     * like one. Such a body is refused; nothing is cast, and the core is not
     * asked.
     *
     * @param array<string, mixed> $fields
     */
    #[DataProvider('bodiesThatAreNotAsDescribed')]
    public function testABodyThatIsNotAsDescribedIsRefusedAndNeverConverted(array $fields, string $field): void
    {
        $this->paid('A', '40000000');
        $body = $this->body($fields + ['amount' => '10', 'ownWalletConfirmed' => true]);

        foreach (['preview', 'create'] as $action) {
            $response = $this->controller()->{$action}($body, $this->asUser());

            $this->assertSame(400, $response->getStatusCode(), $action);
            $this->assertSame(['error' => 'invalid_request', 'field' => $field], self::json($response), $action);
        }

        $this->assertSame([], $this->node->calls, 'no node was asked');
        $this->assertSame([], $this->xrplRefunds->storedRows());
    }

    /**
     * JSON null is how a client says "not given". It is read as absent in
     * every field that may be absent, a confirmation included, and an
     * absent confirmation is no confirmation.
     */
    public function testNullIsNotGivenAndNoConfirmation(): void
    {
        $this->paid('A', '40000000');
        $body = new Request([], [
            'orderTransactionId' => self::ORDER_TRANSACTION,
            'sourceHash' => self::hash('A'),
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
            'amount' => '10',
            'fiatAmount' => null,
            'everything' => null,
            'destination' => null,
            'destinationTag' => null,
            'destinationTagRepeat' => null,
            'ownWalletConfirmed' => null,
            'reason' => null,
        ]);

        $response = $this->controller()->preview($body, $this->asUser());
        $preview = self::json($response)['preview'];

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([RefundNotice::CONFIRMATION_REQUIRED], self::blocking($preview['notices']));
        $this->assertSame(self::CUSTOMER, $preview['destination']);

        $refused = $this->controller()->create($body, $this->asUser());
        $this->assertSame(422, $refused->getStatusCode());
        $this->assertSame([], $this->xrplRefunds->storedRows());
    }

    /**
     * The tag and its repetition reach the core as they were typed: it is
     * the core that compares them, and it refuses when they differ.
     */
    public function testATypedTagAndItsRepetitionReachTheCoreAsTyped(): void
    {
        $this->paid('A', '40000000');
        $named = ['amount' => '10', 'destination' => self::NAMED, 'destinationTag' => '0012345'];

        $differs = self::json($this->controller()->preview($this->body($named + ['destinationTagRepeat' => '0012346']), $this->asUser()))['preview'];
        $this->assertContains(RefundNotice::TAG_INVALID, self::blocking($differs['notices']));
        $this->assertSame('repetition_differs', $differs['notices'][array_search(RefundNotice::TAG_INVALID, array_column($differs['notices'], 'code'), true)]['context']['reason']);

        $response = $this->controller()->create($this->body($named + ['destinationTagRepeat' => '0012345']), $this->asUser());
        $answer = self::json($response);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(self::NAMED, $answer['refund']['destination']['account']);
        $this->assertSame('12345', $answer['refund']['destination']['tag']);
        $this->assertSame(RefundDestination::ORIGIN_STATED, $answer['refund']['destination']['origin']);
        $this->assertStringContainsString('dt=12345', (string) $answer['paymentUri']);
    }

    /**
     * Whoever may change orders may enter where a refund goes, and could
     * enter an address of their own. So everybody else who may change orders
     * is told who entered what, for which order.
     */
    public function testADestinationSomebodyEnteredIsMadeKnown(): void
    {
        $this->paid('A', '40000000');
        $controller = $this->controller();
        $named = ['amount' => '10', 'destination' => self::NAMED, 'destinationTag' => '12345', 'destinationTagRepeat' => '12345'];

        $controller->preview($this->body($named), $this->asUser());
        $this->assertSame([], $this->notifications, 'a preview creates nothing and tells nothing');

        $this->assertSame(201, $controller->create($this->body($named), $this->asUser())->getStatusCode());

        $told = $this->told();
        $this->assertCount(1, $told);
        $this->assertSame('info', $told[0]['status']);
        $this->assertSame(['order:update'], $told[0]['requiredPrivileges']);
        $this->assertFalse($told[0]['adminOnly']);
        $this->assertStringContainsString('m.jansen', $told[0]['message']);
        $this->assertStringContainsString('order 10042', $told[0]['message']);
        $this->assertStringContainsString(self::NAMED, $told[0]['message']);
        $this->assertStringContainsString('destination tag 12345', $told[0]['message']);
        $this->assertTrue($this->logged('notice', 'LedgerDirect: refund created to an entered destination'));
    }

    /** The sender's address is the ledger's, not somebody's entry: nothing to make known. */
    public function testARefundBackToTheSenderIsNoEnteredDestination(): void
    {
        $this->givenRefund();

        $this->assertSame([], $this->notifications);
        $this->assertFalse($this->logged('notice', 'LedgerDirect: refund created to an entered destination'));
    }

    /* ---------- who is refused before the core is asked ---------- */

    /**
     * Every refund names the person who entered its destination or vouched
     * for it. An integration's key has no person behind it.
     */
    public function testACallerThatIsNoUserIsRefused(): void
    {
        $this->paid('A', '40000000');
        $body = $this->body(['amount' => '10', 'ownWalletConfirmed' => true]);

        $integration = new Context(new AdminApiSource(null, '0190c1d8a0e24c2b9c1e1a7b1d2e3f53'));

        foreach ([$integration, new Context(new SystemSource())] as $context) {
            foreach (['preview', 'create'] as $action) {
                $response = $this->controller()->{$action}($body, $context);

                $this->assertSame(403, $response->getStatusCode());
                $this->assertSame(['error' => 'user_required'], self::json($response));
            }
        }

        $this->userName = null;
        $response = $this->controller()->create($body, $this->asUser());
        $this->assertSame(403, $response->getStatusCode(), 'a user id the shop does not know names nobody');

        $this->assertSame([], $this->xrplRefunds->storedRows());
        $this->assertSame([], $this->node->calls);
    }

    /**
     * Shopware allows a longer login name than a refund's record holds. The
     * name is cut to what fits, at a character and not in the middle of
     * one, instead of failing the refund.
     */
    public function testAVeryLongLoginNameIsCutToWhatTheRecordHolds(): void
    {
        $this->userName = str_repeat('ä', 120);
        $this->paid('A', '40000000');

        $response = $this->controller()->create($this->body(['amount' => '10', 'ownWalletConfirmed' => true]), $this->asUser());

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(str_repeat('ä', 95), self::json($response)['refund']['created_by']);
    }

    public function testAnUnknownOrderTransactionIs404(): void
    {
        $this->orderTransaction = null;

        $response = $this->controller()->create($this->body(['amount' => '10']), $this->asUser());

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['error' => 'order_transaction_not_found'], self::json($response));
    }

    public function testAnOrderTransactionThatCannotHaveARefundSaysWhy(): void
    {
        $this->orderTransaction = $this->orderTransaction(null, 100.0);
        $response = $this->controller()->preview($this->body(['amount' => '10']), $this->asUser());
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['error' => 'no_payment_record'], self::json($response), 'paid by invoice');

        $this->orderTransaction = $this->orderTransaction(null, 100.0);
        $this->orderTransaction->setCustomFields([OrderTransactionService::CUSTOM_FIELDS_KEY => ['schema_version' => 1, 'chain' => 'XRPL']]);
        $response = $this->controller()->preview($this->body(['amount' => '10']), $this->asUser());
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['error' => 'unreadable_payment_record'], self::json($response));

        $this->orderTransaction = $this->orderTransaction(PaymentIntent::quote(
            type: 'stellar-xlm-payment', chain: 'STELLAR', network: 'testnet', baseAsset: 'XLM', quoteCurrency: 'EUR',
            pairing: 'XLM/EUR', exchangeRate: 0.25, amountRequested: 400.0,
            destinationAccount: 'GDZST3XVCDTUJ76ZAV2HA72KYQODXXZ5PTMAPZGDHZ6CS7RO7MGG3DBM', destinationTag: self::TAG,
        ), 100.0);
        $response = $this->controller()->preview($this->body(['amount' => '10']), $this->asUser());
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['error' => 'refunds_not_supported'], self::json($response), 'Stellar has no refunds');

        $this->assertSame([], $this->node->calls);
    }

    public function testWhatTheCoreRefusesIsAnsweredWithItsReasons(): void
    {
        $this->paid('A', '40000000');

        $response = $this->controller()->create($this->body(['amount' => '10']), $this->asUser());
        $answer = self::json($response);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('refund_refused', $answer['error']);
        $this->assertSame([RefundNotice::CONFIRMATION_REQUIRED], self::blocking($answer['notices']));
        $this->assertSame([], $this->xrplRefunds->storedRows());
    }

    /**
     * A sender that requires a tag may be an account many customers share.
     * The rule is the core's; the route must not have a way around it.
     */
    public function testConfirmingDoesNotHelpWhereTheSenderMayBeAnExchange(): void
    {
        $this->node->account(self::CUSTOMER, requiresTag: true);
        $this->paid('A', '40000000');

        $response = $this->controller()->create($this->body(['amount' => '10', 'ownWalletConfirmed' => true]), $this->asUser());

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame([RefundNotice::SENDER_MAY_BE_SHARED], self::blocking(self::json($response)['notices']));
        $this->assertSame([], $this->xrplRefunds->storedRows());
    }

    /* ---------- the chain a refund is on ---------- */

    /**
     * The same `r…` address is valid on both chains. A refund of a payment
     * on Xahau is checked against Xahau's node, stored in Xahau's table and
     * found again by its id alone.
     */
    public function testARefundOnXahauIsOnXahausNodeAndTableAndFoundByItsId(): void
    {
        $this->orderTransaction = $this->orderTransaction(self::xahQuote(), 100.0);
        $this->paid('A', '40000000', chain: 'XAHAU');

        $created = self::json($this->controller()->create($this->body(['amount' => '10', 'ownWalletConfirmed' => true]), $this->asUser()));

        $this->assertSame('XAHAU', $created['refund']['chain']);
        $this->assertCount(1, $this->xahauRefunds->storedRows());
        $this->assertSame([], $this->xrplRefunds->storedRows());
        $this->assertGreaterThan(0, $this->node->count('tx', self::XAHAU_NODE));
        $this->assertSame(0, $this->node->count('tx', self::XRPL_NODE), "the XRP Ledger's node was not asked about a Xahau payment");

        $this->node->calls = [];
        $status = $this->controller()->status($created['refund']['id']);

        $this->assertSame(200, $status->getStatusCode());
        $this->assertSame($created['refund']['id'], self::json($status)['refund']['id']);
        $this->assertSame('synced', self::json($status)['sync']);
        $this->assertSame(1, $this->node->count('account_tx', self::XAHAU_NODE));
        $this->assertSame(0, $this->node->count('account_tx', self::XRPL_NODE));
    }

    /**
     * The merchant's `r…` address pays refunds on both chains. Looking for
     * one chain's payment must not count as having looked on the other.
     */
    public function testALookOnOneChainDoesNotHoldBackTheOther(): void
    {
        $onXrpl = $this->givenRefund();

        $this->orderTransaction = $this->orderTransaction(self::xahQuote(), 100.0);
        $this->paid('B', '40000000', chain: 'XAHAU');
        $onXahau = self::json($this->controller()->create($this->body(['sourceHash' => self::hash('B'), 'amount' => '10', 'ownWalletConfirmed' => true]), $this->asUser()))['refund'];
        $this->assertSame('XAHAU', $onXahau['chain']);
        $this->assertSame($onXrpl['paying_account'], $onXahau['paying_account']);

        $controller = $this->controller();

        $this->assertSame('synced', self::json($controller->status($onXrpl['id']))['sync']);
        $this->assertSame('synced', self::json($controller->status($onXahau['id']))['sync'], 'the same address on another chain is another account');
        $this->assertSame('throttled', self::json($controller->status($onXrpl['id']))['sync']);
        $this->assertSame('throttled', self::json($controller->status($onXahau['id']))['sync']);
    }

    /* ---------- reading a refund ---------- */

    #[TestWith(['0190c1d8a0e24c2b9c1e1a7b1d2e3f5f'])]
    #[TestWith(['not-a-refund-id'])]
    #[TestWith(['0190C1D8A0E24C2B9C1E1A7B1D2E3F5F'])]
    public function testARefundTheShopDoesNotHaveIs404OnEveryRoute(string $id): void
    {
        $controller = $this->controller();

        foreach ([$controller->status($id), $controller->cancel($id), $controller->attach($id, new Request([], ['hash' => self::hash('X')]))] as $response) {
            $this->assertSame(404, $response->getStatusCode());
            $this->assertSame(['error' => 'refund_not_found'], self::json($response));
        }

        $this->assertSame([], $this->node->calls);
    }

    /**
     * Reading a refund looks for its payment. Found, the refund is executed
     * and has no payment request any more.
     */
    public function testReadingARefundFindsItsPaymentOnTheLedger(): void
    {
        $refund = $this->givenRefund();

        $this->pays('EXECUTION', '10000000', invoiceId: $refund['reference']);
        $response = $this->controller()->status($refund['id']);
        $answer = self::json($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('synced', $answer['sync']);
        $this->assertSame(Refund::STATUS_EXECUTED, $answer['refund']['status']);
        $this->assertSame(self::hash('EXECUTION'), $answer['refund']['execution']['hash']);
        $this->assertSame(Refund::MATCHED_BY_REFERENCE, $answer['refund']['execution']['matched_by']);
        $this->assertNull($answer['paymentUri'], 'an executed refund is not offered for signing again');
        $this->assertTrue($this->logged('info', 'LedgerDirect: refund found executed on the ledger'));
    }

    /**
     * The look that finds the payment books it, and the answer says so: the
     * refund in it is the one that is stored after the booking.
     */
    public function testTheStatusThatFindsThePaymentBooksItAndAnswersTheBookedRefund(): void
    {
        $refund = $this->givenRefund();
        $this->pays('EXECUTION', '10000000', invoiceId: $refund['reference']);

        $answer = self::json($this->controller()->status($refund['id']));

        $this->assertSame(['refund_partially'], $this->stateChanges);
        $this->assertSame(self::NOW, $answer['refund']['booking']['booked_at']);
        $this->assertSame(RefundBooking::NOTE_REFUNDED_PARTIALLY, $answer['refund']['booking']['note']);
        $this->assertTrue($this->xrplRefunds->find($refund['id'])?->isBooked());
    }

    /**
     * Throttled per paying account: the status is asked for every few
     * seconds while a refund is open, by everybody who has the order open.
     */
    public function testReadingAgainWithinTheIntervalAsksNoNode(): void
    {
        $refund = $this->givenRefund();
        $controller = $this->controller();

        $this->assertSame('synced', self::json($controller->status($refund['id']))['sync']);
        $asked = \count($this->node->calls);

        $this->pays('EXECUTION', '10000000', invoiceId: $refund['reference']);
        $again = self::json($controller->status($refund['id']));

        $this->assertSame('throttled', $again['sync']);
        $this->assertCount($asked, $this->node->calls);
        $this->assertSame(Refund::STATUS_AWAITING_EXECUTION, $again['refund']['status']);

        $this->clock->advance(RefundStack::THROTTLE_SECONDS + 1);
        $this->assertSame(Refund::STATUS_EXECUTED, self::json($controller->status($refund['id']))['refund']['status'], 'and after the interval the payment is found');
    }

    /**
     * A node that does not answer has found nothing and has ruled nothing
     * out. The answer says so instead of looking like "not paid yet".
     */
    public function testANodeThatDoesNotAnswerIsAFailedLookAndNotAnUnpaidRefund(): void
    {
        $refund = $this->givenRefund();
        $this->pays('EXECUTION', '10000000', invoiceId: $refund['reference']);
        $this->node->down = true;

        $answer = self::json($this->controller()->status($refund['id']));

        $this->assertSame('failed', $answer['sync']);
        $this->assertSame(Refund::STATUS_AWAITING_EXECUTION, $answer['refund']['status']);
        $this->assertNotNull($answer['paymentUri']);
        $this->assertTrue($this->logged('warning', 'LedgerDirect: the paying account could not be read to the end'));
    }

    /**
     * A test network is reset now and then, and its ledger starts anew far
     * below where a refund was created. The core does not look for such a
     * refund's payment, and the look is complete all the same. That it was
     * not looked for must not go unsaid.
     */
    public function testARefundFromBeforeAResetOfTheTestNetworkIsNamedInTheLog(): void
    {
        $refund = $this->givenRefund();
        $this->node->validatedLedger = 100;

        $answer = self::json($this->controller()->status($refund['id']));

        $this->assertSame('synced', $answer['sync']);
        $this->assertSame(Refund::STATUS_AWAITING_EXECUTION, $answer['refund']['status']);
        $this->assertTrue($this->logged('warning', 'LedgerDirect: refund from before a reset of the test network, no payment for it can be found'));
        $this->assertFalse($this->logged('warning', 'LedgerDirect: the paying account could not be read to the end'));
    }

    /**
     * A payment to the refund's destination that is not its execution is a
     * finding. The pass that makes it is the only one that names it, so it
     * is reported there and then: once, not again with the next look.
     */
    public function testAFindingIsReportedOnceByTheLookThatMadeIt(): void
    {
        $refund = $this->givenRefund();
        $controller = $this->controller();

        // The right destination and reference, the wrong amount.
        $this->pays('SHORT', '9000000', invoiceId: $refund['reference']);
        $answer = self::json($controller->status($refund['id']));

        $this->assertSame(Refund::STATUS_AWAITING_EXECUTION, $answer['refund']['status'], 'a payment in another amount executes nothing');
        $this->assertSame([RefundFinding::AMOUNT_MISMATCH], array_column($answer['refund']['findings'], 'code'));
        $this->assertCount(1, $this->notifications);
        $this->assertStringContainsString(RefundFinding::AMOUNT_MISMATCH, $this->notifications[0]['message']);
        $this->assertStringContainsString(self::hash('SHORT'), $this->notifications[0]['message']);
        $this->assertStringContainsString('order 10042', $this->notifications[0]['message']);
        $this->assertSame(['order:read'], $this->notifications[0]['requiredPrivileges']);
        $this->assertFalse($this->notifications[0]['adminOnly']);
        $this->assertTrue($this->logged('warning', 'LedgerDirect: finding on a refund'));
        $this->assertFalse($this->logged('error', 'LedgerDirect: a notification about a refund could not be written'));

        $this->clock->advance(RefundStack::THROTTLE_SECONDS + 1);
        $controller->status($refund['id']);
        $this->assertCount(1, $this->notifications, 'the same finding is not news a second time');
    }

    /* ---------- cancelling ---------- */

    public function testCancellingWithdrawsARefundNobodyPaid(): void
    {
        $refund = $this->givenRefund();

        $response = $this->controller()->cancel($refund['id']);
        $answer = self::json($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('cancelled', $answer['outcome']);
        $this->assertSame(Refund::STATUS_CANCELLED, $answer['refund']['status']);
        $this->assertNull($answer['paymentUri']);
        $this->assertGreaterThan(0, $this->node->count('account_tx'), 'the ledger was read before anything was withdrawn');
    }

    /**
     * Paid a moment before the merchant clicked "cancel": the refund comes
     * back executed. Calling it cancelled would free its amount for a second
     * refund of money that is already gone.
     */
    public function testCancellingARefundThatWasJustPaidAnswersExecuted(): void
    {
        $refund = $this->givenRefund();
        $this->pays('EXECUTION', '10000000', invoiceId: $refund['reference']);

        $answer = self::json($this->controller()->cancel($refund['id']));

        $this->assertSame('executed', $answer['outcome']);
        $this->assertSame(Refund::STATUS_EXECUTED, $answer['refund']['status']);
        $this->assertSame(self::hash('EXECUTION'), $answer['refund']['execution']['hash']);
        $this->assertTrue($this->logged('info', 'LedgerDirect: refund found executed on the ledger'), 'what the look before the cancellation found is not dropped');
        $this->assertSame(['refund_partially'], $this->stateChanges, 'and it is booked like any execution');
        $this->assertSame(self::NOW, $answer['refund']['booking']['booked_at'], 'the answer is the refund as it is after the booking');
    }

    /**
     * While the ledger cannot be read, nobody knows whether the refund was
     * paid. It is not withdrawn, and the answer does not look like a
     * cancellation.
     */
    public function testCancellingWhileTheLedgerCannotBeReadWithdrawsNothing(): void
    {
        $refund = $this->givenRefund();
        $this->node->down = true;

        $response = $this->controller()->cancel($refund['id']);
        $answer = self::json($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('not_verified', $answer['outcome']);
        $this->assertSame(Refund::STATUS_AWAITING_EXECUTION, $answer['refund']['status']);
        $this->assertNotNull($answer['paymentUri']);
        $this->assertSame(Refund::STATUS_AWAITING_EXECUTION, $this->xrplRefunds->find($refund['id'])?->status);
    }

    public function testAFindingMadeWhileCancellingIsReportedToo(): void
    {
        $refund = $this->givenRefund();
        $this->pays('SHORT', '9000000', invoiceId: $refund['reference']);

        $answer = self::json($this->controller()->cancel($refund['id']));

        $this->assertSame('cancelled', $answer['outcome']);
        $this->assertCount(1, $this->notifications);
        $this->assertStringContainsString(RefundFinding::AMOUNT_MISMATCH, $this->notifications[0]['message']);
    }

    /* ---------- naming the transaction that paid ---------- */

    /**
     * Paid by hand in another amount: the core does not take it for the
     * execution by itself, the merchant names it, and the refund says in
     * what the payment differs.
     */
    public function testTheMerchantNamesTheTransactionThatPaid(): void
    {
        $refund = $this->givenRefund();
        $this->pays('BY-HAND', '9000000');

        $response = $this->controller()->attach($refund['id'], new Request([], ['hash' => strtolower(self::hash('BY-HAND'))]));
        $answer = self::json($response);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(Refund::STATUS_EXECUTED, $answer['refund']['status']);
        $this->assertSame(Refund::MATCHED_BY_ATTACHED, $answer['refund']['execution']['matched_by']);
        $this->assertSame([Refund::DEVIATION_AMOUNT], $answer['refund']['execution']['deviations']);
        $this->assertSame('9', $answer['refund']['execution']['delivered_amount']);
        $this->assertSame(['refund_partially'], $this->stateChanges, 'no pass will ever name this execution, so the route books it');
        $this->assertSame(self::NOW, $answer['refund']['booking']['booked_at']);
    }

    public function testATransactionThatDidNotPayTheRefundIsRefusedWithTheReason(): void
    {
        $refund = $this->givenRefund();
        // To another account than the refund's destination.
        $this->node->payment(self::hash('ELSEWHERE'), self::MERCHANT, self::NAMED, '10000000', $this->node->validatedLedger);

        $controller = $this->controller();

        $elsewhere = $controller->attach($refund['id'], new Request([], ['hash' => self::hash('ELSEWHERE')]));
        $this->assertSame(422, $elsewhere->getStatusCode());
        $this->assertSame('refund_refused', self::json($elsewhere)['error']);
        $this->assertSame(RefundNotice::TRANSACTION_MISMATCH, self::json($elsewhere)['notices'][0]['code']);
        $this->assertSame('destination', self::json($elsewhere)['notices'][0]['context']['field']);

        $unknown = $controller->attach($refund['id'], new Request([], ['hash' => self::hash('NOWHERE')]));
        $this->assertSame(422, $unknown->getStatusCode());
        $this->assertSame(RefundNotice::TRANSACTION_NOT_FOUND, self::json($unknown)['notices'][0]['code']);

        $this->assertSame(Refund::STATUS_AWAITING_EXECUTION, $this->xrplRefunds->find($refund['id'])?->status);
    }

    #[TestWith([[]])]
    #[TestWith([['hash' => 12345]])]
    #[TestWith([['hash' => ['A']]])]
    #[TestWith([['hash' => ' ']])]
    public function testNamingATransactionNeedsItsHashAsText(array $body): void
    {
        $refund = $this->givenRefund();
        $this->node->calls = [];

        $response = $this->controller()->attach($refund['id'], new Request([], $body));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(['error' => 'invalid_request', 'field' => 'hash'], self::json($response));
        $this->assertSame([], $this->node->calls);
    }

    /* ---------- the world of these tests ---------- */

    /**
     * 10 of the 40 XRP of payment A, to the sender, confirmed as the
     * customer's own wallet.
     *
     * @return array<string, mixed> the refund as the create route answered it
     */
    private function givenRefund(): array
    {
        $this->paid('A', '40000000');

        $response = $this->controller()->create($this->body(['amount' => '10', 'ownWalletConfirmed' => true]), $this->asUser());
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return self::json($response)['refund'];
    }

    /**
     * A payment the order received: on the ledger, and in the table as the
     * payment sync stores it.
     */
    private function paid(string $name, string $drops, string $chain = 'XRPL'): void
    {
        $hash = self::hash($name);
        $this->node->payment($hash, self::CUSTOMER, self::MERCHANT, $drops, self::PAID_IN_LEDGER, destinationTag: self::TAG);

        $tx = [
            'TransactionType' => 'Payment', 'Account' => self::CUSTOMER, 'Destination' => self::MERCHANT,
            'DestinationTag' => self::TAG, 'Amount' => $drops, 'hash' => $hash, 'ledger_index' => self::PAID_IN_LEDGER,
        ];

        ($chain === 'XAHAU' ? $this->xahauPayments : $this->xrplPayments)->saveTransactions([new XrplTransaction(
            network: 'testnet', ledgerIndex: (string) self::PAID_IN_LEDGER, hash: $hash, ctid: 'C0000FA000010001',
            account: self::CUSTOMER, destination: self::MERCHANT, destinationTag: self::TAG, date: 848500511,
            meta: ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => $drops], tx: $tx,
        )]);
    }

    /**
     * The merchant's account pays the customer, in a ledger after the one
     * the refund was created in.
     */
    private function pays(string $name, string $drops, ?string $invoiceId = null): void
    {
        $this->node->validatedLedger += 10;
        $this->node->payment(self::hash($name), self::MERCHANT, self::CUSTOMER, $drops, $this->node->validatedLedger - 5, invoiceId: $invoiceId);
    }

    /**
     * A body that asks for an order refund of payment A; $fields replace or
     * add, and a null removes.
     *
     * @param array<string, mixed> $fields
     */
    private function body(array $fields): Request
    {
        $body = $fields + [
            'orderTransactionId' => self::ORDER_TRANSACTION,
            'sourceHash' => self::hash('A'),
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
        ];

        return new Request([], array_filter($body, static fn (mixed $value): bool => $value !== null));
    }

    private function asUser(): Context
    {
        return new Context(new AdminApiSource(self::USER));
    }

    private function controller(): RefundController
    {
        $notifications = $this->createStub(EntityRepository::class);
        $notifications->method('create')->willReturnCallback(function (array $rows): EntityWrittenContainerEvent {
            array_push($this->notifications, ...$rows);

            return $this->createStub(EntityWrittenContainerEvent::class);
        });

        $facade = RefundStack::facade(
            $this->node,
            $this->xrplPayments,
            $this->xahauPayments,
            $this->xrplRefunds,
            $this->xahauRefunds,
            new RefundNotifier($notifications, $this->repository('order_transaction', new OrderTransactionCollection(array_filter([$this->orderTransaction]))), $this->logger),
            $this->logger,
            $this->clock,
            null,
            $this->orderTransactionService(),
            $this->stateMachine(),
            $this->stateHandler(),
        );

        $user = new UserEntity();
        $user->setId(self::USER);
        $user->setUniqueIdentifier(self::USER);
        $user->setUsername((string) $this->userName);

        return new RefundController(
            $this->orderTransactionService(),
            $facade,
            $this->repository('user', new UserCollection($this->userName === null ? [] : [$user])),
        );
    }

    /** A state machine that offers both ways to "refunded" from wherever the order transaction is. */
    private function stateMachine(): StateMachineRegistry
    {
        $refund = new StateMachineTransitionEntity();
        $refund->setActionName('refund');
        $refundPartially = new StateMachineTransitionEntity();
        $refundPartially->setActionName('refund_partially');

        $stateMachine = $this->createStub(StateMachineRegistry::class);
        $stateMachine->method('getAvailableTransitions')->willReturn([$refund, $refundPartially]);

        return $stateMachine;
    }

    private function stateHandler(): OrderTransactionStateHandler
    {
        $stateHandler = $this->createStub(OrderTransactionStateHandler::class);
        $stateHandler->method('refund')->willReturnCallback(function (): void {
            $this->stateChanges[] = 'refund';
        });
        $stateHandler->method('refundPartially')->willReturnCallback(function (): void {
            $this->stateChanges[] = 'refund_partially';
        });

        return $stateHandler;
    }

    /**
     * The real service; of its dependencies only the order transaction
     * repository is asked by these routes.
     */
    private function orderTransactionService(): OrderTransactionService
    {
        $httpFactory = new HttpFactory();
        $prices = new PriceService($this->node, $httpFactory, $this->logger);
        $config = new FakeConfigProvider();
        $cache = new InMemoryCache($this->clock);
        $stellarPayments = new InMemoryStellarPaymentRepository();

        return new OrderTransactionService(
            $this->createStub(EntityRepository::class),
            $this->repository('order_transaction', new OrderTransactionCollection(array_filter([$this->orderTransaction]))),
            $this->createStub(EntityRepository::class),
            new PaymentIntentService($prices, new DestinationTagService($this->xrplPayments), $config),
            new SyncService(new XrplClient($this->node, $httpFactory, $httpFactory), $this->xrplPayments, $this->logger),
            new StellarPaymentIntentService($prices, new MemoIdService($stellarPayments), $config),
            new StellarSyncService(new HorizonClient($this->node, $httpFactory), $stellarPayments, $this->logger),
            new SyncThrottle($cache, $this->logger),
            $this->logger,
            new PaymentIntentService($prices, new DestinationTagService($this->xahauPayments), $config, null, 'XAHAU'),
            new SyncService(new XrplClient($this->node, $httpFactory, $httpFactory, 'XAHAU'), $this->xahauPayments, $this->logger, null, 'XAHAU'),
            new SyncThrottle($cache, $this->logger, chain: 'XAHAU')
        );
    }

    /**
     * A repository that finds what it was given, whatever it is asked for.
     *
     * @param EntityCollection<covariant \Shopware\Core\Framework\DataAbstractionLayer\Entity> $found
     */
    private function repository(string $entity, EntityCollection $found): EntityRepository
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('search')->willReturn(new EntitySearchResult(
            $entity,
            $found->count(),
            $found,
            null,
            new Criteria(),
            Context::createDefaultContext()
        ));

        return $repository;
    }

    private function orderTransaction(?PaymentIntent $intent, float $amount): OrderTransactionEntity
    {
        $order = new OrderEntity();
        $order->setId('0190c1d8a0e24c2b9c1e1a7b1d2e3f50');
        $order->setOrderNumber('10042');

        $orderTransaction = new OrderTransactionEntity();
        $orderTransaction->setId(self::ORDER_TRANSACTION);
        $orderTransaction->setUniqueIdentifier(self::ORDER_TRANSACTION);
        $orderTransaction->setOrder($order);
        $orderTransaction->setAmount(new CalculatedPrice($amount, $amount, new CalculatedTaxCollection(), new TaxRuleCollection()));

        if ($intent !== null) {
            $orderTransaction->setCustomFields([OrderTransactionService::CUSTOM_FIELDS_KEY => $intent->toArray()]);
        }

        return $orderTransaction;
    }

    /** 100.00 EUR quoted as 40 XRP. */
    private static function xrpQuote(): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xrp-payment', chain: 'XRPL', network: 'testnet', baseAsset: 'XRP', quoteCurrency: 'EUR',
            pairing: 'XRP/EUR', exchangeRate: 2.5, amountRequested: 40.0,
            destinationAccount: self::MERCHANT, destinationTag: self::TAG,
        );
    }

    /** The same order on Xahau: 100.00 EUR quoted as 40 XAH, to the same address. */
    private static function xahQuote(): PaymentIntent
    {
        return PaymentIntent::quote(
            type: 'xahau-xah-payment', chain: 'XAHAU', network: 'testnet', baseAsset: 'XAH', quoteCurrency: 'EUR',
            pairing: 'XAH/EUR', exchangeRate: 2.5, amountRequested: 40.0,
            destinationAccount: self::MERCHANT, destinationTag: self::TAG,
        );
    }

    /** A transaction hash for a name: 64 upper-case hex digits. */
    private static function hash(string $name): string
    {
        return strtoupper(hash('sha256', $name));
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array{code: string, blocks: bool}> $notices
     * @return list<string> the codes of those that block
     */
    private static function blocking(array $notices): array
    {
        return array_column(array_filter($notices, static fn (array $notice): bool => $notice['blocks']), 'code');
    }

    /**
     * @return list<array<string, mixed>> the notifications written so far
     */
    private function told(): array
    {
        return $this->notifications;
    }

    private function logged(string $level, string $message): bool
    {
        foreach ($this->logger->records() as $record) {
            if ($record['level'] === $level && $record['message'] === $message) {
                return true;
            }
        }

        return false;
    }
}
