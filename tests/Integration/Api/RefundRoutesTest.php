<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Integration\Api;

use Doctrine\DBAL\Connection;
use Hardcastle\LedgerDirect\Api\ReceivedPaymentsController;
use Hardcastle\LedgerDirect\Api\RefundController;
use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundDestination;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Testing\InMemoryXrplTransactionRepository;
use Hardcastle\LedgerDirect\Core\Xrpl\LedgerAmount;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundReconciler;
use Hardcastle\LedgerDirect\Core\Xrpl\RefundService;
use Hardcastle\LedgerDirect\Core\Xrpl\XrplTransaction;
use Hardcastle\LedgerDirect\Installer\PaymentMethodInstaller;
use Hardcastle\LedgerDirect\Port\DbalRefundRepository;
use Hardcastle\LedgerDirect\Port\DbalXrplTransactionRepository;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use Hardcastle\LedgerDirect\Service\RefundNotifier;
use Hardcastle\LedgerDirect\Tests\Mock\Http\RefundNodeStub;
use Hardcastle\LedgerDirect\Tests\Mock\RefundStack;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\Checkout\Cart\Price\Struct\CalculatedPrice;
use Shopware\Core\Checkout\Cart\Tax\Struct\CalculatedTaxCollection;
use Shopware\Core\Checkout\Cart\Tax\Struct\TaxRuleCollection;
use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionStates;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\IntegrationTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\StateMachine\Loader\InitialStateIdLoader;
use Shopware\Core\Test\Integration\Traits\OrderFixture;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The refund routes in the booted shop: what the router and Shopware's own
 * checks make of them, what a real request body arrives as, and what a
 * refund leaves in the shop's database.
 *
 * Three things a unit test cannot say:
 *
 * - whether Shopware lets a user through who may only read orders, and
 *   keeps one out who may not change them;
 * - whether a JSON number in a request body still is a number when the
 *   route sees it (the routes refuse numbers where text was typed, and that
 *   only works if nothing in front of them has made text of them);
 * - whether the facade the shop builds reads and writes each chain's own
 *   table.
 *
 * No node is asked over the network: the requests sent over HTTP stop before
 * the core asks one, and where a refund is created the core's services run
 * over the shop's tables with a node of the test.
 */
class RefundRoutesTest extends TestCase
{
    use IntegrationTestBehaviour;
    use AdminApiTestBehaviour;
    use OrderFixture;

    private const MERCHANT = 'rHKho3gASqL4SQYjnrrKdAoq2a3vyyLLKL';

    private const CUSTOMER = 'rD8GY2xd9q8aRtfYqBWdngj2TsF2wL5Jnk';

    #[TestWith(['api.action.ledger-direct.refund.preview', '/api/_action/ledger-direct/refund/preview', 'POST', 'order:update'])]
    #[TestWith(['api.action.ledger-direct.refund.create', '/api/_action/ledger-direct/refund', 'POST', 'order:update'])]
    #[TestWith(['api.action.ledger-direct.refund.status', '/api/_action/ledger-direct/refund/{refundId}', 'GET', 'order:read'])]
    #[TestWith(['api.action.ledger-direct.refund.cancel', '/api/_action/ledger-direct/refund/{refundId}/cancel', 'POST', 'order:update'])]
    #[TestWith(['api.action.ledger-direct.refund.attach', '/api/_action/ledger-direct/refund/{refundId}/attach', 'POST', 'order:update'])]
    public function testTheShopKnowsTheRoutesAndTheirPrivileges(string $name, string $path, string $method, string $privilege): void
    {
        $route = $this->getContainer()->get('router')->getRouteCollection()->get($name);

        $this->assertNotNull($route, 'the route is not registered');
        $this->assertSame($path, $route->getPath());
        $this->assertSame([$method], $route->getMethods());
        $this->assertSame([$privilege], $route->getDefault('_acl'));
        $this->assertSame(['api'], $route->getDefault('_routeScope'));
    }

