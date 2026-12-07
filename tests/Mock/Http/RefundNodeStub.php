<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Mock\Http;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * An XRPL or Xahau node for the refund tests, which ask more of a node than
 * a payment sync does: the validated ledger (`server_state`), an account's
 * flags and trust lines, one transaction by its hash, and what an account
 * sent (`account_tx`).
 *
 * It holds a small ledger a test fills: accounts, transactions by hash, the
 * transactions an account sent, and the newest validated ledger. Every call
 * is remembered with the URL it went to, so a test can say which chain's
 * node was asked. LedgerNodeStub answers `account_tx` only.
 */
class RefundNodeStub implements ClientInterface
{
    /** The AccountRoot flag of an account that requires a destination tag, as a node reports it in `Flags`. */
    private const LSF_REQUIRE_DEST_TAG = 0x00020000;

    /** The newest validated ledger. */
    public int $validatedLedger = 5000;

    /** No call gets an answer. */
    public bool $down = false;

    /** @var array<string, bool> account => requires a destination tag */
    private array $accounts = [];

    /** @var array<string, array<string, mixed>> hash => what `tx` answers */
    private array $transactions = [];

    /** @var array<string, list<array<string, mixed>>> account => entries of `account_tx` */
    private array $sent = [];

    /** @var list<array{url: string, method: string, subject: string}> */
    public array $calls = [];

    public function account(string $address, bool $requiresTag = false): self
    {
        $this->accounts[$address] = $requiresTag;

        return $this;
    }

    /**
     * A payment in the native asset, validated and successful: `tx` answers
     * it, and `account_tx` lists it for the account that sent it.
     */
    public function payment(
        string $hash,
        string $from,
        string $to,
        string $drops,
        int $ledgerIndex,
        ?int $destinationTag = null,
        ?int $sourceTag = null,
        ?string $invoiceId = null,
    ): self {
        $tx = [
            'Account' => $from,
            'Amount' => $drops,
            'DeliverMax' => $drops,
            'Destination' => $to,
            'Fee' => '12',
            'Flags' => 0,
            'TransactionType' => 'Payment',
            'date' => 848500511,
            'hash' => $hash,
            'ledger_index' => $ledgerIndex,
        ];

        if ($destinationTag !== null) {
            $tx['DestinationTag'] = $destinationTag;
        }

        if ($sourceTag !== null) {
            $tx['SourceTag'] = $sourceTag;
        }

        if ($invoiceId !== null) {
            $tx['InvoiceID'] = $invoiceId;
        }

        $meta = ['TransactionIndex' => 1, 'TransactionResult' => 'tesSUCCESS', 'delivered_amount' => $drops];

        $this->transactions[$hash] = $tx + ['meta' => $meta, 'validated' => true, 'status' => 'success'];
        $this->sent[$from][] = ['meta' => $meta, 'tx' => $tx, 'validated' => true];

        return $this;
    }

    /**
     * `account_tx` of the receiving account lists a payment too, as a node
     * does, for a test whose payment the shop's own sync is to read. Only
     * where a test asks for it: elsewhere a paying account lists what it
     * sent and nothing else.
     */
    public function received(string $account, string $hash): self
    {
        $entry = $this->transactions[$hash];
        $tx = array_diff_key($entry, ['meta' => true, 'validated' => true, 'status' => true]);
        // The sync stores a payment with its CTID: ledger, index in it, network.
        $tx['ctid'] = sprintf('C%07X%04X%04X', $tx['ledger_index'], 1, 1);
        $this->sent[$account][] = ['meta' => $entry['meta'], 'tx' => $tx, 'validated' => true];

        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $body = json_decode((string) $request->getBody(), true);
        $method = (string) ($body['method'] ?? '');
        $params = (array) ($body['params'][0] ?? []);
        $subject = (string) ($params['account'] ?? $params['transaction'] ?? '');

        $this->calls[] = ['url' => (string) $request->getUri(), 'method' => $method, 'subject' => $subject];

        if ($this->down) {
            throw new class('The node did not answer.') extends \RuntimeException implements ClientExceptionInterface {};
        }

        $result = match ($method) {
            'server_state' => ['status' => 'success', 'state' => ['server_state' => 'full', 'validated_ledger' => [
                'base_fee' => 10, 'close_time' => 848500600, 'hash' => str_repeat('A', 64),
                'reserve_base' => 1000000, 'reserve_inc' => 200000, 'seq' => $this->validatedLedger,
            ]]],
            'account_info' => isset($this->accounts[$subject])
                ? ['status' => 'success', 'validated' => true, 'ledger_index' => $this->validatedLedger,
                    'account_data' => ['Account' => $subject, 'Balance' => '50000000', 'Flags' => $this->accounts[$subject] ? self::LSF_REQUIRE_DEST_TAG : 0, 'LedgerEntryType' => 'AccountRoot', 'OwnerCount' => 0, 'Sequence' => 1],
                    'account_flags' => ['depositAuth' => false, 'globalFreeze' => false, 'requireAuthorization' => false, 'requireDestinationTag' => $this->accounts[$subject]]]
                : ['status' => 'error', 'error' => 'actNotFound', 'error_code' => 19],
            'account_lines' => ['status' => 'success', 'account' => $subject, 'lines' => []],
            'tx' => $this->transactions[$subject] ?? ['status' => 'error', 'error' => 'txnNotFound', 'error_code' => 29],
            'account_tx' => ['status' => 'success', 'account' => $subject, 'ledger_index_max' => $this->validatedLedger,
                'transactions' => array_values(array_filter(
                    $this->sent[$subject] ?? [],
                    static fn (array $entry): bool => $entry['tx']['ledger_index'] >= (int) ($params['ledger_index_min'] ?? 0)
                ))],
            default => throw new \LogicException("RefundNodeStub: no answer for '{$method}'."),
        };

        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['result' => $result]));
    }

    /**
     * How often a method was called, on any URL or on one that contains $urlPart.
     */
    public function count(string $method, string $urlPart = ''): int
    {
        return count(array_filter(
            $this->calls,
            static fn (array $call): bool => $call['method'] === $method && ($urlPart === '' || str_contains($call['url'], $urlPart))
        ));
    }
}
