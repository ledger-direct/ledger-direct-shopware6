<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Resources;

use Hardcastle\LedgerDirect\Core\Refund\Refund;
use Hardcastle\LedgerDirect\Core\Refund\RefundFinding;
use Hardcastle\LedgerDirect\Core\Refund\RefundNotice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The administration's refund dialog and the tile of a refund.
 *
 * What the two do is their own code, run on plain Node by
 * administration-refund.mjs: what leaves the browser when an amount is typed,
 * that what is created is what was checked, that neither answer to "did the
 * customer pay from a wallet of their own?" is set for the merchant, that a
 * destination the customer named leaves as it was typed and is shown as the
 * server read it before it is created, that
 * opening an order asks no node, that the request to sign is gone the moment
 * a refund is closed, and that no answer, whatever its order, takes a closed
 * refund back.
 *
 * What a template must not do, and that every code the core can answer has a
 * sentence in every language, is read from the sources here.
 *
 * The Node run is skipped where Node is missing; the dockware container the
 * suite runs in (locally and in CI) has it.
 */
class AdministrationRefundTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/administration-refund.mjs';

    private const SOURCES = __DIR__ . '/../../../src/Resources/app/administration/src';

    private const LOCALES = ['en-GB', 'de-DE', 'fr-FR', 'nl-NL', 'es-ES', 'pt-PT'];

    public function testTheDialogAndTheTileHoldToTheirRules(): void
    {
        if (!\function_exists('exec')) {
            $this->markTestSkipped('exec() is not available here; run `node ' . basename(self::SCRIPT) . '` by hand');
        }

        exec('node --version 2>&1', $version, $missing);

        if ($missing !== 0) {
            $this->markTestSkipped('node is not installed here; the refund components are checked where it is');
        }

        exec('node ' . escapeshellarg(self::SCRIPT) . ' 2>&1', $lines, $exit);
        $report = implode("\n", $lines);

        $this->assertSame(0, $exit, $report);
        $this->assertStringContainsString('ok      dialog: what was typed leaves as text, as it was typed', $report, 'the run did not reach the dialog');
        $this->assertStringContainsString('ok      tile: opening the order asks no node', $report, 'the run did not reach the tile');
        $this->assertStringNotContainsString('FAILED', $report);
        $this->assertStringContainsString('ok      dialog: a named address and its tag leave as typed, the tag twice', $report, 'the run did not reach the named destination');
        $this->assertGreaterThanOrEqual(77, substr_count($report, "\nok      ") + 1, 'cases have gone missing');
    }

    /**
     * A notice the dialog has no sentence for shows as a code. That is the
     * net for a core newer than the plugin, not the plan: every code this
     * core can answer is written out, in all six languages.
     *
     * @param list<string> $codes
     */
    #[DataProvider('coreCodes')]
    public function testEveryCodeTheCoreCanAnswerHasASentenceInEveryLanguage(string $group, array $codes): void
    {
        $this->assertNotEmpty($codes);

        foreach (self::LOCALES as $locale) {
            $texts = self::snippets($locale)['ledger-direct']['refund'][$group] ?? [];

            foreach ($codes as $code) {
                $text = $texts[$code] ?? null;
                // A notice with kinds of its own has a sentence per kind and one for any other kind.
                $sentence = \is_array($text) ? ($text['default'] ?? null) : $text;

                $this->assertIsString($sentence, "{$locale}: no sentence for refund.{$group}.{$code}");
                $this->assertNotSame('', trim($sentence), "{$locale}: refund.{$group}.{$code} is empty");
            }
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>}>
     */
    public static function coreCodes(): iterable
    {
        $notices = array_values(array_filter(
            (new \ReflectionClass(RefundNotice::class))->getConstants(),
            static fn (mixed $value): bool => \is_string($value)
        ));

        yield 'what a request or a named transaction is refused or warned for' => ['notice', $notices];
        yield 'what a transaction of the paying account can be for a refund' => ['finding', RefundFinding::CODES];
        yield 'what a refund is' => ['status', Refund::STATUSES];
        yield 'what a refund is for' => ['purpose', Refund::PURPOSES];
        yield 'in what an execution differs from the request' => ['deviation', Refund::DEVIATIONS];
    }

    /**
     * The kinds of the three notices that have kinds: why a tag is invalid,
     * why a sender may be shared, in what a named transaction differs.
     */
    public function testTheKindsOfANoticeHaveTheirSentences(): void
    {
        $kinds = [
            RefundNotice::TAG_INVALID => ['not_a_tag', 'repetition_differs', 'tag_without_destination'],
            RefundNotice::SENDER_MAY_BE_SHARED => ['requires_tag', 'source_unreadable', 'source_tag'],
            RefundNotice::TRANSACTION_MISMATCH => ['type', 'destination', 'tag', 'asset'],
        ];

        foreach (self::LOCALES as $locale) {
            $notices = self::snippets($locale)['ledger-direct']['refund']['notice'];

            foreach ($kinds as $code => $expected) {
                $this->assertSame(['default', ...$expected], array_keys($notices[$code]), "{$locale}: refund.notice.{$code}");
            }
        }
    }

    /**
     * What a cancellation can answer besides "cancelled", which needs no
     * sentence: the tile then shows the refund as withdrawn.
     */
    public function testEveryOutcomeOfACancellationThatIsNoCancellationIsSaid(): void
    {
        foreach (self::LOCALES as $locale) {
            $this->assertSame(
                ['executed', 'not_verified', 'conflict'],
                array_keys(self::snippets($locale)['ledger-direct']['refund']['cancel']),
                $locale
            );
        }
    }

    /**
     * A name, a reason and an account are text somebody typed or the ledger
     * holds. They are written by interpolation, which escapes them; `v-html`
     * would run what they contain.
     */
    public function testNoTemplateOfTheAdministrationWritesHtml(): void
    {
        $templates = [...(array) glob(self::SOURCES . '/component/*/template.html.twig'), ...(array) glob(self::SOURCES . '/view/*/template.html.twig')];
        $this->assertGreaterThanOrEqual(5, \count($templates));

        foreach ($templates as $template) {
            $this->assertStringNotContainsString('v-html', (string) file_get_contents((string) $template), (string) $template);
        }
    }

    /**
     * An amount and a hash are text fields. A number field hands the browser
     * the right to reformat what was typed, and the routes refuse a number.
     */
    public function testWhatIsTypedIsTypedIntoTextFields(): void
    {
        foreach (['ledger-direct-refund-dialog', 'ledger-direct-refund-request'] as $component) {
            $template = (string) file_get_contents(self::SOURCES . '/component/' . $component . '/template.html.twig');

            $this->assertStringNotContainsString('type="number"', $template, $component);
            $this->assertDoesNotMatchRegularExpression('/v-model\.(number|trim)/', $template, $component);
        }

        $dialog = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-refund-dialog/template.html.twig');
        $this->assertSame(2, preg_match_all('/<input\b[^>]*v-model="(amount|fiatAmount)"[^>]*type="text"/s', $dialog), 'both amounts are typed as text');
    }

    /**
     * Each amount field stands inside the label of its radio button, and
     * that label names the radio button. The field has a name of its own,
     * in every language, or a screen reader announces an unnamed text field.
     */
    public function testEveryAmountFieldHasANameOfItsOwn(): void
    {
        $dialog = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-refund-dialog/template.html.twig');
        $expected = ['amount' => 'amountInAsset', 'fiatAmount' => 'amountInCurrency'];

        $this->assertSame(2, preg_match_all('/<input\b[^>]*v-model="(amount|fiatAmount)"[^>]*>/s', $dialog, $fields, \PREG_SET_ORDER));

        foreach ($fields as [$field, $model]) {
            $this->assertMatchesRegularExpression(
                '/:aria-label="\$tc\(\'ledger-direct\.refund\.dialog\.' . $expected[$model] . '\'/',
                $field,
                "the field for {$model} has no name of its own"
            );
        }

        foreach (self::LOCALES as $locale) {
            $texts = self::snippets($locale)['ledger-direct']['refund']['dialog'];

            foreach ($expected as $key) {
                $this->assertIsString($texts[$key] ?? null, "{$locale}: refund.dialog.{$key}");
            }

            $this->assertNotSame($texts['amountInAsset'], $texts['amountInCurrency'], $locale);
        }
    }

    /**
     * The two answers are radio buttons bound to what the merchant chose,
     * with no model that could carry a default, and the button that creates
     * follows the component's own verdict.
     */
    public function testTheChoiceHasNoDefaultAndCreatingFollowsTheCheck(): void
    {
        $dialog = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-refund-dialog/template.html.twig');

        $this->assertSame(2, preg_match_all('/<input\b[^>]*name="ledger-direct-refund-choice"[^>]*>/s', $dialog, $choices));
        foreach ($choices[0] as $choice) {
            $this->assertStringNotContainsString('v-model', $choice);
            $this->assertMatchesRegularExpression('/:checked="choice === \'(confirmed|unknown)\'"/', $choice);
            $this->assertMatchesRegularExpression('/@change="choose\(\'(confirmed|unknown)\'\)"/', $choice);
        }

        $this->assertSame(1, preg_match('/<mt-button\b[^>]*class="ledger-direct-refund-dialog__create"[^>]*>/s', $dialog, $create));
        $this->assertStringContainsString(':disabled="!canCreate"', $create[0]);
        $this->assertStringContainsString('@click="create"', $create[0]);

        $index = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-refund-dialog/index.js');
        $this->assertStringContainsString("choice: null,", $index);
        $this->assertStringContainsString("amountMode: null,", $index);
    }

    /**
     * A destination the customer named is typed into three text fields, the
     * tag twice, and nothing fills them: no bound value, no placeholder taken
     * from the payment. Every keystroke in them, and every change of the
     * destination, throws the preview away. Neither destination is chosen
     * for the merchant.
     */
    public function testANamedDestinationIsTypedAndNothingFillsItIn(): void
    {
        $dialog = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-refund-dialog/template.html.twig');
        $named = self::block($dialog, 'ledger_direct_refund_dialog_destination');

        $this->assertSame(3, preg_match_all('/<input\b[^>]*v-model="(destination|destinationTag|destinationTagRepeat)"[^>]*>/s', $named, $fields, \PREG_SET_ORDER));
        $this->assertSame(['destination', 'destinationTag', 'destinationTagRepeat'], array_column($fields, 1));

        foreach ($fields as [$field, $model]) {
            $this->assertStringContainsString('type="text"', $field, $model);
            $this->assertStringContainsString('@input="changed"', $field, $model);
            $this->assertDoesNotMatchRegularExpression('/\s(:value|value|:placeholder|placeholder)=/', $field, "{$model} is filled in or suggested");
        }

        $this->assertSame(2, preg_match_all('/<input\b[^>]*name="ledger-direct-refund-destination"[^>]*>/s', $named, $modes));
        foreach ($modes[0] as $mode) {
            $this->assertStringContainsString('v-model="destinationMode"', $mode);
            $this->assertStringContainsString('@change="changed"', $mode);
            $this->assertStringNotContainsString(':checked', $mode);
        }

        // What the server read of a named destination is shown in the block to compare, and only there.
        $this->assertStringContainsString('<template v-if="preview.destination && !checkedStated">', $dialog);
        $this->assertStringContainsString('<div v-if="showCompare" class="ledger-direct-refund-dialog__compare">', $dialog);

        $index = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-refund-dialog/index.js');
        $this->assertStringContainsString('destinationMode: null,', $index);
        foreach (["destination: '',", "destinationTag: '',", "destinationTagRepeat: '',"] as $empty) {
            $this->assertStringContainsString($empty, $index);
        }

        foreach (self::LOCALES as $locale) {
            $texts = self::snippets($locale)['ledger-direct']['refund']['dialog'];

            foreach (['namedAddress', 'namedTag', 'namedTagRepeat'] as $label) {
                $this->assertIsString($texts[$label] ?? null, "{$locale}: refund.dialog.{$label}");
            }

            $this->assertNotSame($texts['namedTag'], $texts['namedTagRepeat'], "{$locale}: the two tag fields are told apart");
        }
    }

    /**
     * A destination entered by hand is said in the tile above the code,
     * while there is a request to sign: the card hands the tile the account
     * the payment came from, so that the tile can say when it is another.
     */
    public function testWhoEnteredADestinationIsSaidAboveTheCode(): void
    {
        $tile = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-refund-request/template.html.twig');
        $open = self::block($tile, 'ledger_direct_refund_request_open');

        $entered = strpos($open, 'v-if="entered"');
        $code = strpos($open, '<div data-ld-qr ');
        $this->assertNotFalse($entered, 'the tile says nothing about a destination entered by hand');
        $this->assertNotFalse($code);
        $this->assertLessThan($code, $entered, 'who entered the destination stands above the code');
        foreach (['destinationEntered', 'enteredOtherThanSender', 'withoutTagConfirmed'] as $key) {
            $this->assertStringContainsString("'ledger-direct.refund.request.{$key}'", $open, $key);
        }

        $card = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-received-payments/template.html.twig');
        $this->assertStringContainsString(':sender="payment.sender || \'\'"', $card);
    }

    /**
     * "Pay back" is offered to who may change orders, for a payment the
     * server names something to pay back from; a tile's buttons that change
     * a refund follow the same right; and the QR code, the fields to copy
     * and the link stand inside what is shown while there is a request to
     * sign and at no other time.
     */
    public function testWhatChangesARefundIsOfferedToWhoMayChangeOrders(): void
    {
        $card = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-received-payments/template.html.twig');
        $this->assertSame(1, preg_match('/<mt-button\b[^>]*class="ledger-direct-received-payments__pay-back"[^>]*>/s', $card, $payBack));
        $this->assertStringContainsString('v-if="canRefund && refundable(payment)"', $payBack[0]);
        $this->assertStringContainsString(':can-edit="canRefund"', $card);

        $cardIndex = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-received-payments/index.js');
        $this->assertStringContainsString("return this.acl.can('order.editor');", $cardIndex);

        $tile = (string) file_get_contents(self::SOURCES . '/component/ledger-direct-refund-request/template.html.twig');
        $this->assertStringContainsString('<div v-if="canEdit && refund.status !== \'executed\'" class="ledger-direct-refund-request__edit">', $tile);

        $open = self::block($tile, 'ledger_direct_refund_request_open');
        $this->assertStringStartsWith('<template v-if="paymentUri">', trim($open));
        foreach (['<div data-ld-qr ', ':data-ld-payment-uri="paymentUri"', "copy('link', paymentUri)", "copy('destination'", '@click="watch"', '<code>{{ paymentUri }}</code>'] as $inside) {
            $this->assertStringContainsString($inside, $open, $inside);
            $this->assertSame(1, substr_count($tile, $inside), "{$inside} stands outside what is shown for an open refund as well");
        }
    }

    /** What stands between a block's tags in a template. */
    private static function block(string $template, string $name): string
    {
        $start = '{% block ' . $name . ' %}';
        $from = strpos($template, $start);
        self::assertNotFalse($from, "no block {$name}");
        $to = strpos($template, '{% endblock %}', $from);
        self::assertNotFalse($to);

        return substr($template, $from + \strlen($start), $to - $from - \strlen($start));
    }

    /**
     * @return array<string, mixed>
     */
    private static function snippets(string $locale): array
    {
        return json_decode((string) file_get_contents(self::SOURCES . '/snippet/' . $locale . '.json'), true, 512, \JSON_THROW_ON_ERROR);
    }
}
