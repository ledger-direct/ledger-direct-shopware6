<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Exception;

use Shopware\Core\Framework\HttpException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The order is not asked to be paid right now: a refund of its money is
 * open or has been paid out, and the amount a quote would name still counts
 * what goes back. A front end shows a notice instead of payment
 * instructions and does not poll; `state` says whether the refund is still
 * being processed (`open`) or was paid out (`executed`).
 *
 * 409, not 410: if the merchant withdraws the refund, the order can be paid
 * again.
 */
class RefundInProgressException extends HttpException
{
    public const ERROR_CODE = 'LEDGER_DIRECT__REFUND_IN_PROGRESS';

    public function __construct(string $state)
    {
        parent::__construct(
            Response::HTTP_CONFLICT,
            self::ERROR_CODE,
            'A refund is on this order ({{ state }}). Please do not pay again.',
            ['state' => $state]
        );
    }
}
