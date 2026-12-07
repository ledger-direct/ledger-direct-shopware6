const { ApiService } = Shopware.Classes;

/**
 * The refund routes (RefundController). No route sends money: a refund is a
 * payment request the merchant signs in their own wallet.
 *
 * POST /api/_action/ledger-direct/refund/preview
 *   What a request would do, as of now: { preview }. Always 200 for a body
 *   that could be read, also when the refund would be refused.
 * POST /api/_action/ledger-direct/refund
 *   Creates it: { refund, paymentUri }. 422 `refund_refused` with `notices`.
 * GET /api/_action/ledger-direct/refund/{refundId}
 *   The refund after a look at the ledger: { refund, paymentUri, sync }.
 * POST /api/_action/ledger-direct/refund/{refundId}/cancel
 *   { refund, paymentUri, outcome }: cancelled, executed, not_verified, conflict.
 * POST /api/_action/ledger-direct/refund/{refundId}/attach
 *   Body { hash }: { refund, paymentUri }. 422 `refund_refused` with `notices`.
 *
 * Every typed value is sent as the text that was typed. The routes refuse a
 * number where text was typed, and nothing here makes one.
 */
class LedgerDirectRefundService extends ApiService {
    constructor(httpClient, loginService, apiEndpoint = 'ledger-direct') {
        super(httpClient, loginService, apiEndpoint);
        this.name = 'ledgerDirectRefundService';
    }

    preview(body) {
        return this.httpClient
            .post(`/_action/ledger-direct/refund/preview`, body, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    create(body) {
        return this.httpClient
            .post(`/_action/ledger-direct/refund`, body, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    status(refundId) {
        return this.httpClient
            .get(`/_action/ledger-direct/refund/${refundId}`, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    cancel(refundId) {
        return this.httpClient
            .post(`/_action/ledger-direct/refund/${refundId}/cancel`, {}, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    attach(refundId, hash) {
        return this.httpClient
            .post(`/_action/ledger-direct/refund/${refundId}/attach`, { hash }, { headers: this.getBasicHeaders() })
            .then((response) => ApiService.handleResponse(response));
    }

    /**
     * The core's notices of a refusal (422 `refund_refused`), or null for any
     * other failure: a refusal is an answer to show, anything else an error.
     */
    refusalOf(error) {
        const data = error && error.response ? error.response.data : null;

        return data && data.error === 'refund_refused' && Array.isArray(data.notices) ? data.notices : null;
    }
}

Shopware.Service().register('ledgerDirectRefundService', (container) => {
    const initContainer = Shopware.Application.getContainer('init');

    return new LedgerDirectRefundService(initContainer.httpClient, container.loginService);
});

export default LedgerDirectRefundService;
