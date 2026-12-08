import template from './template.html.twig';
import './style.scss';

const { Component } = Shopware;

/** How often the ledger is asked while a refund is watched, and for how long, in milliseconds. */
const WATCH_INTERVAL = 15000;
const WATCH_FOR = 600000;

/**
 * One refund of a received payment: the request the merchant signs in their
 * own wallet while it awaits execution, and what became of it afterwards.
 * Nothing here sends money, and nothing here calls a refund paid: that is
 * said when the server has found the payment on the ledger.
 *
 * - **Opening the order asks no node.** The request comes with the list, as
 *   the shop has it stored. The ledger is asked when somebody asks: with
 *   "Check for the payment", or right after the refund was created here.
 *   Then it is asked every few seconds for a while, and stops by itself.
 * - **The request to sign is shown only while the refund awaits execution.**
 *   The moment an answer says executed or cancelled, the QR code and the
 *   link are gone: a request that was paid or withdrawn must not be scanned.
 * - **No answer takes a refund back.** Of what the list handed in and what
 *   the requests answered, the refund with the highest version is shown,
 *   whichever request answered first. The core raises the version with
 *   every change and never lets a paid or withdrawn refund await execution
 *   again, so an answer that closed the refund is never lost to one read
 *   before it. What only a request says (how a look went, a withdrawal's
 *   outcome, a refusal) is taken from the newest request alone, and
 *   nothing is taken after the tile is gone.
 */
