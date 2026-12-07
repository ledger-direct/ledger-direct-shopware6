<?php declare(strict_types=1);

namespace Hardcastle\LedgerDirect\Presentation;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * The QR code the payment page shows without JavaScript (LD-0037): the
 * payment request the page carries in `data-ld-payment-uri`, drawn on the
 * server as an SVG image inside `[data-ld-qr]`. With scripts on,
 * @ledger-direct/payment-ui draws its own code of the same request in its
 * place.
 *
 * The SVG back end needs no image extension (GD, Imagick), only XMLWriter;
 * the size and margin are the ones the other LedgerDirect plugins use.
 */
final class PaymentQrCode
{
    private const SIZE = 320;

    private const MARGIN = 1;

    /**
     * The code as a `data:` URI for an `<img src>`: an image, so nothing of
     * the request reaches the page as markup.
     */
    public static function dataUri(string $paymentUri): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(self::SIZE, self::MARGIN), new SvgImageBackEnd()));

        return 'data:image/svg+xml;base64,' . base64_encode($writer->writeString($paymentUri));
    }
}