    /**
     * The same `r…` address is valid on the XRP Ledger and on Xahau. A
     * facade that asked Xahau's service about an XRP Ledger payment would
     * look for the money on the wrong ledger and count against the wrong
     * table.
     */
    public function testTheShopsFacadeHasEachChainsOwnServices(): void
    {
        $container = $this->getContainer();
        $facade = self::property($container->get(RefundController::class), 'refunds');

        $this->assertInstanceOf(RefundFacade::class, $facade);
        $this->assertSame($facade, self::property($container->get(ReceivedPaymentsController::class), 'refunds'), 'one facade for both controllers');

        $this->assertSame($container->get(RefundService::class), self::property($facade, 'xrplRefunds'));
        $this->assertSame($container->get(RefundReconciler::class), self::property($facade, 'xrplReconciler'));
        $this->assertSame($container->get('ledger_direct.xrpl.refund_throttle'), self::property($facade, 'xrplThrottle'));
        $this->assertSame($container->get('ledger_direct.xahau.refunds'), self::property($facade, 'xahauRefunds'));
        $this->assertSame($container->get('ledger_direct.xahau.refund_reconciler'), self::property($facade, 'xahauReconciler'));
        $this->assertSame($container->get('ledger_direct.xahau.refund_throttle'), self::property($facade, 'xahauThrottle'));

        $notifier = self::property($facade, 'notifier');
        $this->assertInstanceOf(RefundNotifier::class, $notifier);
        $this->assertNotNull(self::property($notifier, 'notifications'), 'this shop has the administration and its notifications');
    }

    /**
     * Over HTTP, through Shopware's request handling: the amount is sent as
     * a JSON number and is refused as one. If the body arrived as text, the
     * route could not tell a typed "10" from a number a parser had read.
     */
    public function testAJsonNumberArrivesAsANumberAndIsRefused(): void
    {
        $body = [
            'orderTransactionId' => Uuid::randomHex(),
            'sourceHash' => str_repeat('A', 64),
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
        ];

        foreach (['/api/_action/ledger-direct/refund/preview', '/api/_action/ledger-direct/refund'] as $path) {
            $number = $this->post($path, $body + ['amount' => 10]);
            $this->assertSame(400, $number['status'], $path);
            $this->assertSame(['error' => 'invalid_request', 'field' => 'amount'], $number['body'], $path);

            $tag = $this->post($path, $body + ['amount' => '10', 'destination' => self::CUSTOMER, 'destinationTag' => 12345, 'destinationTagRepeat' => '12345']);
            $this->assertSame(['error' => 'invalid_request', 'field' => 'destinationTag'], $tag['body'], $path);

            $flag = $this->post($path, $body + ['amount' => '10', 'ownWalletConfirmed' => 'true']);
            $this->assertSame(['error' => 'invalid_request', 'field' => 'ownWalletConfirmed'], $flag['body'], $path);

            // As text it passes the body's check and stops at the order transaction nobody has.
            $text = $this->post($path, $body + ['amount' => '10', 'ownWalletConfirmed' => true]);
            $this->assertSame(404, $text['status'], $path);
            $this->assertSame(['error' => 'order_transaction_not_found'], $text['body'], $path);
        }
    }

    public function testAnOrderTransactionOfAnotherPaymentMethodHasNoRefunds(): void
    {
        [, $orderTransactionId] = $this->givenOrder(null);

        $answer = $this->post('/api/_action/ledger-direct/refund/preview', [
            'orderTransactionId' => $orderTransactionId,
            'sourceHash' => str_repeat('A', 64),
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
            'amount' => '10',
        ]);

        $this->assertSame(422, $answer['status']);
        $this->assertSame(['error' => 'no_payment_record'], $answer['body']);
    }

    public function testAnUnknownRefundIs404OverHttp(): void
    {
        $id = Uuid::randomHex();

        $this->getBrowser()->request('GET', '/api/_action/ledger-direct/refund/' . $id);
        $this->assertSame(404, $this->getBrowser()->getResponse()->getStatusCode());
        $this->assertSame(['error' => 'refund_not_found'], json_decode((string) $this->getBrowser()->getResponse()->getContent(), true));

        foreach (['cancel', 'attach'] as $action) {
            $answer = $this->post('/api/_action/ledger-direct/refund/' . $id . '/' . $action, ['hash' => str_repeat('A', 64)]);
            $this->assertSame(404, $answer['status'], $action);
            $this->assertSame(['error' => 'refund_not_found'], $answer['body'], $action);
        }
    }

