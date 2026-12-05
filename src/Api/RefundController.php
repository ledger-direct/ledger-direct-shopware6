<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Api;

use Hardcastle\LedgerDirect\Core\Payment\PaymentIntent;
use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use Hardcastle\LedgerDirect\Core\Refund\RefundRefusedException;
use Hardcastle\LedgerDirect\Core\Refund\RefundRequest;
use Hardcastle\LedgerDirect\Service\OrderTransactionService;
use Hardcastle\LedgerDirect\Service\RefundFacade;
use InvalidArgumentException;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\User\UserEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use UnexpectedValueException;

/**
 * Refunds for the administration: preview and create one for a payment an
 * order received, read it, cancel it, name the transaction that paid it.
 *
 * **No route here sends money, and none calls a refund paid.** A created
 * refund is a payment request; the merchant signs it in their own wallet,
 * and the refund is executed when the core finds that payment on the ledger.
 *
 * The rules are the core's (INVARIANTS.md, "Refund"): the routes carry what
 * was typed to it unchanged and carry its answer back. Three things they see
 * to themselves:
 *
 * - **What was typed stays text.** An amount, a tag and its repetition are
 *   accepted as JSON strings only. A number would already have been read by
 *   a JSON parser, and a tag or an amount that a parser rounded is not the
 *   one the user typed. Nothing is cast.
 * - **What the shop knows is not asked of the caller:** the payment record,
 *   the order transaction, the order's value and the user come from the shop.
 * - **A refund names who created it.** A caller without a user of the
 *   administration behind it (an integration's key) is refused: the person
 *   who entered a destination or vouched for one has to be on the record.
 *
 * Reading asks for `order:read`, everything that creates or changes a refund
 * for `order:update`.
 *
 * Answers: 400 `invalid_request` with the `field` for a body that is not as
 * described, 403 `user_required`, 404 `order_transaction_not_found` or
 * `refund_not_found`, 422 `no_payment_record`, `unreadable_payment_record`
 * or `refunds_not_supported` for an order transaction that cannot have a
 * refund, and 422 `refund_refused` with the core's `notices` when the core
 * says no.
 */
#[Route(defaults: ['_routeScope' => ['api']])]
class RefundController extends AbstractController
{
    public function __construct(
        private readonly OrderTransactionService $orderTransactionService,
        private readonly RefundFacade $refunds,
        private readonly EntityRepository $userRepository,
    ) {
    }

