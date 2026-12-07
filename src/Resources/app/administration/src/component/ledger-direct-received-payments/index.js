import template from './template.html.twig';
import './style.scss';

const { Component } = Shopware;

/**
 * "Received payments" on the order detail's Details tab: for every order
 * transaction with a LedgerDirect payment record, the ledger payments stored
 * for its account and tag. A cancelled or failed transaction is listed like
 * the current one, because a customer can still pay an attempt the shop has
 * given up on. Read-only; the server decides what is listed and whether a
 * payment is in the requested asset (ReceivedPaymentsController).
 *
 * The list is what the shop has stored. "Refresh" has the server ask the
 * ledger first: once a transaction is no longer open, only the scheduled task
 * syncs its account, and a late or second payment would show minutes later.
 *
 * On the XRP Ledger and Xahau a payment also says what of it went back, what
 * is asked for and what can still go back, and lists its refunds, each as a
 * tile of its own (ledger-direct-refund-request). "Pay back" opens the
 * dialog that creates one (ledger-direct-refund-dialog), for whoever may
 * change orders and only where the server names a purpose that is possible.
 * Reading the list still asks no node: a refund's request to sign comes with
 * it as the shop has it stored.
 */
Component.register('ledger-direct-received-payments', {
    template,

    inject: ['ledgerDirectReceivedPaymentsService', 'acl'],

    /** refreshed: the list shows what a refresh answered; whatever else on the page shows these transactions is older now. */
    emits: ['refreshed'],

    props: {
        orderId: {
            type: String,
            required: true,
        },
    },

    data() {
        return {
            isLoading: true,
            /** [{ orderTransactionId, state, stateName, unreadable, chain, network, asset, amountRequested, issuer, payments[] }] */
            transactions: [],
            failed: false,
            /** The last refresh that asked a node got no answer from it: the rows may not be all there are. */
            ledgerUnreachable: false,
            /** { transaction, payment } the "Pay back" dialog is open for; null while it is closed. */
            refunding: null,
            /** The id of the refund created on this page a moment ago: its tile starts looking for the payment. */
            justCreated: null,
        };
    },

    computed: {
        /** Nothing to show: the order has no LedgerDirect transaction, or no longer exists. */
        hidden() {
            return !this.isLoading && !this.failed && this.transactions.length === 0;
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },

        /** Creating, withdrawing and naming a transaction change an order; reading does not. */
        canRefund() {
            return this.acl.can('order.editor');
        },
    },

    watch: {
        orderId() {
            // The dialog and the refund created a moment ago belong to the order shown before.
            this.refunding = null;
            this.justCreated = null;
            this.load();
        },
    },

    created() {
        // Counts the requests. Not in data(): nothing renders from it.
        this.latestLoad = 0;
        this.load();
    },

    methods: {
        /** What the shop has stored for the order. */
        load() {
            // What an earlier refresh found out about the ledger was said about another list.
            this.ledgerUnreachable = false;

            return this.show(() => this.ledgerDirectReceivedPaymentsService.payments(this.orderId));
        },

        /** The button: the server asks the ledger, then answers the list. */
        async refresh() {
            const answer = await this.show(() => this.ledgerDirectReceivedPaymentsService.refresh(this.orderId));

            if (answer === null) {
                return;
            }

            // "throttled" changes nothing: no node was asked, so it does not take back what the
            // click before found out. The server marks the throttle before it asks, so the click
            // right after a failed one is throttled.
            if (answer.sync === 'failed') {
                this.ledgerUnreachable = true;
            } else if (answer.sync === 'synced') {
                this.ledgerUnreachable = false;
            }

            // Every time, not only when this refresh settled something: a transaction can have
            // been settled since the page was opened, by the scheduled task or the customer's
            // payment page, and then the list says "paid" from now on while the payment card
            // above still shows what it loaded.
            this.$emit('refreshed');
        },

        /** Whether the server names anything that can go back from this payment right now. */
        refundable(payment) {
            return Boolean(payment.refunds) && Object.keys(payment.refunds.limits || {}).length > 0;
        },

        openRefund(transaction, payment) {
            this.refunding = { transaction, payment };
        },

        /**
         * The dialog is creating a refund. Whatever becomes of the dialog meanwhile, a refund it
         * creates is on its payment's row at once, from the creation's answer, and its tile
         * watches for the payment; the list is read again for the sums and replaces the tile by
         * the refund's id. One created for the order shown before is listed with that order.
         */
        async onRefundCreating(creation) {
            const order = this.orderId;
            const dialog = this.refunding;
            const created = await creation;

            if (created === null || this.orderId !== order) {
                return;
            }

            // Closed if it is still the dialog that created it; one opened since stays open.
            if (this.refunding === dialog) {
                this.refunding = null;
            }

            this.justCreated = created.refund.id;
            this.list(created);

            await this.reload();
        },

        /** A refund on its payment's row before the list says so, and never twice. */
        list(created) {
            const { refund } = created;
            const transaction = this.transactions.find((candidate) => candidate.orderTransactionId === refund.platform_reference);
            const payment = transaction && (transaction.payments || []).find(
                (candidate) => String(candidate.hash).toUpperCase() === String(refund.source_hash).toUpperCase()
            );

            if (!payment || !payment.refunds) {
                return;
            }

            const requests = payment.refunds.requests || [];

            if (!requests.some((request) => request.refund.id === refund.id)) {
                payment.refunds.requests = [...requests, { refund, paymentUri: created.paymentUri }];
            }
        },

        /**
         * A tile learned something the list does not show yet (executed, withdrawn, a finding):
         * the sums beside it are older now. Read from the shop's tables, no node is asked; and
         * the payment card above is told, because a booking may have changed the transaction.
         */
        async onRefundChanged() {
            await this.reload();
            this.$emit('refreshed');
        },

        /**
         * The list again, without the loading state taking the tiles away while somebody reads
         * them. Started while a load is on its way, it is the newest load: its rows are the
         * ones shown, and its end ends the loading.
         */
        async reload() {
            this.latestLoad += 1;
            const request = this.latestLoad;

            try {
                const answer = await this.ledgerDirectReceivedPaymentsService.payments(this.orderId);

                if (request === this.latestLoad) {
                    this.transactions = answer.transactions;
                }
            } catch {
                // The rows stay as they are; the next load or refresh says what is wrong.
            } finally {
                if (request === this.latestLoad) {
                    this.isLoading = false;
                }
            }
        },

        /**
         * Asks and shows the rows. Answers what was asked for the order shown now, also when
         * a reload started since shows newer rows; null when the request failed or was for the
         * order shown before.
         */
        async show(ask) {
            // The order can change while an answer is on its way, and the older request can
            // answer last. Only the newest one writes: an answer for the order shown before
            // must neither replace the rows of this one nor end its loading. One count for
            // loading and refreshing: a refresh for the order before is such an answer too.
            this.latestLoad += 1;
            const request = this.latestLoad;
            const order = this.orderId;

            this.isLoading = true;
            this.failed = false;

            try {
                const answer = await ask();

                if (request === this.latestLoad) {
                    this.transactions = answer.transactions;
                }

                if (order === this.orderId) {
                    return answer;
                }
            } catch (error) {
                if (request === this.latestLoad) {
                    this.transactions = [];
                    this.ledgerUnreachable = false;
                    // An order that is gone has no payments to show; anything else is said.
                    this.failed = !(error && error.response && error.response.status === 404);
                }
            } finally {
                if (request === this.latestLoad) {
                    this.isLoading = false;
                }
            }

            return null;
        },
    },
});