    /**
     * Shopware's own check, in front of the routes: who may only read orders
     * can read a refund and can neither create nor change one.
     */
    public function testAUserWhoMayOnlyReadOrdersCanReadARefundAndChangeNone(): void
    {
        $id = Uuid::randomHex();
        $browser = $this->getBrowser(true, [], ['order:read']);

        $browser->request('GET', '/api/_action/ledger-direct/refund/' . $id);
        $this->assertSame(404, $browser->getResponse()->getStatusCode(), 'let through to the route, which has no such refund');

        foreach (['refund/preview', 'refund', 'refund/' . $id . '/cancel', 'refund/' . $id . '/attach'] as $path) {
            $browser->request('POST', '/api/_action/ledger-direct/' . $path, [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
            $this->assertSame(403, $browser->getResponse()->getStatusCode(), $path);
        }

        $this->resetBrowser();
    }

    /**
     * An integration's key may do what its role allows, and still names no
     * person: no refund is previewed or created with it.
     */
    public function testAnIntegrationIsNoUserAndCreatesNoRefund(): void
    {
        $browser = $this->getBrowserAuthenticatedWithIntegration();

        foreach (['refund/preview', 'refund'] as $path) {
            $browser->request('POST', '/api/_action/ledger-direct/' . $path, [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
                'orderTransactionId' => Uuid::randomHex(),
                'sourceHash' => str_repeat('A', 64),
                'purpose' => Refund::PURPOSE_ORDER_REFUND,
                'amount' => '10',
                'ownWalletConfirmed' => true,
            ]));

            $this->assertSame(403, $browser->getResponse()->getStatusCode(), $path);
            $this->assertSame(['error' => 'user_required'], json_decode((string) $browser->getResponse()->getContent(), true), $path);
        }

        $this->resetBrowser();
    }

    /**
     * A refund in the shop's database, created by a user who may read and
     * change orders and nothing else: it names that user by their login
     * name (which the user needs no privilege to read users for), is filed
     * under the order transaction, lies in the XRP Ledger's table alone,
     * and is what the list of received payments, built by the shop's own
     * container, shows for the payment. A finding on it reaches the shop's
     * notifications.
     */
    public function testARefundIsStoredForTheOrderTransactionAndNamesTheUserWhoCreatedIt(): void
    {
        $tag = random_int(1_000_000, 2_000_000_000);
        $paid = strtoupper(hash('sha256', 'paid-' . $tag));
        [$orderId, $orderTransactionId, $orderNumber] = $this->givenOrder($tag);
        [$userId, $userName] = $this->givenUser();

        $node = (new RefundNodeStub())->account(self::CUSTOMER)->account(self::MERCHANT);
        $node->payment($paid, self::CUSTOMER, self::MERCHANT, '40000000', 4000, destinationTag: $tag);
        $this->getContainer()->get(DbalXrplTransactionRepository::class)->saveTransactions([new XrplTransaction(
            network: 'testnet', ledgerIndex: '4000', hash: $paid, ctid: 'C0000FA0' . str_pad(strtoupper(dechex($tag % 65536)), 4, '0', \STR_PAD_LEFT) . '0001',
            account: self::CUSTOMER, destination: self::MERCHANT, destinationTag: $tag, date: 848500511,
            meta: ['TransactionResult' => 'tesSUCCESS', 'delivered_amount' => '40000000'],
            tx: ['TransactionType' => 'Payment', 'Account' => self::CUSTOMER, 'Destination' => self::MERCHANT, 'DestinationTag' => $tag, 'hash' => $paid],
        )]);

        $clerk = new AdminApiSource($userId);
        $clerk->setIsAdmin(false);
        $clerk->setPermissions(['order:read', 'order:update']);
        $context = new Context($clerk);
        $this->assertFalse($context->isAllowed('user:read'), 'the user of this test may read no users');

        $controller = $this->controllerOver($node);
        $response = $controller->create(new Request([], [
            'orderTransactionId' => $orderTransactionId,
            'sourceHash' => $paid,
            'purpose' => Refund::PURPOSE_ORDER_REFUND,
            'amount' => '10',
            'ownWalletConfirmed' => true,
        ]), $context);
        $refund = self::json($response)['refund'] ?? null;

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame($userName, $refund['created_by']);
        $this->assertSame($orderTransactionId, $refund['platform_reference']);

        $connection = $this->getContainer()->get(Connection::class);
        $rows = $connection->fetchAllAssociative('SELECT * FROM `ledger_direct_xrpl_refund` WHERE `platform_reference` = :reference', ['reference' => $orderTransactionId]);
        $this->assertCount(1, $rows);
        $this->assertSame($refund['id'], $rows[0]['id']);
        $this->assertSame(Refund::STATUS_AWAITING_EXECUTION, $rows[0]['status']);
        $this->assertSame($userName, $rows[0]['created_by']);
        $this->assertSame(self::MERCHANT, $rows[0]['paying_account']);
        $this->assertNull($rows[0]['destination_tag']);
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM `ledger_direct_xahau_refund` WHERE `platform_reference` = :reference', ['reference' => $orderTransactionId]));

        // The table compares ids without regard to case; the route does not.
        $shouted = $controller->status(strtoupper($refund['id']));
        $this->assertSame(404, $shouted->getStatusCode());
        $this->assertSame(['error' => 'refund_not_found'], self::json($shouted));

        // The shop's own controller and facade, as the container builds them: the same table.
        $list = self::json($this->getContainer()->get(ReceivedPaymentsController::class)->payments($orderId, $context));
        $listed = $list['transactions'][0]['payments'][0];
        $this->assertSame($paid, $listed['hash']);
        $this->assertSame('10', $listed['refunds']['pending']);
        $this->assertSame('30', $listed['refunds']['refundable']);
        $this->assertSame([$refund['id']], array_column(array_column($listed['refunds']['requests'], 'refund'), 'id'));

        // The merchant pays 9 instead of 10: a finding, told to who may read orders.
        $node->validatedLedger += 10;
        $short = strtoupper(hash('sha256', 'short-' . $tag));
        $node->payment($short, self::MERCHANT, self::CUSTOMER, '9000000', $node->validatedLedger - 5, invoiceId: $refund['reference']);

        $status = self::json($controller->status($refund['id']));
        $this->assertSame([RefundFinding::AMOUNT_MISMATCH], array_column($status['refund']['findings'], 'code'));

        $notifications = $connection->fetchAllAssociative('SELECT * FROM `notification` WHERE `message` LIKE :hash', ['hash' => '%' . $short . '%']);
        $this->assertCount(1, $notifications);
        $this->assertStringContainsString('order ' . $orderNumber, $notifications[0]['message']);
        $this->assertSame(['order:read'], json_decode((string) $notifications[0]['required_privileges'], true));
        $this->assertSame(0, (int) $notifications[0]['admin_only']);
    }

    /**
     * Shopware removes what looks like a tag from a notification's message
     * when it stores it. A login name with `<` in it must not take the
     * destination out of the message that makes the destination known.
     */
    public function testALoginNameThatLooksLikeATagDoesNotHideTheDestination(): void
    {
        $container = $this->getContainer();
        $destination = 'rB2CxqjRjUkbebPZ6MgnXEaoSUFrmfsC9';
        $name = 'clerk<a' . random_int(100000, 999999);

        (new RefundNotifier($container->get('notification.repository'), $container->get('order_transaction.repository'), new NullLogger()))
            ->destinationEntered(Refund::request(
                id: Uuid::randomHex(), chain: 'XRPL', network: 'testnet', purpose: Refund::PURPOSE_ORDER_REFUND,
                platformReference: Uuid::randomHex(), sourceHash: str_repeat('A', 64), serial: 1,
                payingAccount: self::MERCHANT,
                destination: new RefundDestination($destination, 4711, RefundDestination::ORIGIN_STATED),
                amount: LedgerAmount::native('10'), reference: str_repeat('D', 64), createdAt: 1_800_000_000, createdLedger: 2000, createdBy: $name,
            ));

        $messages = $container->get(Connection::class)->fetchFirstColumn(
            'SELECT `message` FROM `notification` WHERE `message` LIKE :name',
            ['name' => 'LedgerDirect: ' . htmlspecialchars($name) . '%']
        );

        $this->assertCount(1, $messages);
        $this->assertStringContainsString($destination . ', destination tag 4711', $messages[0]);
    }

    /**
     * The refund routes over the shop's tables and repositories, with the
     * test's node in place of the network.
     */
    private function controllerOver(RefundNodeStub $node): RefundController
    {
        $container = $this->getContainer();
        $logger = new NullLogger();

        return new RefundController(
            $container->get(OrderTransactionService::class),
            RefundStack::facade(
                $node,
                $container->get(DbalXrplTransactionRepository::class),
                new InMemoryXrplTransactionRepository(),
                $container->get(DbalRefundRepository::class),
                $container->get('ledger_direct.xahau.refund_repository'),
                new RefundNotifier($container->get('notification.repository'), $container->get('order_transaction.repository'), $logger),
                $logger
            ),
            $container->get('user.repository')
        );
    }

    /** A payment method no plugin brought: the shop's own, never one of LedgerDirect's. */
    private function aPaymentMethodThatIsNotOurs(): string
    {
        $id = $this->getContainer()->get(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(`id`)) FROM `payment_method` WHERE `plugin_id` IS NULL ORDER BY `active` DESC, `id` ASC LIMIT 1'
        );
        $this->assertIsString($id, 'the shop has a payment method of its own');
        $this->assertNotContains($id, PaymentMethodInstaller::paymentMethodIds());

        return $id;
    }

