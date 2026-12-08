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
 * - **What is typed leaves as it was typed.** An amount, an address and a
 *   tag are text until the core reads them: nothing is parsed, rounded,
 *   trimmed or compared in the browser, and "10,5" reaches the server as
 *   "10,5", which says what is wrong with it.
 * - **What is created is what was checked.** "Check" asks for a preview of
 *   exactly the body that "Create" then sends, kept as it was sent. Every
 *   change to the form throws the preview away, and the choice with it.
 * - **Nothing is chosen for the merchant.** Neither destination is set: the
 *   account the payment came from, or an address the customer named. Where
 *   the core asks whether a destination without a tag is the customer's own
 *   wallet, the two answers are offered and neither is set. "I don't know"
 *   creates nothing, and the dialog says what to ask the customer for.
 * - **A named destination comes from the customer, whole.** Address and tag
 *   are typed as the customer named them, the tag twice; nothing is filled
 *   in from the payment, neither its sender nor its source tag. The server
 *   compares the two tags, and the address and tag it read are shown before
 *   anything is created. The account the payment came from leaves without
 *   an address and without a tag, whatever the fields still hold.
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
        /** A row of the received payments: its hash, sender, what it delivered, and under `refunds` what can still go back. */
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
            /** sender (the account the payment came from) or stated (an address the customer named); null until chosen. */
            destinationMode: null,
            /** What the customer named, as the merchant typed it: the address, its tag, and the tag again. */
            destination: '',
            destinationTag: '',
            destinationTagRepeat: '',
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
            if (this.isChecking || this.isCreating || !this.purpose || !this.amountMode || !this.destinationMode) {
                return false;
            }

            // Without an address the server would pay the sender back: a named destination needs one.
            if (this.destinationMode === 'stated' && this.destination.trim() === '') {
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

        /** The checked request named a destination of the customer's: the texts speak of that address, not of the sender. */
        checkedStated() {
            return this.checked !== null && this.checked.body.destination !== null;
        },

        /** A tag was typed for the checked request. Then the question for a destination without one is not asked. */
        checkedTagTyped() {
            if (!this.checkedStated) {
                return false;
            }

            const { destinationTag, destinationTagRepeat } = this.checked.body;

            return destinationTag.trim() !== '' || destinationTagRepeat.trim() !== '';
        },

        /**
         * The server asks for the merchant's word, or has it: the choice is shown with what was
         * chosen. Not where a tag was typed: one the server could not read is a mistake to correct,
         * not a destination without a tag.
         */
        asksForChoice() {
            return this.checked !== null
                && !this.checkedTagTyped
                && (this.checked.preview.needs_own_wallet_confirmation === true || this.checked.body.ownWalletConfirmed === true);
        },

        /**
         * What stands in the refund's way. The missing confirmation is not listed where the choice
         * below asks for it, nor next to a tag that could not be read, which is the reason to fix.
         */
        blocking() {
            if (this.preview === null) {
                return [];
            }

            const tagInvalid = this.preview.notices.some((notice) => notice.code === 'tag_invalid');

            return this.preview.notices.filter(
                (notice) => notice.blocks && !(notice.code === 'confirmation_required' && (this.asksForChoice || tagInvalid))
            );
        },

        hints() {
            return this.preview === null ? [] : this.preview.notices.filter((notice) => !notice.blocks);
        },

        /**
         * The destination the server read from what the customer named. Null where it read none,
         * and where a tag was typed and it read no tag: that is a tag to correct, not "no tag".
         */
        statedDestination() {
            if (!this.checkedStated || !this.preview.destination || this.preview.destination_origin !== 'stated') {
                return null;
            }

            if (this.checkedTagTyped && this.preview.destination_tag === null) {
                return null;
            }

            return { account: this.preview.destination, tag: this.preview.destination_tag };
        },

        /** Address and tag are shown large, to compare with the customer's message, where nothing else stands in the way. */
        showCompare() {
            return this.statedDestination !== null && this.blocking.length === 0;
        },

        /**
         * What to ask the customer for when the destination cannot be used as it is: a snippet key
         * with its values, and whether a named address is the way. Null when nothing is refused
         * that asking would mend.
         */
        wayOut() {
            if (this.checked === null) {
                return null;
            }

            const shared = this.blocking.find((notice) => notice.code === 'sender_may_be_shared');

            if (shared && this.checkedStated) {
                const sourceTag = (shared.context && shared.context.source_tag) || '';

                return { key: sourceTag === '' ? 'wayOutNamedSender' : 'wayOutNamedSenderSourceTag', values: { sourceTag }, toStated: false };
            }

            if (shared || (this.choice === 'unknown' && !this.checkedStated)) {
                return { key: 'wayOutSender', values: {}, toStated: true };
            }

            if (this.checkedStated && (this.choice === 'unknown' || this.blocking.some((notice) => notice.code === 'tag_required'))) {
                return { key: 'wayOutNamedTag', values: {}, toStated: false };
            }

            return null;
        },

        /** The question for a destination without a tag, about the sender or about the address the customer named. */
        choiceTexts() {
            const named = this.checkedStated ? 'Named' : '';

            return {
                question: `ledger-direct.refund.dialog.choiceQuestion${named}`,
                why: `ledger-direct.refund.dialog.choiceWhy${named}`,
                confirmed: `ledger-direct.refund.dialog.choiceConfirmed${named}`,
            };
        },

        /**
         * The server allowed exactly what was checked. A request that named a destination is
         * created only where the server read it as one: an address it took for none would pay the
         * sender back, which is not what the merchant compared.
         */
        canCreate() {
            if (this.checked === null || this.checked.preview.allowed !== true || this.isCreating || this.isChecking) {
                return false;
            }

            // A named destination is created only as it was shown to compare.
            return !this.checkedStated || this.showCompare;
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

        /** The way out of a refusal: an address the customer names. Its fields are left as they were, nothing is filled in. */
        nameADestination() {
            this.destinationMode = 'stated';
            this.changed();
        },

        /**
         * The request as the routes take it: text as typed, a yes or no as a boolean, and
         * nothing the shop knows itself (the order's value, the user, the payment record).
         * Address and tags go only with a destination the customer named.
         */
        body(ownWalletConfirmed) {
            const stated = this.destinationMode === 'stated';

            return Object.freeze({
                orderTransactionId: this.orderTransactionId,
                sourceHash: this.payment.hash,
                purpose: this.purpose,
                amount: this.amountMode === 'token' ? this.amount : null,
                fiatAmount: this.amountMode === 'fiat' ? this.fiatAmount : null,
                everything: this.amountMode === 'everything',
                destination: stated ? this.destination : null,
                destinationTag: stated ? this.destinationTag : null,
                destinationTagRepeat: stated ? this.destinationTagRepeat : null,
                ownWalletConfirmed: ownWalletConfirmed === true,
                reason: this.reason.trim() === '' ? null : this.reason,
            });
        },

        /** "Check": what would this refund do? Without the merchant's word, which is asked for afterwards if it is needed. */
        check() {
            this.choice = null;

            return this.ask(false);
        },

        /** The merchant answers whether the destination without a tag is the customer's own wallet. */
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
