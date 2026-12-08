/**
 * Runs the administration's two refund components: the dialog that asks for
 * a refund and the tile that shows one. What they must hold to is decided by
 * what their methods and computed values do, and reading the source for a
 * pattern would not say. So the components' own code is run, as
 * administration-load-order.mjs does it: each definition is taken from its
 * index.js as the source registers it, and its methods and computed values
 * run on a plain object that holds what they touch. No Vue, no browser, no
 * package; plain Node.
 *
 *   node administration-refund.mjs      exit 0 when every case holds
 *
 * AdministrationRefundTest runs it with the PHPUnit suite.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const COMPONENTS = join(dirname(fileURLToPath(import.meta.url)), '../../../src/Resources/app/administration/src/component');

const DIALOG = 'ledger-direct-refund-dialog';
const TILE = 'ledger-direct-refund-request';
const CARD = 'ledger-direct-received-payments';

/** The timers a component started and has not stopped. */
const timers = new Set();
let now = 1_800_000_000_000;
/** The browser's clipboard, as a case wants it to answer. */
let clipboard = { writeText: async () => {} };

function definitionOf(name) {
    const source = readFileSync(join(COMPONENTS, name, 'index.js'), 'utf8')
        .replace(/^import template from '[^']+';$/m, "const template = '';")
        .replace(/^import '[^']+';$/gm, '');
    let definition = null;
    const shopware = {
        Component: {
            register(registered, options) {
                if (registered === name) {
                    definition = options;
                }
            },
        },
        Filter: { getByName: () => null },
    };
    const setIntervalFake = (callback, delay) => {
        const timer = { callback, delay };
        timers.add(timer);

        return timer;
    };
    const clearIntervalFake = (timer) => { timers.delete(timer); };
    const dateFake = { now: () => now };
    const navigatorFake = { get clipboard() { return clipboard; } };

    // eslint-disable-next-line no-new-func
    new Function('Shopware', 'setInterval', 'clearInterval', 'Date', 'navigator', source)(shopware, setIntervalFake, clearIntervalFake, dateFake, navigatorFake);
    assert.ok(definition, `${name}: the source registered no component of that name`);

    return definition;
}

function deferred() {
    const answer = {};
    answer.promise = new Promise((resolve, reject) => {
        answer.resolve = resolve;
        answer.reject = reject;
    });

    return answer;
}

/** Lets everything that waits on an answer run before the next step. */
const settled = () => new Promise((resolve) => { setImmediate(resolve); });

/** A service whose every call is noted and answered when the case says so. */
function service(methods) {
    const calls = [];
    const stub = {
        calls,
        /** The answer of the newest call, to settle. */
        last() {
            return calls[calls.length - 1].answer;
        },
        refusalOf(error) {
            const data = error && error.response ? error.response.data : null;

            return data && data.error === 'refund_refused' ? data.notices : null;
        },
    };

    for (const method of methods) {
        stub[method] = (...args) => {
            const answer = deferred();
            calls.push({ method, args, answer });

            return answer.promise;
        };
    }

    return stub;
}

/**
 * The component as Vue would hold it after created(): props, data, computed values as getters,
 * methods. unmount() runs beforeUnmount(); from then on what the component emits reaches nobody,
 * as in Vue, whose emit() returns at once for an unmounted component.
 */
function mount(name, props, extra) {
    const definition = definitionOf(name);
    const emitted = [];
    const instance = Object.create(definition.methods);
    let unmounted = false;

    Object.assign(instance, props, extra, {
        $emit(event, payload) {
            if (!unmounted) {
                emitted.push({ event, payload });
            }
        },
        $refs: {},
    });

    for (const [key, compute] of Object.entries(definition.computed ?? {})) {
        Object.defineProperty(instance, key, { get: () => compute.call(instance), enumerable: true });
    }

    Object.assign(instance, definition.data.call(instance));
    definition.created.call(instance);

    const unmount = () => {
        if (definition.beforeUnmount) {
            definition.beforeUnmount.call(instance);
        }
        unmounted = true;
    };

    return { instance, emitted, definition, unmount };
}

const HASH = 'A'.repeat(64);

/** A row of the received payments: 40 XRP in the quoted asset, with what can go back from it. */
function payment(limits = { order_refund: '40' }, quotedAsset = true) {
    return {
        hash: HASH,
        sender: 'rSender',
        quotedAsset,
        amount: { value: '40', asset: 'XRP', issuer: null },
        refunds: { refunded: '0', pending: '0', refundable: '40', limits, requests: [] },
    };
}

function dialog(row = payment()) {
    const refunds = service(['preview', 'create']);
    const mounted = mount(DIALOG, { orderTransactionId: 'order-transaction', payment: row, quoteCurrency: 'EUR' }, { ledgerDirectRefundService: refunds });

    return { ...mounted, refunds };
}

const allowed = (overrides = {}) => ({
    allowed: true,
    notices: [],
    amount: { value: '10', currency: null, issuer: null },
    limit: '40',
    destination: 'rSender',
    destination_tag: null,
    destination_origin: 'sender',
    paying_account: 'rMerchant',
    needs_own_wallet_confirmation: false,
    source_tag: null,
    ...overrides,
});

const needsWord = () => allowed({
    allowed: false,
    needs_own_wallet_confirmation: true,
    notices: [{ code: 'confirmation_required', blocks: true, context: { destination: 'rSender' } }],
});

/** A refund as the routes answer it. */
function refund(overrides = {}) {
    return {
        id: 'a'.repeat(32),
        status: 'awaiting_execution',
        purpose: 'order_refund',
        platform_reference: 'order-transaction',
        source_hash: HASH,
        version: 1,
        amount: '10',
        asset: { native: true, currency: 'XRP', issuer: null },
        destination: { account: 'rSender', tag: null, origin: 'sender', attestation: null },
        booking: { claimed_until: null, booked_at: null, note: null },
        execution: null,
        findings: [],
        ...overrides,
    };
}

const URI = 'https://xrpl.to/pay?to=rSender&amount=10';

function tile(request = { refund: refund(), paymentUri: URI }, props = {}) {
    const refunds = service(['status', 'cancel', 'attach']);
    const drawn = [];
    const mounted = mount(TILE, { request, explorerBase: '', sender: '', canEdit: true, watchFromStart: false, ...props }, {
        ledgerDirectRefundService: refunds,
        ledgerDirectQrService: { render(root) { drawn.push(root.uri); } },
    });

    return { ...mounted, refunds, drawn };
}

/** The received-payments card with its first load answered: one transaction with one payment. */
async function card(acl = { can: () => true }) {
    const payments = service(['payments', 'refresh']);
    const mounted = mount(CARD, { orderId: 'order' }, { ledgerDirectReceivedPaymentsService: payments, acl });
    payments.last().resolve({ transactions: [{ orderTransactionId: 'order-transaction', payments: [payment()] }] });
    await settled();

    return { ...mounted, payments };
}

