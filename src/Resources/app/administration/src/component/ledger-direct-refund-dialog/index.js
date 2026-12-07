import template from './template.html.twig';
import './style.scss';

const { Component } = Shopware;

/**
 * "Pay back": asks the server what a refund of one received payment would
 * do, and creates it once the server says it may exist. The refund is a
 * payment request the merchant signs in their own wallet; nothing is sent
 * from here.
 *
 * The rules are the core's and are not repeated here. What this dialog sees
 * to itself:
 *
 * - **What is typed leaves as it was typed.** An amount is text until the
 *   core reads it: nothing is parsed, rounded or converted in the browser,
 *   and "10,5" reaches the server as "10,5", which says what is wrong with it.
 * - **What is created is what was checked.** "Check" asks for a preview of
 *   exactly the body that "Create" then sends, kept as it was sent. Every
 *   change to the form throws the preview away, and the choice with it.
 * - **Nothing is chosen for the merchant.** Where the core asks whether the
 *   customer paid from a wallet of their own, the two answers are offered
 *   and neither is set. "I don't know" creates nothing: then the customer
 *   has to be asked for an address and a destination tag.
 * - **An answer that comes late changes nothing.** Only the newest request
 *   writes, and none writes after the dialog is closed.
 * - **A creation is the card's to follow.** The card is handed it the
 *   moment it is sent: Vue drops what a closed dialog emits, and a refund
 *   created after the merchant closed the dialog is listed all the same.
 */