    /**
     * An order with one transaction: quoted as 40 XRP for 100.00 EUR on the
     * given tag, or, without a tag, of a payment method that is not ours.
     *
     * @return array{0: string, 1: string, 2: string} the ids of the order and its transaction, and the order number
     */
    private function givenOrder(?int $tag): array
    {
        $orderId = Uuid::randomHex();
        $orderTransactionId = Uuid::randomHex();
        $context = Context::createDefaultContext();

        $data = $this->getOrderData($orderId, $context);
        // The fixture numbers an order with 32 hex digits. A shop's numbers are short, and a notification cuts a long one.
        $data[0]['orderNumber'] = 'T' . substr($orderId, 0, 12);
        $transaction = [
            'id' => $orderTransactionId,
            'paymentMethodId' => $tag === null ? $this->aPaymentMethodThatIsNotOurs() : PaymentMethodInstaller::XRP_PAYMENT_ID,
            'stateId' => $this->getContainer()->get(InitialStateIdLoader::class)->get(OrderTransactionStates::STATE_MACHINE),
            'amount' => new CalculatedPrice(100, 100, new CalculatedTaxCollection(), new TaxRuleCollection()),
        ];

        if ($tag !== null) {
            $transaction['customFields'] = [OrderTransactionService::CUSTOM_FIELDS_KEY => PaymentIntent::quote(
                type: 'xrp-payment', chain: 'XRPL', network: 'testnet', baseAsset: 'XRP', quoteCurrency: 'EUR',
                pairing: 'XRP/EUR', exchangeRate: 2.5, amountRequested: 40.0,
                destinationAccount: self::MERCHANT, destinationTag: $tag,
            )->toArray()];
        }

        $data[0]['transactions'] = [$transaction];
        $this->getContainer()->get('order.repository')->create($data, $context);

        return [$orderId, $orderTransactionId, (string) $data[0]['orderNumber']];
    }

    /**
     * @return array{0: string, 1: string} the id and the login name of a user of the administration
     */
    private function givenUser(): array
    {
        $id = Uuid::randomHex();
        $name = 'refund.clerk.' . substr($id, 0, 8);

        $this->getContainer()->get('user.repository')->create([[
            'id' => $id,
            'username' => $name,
            'firstName' => 'Refund',
            'lastName' => 'Clerk',
            'email' => $name . '@example.com',
            'password' => Uuid::randomHex(),
            'localeId' => $this->getLocaleIdOfSystemLanguage(),
        ]], Context::createDefaultContext());

        return [$id, $name];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, body: mixed}
     */
    private function post(string $path, array $body): array
    {
        $browser = $this->getBrowser();
        $browser->request('POST', $path, [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($body));

        return [
            'status' => $browser->getResponse()->getStatusCode(),
            'body' => json_decode((string) $browser->getResponse()->getContent(), true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private static function property(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }
}