const cases = {
    /* ---------- the card ---------- */

    'card: "pay back" is for who may change orders, and for a payment the server names something to pay back from': async () => {
        const allowedToEdit = [];
        const { instance } = await card({ can(privilege) { allowedToEdit.push(privilege); return privilege === 'order.editor'; } });

        assert.equal(instance.canRefund, true);
        assert.deepEqual(allowedToEdit, ['order.editor']);
        assert.equal((await card({ can: () => false })).instance.canRefund, false);

        assert.equal(instance.refundable(payment()), true);
        assert.equal(instance.refundable(payment({})), false, 'nothing can go back any more');
        assert.equal(instance.refundable({ ...payment(), refunds: null }), false, 'a chain without refunds, or a payment the core does not count');
    },

    'card: a refund created here is on the list at once, and its tile is the one that watches': async () => {
        const { instance, payments } = await card();
        instance.openRefund({ orderTransactionId: 'order-transaction' }, payment());
        assert.equal(instance.refunding.payment.hash, HASH);

        const creation = deferred();
        const following = instance.onRefundCreating(creation.promise);
        assert.notEqual(instance.refunding, null, 'the dialog stays open while the refund is created');
        creation.resolve({ refund: refund(), paymentUri: URI });
        await settled();

        assert.equal(instance.refunding, null, 'the dialog is closed');
        assert.equal(instance.justCreated, 'a'.repeat(32));
        assert.deepEqual(instance.transactions[0].payments[0].refunds.requests, [{ refund: refund(), paymentUri: URI }], 'its tile, from the creation\'s answer');
        assert.equal(instance.isLoading, false, 'the rows stay on the screen while the list is read again');
        assert.equal(payments.calls[1].method, 'payments', 'read from the shop, no node asked');

        const withRequest = { ...payment(), refunds: { ...payment().refunds, refundable: '30', requests: [{ refund: refund(), paymentUri: URI }] } };
        payments.last().resolve({ transactions: [{ orderTransactionId: 'order-transaction', payments: [withRequest] }] });
        await following;
        assert.equal(instance.transactions[0].payments[0].refunds.requests.length, 1, 'the list\'s tile in its place, not beside it');
        assert.equal(instance.transactions[0].payments[0].refunds.refundable, '30', 'and the sums are the list\'s');
    },

    'card: a refund created here stays on the list when reading the list again fails': async () => {
        const { instance, payments } = await card();
        instance.openRefund({ orderTransactionId: 'order-transaction' }, payment());
        const following = instance.onRefundCreating(Promise.resolve({ refund: refund(), paymentUri: URI }));
        await settled();
        payments.last().reject({ response: { status: 500 } });
        await following;

        assert.deepEqual(instance.transactions[0].payments[0].refunds.requests.map((request) => request.refund.id), ['a'.repeat(32)]);
        assert.equal(instance.justCreated, 'a'.repeat(32), 'and its tile watches for the payment');
        assert.equal(instance.failed, false);
    },

    'card: a refund the list already shows is not listed twice': async () => {
        const { instance, payments } = await card();
        instance.openRefund({ orderTransactionId: 'order-transaction' }, payment());
        const creation = deferred();
        const following = instance.onRefundCreating(creation.promise);

        // A Refresh answered between the creation and its answer, and lists the refund already.
        instance.transactions[0].payments[0].refunds.requests = [{ refund: refund({ version: 2 }), paymentUri: URI }];
        creation.resolve({ refund: refund(), paymentUri: URI });
        await settled();

        assert.deepEqual(instance.transactions[0].payments[0].refunds.requests.map((request) => request.refund.version), [2]);
        payments.last().resolve({ transactions: instance.transactions });
        await following;
    },

    'card: a refund whose creation ends after the dialog was closed is listed and watched': async () => {
        const { instance, payments } = await card();
        instance.openRefund({ orderTransactionId: 'order-transaction' }, payment());
        const creation = deferred();
        const following = instance.onRefundCreating(creation.promise);
        instance.refunding = null;

        creation.resolve({ refund: refund(), paymentUri: URI });
        await settled();

        assert.equal(instance.justCreated, 'a'.repeat(32));
        assert.equal(instance.transactions[0].payments[0].refunds.requests.length, 1);
        assert.equal(payments.calls.length, 2, 'and the list is read again, after the refund exists');
        payments.last().resolve({ transactions: instance.transactions });
        await following;
    },

    'card: a creation that ends after another dialog was opened leaves that one open': async () => {
        const { instance, payments } = await card();
        instance.openRefund({ orderTransactionId: 'order-transaction' }, payment());
        const creation = deferred();
        const following = instance.onRefundCreating(creation.promise);
        instance.refunding = null;
        instance.openRefund({ orderTransactionId: 'order-transaction' }, payment());
        const opened = instance.refunding;

        creation.resolve({ refund: refund(), paymentUri: URI });
        await settled();

        assert.equal(instance.refunding, opened);
        assert.equal(instance.justCreated, 'a'.repeat(32));
        payments.last().resolve({ transactions: instance.transactions });
        await following;
    },

    'card: a refund created for the order shown before stays with that order': async () => {
        const { instance, payments, definition } = await card();
        instance.openRefund({ orderTransactionId: 'order-transaction' }, payment());
        const creation = deferred();
        instance.onRefundCreating(creation.promise);

        instance.orderId = 'other-order';
        definition.watch.orderId.call(instance);
        assert.equal(instance.refunding, null, 'the dialog of the order before is closed');
        creation.resolve({ refund: refund(), paymentUri: URI });
        await settled();

        assert.equal(instance.justCreated, null);
        assert.deepEqual(instance.transactions[0].payments[0].refunds.requests, [], 'not put on the rows still on the screen');
        assert.deepEqual(payments.calls.map((call) => call.args[0]), ['order', 'other-order'], 'and no list is read for it');
    },

    'card: a creation that was refused changes nothing on the card': async () => {
        const { instance, payments } = await card();
        instance.openRefund({ orderTransactionId: 'order-transaction' }, payment());
        const opened = instance.refunding;
        await instance.onRefundCreating(Promise.resolve(null));

        assert.equal(instance.refunding, opened, 'the dialog stays open and says why');
        assert.equal(instance.justCreated, null);
        assert.equal(payments.calls.length, 1);
    },

    'card: another order closes the dialog and forgets the refund created a moment ago': async () => {
        const { instance, definition } = await card();
        instance.openRefund({ orderTransactionId: 'order-transaction' }, payment());
        instance.justCreated = 'a'.repeat(32);

        instance.orderId = 'other-order';
        definition.watch.orderId.call(instance);

        assert.equal(instance.refunding, null);
        assert.equal(instance.justCreated, null);
        assert.equal(instance.isLoading, true, 'and the other order is loaded');
    },

    'card: a tile\'s change during a load ends the loading when the newer of the two ends': async () => {
        // The load ends first: its rows are older than the reload's, and the loading goes on.
        const first = await card();
        first.instance.refresh();
        const refreshing = first.payments.last();
        first.instance.reload();
        const reloading = first.payments.last();
        refreshing.resolve({ transactions: [{ orderTransactionId: 'older', payments: [] }], sync: 'synced' });
        await settled();
        assert.equal(first.instance.isLoading, true);
        reloading.resolve({ transactions: [{ orderTransactionId: 'newer', payments: [] }] });
        await settled();
        assert.equal(first.instance.isLoading, false);
        assert.equal(first.instance.transactions[0].orderTransactionId, 'newer');

        // The reload ends first: the loading ends with it, and the load's rows come too late.
        const second = await card();
        second.instance.refresh();
        const late = second.payments.last();
        second.instance.reload();
        second.payments.last().resolve({ transactions: [{ orderTransactionId: 'newer', payments: [] }] });
        await settled();
        assert.equal(second.instance.isLoading, false);
        late.resolve({ transactions: [{ orderTransactionId: 'older', payments: [] }], sync: 'synced' });
        await settled();
        assert.equal(second.instance.transactions[0].orderTransactionId, 'newer');
        assert.equal(second.instance.isLoading, false);

        // The reload fails: the loading ends all the same, and the rows stay.
        const third = await card();
        third.instance.refresh();
        third.instance.reload();
        third.payments.last().reject({ response: { status: 500 } });
        await settled();
        assert.equal(third.instance.isLoading, false);
        assert.equal(third.instance.transactions[0].orderTransactionId, 'order-transaction');
    },

    'card: a Refresh a tile\'s reload overtook still says what the ledger answered': async () => {
        const { instance, payments, emitted } = await card();
        const refreshed = instance.refresh();
        const refreshing = payments.last();
        instance.reload();
        payments.last().resolve({ transactions: [{ orderTransactionId: 'newer', payments: [] }] });
        await settled();
        refreshing.resolve({ transactions: [{ orderTransactionId: 'older', payments: [] }], sync: 'failed' });
        await refreshed;

        assert.equal(instance.ledgerUnreachable, true);
        assert.deepEqual(emitted.map((entry) => entry.event), ['refreshed']);
        assert.equal(instance.transactions[0].orderTransactionId, 'newer', 'the rows are the reload\'s');
    },

    'card: a Refresh for the order shown before says nothing about this one': async () => {
        const { instance, payments, emitted, definition } = await card();
        const refreshed = instance.refresh();
        const refreshing = payments.last();
        instance.orderId = 'other-order';
        definition.watch.orderId.call(instance);
        refreshing.resolve({ transactions: [], sync: 'failed' });
        await refreshed;

        assert.equal(instance.ledgerUnreachable, false);
        assert.deepEqual(emitted, []);
    },

    'card: what a tile learned makes the list read again and tells the payment card above': async () => {
        const { instance, payments, emitted } = await card();
        const done = instance.onRefundChanged();

        assert.deepEqual(emitted, [], 'not before the list is read');
        assert.equal(payments.calls[1].method, 'payments');
        payments.last().resolve({ transactions: [] });
        await done;

        assert.deepEqual(emitted.map((entry) => entry.event), ['refreshed']);
        assert.deepEqual(instance.transactions, []);
    },

    'card: a list read again that answers late does not replace a newer one, and one that fails leaves the rows': async () => {
        const { instance, payments } = await card();
        instance.reload();
        const early = payments.last();
        instance.reload();
        payments.last().resolve({ transactions: [{ orderTransactionId: 'newer', payments: [] }] });
        await settled();
        early.resolve({ transactions: [{ orderTransactionId: 'older', payments: [] }] });
        await settled();
        assert.equal(instance.transactions[0].orderTransactionId, 'newer');

        instance.reload();
        payments.last().reject({ response: { status: 500 } });
        await settled();
        assert.equal(instance.transactions[0].orderTransactionId, 'newer');
        assert.equal(instance.failed, false);
    },

    /* ---------- the dialog ---------- */

    'dialog: the only purpose is set, and of several none is chosen for the merchant': async () => {
        assert.equal(dialog().instance.purpose, 'order_refund');
        assert.equal(dialog(payment({ order_refund: '40', surplus_return: '10' })).instance.purpose, null);
    },

    'dialog: no amount is chosen for the merchant, and nothing can be checked before one is': async () => {
        const { instance } = dialog();
        instance.destinationMode = 'sender';

        assert.equal(instance.amountMode, null);
        assert.equal(instance.canCheck, false);

        instance.amountMode = 'token';
        assert.equal(instance.canCheck, false, 'an amount in the asset has to be typed');
        instance.amount = '10';
        assert.equal(instance.canCheck, true);

        instance.amountMode = 'everything';
        instance.amount = '';
        assert.equal(instance.canCheck, true);
    },

    'dialog: what was typed leaves as text, as it was typed': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'token';
        instance.amount = '10,5';
        instance.reason = '';
        instance.check();

        const [body] = refunds.calls[0].args;
        assert.deepEqual({ ...body }, {
            orderTransactionId: 'order-transaction',
            sourceHash: HASH,
            purpose: 'order_refund',
            amount: '10,5',
            fiatAmount: null,
            everything: false,
            destination: null,
            destinationTag: null,
            destinationTagRepeat: null,
            ownWalletConfirmed: false,
            reason: null,
        });
        assert.equal(typeof body.amount, 'string', 'a number would be refused by the route, and would not be what was typed');
    },

    'dialog: an amount in the shop currency is sent as that, and "everything" sends no amount': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'fiat';
        instance.fiatAmount = '25.00';
        instance.amount = '7';
        instance.check();
        assert.equal(refunds.calls[0].args[0].fiatAmount, '25.00');
        assert.equal(refunds.calls[0].args[0].amount, null, 'what stands in the other field is not sent');

        instance.amountMode = 'everything';
        instance.check();
        const [body] = refunds.calls[1].args;
        assert.deepEqual([body.amount, body.fiatAmount, body.everything], [null, null, true]);
    },

    'dialog: an amount in the shop currency is offered for a refund of the order only': async () => {
        assert.equal(dialog().instance.fiatPossible, true);
        assert.equal(dialog(payment({ wrong_asset_return: '25' }, false)).instance.fiatPossible, false);

        const { instance } = dialog(payment({ order_refund: '40', surplus_return: '10' }));
        instance.purpose = 'order_refund';
        instance.amountMode = 'fiat';
        instance.purpose = 'surplus_return';
        instance.purposeChanged();
        assert.equal(instance.amountMode, null, 'the amount mode that is no longer offered is not left chosen');
    },

    'dialog: what is created is the body that was checked, not what the form holds now': async () => {
        const { instance, refunds, emitted } = dialog();
        instance.amountMode = 'token';
        instance.amount = '10';
        instance.check();
        const [checkedBody] = refunds.calls[0].args;
        refunds.last().resolve({ preview: allowed() });
        await settled();

        assert.equal(instance.canCreate, true);
        // The field changes without the form saying so, as a late keystroke would.
        instance.amount = '39';
        instance.create();

        assert.equal(refunds.calls[1].method, 'create');
        assert.equal(refunds.calls[1].args[0], checkedBody, 'the very object the preview was asked with');
        assert.throws(() => { checkedBody.amount = '39'; }, TypeError, 'and it cannot be changed after the check');

        refunds.last().resolve({ refund: refund(), paymentUri: URI, sync: 'synced' });
        await settled();
        assert.deepEqual(emitted.map((entry) => entry.event), ['creating']);
        assert.deepEqual(await emitted[0].payload, { refund: refund(), paymentUri: URI }, 'the card learns the refund and its request');
    },

    'dialog: the card is handed the creation the moment it is sent, and learns the refund also after the dialog was closed': async () => {
        const { instance, refunds, emitted, unmount } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        refunds.last().resolve({ preview: allowed() });
        await settled();
        instance.create();

        assert.deepEqual(emitted.map((entry) => entry.event), ['creating'], 'before the answer, while the dialog can still tell');
        unmount();
        refunds.last().resolve({ refund: refund(), paymentUri: URI });

        assert.deepEqual(await emitted[0].payload, { refund: refund(), paymentUri: URI });
    },

    'dialog: a creation that is refused or fails gives the card nothing, and never an error': async () => {
        for (const failure of [
            { response: { status: 422, data: { error: 'refund_refused', notices: [{ code: 'conflict', blocks: true, context: {} }] } } },
            { response: { status: 502, data: {} } },
        ]) {
            const { instance, refunds, emitted } = dialog();
            instance.amountMode = 'everything';
            instance.check();
            refunds.last().resolve({ preview: allowed() });
            // eslint-disable-next-line no-await-in-loop
            await settled();
            instance.create();
            refunds.last().reject(failure);

            // eslint-disable-next-line no-await-in-loop
            assert.equal(await emitted[0].payload, null);
        }
    },

    'dialog: a change to the form throws the preview and the choice away': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        refunds.last().resolve({ preview: needsWord() });
        await settled();
        instance.choose('confirmed');
        refunds.last().resolve({ preview: allowed() });
        await settled();
        assert.equal(instance.canCreate, true);

        instance.changed();

        assert.equal(instance.checked, null);
        assert.equal(instance.choice, null);
        assert.equal(instance.canCreate, false);
        instance.create();
        assert.equal(refunds.calls.filter((call) => call.method === 'create').length, 0, 'nothing is created without a check');
    },

    'dialog: where the core asks for the merchant\'s word, neither answer is set and nothing can be created': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        assert.equal(refunds.calls[0].args[0].ownWalletConfirmed, false, 'the first check never carries the confirmation');
        refunds.last().resolve({ preview: needsWord() });
        await settled();

        assert.equal(instance.asksForChoice, true);
        assert.equal(instance.choice, null);
        assert.equal(instance.canCreate, false);
        assert.deepEqual(instance.blocking, [], 'the missing confirmation is asked for below, not listed as an error');
    },

    'dialog: "confirmed" is checked again with the confirmation, and that body is created': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        refunds.last().resolve({ preview: needsWord() });
        await settled();

        instance.choose('confirmed');
        assert.equal(refunds.calls[1].method, 'preview');
        assert.equal(refunds.calls[1].args[0].ownWalletConfirmed, true);
        assert.equal(instance.canCreate, false, 'not before the server has answered the confirmed request');
        refunds.last().resolve({ preview: allowed() });
        await settled();

        assert.equal(instance.asksForChoice, true, 'the choice stays on the screen as it was made');
        assert.equal(instance.choice, 'confirmed');
        instance.create();
        assert.equal(refunds.calls[2].args[0].ownWalletConfirmed, true);
        assert.equal(refunds.calls[2].args[0], refunds.calls[1].args[0]);
    },

    'dialog: "I don\'t know" creates nothing': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        refunds.last().resolve({ preview: needsWord() });
        await settled();

        instance.choose('unknown');
        assert.equal(refunds.calls[1].args[0].ownWalletConfirmed, false);
        refunds.last().resolve({ preview: needsWord() });
        await settled();

        assert.equal(instance.choice, 'unknown');
        assert.equal(instance.canCreate, false);
        instance.create();
        assert.equal(refunds.calls.filter((call) => call.method === 'create').length, 0);
    },

    'dialog: taking the confirmation back is checked again without it': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        refunds.last().resolve({ preview: needsWord() });
        await settled();
        instance.choose('confirmed');
        refunds.last().resolve({ preview: allowed() });
        await settled();

        instance.choose('unknown');
        assert.equal(instance.canCreate, false, 'not while the unconfirmed request is under way');
        refunds.last().resolve({ preview: needsWord() });
        await settled();

        assert.equal(instance.checked.body.ownWalletConfirmed, false);
        assert.equal(instance.canCreate, false);
    },

    'dialog: what stands in the way is listed, and a hint is not in its way': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        refunds.last().resolve({ preview: allowed({
            allowed: false,
            notices: [
                { code: 'sender_may_be_shared', blocks: true, context: { reason: 'source_tag' } },
                { code: 'paid_before', blocks: false, context: {} },
            ],
        }) });
        await settled();

        assert.deepEqual(instance.blocking.map((notice) => notice.code), ['sender_may_be_shared']);
        assert.deepEqual(instance.hints.map((notice) => notice.code), ['paid_before']);
        assert.equal(instance.asksForChoice, false, 'no word of the merchant opens a refund the core refuses for a shared account');
        assert.equal(instance.canCreate, false);
    },

    'dialog: a late answer for what was checked before changes nothing': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'token';
        instance.amount = '10';
        instance.check();
        const first = refunds.last();
        instance.amount = '20';
        instance.changed();
        instance.check();
        const second = refunds.last();

        second.resolve({ preview: allowed({ amount: { value: '20', currency: null, issuer: null } }) });
        await settled();
        first.resolve({ preview: allowed({ amount: { value: '10', currency: null, issuer: null } }) });
        await settled();

        assert.equal(instance.checked.preview.amount.value, '20');
        assert.equal(instance.checked.body.amount, '20');
        assert.equal(instance.isChecking, false);
    },

    'dialog: an answer that arrives after a change of the form is not taken': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        instance.changed();
        refunds.last().resolve({ preview: allowed() });
        await settled();

        assert.equal(instance.checked, null);
        assert.equal(instance.canCreate, false);
    },

    'dialog: a creation the core refuses after all shows its reasons and has to be checked again': async () => {
        const { instance, refunds, emitted } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        refunds.last().resolve({ preview: allowed() });
        await settled();
        instance.create();
        refunds.last().reject({ response: { status: 422, data: { error: 'refund_refused', notices: [{ code: 'amount_exceeds_refundable', blocks: true, context: { refundable: '5' } }] } } });
        await settled();

        assert.deepEqual(instance.refusal.map((notice) => notice.code), ['amount_exceeds_refundable']);
        assert.equal(instance.failed, false);
        assert.equal(instance.checked, null);
        assert.equal(instance.canCreate, false);
        assert.equal(await emitted[0].payload, null, 'the card is given no refund');
    },

    'dialog: a request that fails is said, and is no refusal': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        refunds.last().reject({ response: { status: 500, data: {} } });
        await settled();

        assert.equal(instance.failed, true);
        assert.equal(instance.checked, null);
        assert.equal(instance.isChecking, false);
    },

    'dialog: a check that fails takes the preview of the check before it away': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        refunds.last().resolve({ preview: allowed() });
        await settled();
        assert.equal(instance.canCreate, true);

        instance.check();
        refunds.last().reject({ response: { status: 502, data: {} } });
        await settled();

        assert.equal(instance.checked, null, 'what the server said a moment ago is not what it would say now');
        assert.equal(instance.canCreate, false);
    },

    'dialog: nothing of the dialog changes, and nothing more is told, after it was closed': async () => {
        const { instance, refunds, emitted, unmount } = dialog();
        instance.amountMode = 'everything';
        instance.check();
        refunds.last().resolve({ preview: allowed() });
        await settled();
        instance.create();
        unmount();
        const closedWith = JSON.stringify({ ...instance, $refs: undefined });
        refunds.last().resolve({ refund: refund(), paymentUri: URI });
        await settled();

        assert.deepEqual(emitted.map((entry) => entry.event), ['creating'], 'what the card learns, it learns from the creation handed to it');
        assert.equal(JSON.stringify({ ...instance, $refs: undefined }), closedWith);
    },

    'dialog: a creation that fails after the form was changed frees the buttons again': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.destinationMode = 'sender';
        instance.check();
        refunds.last().resolve({ preview: allowed() });
        await settled();
        instance.create();
        const creating = refunds.last();

        // The merchant types on while the creation is on its way.
        instance.amountMode = 'token';
        instance.amount = '5';
        instance.changed();
        creating.reject({ response: { status: 502, data: {} } });
        await settled();

        assert.equal(instance.isCreating, false);
        assert.equal(instance.canCheck, true, 'the changed form can be checked');
        assert.equal(instance.failed, false, 'what failed was a request for the form as it was before');
    },

    'dialog: a notice gets the sentence of its kind, its own, or its code': async () => {
        const { instance } = dialog();
        const known = new Set([
            'ledger-direct.refund.notice.tag_invalid.repetition_differs',
            'ledger-direct.refund.notice.tag_invalid.default',
            'ledger-direct.refund.notice.amount_invalid',
            'ledger-direct.refund.notice.unknown',
        ]);
        instance.$te = (key) => known.has(key);
        instance.$tc = (key, count, values) => `${key}${values && values.code ? `:${values.code}` : ''}`;

        assert.equal(instance.noticeText({ code: 'tag_invalid', context: { reason: 'repetition_differs' } }), 'ledger-direct.refund.notice.tag_invalid.repetition_differs');
        assert.equal(instance.noticeText({ code: 'tag_invalid', context: { reason: 'a_new_reason' } }), 'ledger-direct.refund.notice.tag_invalid.default');
        assert.equal(instance.noticeText({ code: 'amount_invalid', context: {} }), 'ledger-direct.refund.notice.amount_invalid');
        assert.equal(instance.noticeText({ code: 'a_new_code' }), 'ledger-direct.refund.notice.unknown:a_new_code');
    },

    /* ---------- the dialog: a destination the customer named ---------- */

    'dialog: no destination is chosen for the merchant, and a named one needs an address before anything can be checked': async () => {
        const { instance } = dialog();
        instance.amountMode = 'everything';

        assert.equal(instance.destinationMode, null);
        assert.equal(instance.canCheck, false, 'neither the sender nor a named address is set');

        instance.destinationMode = 'sender';
        assert.equal(instance.canCheck, true);

        instance.destinationMode = 'stated';
        assert.equal(instance.canCheck, false, 'without an address the server would pay the sender back');
        instance.destination = '   ';
        assert.equal(instance.canCheck, false);
        instance.destination = 'rCustomer';
        assert.equal(instance.canCheck, true, 'a tag is not required to check: the server says whether one is');
    },

    'dialog: nothing of the payment is filled in for a named destination': async () => {
        const row = { ...payment(), sender: 'rSender' };
        const { instance, refunds } = dialog(row);
        instance.amountMode = 'everything';
        instance.destinationMode = 'sender';
        instance.check();
        refunds.last().resolve({ preview: allowed({ source_tag: '12345' }) });
        await settled();

        instance.nameADestination();

        assert.equal(instance.destinationMode, 'stated');
        assert.deepEqual([instance.destination, instance.destinationTag, instance.destinationTagRepeat], ['', '', ''], 'neither the sender nor the source tag');
        assert.equal(instance.checked, null, 'the preview for the sender is gone');
        assert.equal(instance.canCreate, false);
    },

    'dialog: a named address and its tag leave as typed, the tag twice': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.destinationMode = 'stated';
        instance.destination = ' rCustomer ';
        instance.destinationTag = ' 0042';
        instance.destinationTagRepeat = '42 ';
        instance.check();

        const [body] = refunds.calls[0].args;
        assert.deepEqual(
            [body.destination, body.destinationTag, body.destinationTagRepeat],
            [' rCustomer ', ' 0042', '42 '],
            'not trimmed, not parsed, not compared: the server does that'
        );
        assert.equal(body.ownWalletConfirmed, false);
    },

    'dialog: the account the payment came from leaves without an address and a tag, whatever the fields hold': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.destinationMode = 'stated';
        instance.destination = 'rCustomer';
        instance.destinationTag = '42';
        instance.destinationTagRepeat = '42';
        instance.destinationMode = 'sender';
        instance.changed();
        instance.check();

        const [body] = refunds.calls[0].args;
        assert.deepEqual([body.destination, body.destinationTag, body.destinationTagRepeat], [null, null, null]);
    },

    'dialog: the named destination is shown as the server read it, and the very body that was checked is created': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.destinationMode = 'stated';
        instance.destination = 'rCustomer';
        instance.destinationTag = '0042';
        instance.destinationTagRepeat = '0042';
        assert.equal(instance.statedDestination, null, 'nothing to compare before the server answered');
        instance.check();
        const [checkedBody] = refunds.calls[0].args;
        refunds.last().resolve({ preview: allowed({
            destination: 'rCustomer',
            destination_tag: '42',
            destination_origin: 'stated',
            notices: [{ code: 'check_tag_in_wallet', blocks: false, context: { destination: 'rCustomer' } }],
        }) });
        await settled();

        assert.deepEqual(instance.statedDestination, { account: 'rCustomer', tag: '42' }, 'the tag as the server read it, not as it was typed');
        assert.equal(instance.showCompare, true);
        assert.equal(instance.asksForChoice, false);
        assert.equal(instance.wayOut, null);
        assert.equal(instance.canCreate, true);

        instance.destinationTag = '0043';
        instance.create();
        assert.equal(refunds.calls[1].method, 'create');
        assert.equal(refunds.calls[1].args[0], checkedBody, 'what was compared is what is created');
        assert.equal(refunds.calls[1].args[0].destinationTag, '0042');
    },

    'dialog: a named destination the server did not read as one is not created': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.destinationMode = 'stated';
        instance.destination = 'rCustomer';
        instance.destinationTag = '42';
        instance.destinationTagRepeat = '42';
        instance.check();
        // An answer for the sender to a request that named an address: nothing to compare, nothing to create.
        refunds.last().resolve({ preview: allowed({ destination: 'rSender', destination_tag: null, destination_origin: 'sender' }) });
        await settled();

        assert.equal(instance.statedDestination, null);
        assert.equal(instance.canCreate, false);
        instance.create();
        assert.equal(refunds.calls.filter((call) => call.method === 'create').length, 0);
    },

    'dialog: a refused named destination is not offered to compare, and a typed tag is never shown as none': async () => {
        const typedTag = dialog();
        typedTag.instance.amountMode = 'everything';
        typedTag.instance.destinationMode = 'stated';
        typedTag.instance.destination = 'rCustomer';
        typedTag.instance.destinationTag = '4711';
        typedTag.instance.destinationTagRepeat = '4717';
        typedTag.instance.check();
        typedTag.refunds.last().resolve({ preview: allowed({
            allowed: false,
            destination: 'rCustomer',
            destination_tag: null,
            destination_origin: 'stated',
            notices: [{ code: 'tag_invalid', blocks: true, context: { reason: 'repetition_differs' } }],
        }) });
        await settled();

        assert.equal(typedTag.instance.statedDestination, null, 'the server read no tag where one was typed');
        assert.equal(typedTag.instance.showCompare, false);

        const shared = dialog();
        shared.instance.amountMode = 'everything';
        shared.instance.destinationMode = 'stated';
        shared.instance.destination = 'rSender';
        shared.instance.check();
        shared.refunds.last().resolve({ preview: allowed({
            allowed: false,
            destination: 'rSender',
            destination_origin: 'stated',
            notices: [{ code: 'sender_may_be_shared', blocks: true, context: { sender: 'rSender', reason: 'source_tag', source_tag: '12345' } }],
        }) });
        await settled();

        assert.deepEqual(shared.instance.statedDestination, { account: 'rSender', tag: null });
        assert.equal(shared.instance.showCompare, false, 'nothing to compare for a refund that is refused');
    },

    'dialog: a named destination is created only as it was shown to compare': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.destinationMode = 'stated';
        instance.destination = 'rCustomer';
        instance.destinationTag = '42';
        instance.destinationTagRepeat = '42';
        instance.check();
        refunds.last().resolve({ preview: allowed({
            allowed: true,
            destination: 'rCustomer',
            destination_tag: '42',
            destination_origin: 'stated',
            notices: [{ code: 'destination_is_issuer', blocks: true, context: {} }],
        }) });
        await settled();

        assert.equal(instance.showCompare, false);
        assert.equal(instance.canCreate, false, 'an answer that allows and blocks at once creates nothing');
    },

    'dialog: a change to a named destination throws the preview away': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.destinationMode = 'stated';
        instance.destination = 'rCustomer';
        instance.destinationTag = '42';
        instance.destinationTagRepeat = '42';
        instance.check();
        refunds.last().resolve({ preview: allowed({ destination: 'rCustomer', destination_tag: '42', destination_origin: 'stated' }) });
        await settled();
        assert.equal(instance.canCreate, true);

        // The template calls changed() on every input of the three fields and on the choice of destination.
        instance.destinationTagRepeat = '43';
        instance.changed();

        assert.equal(instance.checked, null);
        assert.equal(instance.statedDestination, null);
        assert.equal(instance.canCreate, false);
    },

    'dialog: a named address without a tag asks the merchant\'s word about that address, with neither answer set': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.destinationMode = 'stated';
        instance.destination = 'rCustomer';
        instance.check();
        refunds.last().resolve({ preview: allowed({
            allowed: false,
            destination: 'rCustomer',
            destination_origin: 'stated',
            needs_own_wallet_confirmation: true,
            notices: [{ code: 'confirmation_required', blocks: true, context: { destination: 'rCustomer' } }],
        }) });
        await settled();

        assert.equal(instance.asksForChoice, true);
        assert.equal(instance.choice, null);
        assert.equal(instance.canCreate, false);
        assert.deepEqual(instance.blocking, []);
        assert.deepEqual(instance.statedDestination, { account: 'rCustomer', tag: null }, '"no tag" is shown to compare as well');
        assert.equal(instance.showCompare, true, 'while the merchant is asked, address and "no tag" are there to compare');
        assert.deepEqual(instance.choiceTexts, {
            question: 'ledger-direct.refund.dialog.choiceQuestionNamed',
            why: 'ledger-direct.refund.dialog.choiceWhyNamed',
            confirmed: 'ledger-direct.refund.dialog.choiceConfirmedNamed',
        }, 'the question is about the address the customer named, not about where they paid from');

        instance.choose('confirmed');
        const [confirmedBody] = refunds.calls[1].args;
        assert.deepEqual([confirmedBody.destination, confirmedBody.ownWalletConfirmed], ['rCustomer', true]);
        refunds.last().resolve({ preview: allowed({ destination: 'rCustomer', destination_origin: 'stated' }) });
        await settled();

        assert.equal(instance.canCreate, true);
        instance.create();
        assert.equal(refunds.calls[2].args[0], confirmedBody);
    },

    'dialog: "I don\'t know" names what to ask the customer for: a tag for a named address, an address and a tag for the sender': async () => {
        const named = dialog();
        named.instance.amountMode = 'everything';
        named.instance.destinationMode = 'stated';
        named.instance.destination = 'rCustomer';
        named.instance.check();
        const unconfirmed = allowed({
            allowed: false,
            destination: 'rCustomer',
            destination_origin: 'stated',
            needs_own_wallet_confirmation: true,
            notices: [{ code: 'confirmation_required', blocks: true, context: {} }],
        });
        named.refunds.last().resolve({ preview: unconfirmed });
        await settled();
        assert.equal(named.instance.wayOut, null, 'no way out before the merchant answered');
        named.instance.choose('unknown');
        named.refunds.last().resolve({ preview: unconfirmed });
        await settled();

        assert.deepEqual(named.instance.wayOut, { key: 'wayOutNamedTag', values: {}, toStated: false });
        assert.equal(named.instance.canCreate, false);

        const sender = dialog();
        sender.instance.amountMode = 'everything';
        sender.instance.destinationMode = 'sender';
        sender.instance.check();
        sender.refunds.last().resolve({ preview: needsWord() });
        await settled();
        sender.instance.choose('unknown');
        sender.refunds.last().resolve({ preview: needsWord() });
        await settled();

        assert.deepEqual(sender.instance.wayOut, { key: 'wayOutSender', values: {}, toStated: true });
        assert.equal(sender.instance.choiceTexts.question, 'ledger-direct.refund.dialog.choiceQuestion');
        assert.equal(sender.refunds.calls.filter((call) => call.method === 'create').length + named.refunds.calls.filter((call) => call.method === 'create').length, 0);
    },

    'dialog: the sender named as the address without a tag stays refused, and the dialog says why and what to ask for': async () => {
        for (const [context, key, values] of [
            [{ sender: 'rSender', reason: 'source_tag', source_tag: '12345' }, 'wayOutNamedSenderSourceTag', { sourceTag: '12345' }],
            [{ sender: 'rSender', reason: 'source_unreadable' }, 'wayOutNamedSender', { sourceTag: '' }],
            [{ sender: 'rSender', reason: 'requires_tag' }, 'wayOutNamedSender', { sourceTag: '' }],
        ]) {
            const { instance, refunds } = dialog();
            instance.amountMode = 'everything';
            instance.destinationMode = 'stated';
            instance.destination = 'rSender';
            instance.check();
            refunds.last().resolve({ preview: allowed({
                allowed: false,
                destination: 'rSender',
                destination_origin: 'stated',
                source_tag: context.source_tag ?? null,
                notices: [{ code: 'sender_may_be_shared', blocks: true, context }],
            }) });
            // eslint-disable-next-line no-await-in-loop
            await settled();

            assert.deepEqual(instance.blocking.map((notice) => notice.code), ['sender_may_be_shared'], `${context.reason}: the core's reason is said`);
            assert.equal(instance.asksForChoice, false, `${context.reason}: no word of the merchant opens it`);
            assert.deepEqual(instance.wayOut, { key, values, toStated: false }, `${context.reason}: the ways out`);
            assert.equal(instance.canCreate, false);
        }
    },

    'dialog: the sender refused for a shared account points to a named destination': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.destinationMode = 'sender';
        instance.check();
        refunds.last().resolve({ preview: allowed({
            allowed: false,
            source_tag: '12345',
            notices: [{ code: 'sender_may_be_shared', blocks: true, context: { sender: 'rSender', reason: 'source_tag', source_tag: '12345' } }],
        }) });
        await settled();

        assert.deepEqual(instance.wayOut, { key: 'wayOutSender', values: {}, toStated: true });
        instance.nameADestination();
        assert.equal(instance.destinationMode, 'stated');
        assert.equal(instance.destinationTag, '', 'the source tag is not taken over');
        assert.equal(instance.wayOut, null);
    },

    'dialog: an account that requires a tag names the tag as the way out': async () => {
        const { instance, refunds } = dialog();
        instance.amountMode = 'everything';
        instance.destinationMode = 'stated';
        instance.destination = 'rExchange';
        instance.check();
        refunds.last().resolve({ preview: allowed({
            allowed: false,
            destination: 'rExchange',
            destination_origin: 'stated',
            notices: [{ code: 'tag_required', blocks: true, context: { destination: 'rExchange' } }],
        }) });
        await settled();

        assert.deepEqual(instance.blocking.map((notice) => notice.code), ['tag_required']);
        assert.equal(instance.asksForChoice, false);
        assert.deepEqual(instance.wayOut, { key: 'wayOutNamedTag', values: {}, toStated: false });
        assert.equal(instance.canCreate, false);
    },

    'dialog: a typed tag the server could not read is to be corrected, and is not asked about as no tag': async () => {
        for (const reason of ['repetition_differs', 'not_a_tag']) {
            const { instance, refunds } = dialog();
            instance.amountMode = 'everything';
            instance.destinationMode = 'stated';
            instance.destination = 'rCustomer';
            instance.destinationTag = '42';
            instance.destinationTagRepeat = reason === 'not_a_tag' ? '42' : '24';
            instance.check();
            // Without a tag it could read, the core asks for the confirmation as for no tag at all.
            refunds.last().resolve({ preview: allowed({
                allowed: false,
                destination: 'rCustomer',
                destination_origin: 'stated',
                needs_own_wallet_confirmation: true,
                notices: [
                    { code: 'tag_invalid', blocks: true, context: { reason } },
                    { code: 'confirmation_required', blocks: true, context: {} },
                ],
            }) });
            // eslint-disable-next-line no-await-in-loop
            await settled();

            assert.equal(instance.asksForChoice, false, `${reason}: no question for a destination without a tag`);
            assert.deepEqual(instance.blocking.map((notice) => notice.code), ['tag_invalid'], `${reason}: the tag is the reason`);
            assert.equal(instance.canCreate, false);
        }
    },

    /* ---------- the tile ---------- */

    'tile: opening the order asks no node': async () => {
        const { refunds, instance, definition } = tile();
        definition.mounted.call(instance);

        assert.deepEqual(refunds.calls, []);
        assert.equal(timers.size, 0);
        assert.equal(instance.isWatching, false);
        assert.equal(instance.paymentUri, URI, 'the request to sign came with the list');
    },

    'tile: a refund created a moment ago is looked for at once, and again every few seconds': async () => {
        const { refunds, instance } = tile(undefined, { watchFromStart: true });

        assert.deepEqual(refunds.calls.map((call) => call.method), ['status']);
        assert.equal(instance.isWatching, true);
        assert.equal(instance.isBusy, false, 'a look in the background does not lock the buttons');
        assert.equal(timers.size, 1);
        assert.equal([...timers][0].delay, 15000, 'every fifteen seconds');

        refunds.last().resolve({ refund: refund(), paymentUri: URI, sync: 'synced' });
        await settled();
        [...timers][0].callback();
        assert.equal(refunds.calls.length, 2);
        refunds.last().resolve({ refund: refund(), paymentUri: URI, sync: 'throttled' });
        await settled();
        assert.equal(instance.sync, 'throttled');
    },

    'tile: a closed refund is not looked for, whatever the page says': async () => {
        const { refunds } = tile({ refund: refund({ status: 'executed', version: 3 }), paymentUri: null }, { watchFromStart: true });

        assert.deepEqual(refunds.calls, []);
        assert.equal(timers.size, 0);
    },

    'tile: looking stops by itself after a while': async () => {
        const { refunds, instance } = tile();
        instance.watch();
        refunds.last().resolve({ refund: refund(), paymentUri: URI, sync: 'synced' });
        await settled();

        now += 600_000;
        [...timers][0].callback();

        assert.equal(timers.size, 0);
        assert.equal(instance.isWatching, false);
        assert.equal(refunds.calls.length, 1, 'the tick that ends the watch asks nothing');
    },

    'tile: the moment an answer says executed, the request to sign is gone and the list is told': async () => {
        const { refunds, instance, emitted } = tile();
        instance.watch();
        refunds.last().resolve({
            // The server sends no link for a closed refund; even if one came, it would not be shown.
            refund: refund({ status: 'executed', version: 2, execution: { hash: HASH, deviations: [] } }),
            paymentUri: URI,
            sync: 'synced',
        });
        await settled();

        assert.equal(instance.refund.status, 'executed');
        assert.equal(instance.paymentUri, null);
        assert.equal(timers.size, 0, 'and nothing goes on asking');
        assert.equal(instance.isWatching, false);
        assert.deepEqual(emitted.map((entry) => entry.event), ['changed']);
    },

    'tile: a refund handed in as closed shows no request to sign, whatever came with it': async () => {
        const { instance } = tile({ refund: refund({ status: 'cancelled', version: 2 }), paymentUri: URI });

        assert.equal(instance.paymentUri, null);
    },

    'tile: of the list\'s refund and its own answer the newer one is shown': async () => {
        const { refunds, instance } = tile();
        instance.look();
        refunds.last().resolve({ refund: refund({ version: 2, findings: [{ code: 'amount_mismatch', hash: HASH }] }), paymentUri: URI, sync: 'synced' });
        await settled();
        assert.equal(instance.refund.version, 2);

        // The list is read again and hands in what it has: the same, then something newer.
        instance.request = { refund: refund({ version: 2 }), paymentUri: URI };
        assert.equal(instance.refund.findings.length, 1, 'the same version: the tile\'s own answer stays');
        instance.request = { refund: refund({ version: 3, status: 'cancelled' }), paymentUri: null };
        assert.equal(instance.refund.status, 'cancelled');
        assert.equal(instance.paymentUri, null);
    },

    'tile: a look that changed nothing does not make the list read again': async () => {
        const { refunds, instance, emitted } = tile();
        instance.look();
        refunds.last().resolve({ refund: refund(), paymentUri: URI, sync: 'throttled' });
        await settled();

        assert.deepEqual(emitted, []);
    },

    'tile: a withdrawal that finds the refund paid says so and takes the request away': async () => {
        const { refunds, instance, emitted } = tile();
        instance.confirmingCancel = true;
        instance.cancel();
        assert.equal(instance.isBusy, true);
        refunds.last().resolve({ refund: refund({ status: 'executed', version: 2, execution: { hash: HASH, deviations: [] } }), paymentUri: null, outcome: 'executed' });
        await settled();

        assert.equal(instance.outcome, 'executed');
        assert.equal(instance.paymentUri, null);
        assert.equal(instance.isBusy, false);
        assert.equal(instance.confirmingCancel, false);
        assert.deepEqual(emitted.map((entry) => entry.event), ['changed']);
    },

    'tile: a look does not take the place of a withdrawal that is on its way': async () => {
        const { refunds, instance } = tile();
        instance.cancel();
        const cancelling = refunds.last();

        // "Check for the payment", and the timer's next tick, while the withdrawal is not answered.
        instance.watch();
        [...timers][0].callback();
        assert.deepEqual(refunds.calls.map((call) => call.method), ['cancel'], 'no status request beside it');

        cancelling.resolve({ refund: refund(), paymentUri: URI, outcome: 'not_verified' });
        await settled();
        assert.equal(instance.outcome, 'not_verified', 'the withdrawal\'s answer is taken');
        assert.equal(instance.isBusy, false);

        [...timers][0].callback();
        assert.deepEqual(refunds.calls.map((call) => call.method), ['cancel', 'status'], 'and the watch goes on afterwards');
    },

    'tile: a withdrawal the ledger could not vouch for leaves the request and says why': async () => {
        const { refunds, instance, emitted } = tile();
        instance.cancel();
        refunds.last().resolve({ refund: refund(), paymentUri: URI, outcome: 'not_verified' });
        await settled();

        assert.equal(instance.outcome, 'not_verified');
        assert.equal(instance.paymentUri, URI);
        assert.deepEqual(emitted, []);
    },

    'tile: the hash is sent as it was typed, and a refusal is shown with its reasons': async () => {
        const { refunds, instance } = tile();
        instance.hash = ` ${HASH.toLowerCase()} `;
        instance.attach();
        assert.deepEqual(refunds.calls[0].args, ['a'.repeat(32), ` ${HASH.toLowerCase()} `]);
        refunds.last().reject({ response: { status: 422, data: { error: 'refund_refused', notices: [{ code: 'transaction_mismatch', blocks: true, context: { field: 'tag' } }] } } });
        await settled();

        assert.deepEqual(instance.refusal.map((notice) => notice.code), ['transaction_mismatch']);
        assert.equal(instance.failed, false);
        assert.equal(instance.hash, ` ${HASH.toLowerCase()} `, 'what was typed stays for a second try');
        assert.equal(instance.isBusy, false);
    },

    'tile: a named transaction that paid the refund closes it': async () => {
        const { refunds, instance, emitted } = tile();
        instance.hash = HASH;
        instance.attach();
        refunds.last().resolve({ refund: refund({ status: 'executed', version: 2, execution: { hash: HASH, deviations: ['amount'] } }), paymentUri: null });
        await settled();

        assert.equal(instance.refund.status, 'executed');
        assert.equal(instance.hash, '');
        assert.equal(instance.paymentUri, null);
        assert.deepEqual(emitted.map((entry) => entry.event), ['changed']);
    },

    'tile: an answer read before the refund shown changes nothing, and none is taken after the tile is gone': async () => {
        const first = tile();
        first.instance.look();
        const early = first.refunds.last();
        first.instance.look();
        first.refunds.last().resolve({ refund: refund({ version: 3, findings: [{ code: 'amount_mismatch', hash: HASH }] }), paymentUri: URI, sync: 'synced' });
        await settled();
        early.resolve({ refund: refund({ version: 2 }), paymentUri: URI, sync: 'synced' });
        await settled();
        assert.equal(first.instance.refund.version, 3);
        assert.equal(first.instance.refund.findings.length, 1, 'the finding stays');
        assert.deepEqual(first.emitted.map((entry) => entry.event), ['changed'], 'the list is told once, for the newer answer');

        // The list was read again meanwhile and is ahead of an answer that comes now.
        first.instance.request = { refund: refund({ version: 4, status: 'cancelled' }), paymentUri: null };
        first.instance.look();
        first.refunds.last().resolve({ refund: refund({ version: 3 }), paymentUri: URI, sync: 'synced' });
        await settled();
        assert.equal(first.instance.refund.status, 'cancelled');
        assert.equal(first.emitted.length, 1, 'and it is not told again by an answer older than what it shows');

        const gone = tile(undefined, { watchFromStart: true });
        gone.unmount();
        assert.equal(timers.size, 0, 'the tile takes its timer with it');
        gone.refunds.last().resolve({ refund: refund({ version: 2, status: 'executed' }), paymentUri: null, sync: 'synced' });
        await settled();
        assert.equal(gone.instance.answered, null);
        assert.deepEqual(gone.emitted, []);
    },

    'tile: a look answering after a newer one with the refund paid closes it': async () => {
        const { refunds, instance, emitted } = tile();
        instance.watch();
        const older = refunds.last();
        [...timers][0].callback();
        // The newer look read the refund before the older one stored the payment it found.
        refunds.last().resolve({ refund: refund(), paymentUri: URI, sync: 'synced' });
        await settled();
        older.resolve({ refund: refund({ status: 'executed', version: 2, execution: { hash: HASH, deviations: [] } }), paymentUri: null, sync: 'synced' });
        await settled();

        assert.equal(instance.refund.status, 'executed');
        assert.equal(instance.paymentUri, null, 'no request to sign for a refund that is paid');
        assert.equal(timers.size, 0);
        assert.equal(instance.isWatching, false);
        assert.deepEqual(emitted.map((entry) => entry.event), ['changed']);
    },

    'tile: a look answering after a newer one with the refund withdrawn closes it': async () => {
        const { refunds, instance } = tile();
        instance.look();
        const older = refunds.last();
        instance.look();
        refunds.last().resolve({ refund: refund(), paymentUri: URI, sync: 'synced' });
        await settled();
        older.resolve({ refund: refund({ status: 'cancelled', version: 2 }), paymentUri: null, sync: 'synced' });
        await settled();

        assert.equal(instance.refund.status, 'cancelled');
        assert.equal(instance.paymentUri, null);
    },

    'tile: an answer read before the payment was found does not bring the request back': async () => {
        const { refunds, instance, emitted } = tile();
        instance.watch();
        const older = refunds.last();
        [...timers][0].callback();
        const newer = refunds.last();
        older.resolve({ refund: refund({ status: 'executed', version: 2, execution: { hash: HASH, deviations: [] } }), paymentUri: null, sync: 'synced' });
        await settled();
        newer.resolve({ refund: refund(), paymentUri: URI, sync: 'synced' });
        await settled();

        assert.equal(instance.refund.status, 'executed');
        assert.equal(instance.paymentUri, null);
        assert.equal(timers.size, 0, 'and nothing starts asking again');
        assert.deepEqual(emitted.map((entry) => entry.event), ['changed'], 'the list is told once, not for the answer that was older');
    },

    'tile: a look from before a withdrawal does not bring the request back, and the withdrawal\'s answer stays': async () => {
        const { refunds, instance } = tile();
        instance.look();
        const looking = refunds.last();
        instance.cancel();
        refunds.last().resolve({ refund: refund({ status: 'cancelled', version: 2 }), paymentUri: null, outcome: 'cancelled' });
        await settled();
        looking.resolve({ refund: refund(), paymentUri: URI, sync: 'failed' });
        await settled();

        assert.equal(instance.refund.status, 'cancelled');
        assert.equal(instance.paymentUri, null);
        assert.equal(instance.outcome, 'cancelled');
        assert.equal(instance.sync, null, 'how the older look went is not said');
        assert.equal(instance.isBusy, false);
    },

    'tile: a withdrawn refund that is paid after all shows the payment, and a late answer does not withdraw it again': async () => {
        const withdrawn = refund({ status: 'cancelled', version: 2 });
        const paid = refund({ status: 'executed', version: 3, execution: { hash: HASH, deviations: ['after_cancel'] } });

        const { refunds, instance } = tile({ refund: withdrawn, paymentUri: null });
        instance.hash = HASH;
        instance.attach();
        refunds.last().resolve({ refund: paid, paymentUri: null });
        await settled();
        assert.equal(instance.refund.status, 'executed');

        instance.request = { refund: withdrawn, paymentUri: null };
        assert.equal(instance.refund.status, 'executed', 'the list read before the payment');

        const late = tile({ refund: withdrawn, paymentUri: null });
        late.instance.look();
        const older = late.refunds.last();
        late.instance.look();
        late.refunds.last().resolve({ refund: paid, paymentUri: null, sync: 'synced' });
        await settled();
        older.resolve({ refund: withdrawn, paymentUri: null, sync: 'synced' });
        await settled();
        assert.equal(late.instance.refund.status, 'executed');
    },

    'tile: how a look went is said by the newest look, and an older one that fails is not said': async () => {
        const { refunds, instance } = tile();
        instance.look();
        const older = refunds.last();
        instance.look();
        refunds.last().resolve({ refund: refund(), paymentUri: URI, sync: 'synced' });
        await settled();
        older.resolve({ refund: refund(), paymentUri: URI, sync: 'failed' });
        await settled();
        assert.equal(instance.sync, 'synced');

        const second = tile();
        second.instance.look();
        const failing = second.refunds.last();
        second.instance.look();
        second.refunds.last().resolve({ refund: refund(), paymentUri: URI, sync: 'synced' });
        await settled();
        failing.reject({ response: { status: 502, data: {} } });
        await settled();
        assert.equal(second.instance.failed, false);
    },

    'tile: a link that cannot be copied is shown to select, and only the link': async () => {
        const { instance } = tile();
        clipboard = { writeText: async () => {} };
        await instance.copy('link', URI);
        assert.equal(instance.copied, 'link');
        assert.equal(instance.linkAsText, false, 'copied: nothing more to show');

        clipboard = { writeText: async () => { throw new Error('NotAllowedError'); } };
        await instance.copy('destination', 'rSender');
        assert.equal(instance.linkAsText, false, 'the destination stands next to its button');
        await instance.copy('link', URI);
        assert.equal(instance.copied, null);
        assert.equal(instance.linkAsText, true);

        clipboard = undefined;
        const insecure = tile();
        await insecure.instance.copy('link', URI);
        assert.equal(insecure.instance.linkAsText, true, 'no clipboard at all, on a page without https');
    },

    'tile: the code is drawn once per request and never for a closed refund': async () => {
        const { instance, drawn } = tile();
        instance.$refs.request = { uri: URI };
        instance.draw();
        instance.draw();
        assert.deepEqual(drawn, [URI]);

        instance.answered = { refund: refund({ status: 'executed', version: 2 }), paymentUri: null };
        instance.draw();
        assert.deepEqual(drawn, [URI], 'nothing is drawn for a refund that is paid');
    },

    'tile: a booking that left the order\'s state is said, one that changed it is not': async () => {
        const booked = (note, purpose = 'order_refund') => tile({
            refund: refund({ status: 'executed', version: 4, purpose, booking: { claimed_until: null, booked_at: 1, note } }),
            paymentUri: null,
        }).instance.bookedWithoutStateChange;

        assert.equal(booked('refunded'), false);
        assert.equal(booked('refunded_partially'), false);
        assert.equal(booked('state unchanged, no transition from open'), true);
        assert.equal(booked('already refunded_partially'), true);
        assert.equal(booked(null), false, 'not booked yet');
        assert.equal(booked('no state change for surplus_return', 'surplus_return'), false, 'a return never changes the state');
    },

    'tile: the customer\'s payment after the refund is shown on its own, not as one of the paying account': async () => {
        const after = { code: 'payment_after_refund', hash: 'B'.repeat(64), account: 'rCustomer', result: 'tesSUCCESS' };
        const mismatch = { code: 'amount_mismatch', hash: 'C'.repeat(64), account: 'rMerchant', result: 'tesSUCCESS' };
        const { instance } = tile({ refund: refund({ findings: [mismatch, after] }), paymentUri: URI });
        const asked = [];
        instance.$te = () => true;
        instance.$tc = (key, count, values) => { asked.push({ key, values }); return key; };

        assert.deepEqual(instance.paymentsAfter, [after]);
        assert.deepEqual(instance.accountFindings, [mismatch], 'the paying account\'s findings stay where they were');

        assert.equal(instance.findingText(after), 'ledger-direct.refund.finding.payment_after_refund');
        assert.deepEqual(asked[0].values, { result: 'tesSUCCESS', account: 'rCustomer' }, 'the sentence names who sent it');

        instance.$te = () => false;
        instance.findingText({ code: 'something_newer', hash: HASH });
        assert.deepEqual(asked[1], { key: 'ledger-direct.refund.finding.unknown', values: { code: 'something_newer' } });

        const none = tile().instance;
        assert.deepEqual(none.paymentsAfter, []);
        assert.deepEqual(none.accountFindings, []);
    },

    'tile: a destination entered by hand says above the code who entered it, whether it is the sender\'s, and who vouched for no tag': async () => {
        const named = (destination) => ({ refund: refund({ destination: { origin: 'stated', attestation: null, ...destination } }), paymentUri: URI });

        assert.deepEqual(
            tile(named({ account: 'rCustomer', tag: '42' }), { sender: 'rSender' }).instance.entered,
            { otherThanSender: true, withoutTag: false, vouched: false }
        );
        assert.deepEqual(
            tile(named({ account: 'rSender', tag: '42' }), { sender: 'rSender' }).instance.entered,
            { otherThanSender: false, withoutTag: false, vouched: false },
            'the sender named with a tag is the sender'
        );
        assert.deepEqual(
            tile(named({ account: 'rCustomer', tag: null, attestation: 'own_wallet' }), { sender: 'rSender' }).instance.entered,
            { otherThanSender: true, withoutTag: true, vouched: true }
        );
        assert.equal(
            tile(named({ account: 'rCustomer', tag: '42' })).instance.entered.otherThanSender,
            false,
            'without the sender nothing is claimed about it'
        );
        assert.equal(tile().instance.entered, null, 'a refund to the sender was entered by nobody');
    },

    /* ---------- the payment card ---------- */

    'payment card: while a refund holds the order it says so, open or paid out, and as a warning': async () => {
        const info = service(['info']);
        const { instance } = mount('ledger-direct-payment-card', { orderTransactionId: 'order-transaction' }, {
            ledgerDirectPaymentInfoService: info,
            $tc: (key) => key,
        });
        const status = (state, hold = null) => ({ schema_version: 2, state, refund: hold });

        instance.info = { status: status('refund', 'open'), display: {} };
        assert.equal(instance.stateLabel, 'ledger-direct.paymentCard.state.refund.open');
        assert.equal(instance.stateVariant, 'warning');

        instance.info = { status: status('refund', 'executed'), display: {} };
        assert.equal(instance.stateLabel, 'ledger-direct.paymentCard.state.refund.executed');

        instance.info = { status: status('settled'), display: {} };
        assert.equal(instance.stateLabel, 'ledger-direct.paymentCard.state.settled');
        assert.equal(instance.stateVariant, 'success');
    },
};

let failed = 0;

for (const [name, run] of Object.entries(cases)) {
    timers.clear();
    clipboard = { writeText: async () => {} };

    try {
        // eslint-disable-next-line no-await-in-loop
        await run();
        console.log(`ok      ${name}`);
    } catch (error) {
        failed += 1;
        console.log(`FAILED  ${name}\n        ${String(error && error.message).split('\n').join('\n        ')}`);
    }
}

// Not process.exit(): the report has to be written out before the run ends.
process.exitCode = failed === 0 ? 0 : 1;