Component.register('ledger-direct-refund-dialog', {
    template,

    inject: ['ledgerDirectRefundService'],

    /**
     * creating: a refund is being created, with a promise of { refund, paymentUri }, or of null
     * when none was created; it never rejects. close: the dialog is done.
     */
    emits: ['creating', 'close'],

    props: {
        orderTransactionId: {
            type: String,
            required: true,
        },
        /** A row of the received payments: its hash, what it delivered, and under `refunds` what can still go back. */
        payment: {
            type: Object,
            required: true,
        },
        /** The currency of the shop's amounts, for "in the order's currency". */
        quoteCurrency: {
            type: String,
            required: false,
            default: '',
        },
    },

    data() {
        const purposes = Object.keys((this.payment.refunds && this.payment.refunds.limits) || {});

        return {
            /** One purpose is the only one; of several, none is chosen for the merchant. */
            purpose: purposes.length === 1 ? purposes[0] : null,
            /** everything, token or fiat; null until chosen. */
            amountMode: null,
            amount: '',
            fiatAmount: '',
            reason: '',
            /** confirmed or unknown; null until the merchant chose. */
            choice: null,
            /** { body, preview }: what was asked and what the server answered; null while nothing is checked. */
            checked: null,
            isChecking: false,
            isCreating: false,
            /** A request failed for another reason than a refusal. */
            failed: false,
            /** The core's notices when the creation was refused. */
            refusal: null,
        };
    },

    computed: {
        purposes() {
            return Object.keys((this.payment.refunds && this.payment.refunds.limits) || {});
        },

        /** The most a refund with the chosen purpose may ask for. */
        limit() {
            return this.purpose ? this.payment.refunds.limits[this.purpose] : null;
        },

        /**
         * An amount in the shop's currency is converted with the order's quote. That is for a
         * refund of the order, which the server offers for a payment in the quoted asset only.
         */
        fiatPossible() {
            return this.purpose === 'order_refund';
        },

        canCheck() {
            if (this.isChecking || this.isCreating || !this.purpose || !this.amountMode) {
                return false;
            }

            if (this.amountMode === 'token') {
                return this.amount.trim() !== '';
            }

            return this.amountMode === 'fiat' ? this.fiatAmount.trim() !== '' : true;
        },

        preview() {
            return this.checked ? this.checked.preview : null;
        },

        /** The server asks for the merchant's word, or has it: the choice is shown with what was chosen. */
        asksForChoice() {
            return this.checked !== null
                && (this.checked.preview.needs_own_wallet_confirmation === true || this.checked.body.ownWalletConfirmed === true);
        },

        /** What stands in the refund's way. The missing confirmation is not listed: the choice below asks for it. */
        blocking() {
            return this.preview === null ? [] : this.preview.notices.filter(
                (notice) => notice.blocks && !(notice.code === 'confirmation_required' && this.preview.needs_own_wallet_confirmation)
            );
        },

        hints() {
            return this.preview === null ? [] : this.preview.notices.filter((notice) => !notice.blocks);
        },

        canCreate() {
            return this.checked !== null && this.checked.preview.allowed === true && !this.isCreating && !this.isChecking;
        },
    },

    created() {
        // Counts the requests. Not in data(): nothing renders from it.
        this.latestRequest = 0;
        this.gone = false;
    },

    beforeUnmount() {
        this.gone = true;
    },

    methods: {
        /** Something on the form changed: what was checked is no longer what would be created. */
        changed() {
            this.latestRequest += 1;
            this.checked = null;
            this.choice = null;
            this.refusal = null;
            this.failed = false;
            this.isChecking = false;
        },

        /** The purpose decides which amounts can be typed; one that no longer can is not left chosen. */
        purposeChanged() {
            if (this.amountMode === 'fiat' && !this.fiatPossible) {
                this.amountMode = null;
            }

            this.changed();
        },

        /**
         * The request as the routes take it: text as typed, a yes or no as a boolean, and
         * nothing the shop knows itself (the order's value, the user, the payment record).
         */
        body(ownWalletConfirmed) {
            return Object.freeze({
                orderTransactionId: this.orderTransactionId,
                sourceHash: this.payment.hash,
                purpose: this.purpose,
                amount: this.amountMode === 'token' ? this.amount : null,
                fiatAmount: this.amountMode === 'fiat' ? this.fiatAmount : null,
                everything: this.amountMode === 'everything',
                ownWalletConfirmed: ownWalletConfirmed === true,
                reason: this.reason.trim() === '' ? null : this.reason,
            });
        },

        /** "Check": what would this refund do? Without the merchant's word, which is asked for afterwards if it is needed. */
        check() {
            this.choice = null;

            return this.ask(false);
        },

        /** The merchant answers whether the customer paid from a wallet of their own. */
        choose(choice) {
            this.choice = choice;

            // "I don't know" is asked as well: the answer names the ways out, and nothing can be created from it.
            return this.ask(choice === 'confirmed');
        },

        async ask(ownWalletConfirmed) {
            this.latestRequest += 1;
            const mine = this.latestRequest;
            const body = this.body(ownWalletConfirmed);

            this.isChecking = true;
            this.failed = false;
            this.refusal = null;

            try {
                const answer = await this.ledgerDirectRefundService.preview(body);

                if (!this.gone && mine === this.latestRequest) {
                    this.checked = { body, preview: answer.preview };
                }
            } catch {
                if (!this.gone && mine === this.latestRequest) {
                    this.checked = null;
                    this.failed = true;
                }
            } finally {
                if (!this.gone && mine === this.latestRequest) {
                    this.isChecking = false;
                }
            }
        },

        /** Creates the refund that was checked: the same body, as it was sent for the preview. */
        async create() {
            if (!this.canCreate) {
                return;
            }

            this.latestRequest += 1;
            const mine = this.latestRequest;
            const { body } = this.checked;

            this.isCreating = true;
            this.failed = false;
            this.refusal = null;

            const creation = this.ledgerDirectRefundService.create(body);

            this.$emit('creating', creation.then(
                (answer) => ({ refund: answer.refund, paymentUri: answer.paymentUri }),
                () => null,
            ));

            try {
                await creation;
            } catch (error) {
                if (!this.gone && mine === this.latestRequest) {
                    // Refused after all: something changed since the check. It has to be checked again.
                    this.refusal = this.ledgerDirectRefundService.refusalOf(error);
                    this.failed = this.refusal === null;
                    this.checked = null;
                    this.choice = null;
                }
            } finally {
                // Whatever became of the form meanwhile: the creation is over, and the buttons are free again.
                if (!this.gone) {
                    this.isCreating = false;
                }
            }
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
    },
});
