/**
 * The administration side of LedgerDirect: one card on the order detail that
 * shows what the payment page and the harness already know about an order's
 * XRPL payment, under it the ledger payments every LedgerDirect transaction
 * of the order received, with the refunds of each and the dialog that asks
 * for one, and a check in each chain's configuration card of what the
 * receiving account lacks. The server computes everything
 * (PaymentInfoController, ReceivedPaymentsController, RefundController,
 * ReceivingAccountController); the components display, and send what was
 * typed as it was typed.
 */
import './service/ledger-direct-payment-info.service';
import './service/ledger-direct-received-payments.service';
import './service/ledger-direct-receiving-account.service';
import './service/ledger-direct-refund.service';
import './service/ledger-direct-qr.service';
import './component/ledger-direct-payment-card';
import './component/ledger-direct-received-payments';
import './component/ledger-direct-refund-request';
import './component/ledger-direct-refund-dialog';
import './component/ledger-direct-account-check';
import './view/sw-order-detail-details';
import deDE from './snippet/de-DE.json';
import enGB from './snippet/en-GB.json';

Shopware.Locale.extend('de-DE', deDE);
Shopware.Locale.extend('en-GB', enGB);
