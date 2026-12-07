<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Tests\Unit\Presentation;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Hardcastle\LedgerDirect\Presentation\PaymentQrCode;
use PHPUnit\Framework\TestCase;

/**
 * The QR code the payment page shows without JavaScript: an SVG image of
 * the payment request it is given. What the image draws is compared with
 * the QR matrix BaconQrCode's encoder makes of the same string, module by
 * module, so a code of another string or an empty picture fails.
 */
class PaymentQrCodeTest extends TestCase
{
    private const REQUEST = 'https://xrplf.org//send?to=rpgmK4KczivhfUv4iLLgFRANGE4gmyTgnr&dt=110001&amount=40&network=TESTNET';

    private const PREFIX = 'data:image/svg+xml;base64,';

    public function testItIsAnSvgImageAsADataUri(): void
    {
        $svg = self::svg(PaymentQrCode::dataUri(self::REQUEST));

        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML($svg), 'well-formed SVG');
        $root = $document->documentElement;
        $this->assertNotNull($root);
        $this->assertSame('svg', $root->localName);
        $this->assertSame('http://www.w3.org/2000/svg', $root->namespaceURI);
        $this->assertSame('0 0 320 320', $root->getAttribute('viewBox'));
        $this->assertSame(0, $document->getElementsByTagName('script')->length, 'nothing but a drawing');
        $this->assertStringNotContainsString('rpgmK4KczivhfUv4iLLgFRANGE4gmyTgnr', $svg, 'the request is drawn, not written into the markup');
    }

    public function testItDrawsTheQrCodeOfExactlyTheRequestItIsGiven(): void
    {
        $this->assertSame(self::matrix(self::REQUEST), self::drawnModules(self::REQUEST));

        // The shortfall of a partial payment is another request and another code.
        $shortfall = str_replace('&amount=40&', '&amount=24&', self::REQUEST);
        $this->assertSame(self::matrix($shortfall), self::drawnModules($shortfall));
        $this->assertNotSame(self::drawnModules(self::REQUEST), self::drawnModules($shortfall));
    }

    public function testTheSameRequestGivesTheSameImage(): void
    {
        $this->assertSame(PaymentQrCode::dataUri(self::REQUEST), PaymentQrCode::dataUri(self::REQUEST));
    }

    private static function svg(string $dataUri): string
    {
        self::assertStringStartsWith(self::PREFIX, $dataUri);
        $svg = base64_decode(substr($dataUri, strlen(self::PREFIX)), true);
        self::assertIsString($svg);

        return $svg;
    }

    /**
     * The QR matrix of the string as BaconQrCode encodes it, one string of
     * 0 and 1 per row.
     *
     * @return list<string>
     */
    private static function matrix(string $text): array
    {
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::L(), Encoder::DEFAULT_BYTE_MODE_ECODING)->getMatrix();
        $rows = [];

        for ($y = 0; $y < $matrix->getHeight(); ++$y) {
            $row = '';
            for ($x = 0; $x < $matrix->getWidth(); ++$x) {
                $row .= $matrix->get($x, $y) === 1 ? '1' : '0';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The modules the SVG paints dark: the centre of every module tested
     * against the drawn outline (its path, even-odd), in module units
     * behind the one-module margin.
     *
     * @return list<string>
     */
    private static function drawnModules(string $text): array
    {
        $svg = self::svg(PaymentQrCode::dataUri($text));
        self::assertSame(1, preg_match('/<path[^>]* d="([^"]+)"/', $svg, $match), 'one path draws the code');
        // BaconQrCode 3.0.0 writes translate(1.000,1.000), 3.1 translate(1,1).
        self::assertSame(1, preg_match('/translate\((?<x>[\d.]+),\s*(?<y>[\d.]+)\)/', $svg, $margin), 'the code sits behind a margin');
        self::assertSame([1.0, 1.0], [(float) $margin['x'], (float) $margin['y']], 'a margin of one module');

        $edges = [];
        foreach (preg_split('/(?=M)/', trim($match[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $subpath) {
            preg_match_all('/[ML]\s*(-?[\d.]+)[ ,]+(-?[\d.]+)/', $subpath, $points, PREG_SET_ORDER);
            $polygon = array_map(static fn (array $point): array => [(float) $point[1], (float) $point[2]], $points);
            $count = count($polygon);
            for ($i = 0; $i < $count; ++$i) {
                $edges[] = [$polygon[$i], $polygon[($i + 1) % $count]];
            }
        }

        $size = count(self::matrix($text));
        $rows = [];
        for ($y = 0; $y < $size; ++$y) {
            $row = '';
            for ($x = 0; $x < $size; ++$x) {
                $row .= self::inside($x + 0.5, $y + 0.5, $edges) ? '1' : '0';
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param list<array{0: array{0: float, 1: float}, 1: array{0: float, 1: float}}> $edges
     */
    private static function inside(float $x, float $y, array $edges): bool
    {
        $inside = false;
        foreach ($edges as [[$x1, $y1], [$x2, $y2]]) {
            if (($y1 > $y) !== ($y2 > $y) && $x < $x1 + ($y - $y1) * ($x2 - $x1) / ($y2 - $y1)) {
                $inside = !$inside;
            }
        }

        return $inside;
    }
}
