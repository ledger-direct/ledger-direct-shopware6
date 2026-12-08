<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Resources;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;

/**
 * What the payment page offers a browser without JavaScript, read from the
 * template: "Check payment now" reloads the page with a GET form, and the
 * time the amount is guaranteed reads as the script writes it, in minutes
 * and seconds, in every storefront language.
 *
 * The page as the shop renders it: the integration test
 * PaymentPageWithoutScriptTest.
 */
class PaymentPageTemplateTest extends TestCase
{
    private const TEMPLATE = __DIR__ . '/../../../src/Resources/views/storefront/ledger-direct/payment.html.twig';

    private const SNIPPETS = __DIR__ . '/../../../src/Resources/snippet/storefront';

    private const SCRIPT = __DIR__ . '/../../../src/Resources/app/storefront/dist/storefront/js/ledger-direct/ledger-direct.js';

    private const LOCALES = ['en-GB', 'de-DE', 'fr-FR', 'nl-NL', 'es-ES', 'pt-PT'];

    /**
     * A GET to the page itself: a reload, which a browser may repeat or keep
     * as a bookmark. Getting a new quote changes the order and stays a POST.
     */
    public function testTheCheckIsAGetFormToThePageItself(): void
    {
        $forms = $this->forms();

        $this->assertMatchesRegularExpression('#^<form method="get" action="\{\{ pageUrl \}\}" data-ld-check-form>#', $forms['check']);
        foreach (['deepLinkCode', 'returnUrl', 'orderTransactionId'] as $name) {
            $this->assertStringContainsString('<input type="hidden" name="' . $name . '" value="{{ ' . $name . ' }}">', $forms['check']);
        }
        $this->assertMatchesRegularExpression('#^<form method="post" action="\{\{ refreshUrl \}\}">#', $forms['refresh']);
    }

    /**
     * The template's own expression, rendered with each language's sentence:
     * the number in front of "minutes" is minutes and seconds.
     */
    #[DataProvider('times')]
    public function testTheGuaranteedTimeReadsInMinutesAndSecondsInEveryLanguage(?int $secondsLeft, string $shown): void
    {
        $template = (string) file_get_contents(self::TEMPLATE);
        $this->assertSame(1, preg_match('/\{% set countdownSeconds = [^%]+%\}/', $template, $set), 'the template computes the time shown');
        $this->assertSame(1, preg_match('/\{\{ "LedgerDirect\.paymentPage\.quoteValidFor"\|trans\(.+?\)\|raw \}\}/', $template, $sentence));

        foreach (self::LOCALES as $locale) {
            $snippet = $this->snippets($locale)['LedgerDirect']['paymentPage']['quoteValidFor'];
            $twig = new Environment(new ArrayLoader(['timer' => $set[0] . $sentence[0]]));
            $twig->addFilter(new TwigFilter('trans', static fn (string $key, array $parameters = []): string => strtr($snippet, $parameters)));

            $this->assertSame(
                strtr($snippet, ['%countdown%' => '<strong data-ld-countdown>' . $shown . '</strong>']),
                $twig->render('timer', ['secondsLeft' => $secondsLeft]),
                $locale
            );
        }
    }

    /**
     * @return array<string, array{0: int|null, 1: string}>
     */
    public static function times(): array
    {
        return [
            '260 seconds' => [260, '4:20'],
            'a quarter of an hour' => [900, '15:00'],
            'under a minute' => [59, '0:59'],
            'one second past a minute' => [61, '1:01'],
            'an hour' => [3600, '60:00'],
            'none left' => [0, '0:00'],
            'past' => [-5, '0:00'],
            'not known' => [null, '0:00'],
        ];
    }

    /**
     * What the script writes into [data-ld-countdown] every second, as the
     * shipped bundle has it: whole minutes, a colon, the seconds with two
     * digits. The server's value has to be in the same form.
     */
    public function testTheScriptWritesMinutesAndSecondsIntoTheSamePlace(): void
    {
        $script = (string) file_get_contents(self::SCRIPT);

        $this->assertMatchesRegularExpression(
            '/"\[data-ld-countdown\]".{0,200}?(\w+)=Math\.floor\((\w+)\/60\),(\w+)=\2%60;\w+\.textContent=\1\+":"\+\(\3<10\?"0":""\)\+\3/',
            $script,
            'payment-ui writes the countdown in another form now: change the template and this test with it'
        );
    }

    /**
     * @return array{check: string, refresh: string} the template's two forms
     */
    private function forms(): array
    {
        preg_match_all('#<form\b.*?</form>#s', (string) file_get_contents(self::TEMPLATE), $matches);
        $this->assertCount(2, $matches[0]);

        $forms = [];
        foreach ($matches[0] as $form) {
            $forms[str_contains($form, 'data-ld-check-form') ? 'check' : 'refresh'] = $form;
        }
        $this->assertCount(2, $forms);

        return $forms;
    }

    /**
     * @return array<string, mixed>
     */
    private function snippets(string $locale): array
    {
        return json_decode((string) file_get_contents(self::SNIPPETS . "/ledger-direct.{$locale}.json"), true, 512, \JSON_THROW_ON_ERROR);
    }
}
