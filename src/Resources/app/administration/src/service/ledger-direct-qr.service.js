import { startQr } from '@ledger-direct/payment-ui/src/qr.js';

/**
 * The QR code of a payment request, drawn by the module the payment page
 * draws its own with: one code for one request, the same in every plugin.
 *
 * render(root) draws the request in `data-ld-payment-uri` of `root` into the
 * `[data-ld-qr]` element inside it. The request is the server's; nothing is
 * built or changed here.
 */
Shopware.Service().register('ledgerDirectQrService', () => ({
    render(root) {
        startQr(root);
    },
}));