Component.register('ledger-direct-refund-request', {
    template,

    inject: ['ledgerDirectRefundService', 'ledgerDirectQrService'],

    /** changed: the refund is another one now than the list showed; whoever holds the list should read it again. */
    emits: ['changed'],

    props: {
        /** { refund, paymentUri } as the list and the refund routes answer it. */
        request: {
            type: Object,
            required: true,
        },
        /** What a transaction hash is appended to for a link; '' where there is no explorer. */
        explorerBase: {
            type: String,
            required: false,
            default: '',
        },
        /** The user may change orders: withdraw the refund, name the transaction that paid it. */
        canEdit: {
            type: Boolean,
            required: false,
            default: false,
        },
        /** The account the refunded payment came from; '' where it is not known. */
        sender: {
            type: String,
            required: false,
            default: '',
        },
        /** The refund was created a moment ago on this page: somebody is about to pay it. */
        watchFromStart: {
            type: Boolean,
            required: false,
            default: false,
        },
    },

    data() {
        return {
            /** What this tile's own requests answered; null until one did. */
            answered: null,
            /** How the last look at the ledger went: synced, throttled, failed; null before the first. */
            sync: null,
            isWatching: false,
            isBusy: false,
            /** A request failed for another reason than a refusal. */
            failed: false,
            /** What a cancellation answered: cancelled, executed, not_verified, conflict. */
            outcome: null,
            /** The merchant is asked whether they really want to withdraw. */
            confirmingCancel: false,
            /** The hash typed into "name the transaction". */
            hash: '',
            /** The core's notices when a named transaction was refused. */
            refusal: null,
            /** Which field was copied last, for the button's label. */
            copied: null,
            /** Copying the link failed: it is shown as text to select. */
            linkAsText: false,
        };
    },

    computed: {
        /**
         * The newer of what the list handed in and what this tile was answered: a refund only
         * ever moves forward, and its version says which is later.
         */
        shown() {
            const own = this.answered;

            return own && own.refund.version >= this.request.refund.version ? own : this.request;
        },

        refund() {
            return this.shown.refund;
        },

        isAwaiting() {
            return this.refund.status === 'awaiting_execution';
        },

        /** The request to sign; null the moment the refund no longer awaits execution, whatever was handed in. */
        paymentUri() {
            return this.isAwaiting ? this.shown.paymentUri : null;
        },

        assetLabel() {
            return this.refund.asset.currency;
        },

        /**
         * Payments of the customer on the order after this refund: findings of their own, not
         * transactions of the paying account, and shown apart from those.
         */
        paymentsAfter() {
            return this.refund.findings.filter((finding) => finding.code === 'payment_after_refund');
        },

        /** What the paying account did that concerns this refund and did not execute it. */
        accountFindings() {
            return this.refund.findings.filter((finding) => finding.code !== 'payment_after_refund');
        },

        /**
         * A destination somebody entered by hand rests on that person, and the tile says so above
         * the code: who and when, whether it is the account the payment came from, and who vouched
         * for it where it has no tag. Null for a refund to the sender.
         */
        entered() {
            const { destination } = this.refund;

            if (destination.origin !== 'stated') {
                return null;
            }

            return {
                otherThanSender: this.sender !== '' && destination.account !== this.sender,
                withoutTag: destination.tag === null,
                vouched: destination.attestation === 'own_wallet',
            };
        },

        statusVariant() {
            return { awaiting_execution: 'warning', executed: 'success', cancelled: 'neutral' }[this.refund.status] ?? 'neutral';
        },

        /** The booking left the order's state as it was, and the note says why. */
        bookedWithoutStateChange() {
            const note = this.refund.booking.note;

            return this.refund.purpose === 'order_refund' && typeof note === 'string'
                && !['refunded', 'refunded_partially'].includes(note);
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },
    },

    created() {
        // Counts the requests and holds the timers. Not in data(): nothing renders from them.
        this.latestRequest = 0;
        this.gone = false;
        this.timer = null;
        this.watchUntil = 0;
        this.drawn = null;

        if (this.watchFromStart && this.isAwaiting) {
            this.watch();
        }
    },

    mounted() {
        this.draw();
    },

    updated() {
        this.draw();
    },

    beforeUnmount() {
        this.gone = true;
        this.stopWatching();
    },

    methods: {
        /** The QR code of the request, drawn once per request and never for a refund that is closed. */
        draw() {
            const root = this.$refs.request;

            if (!root || !this.paymentUri) {
                this.drawn = null;

                return;
            }

            if (this.drawn !== this.paymentUri) {
                this.drawn = this.paymentUri;
                this.ledgerDirectQrService.render(root);
            }
        },

        /** "Check for the payment": asks now, and goes on asking for a while. */
        watch() {
            this.stopWatching();
            this.isWatching = true;
            this.watchUntil = Date.now() + WATCH_FOR;
            this.timer = setInterval(() => {
                if (Date.now() >= this.watchUntil || !this.isAwaiting) {
                    this.stopWatching();

                    return;
                }

                this.look();
            }, WATCH_INTERVAL);

            return this.look();
        },

        stopWatching() {
            if (this.timer !== null) {
                clearInterval(this.timer);
                this.timer = null;
            }

            this.isWatching = false;
        },

        /**
         * One look at the ledger for this refund's payment. Not while a withdrawal or a named
         * transaction is on its way: only the newest request's answer is taken, and a look must
         * not take the place of the answer the user is waiting for.
         */
        async look() {
            if (this.isBusy) {
                return;
            }

            const answer = await this.ask(() => this.ledgerDirectRefundService.status(this.refund.id));

            if (answer !== null) {
                this.sync = answer.sync;
            }
        },

        /** Withdraws the refund. The server reads the ledger first and says what the refund is afterwards. */
        async cancel() {
            this.confirmingCancel = false;
            const answer = await this.ask(() => this.ledgerDirectRefundService.cancel(this.refund.id), true);

            if (answer !== null) {
                this.outcome = answer.outcome;
            }
        },

        /** Names the transaction that paid the refund, as it was typed. */
        async attach() {
            this.refusal = null;
            const answer = await this.ask(() => this.ledgerDirectRefundService.attach(this.refund.id, this.hash), true);

            if (answer !== null) {
                this.hash = '';
            }
        },

        /**
         * Asks, and takes the refund the answer shows if it is newer than the one shown, from
         * whichever request it comes. Answers the rest of the answer (how a look went, a
         * withdrawal's outcome) only to the newest request; null when that was not taken: the
         * request failed, was refused, or was not the newest any more.
         *
         * @param {boolean} busy the request is one the user waits for
         */
        async ask(request, busy = false) {
            this.latestRequest += 1;
            const mine = this.latestRequest;

            this.failed = false;
            this.isBusy = this.isBusy || busy;

            try {
                const answer = await request();

                if (this.gone) {
                    return null;
                }

                this.take(answer);

                return mine === this.latestRequest ? answer : null;
            } catch (error) {
                if (this.gone || mine !== this.latestRequest) {
                    return null;
                }

                this.refusal = this.ledgerDirectRefundService.refusalOf(error);
                this.failed = this.refusal === null;

                return null;
            } finally {
                if (!this.gone && mine === this.latestRequest) {
                    this.isBusy = false;
                }
            }
        },

        /**
         * The refund an answer shows, if its version is higher than the one shown. An answer
         * with a lower version was read before what is shown and changes nothing, not even the
         * watch; one that closes the refund stops it. The list is told when it shows an older
         * refund than this answer.
         */
        take(answer) {
            const { version } = answer.refund;

            if (version > this.refund.version) {
                this.answered = { refund: answer.refund, paymentUri: answer.paymentUri };
            }

            if (!this.isAwaiting) {
                this.stopWatching();
            }

            if (version >= this.refund.version && version > this.request.refund.version) {
                this.$emit('changed');
            }
        },

        async copy(field, text) {
            try {
                await navigator.clipboard.writeText(String(text));
                this.copied = field;
            } catch {
                // No clipboard here (an insecure origin, a refused permission). Destination, tag
                // and amount stand next to their buttons; the link is shown as text to select.
                this.copied = null;
                this.linkAsText = this.linkAsText || field === 'link';
            }
        },

        explorerUrl(hash) {
            return this.explorerBase && hash ? this.explorerBase + hash : null;
        },

        /** A sentence for one of the core's notices; the code itself for one this version has no sentence for. */
        noticeText(notice) {
            const context = notice.context || {};
            const key = `ledger-direct.refund.notice.${notice.code}`;
            // A notice with kinds of its own (why a tag is invalid, in what a transaction differs)
            // has a sentence per kind and one for a kind this version does not know.
            const candidates = [`${key}.${context.reason || context.field}`, `${key}.default`, key];
            const known = candidates.find((candidate) => this.$te(candidate));

            return known ? this.$tc(known, 0, context) : this.$tc('ledger-direct.refund.notice.unknown', 0, { code: notice.code });
        },

        findingText(finding) {
            const key = `ledger-direct.refund.finding.${finding.code}`;

            return this.$te(key)
                ? this.$tc(key, 0, { result: finding.result || '', account: finding.account || '' })
                : this.$tc('ledger-direct.refund.finding.unknown', 0, { code: finding.code });
        },
    },
});