    /**
     * What the request would do, as of now: whether the refund would be
     * created, what stands in its way, what the merchant should know, and
     * the amount and destination it would have. Asks the ledger about the
     * payment and the destination. Stores nothing.
     *
     * Always 200 for a request that could be read, also when the refund
     * would be refused: that is what a preview is asked for.
     */
    #[Route(
        path: '/api/_action/ledger-direct/refund/preview',
        name: 'api.action.ledger-direct.refund.preview',
        defaults: ['_acl' => ['order:update']],
        methods: ['POST']
    )]
    public function preview(Request $request, Context $context): JsonResponse
    {
        $refundRequest = $this->refundRequest($request, $context);

        if ($refundRequest instanceof JsonResponse) {
            return $refundRequest;
        }

        return new JsonResponse(['preview' => $this->refunds->preview($refundRequest)->toArray()]);
    }

    /**
     * Creates the refund, awaiting execution, from the same body a preview
     * takes. The core runs every check again; what the preview said a moment
     * ago decides nothing.
     */
    #[Route(
        path: '/api/_action/ledger-direct/refund',
        name: 'api.action.ledger-direct.refund.create',
        defaults: ['_acl' => ['order:update']],
        methods: ['POST']
    )]
    public function create(Request $request, Context $context): JsonResponse
    {
        $refundRequest = $this->refundRequest($request, $context);

        if ($refundRequest instanceof JsonResponse) {
            return $refundRequest;
        }

        try {
            $refund = $this->refunds->create($refundRequest);
        } catch (RefundRefusedException $refused) {
            return self::refused($refused);
        }

        return new JsonResponse($this->present($refund), Response::HTTP_CREATED);
    }

    /**
     * The refund as it is after a look at the ledger for its payment,
     * throttled per paying account. `sync` says what that look was:
     * `synced`, `throttled` (the account was read within the last seconds)
     * or `failed` (the ledger could not be read to its end, so the refund
     * may have been paid without the answer saying so).
     *
     * Reading decides nothing, so `order:read` is enough.
     */
    #[Route(
        path: '/api/_action/ledger-direct/refund/{refundId}',
        name: 'api.action.ledger-direct.refund.status',
        defaults: ['_acl' => ['order:read']],
        methods: ['GET']
    )]
    public function status(string $refundId): JsonResponse
    {
        $refund = $this->find($refundId);

        if ($refund === null) {
            return self::notFound();
        }

        [$refund, $sync] = $this->refunds->look($refund);

        return new JsonResponse($this->present($refund) + ['sync' => $sync]);
    }

    /**
     * Withdraws a refund that awaits execution. The core reads the ledger
     * first, and `outcome` says what became of the request:
     *
     * - `cancelled`: withdrawn, or it was cancelled before;
     * - `executed`: its payment is on the ledger, it was not withdrawn;
     * - `not_verified`: the ledger could not be read to its end. The refund
     *   still awaits execution: withdrawing it would free its amount for a
     *   second refund while nobody knows whether the first was paid;
     * - `conflict`: it changed while it was being withdrawn; ask again.
     *
     * 200 in each case: the answer is what the refund is now.
     */
    #[Route(
        path: '/api/_action/ledger-direct/refund/{refundId}/cancel',
        name: 'api.action.ledger-direct.refund.cancel',
        defaults: ['_acl' => ['order:update']],
        methods: ['POST']
    )]
    public function cancel(string $refundId): JsonResponse
    {
        $refund = $this->find($refundId);

        if ($refund === null) {
            return self::notFound();
        }

        $cancellation = $this->refunds->cancel($refund);
        // Read again: a refund found executed instead was booked after the core made its answer.
        $now = $cancellation->refund === null ? null : ($this->find($refundId) ?? $cancellation->refund);

        if ($now === null) {
            return self::notFound();
        }

        $outcome = match (true) {
            $now->isCancelled() => 'cancelled',
            $now->isExecuted() => 'executed',
            $cancellation->couldNotVerify() => 'not_verified',
            default => 'conflict',
        };

        return new JsonResponse($this->present($now) + ['outcome' => $outcome]);
    }

    /**
     * The merchant names the transaction that paid the refund: one the core
     * did not recognise by itself. Body: `hash`, as text. The core checks
     * the transaction on the ledger and refuses what is not a payment to the
     * refund's destination, with its tag, in its asset.
     */
    #[Route(
        path: '/api/_action/ledger-direct/refund/{refundId}/attach',
        name: 'api.action.ledger-direct.refund.attach',
        defaults: ['_acl' => ['order:update']],
        methods: ['POST']
    )]
    public function attach(string $refundId, Request $request): JsonResponse
    {
        $refund = $this->find($refundId);

        if ($refund === null) {
            return self::notFound();
        }

        try {
            $hash = self::text($request->request->all(), 'hash', required: true);
        } catch (UnexpectedValueException $invalid) {
            return self::invalid($invalid->getMessage());
        }

        try {
            return new JsonResponse($this->present($this->refunds->attach($refund, (string) $hash)));
        } catch (RefundRefusedException $refused) {
            return self::refused($refused);
        }
    }

    /**
     * The core's request for the body, or the answer that says why there is
     * none.
     */
    private function refundRequest(Request $request, Context $context): RefundRequest|JsonResponse
    {
        $body = $request->request->all();

        try {
            $orderTransactionId = (string) self::text($body, 'orderTransactionId', required: true);
            $typed = [
                'sourceHash' => (string) self::text($body, 'sourceHash', required: true),
                'purpose' => (string) self::text($body, 'purpose', required: true),
                'amount' => self::text($body, 'amount'),
                'fiatAmount' => self::text($body, 'fiatAmount'),
                'everything' => self::flag($body, 'everything'),
                'destination' => self::text($body, 'destination'),
                'destinationTag' => self::text($body, 'destinationTag'),
                'destinationTagRepeat' => self::text($body, 'destinationTagRepeat'),
                'ownWalletConfirmed' => self::flag($body, 'ownWalletConfirmed'),
                'reason' => self::text($body, 'reason'),
            ];
        } catch (UnexpectedValueException $invalid) {
            return self::invalid($invalid->getMessage());
        }

        if (!Uuid::isValid($orderTransactionId)) {
            return self::invalid('orderTransactionId');
        }

        if (!in_array($typed['purpose'], Refund::PURPOSES, true)) {
            return self::invalid('purpose');
        }

        $createdBy = $this->userName($context);

        if ($createdBy === null) {
            return new JsonResponse(['error' => 'user_required'], Response::HTTP_FORBIDDEN);
        }

        $orderTransaction = $this->orderTransactionService->getOrderTransactionById($orderTransactionId, $context);

        if ($orderTransaction === null) {
            return new JsonResponse(['error' => 'order_transaction_not_found'], Response::HTTP_NOT_FOUND);
        }

        try {
            $intent = $this->orderTransactionService->readPaymentIntent($orderTransaction);
        } catch (InvalidArgumentException) {
            return new JsonResponse(['error' => 'unreadable_payment_record'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!$intent instanceof PaymentIntent) {
            return new JsonResponse(['error' => 'no_payment_record'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!RefundFacade::hasRefunds($intent->chain)) {
            return new JsonResponse(['error' => 'refunds_not_supported'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->refunds->request($orderTransaction, $intent, $createdBy, $typed);
    }

    /**
     * A refund id is 32 lower-case hex digits, and only that is looked up.
     * The tables compare text without regard to case, so the same id in
     * upper case would find the refund too, and one refund would be
     * reachable under more than one id.
     */
    private function find(string $refundId): ?Refund
    {
        return preg_match('/^[0-9a-f]{32}$/', $refundId) === 1 ? $this->refunds->find($refundId) : null;
    }

    /**
     * The login name of the user of the administration who asks, as the
     * record will name them: readable years later, also when the user has
     * been deleted. Null for a caller that is no user.
     */
    private function userName(Context $context): ?string
    {
        $source = $context->getSource();
        $userId = $source instanceof AdminApiSource ? $source->getUserId() : null;

        if ($userId === null) {
            return null;
        }

        $user = $this->userRepository->search(new Criteria([$userId]), $context)->getEntities()->first();

        $name = $user instanceof UserEntity ? trim($user->getUsername()) : '';

        return $name === '' ? null : mb_strcut($name, 0, Refund::MAX_CREATED_BY_LENGTH);
    }

    /**
     * @return array{refund: array<string, mixed>, paymentUri: ?string}
     */
    private function present(Refund $refund): array
    {
        return [
            // The core's status payload of a refund, the same in every plugin.
            'refund' => $refund->toArray(),
            // What the merchant's wallet opens and a QR code encodes; null once the refund is closed.
            'paymentUri' => $this->refunds->paymentUri($refund),
        ];
    }

    /**
     * A text field as it was sent. Null for one that is absent, null or
     * empty; anything that is not a JSON string is refused, not converted.
     *
     * @param array<string, mixed> $body
     * @throws UnexpectedValueException with the field's name
     */
    private static function text(array $body, string $field, bool $required = false): ?string
    {
        $value = $body[$field] ?? null;

        if ($value !== null && !is_string($value)) {
            throw new UnexpectedValueException($field);
        }

        if ($value === null || trim($value) === '') {
            return $required ? throw new UnexpectedValueException($field) : null;
        }

        return $value;
    }

    /**
     * A yes or no. Absent is no, and so is null, which is "not given" in
     * every field of the body; anything else but a JSON boolean is refused:
     * a confirmation is not read out of a text or a number.
     *
     * @param array<string, mixed> $body
     * @throws UnexpectedValueException with the field's name
     */
    private static function flag(array $body, string $field): bool
    {
        $value = $body[$field] ?? false;

        return is_bool($value) ? $value : throw new UnexpectedValueException($field);
    }

    private static function invalid(string $field): JsonResponse
    {
        return new JsonResponse(['error' => 'invalid_request', 'field' => $field], Response::HTTP_BAD_REQUEST);
    }

    private static function notFound(): JsonResponse
    {
        return new JsonResponse(['error' => 'refund_not_found'], Response::HTTP_NOT_FOUND);
    }

    private static function refused(RefundRefusedException $refused): JsonResponse
    {
        return new JsonResponse([
            'error' => 'refund_refused',
            'notices' => array_map(static fn (RefundNotice $notice): array => $notice->toArray(), $refused->notices),
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
