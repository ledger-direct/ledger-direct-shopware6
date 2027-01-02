# LedgerDirect for Shopware 6

[![CI](https://github.com/ledger-direct/ledger-direct-shopware6/actions/workflows/ci.yml/badge.svg)](https://github.com/ledger-direct/ledger-direct-shopware6/actions/workflows/ci.yml)
![Shopware](https://img.shields.io/badge/Shopware-6.6%20%7C%206.7-189eff)
![PHP](https://img.shields.io/badge/PHP-8.2%2B-777bb4)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE.md)

Accept XRP, RLUSD and USDC directly on the XRP Ledger — no payment processor, no custody, funds
land in the merchant's own wallet.

The plugin is the Shopware 6 adapter over
[`hardcastle/ledger-direct-core`](https://packagist.org/packages/hardcastle/ledger-direct-core), the
shared package that holds the XRPL and pricing logic. Everything platform-specific — the payment
handlers, order transaction states, the payment page, the settings cards, the scheduled task — lives
here; price conversion, the oracle set, the stablecoin registry and ledger sync live in the core and
are not reimplemented.

Project website: https://www.ledger-direct.com

![Payment Page](payment_page.png)

## Try it in five minutes

A complete Shopware 6.7 shop with the plugin, on the XRP Ledger and Xahau **testnets** — no Shopware
account, no real money. You need Docker and about 4 GB of disk.

```
git clone https://github.com/ledger-direct/ledger-direct-shopware6.git
cd ledger-direct-shopware6/dev/try
docker compose up -d --wait        # first start builds and sets up the shop: about three minutes
```

1. Open http://localhost:8091/ (German: http://localhost:8091/de/): the home page explains the demo
   and offers three hand-painted **miniatures** (2–4 EUR). They are demo articles, nothing is sold or
   shipped; their pictures and texts are not under the MIT licence, see
   [`dev/try/catalog/NOTICE.md`](dev/try/catalog/NOTICE.md). Put one in the cart and check out as a
   guest with *XRP on XRP Ledger*, *RLUSD*, *USDC*, *EURGH* or *XAH*.
2. The payment page shows the amount, the receiving account and the destination tag. Pay it from a
   testnet wallet — [Xaman](https://xaman.app/) in testnet mode or [Crossmark](https://crossmark.io/)
   — funded from the [XRP Testnet faucet](https://xrpl.org/xrp-testnet-faucet.html); RLUSD and USDC
   come from the [RLUSD faucet](https://tryrlusd.com/) and the [Circle faucet](https://faucet.circle.com/);
   XAH from the Xahau testnet faucet at [xahau-test.net](https://xahau-test.net/), with the wallet
   switched to the Xahau testnet. For testnet EURGH we know of no faucet. Send the amount exactly as shown, **with the destination tag**, or
   connect the wallet with the buttons on the page.
3. The page notices the payment within seconds and moves on to the order; the order's payment is
   *Paid* in the administration at http://localhost:8091/admin (demo login `demo` /
   `demo-ledgerdirect-1` — a local demo login, never reuse it).

On its first start the shop creates its own testnet wallet from the faucet and sets the trust lines
to the RLUSD, USDC and EURGH issuers on it, so all four assets can be paid right away (`docker compose logs
shopware` names the address). A stablecoin whose issuer is not on the testnet, as
happens for a while after a testnet reset, stays off by itself: the log names it, the others are
offered, and the next start tries again. XAH and EURGH on Xahau go to a second account that the shop makes and funds on the
Xahau testnet: one account per chain, because the same address is a different account there. The
seeds stay in the stack's volume, testnet only. When the testnet has been reset, the next start
notices and creates a new wallet. To receive into an address of your own instead — it then needs the
trust lines itself:

```
LD_TESTNET_ACCOUNT=r... docker compose up -d --wait
```

Setting `LD_TESTNET_ACCOUNT` later works too: the next `up` applies it to the existing shop.
It sets the XRP Ledger account only; Xahau keeps the shop's own account there, and every start
sets it again. If the Xahau testnet or its faucet does not answer, the Xahau settings stay as they were
(on a fresh shop: XAH off) and the next `up` tries again.
`LD_TRY_CURRENCY=USD` starts the storefront in US dollars instead of euros; the next `up` switches an
existing shop. EURGH is offered only in euros.
`LD_TRY_PORT` moves the shop off port 8091 (`LD_TRY_TLS_PORT` its https port, 8491, with a
self-signed certificate). `docker compose down` stops the stack and keeps the shop and its orders;
`docker compose down -v` resets everything, and the next `up` starts from a fresh shop.
The shop image is always built from your checkout; none is published, because dockware's base image
carries third-party tools under licences of their own. After a `git pull`, `docker compose up -d --wait`
builds the new state and updates the existing shop. The shop is [dockware](https://dockware.io/)'s
Shopware image, as in this plugin's CI; it is not an official Shopware or dockware image, and it is
for trying the plugin, not for production.

## How it works

A customer picks XRP, RLUSD or USDC at checkout; each is a payment method of its own. The order is
placed straight away with its transaction **Open** and the customer gets a payment page: the exact
amount, the shop's receiving address, and a **destination tag** unique to that order. The tag is what
ties an incoming ledger transaction back to the order, so one wallet address serves every customer.

The quote is fixed for a configurable window (five minutes by default). Reloading the page never
changes the amount; once the quote lapses the customer can ask for an updated one, and the
destination tag stays the same so a payment already in flight is not orphaned.

Payments are confirmed three ways, which is deliberate redundancy:

- the payment page polls while the customer is watching,
- a **check now** button for anyone who would rather not wait (and for browsers without JavaScript),
- a scheduled task that settles orders for customers who closed the page.

An order is credited only from the ledger's `delivered_amount`, only when what arrived covers the
requested amount, and — for stablecoins — only when the currency and issuer match. Several payments
in the quoted asset add up, so a customer who sent too little can send the rest. Anything else stays
open, and the payment page says why: it shows one of five states — waiting, expired, partial payment
(with the outstanding amount), wrong token (with the full amount still due), or paid — and updates
in place while the customer watches, without reloading.

The transaction state in the administration follows the ledger. **Paid** once the order is settled,
whether or not the customer is still looking at the page. **Paid partially** as soon as something
arrives that does not settle the order — also for a payment in another token or from another issuer,
where nothing is credited but money is there and Shopware has no closer state. The numbers behind
that state are on the **LedgerDirect card** of the order detail (tab *Details*, under the transaction
card): the payment's state in the core's six words, what was quoted (asset, amount, rate, receiving
account, destination tag, issuer for a token, quote validity), what arrived — naming the other token
and its issuer when it was the wrong one —, what is still due, and the transaction as a link to the
XRPL explorer. The card is read-only and computed on the server; it is the same payload the payment
page polls. A transaction the merchant closed by hand (cancelled, failed, refunded) is never reopened
by a late payment. And while a refund of the order's money is open or paid out, no payment sets the
transaction to **Paid** by itself: the sum would still count what went back. The card's state is then
*Refund in progress* or *Refund paid out*, with what arrived and nothing as still due, and the payment
page shows a notice instead of a payment request. A payment on the order after the refund was created,
in any asset, is the core's finding on the refund: the scheduled task looks for it while the refund is
open and for a week after it was paid out, the administration gets one notification of it, and the
refund shows it.

Under it, the card **Received payments** lists the ledger payments of every LedgerDirect transaction
of the order, each transaction with its own: when it arrived, the sender, the amount, and the
transaction as a link to the explorer. A cancelled or failed transaction is listed too, also when
Shopware shows another payment method's transaction as the current one, so a payment that arrived
after the shop gave up on an attempt is found here. A payment in another asset than the requested one
is listed and marked as not credited. The list is what the shop has synced from the ledger (payment
page, status endpoint, scheduled task), and only payments on the network the transaction was quoted
for.

Once a transaction is no longer open, only the scheduled task syncs its receiving account, so a
second payment on a paid order, or a payment on a cancelled attempt, shows up with the task's next
run. **Refresh** in the card fetches it now: the shop asks the ledger for the receiving account of
every LedgerDirect transaction of the order (the account each one was quoted for, also after the
configured one has changed), each account once and throttled like every sync, and shows the list
again. A transaction that is still open gets its state from what was found, as on the payment page,
and the LedgerDirect card above loads again; a transaction that is closed keeps its state. If a node
cannot be reached, the card shows what is stored and says that the list may not be up to date; a
click inside the throttle's five seconds asks no node and says nothing. The button needs no more
than the right to read the order (`POST /api/_action/ledger-direct/order/{orderId}/payments/refresh`,
which answers the list plus `sync`: `synced`, `throttled` or `failed`). A state it brings about is
recorded like one the scheduled task sets, without a user. Shopware's own state selection on the
page shows a new state once the order is opened again: the page works on a draft of the order,
taken when it was opened.

The page asks the server every 8 seconds. That endpoint syncs with the XRPL node at most once every
5 seconds per receiving account, whatever the number of customers waiting; in between it answers
from what is already stored. A guest order can poll too — the link carries the order's deep link
code, the same one Shopware uses for its guest order links, and no login is required.

## Requirements

- Shopware 6.6.5 or newer, or 6.7
- PHP 8.2 or newer, with the XMLWriter extension (on in a default PHP build), which the QR code
  of the payment page is drawn with
- An XRP Ledger account. Accepting RLUSD, USDC or EURGH additionally requires a **trustline** to the
  respective issuer on that account, or payments will fail on the ledger.
- For the Stellar preview (see Configuration): a Stellar account, with a trust line to Circle's
  issuer for USDC or EURC.
- For Xahau: a Xahau account, best one of its own (see Configuration), with a trustline of its own
  for EURGH.

## Installation

Three ways in; the result is the same plugin.

**With Composer**, from [Packagist](https://packagist.org/packages/hardcastle/ledger-direct-sw6) — the
way for a shop whose plugins are managed in `composer.json`, and the way Shopware recommends for
production. The core comes along as a dependency; the git tags are the versions:

```
composer require hardcastle/ledger-direct-sw6
bin/console plugin:refresh
bin/console plugin:install LedgerDirect --activate
bin/console assets:install
bin/console cache:clear
```

Updates are `composer update hardcastle/ledger-direct-sw6` followed by `bin/console plugin:update LedgerDirect`.

**As a zip** in the administration (Extensions → My extensions → Upload extension): the release zip
from the [GitHub releases](https://github.com/ledger-direct/ledger-direct-shopware6/releases). Installing
then installs the plugin's dependencies, the core and `bacon/bacon-qr-code`, from Packagist into the
shop — the plugin asks Shopware to run Composer for it
(`executeComposerCommands()`), because Shopware never loads a vendor directory shipped inside a
plugin — so the shop needs to reach the network during that step. In a **cluster setup**
(`shopware.deployment.cluster_setup: true`) Shopware skips that Composer step for every plugin;
there, install through Composer as above, or require `hardcastle/ledger-direct-core` and
`bacon/bacon-qr-code` in the shop's root `composer.json` before uploading the zip.

**From a checkout**, for development: clone this repository into `custom/plugins/LedgerDirect`, then

```
bin/console plugin:refresh
bin/console plugin:install LedgerDirect --activate
bin/console cache:clear
```

The core is installed into the shop as for the zip. The storefront and administration bundles are
committed, no build is needed.

Installing creates the payment methods and the tables for ledger data (synced transactions and the
destination-tag counter); activating the plugin switches the payment methods on, assigning them to
sales channels is still yours to do (see Configuration). Deactivating the plugin switches its payment
methods off, and activating it again switches all of them on, also one you had switched off yourself
before. An update leaves them as you set them. Uninstalling switches the payment methods off, keeps
them for the orders that carry them, and deliberately **keeps** the tables: the destination-tag
counter cannot be reconstructed, and reusing tags would match new orders against old payments.
The same holds for the two refund tables (`ledger_direct_xrpl_refund`, `ledger_direct_xahau_refund`),
which no screen of the shop uses yet: a refund's row holds what is nowhere on the ledger, such as
which order a payment was for and who confirmed where the money goes back to.

Updates run the plugin's migrations through Shopware's usual `plugin:update`.

## Configuration

Settings → Extensions → My extensions → LedgerDirect → Configure. One card per chain, plus the payment page.

**LedgerDirect – XRP Ledger**

| Setting | |
|---|---|
| Accept payments on the XRP Ledger | The chain as a whole. Off, none of its payment methods is offered at checkout. On for every installation that has a receiving address configured. |
| Use testnet | On by default. The receiving address must belong to the selected network. |
| Merchant wallet address, mainnet and testnet | The shop's receiving account on each network; the one for the selected network is used. Checked when saved: an address that is not an XRPL account is refused. |
| Enable RLUSD payments, Enable USDC payments, Enable EURGH payments | Whether the stablecoin payment methods are offered; the receiving account needs the trustline first. Off by default, EURGH only for orders in euros (see [EURGH](#eurgh)). XRP needs no switch. |
| Quote validity in seconds | How long a quoted amount stays fixed, on every chain. Default 300. |

**LedgerDirect – Xahau**

[Xahau](https://xahau.network) speaks the XRP Ledger's protocol on a network of its own, with XAH as
its native asset. Its payment methods are created with the plugin like the XRP Ledger's; the card's
switch is off by default, so nothing is offered until a merchant turns it on.

| Setting | |
|---|---|
| Accept payments on Xahau | Off by default. On, with a receiving account, XAH is offered, and EURGH once its switch below is on and the receiving account has a trustline to the issuer. |
| Use testnet | On by default. |
| Receiving account, mainnet and testnet | The address of your Xahau account (`r…`). Checked when saved. |
| Enable EURGH payments | Whether EURGH is offered on Xahau. Off by default, and only for orders in euros (see [EURGH](#eurgh)). |

Use an account of its own for Xahau. An address has the same form on Xahau and on the XRP Ledger, and
the same keys open the same address on both, so the plugin cannot tell from an address which network
it is meant for. The same account on both chains is accepted and written to the log as a warning. The
two chains never share data: Xahau has its own tables and its own destination tags, and a payment
sent on the wrong network is not matched to the order.

On Xahau the customer pays with a destination tag, as on the XRP Ledger. The QR code carries the same
payment request with the Xahau network named in it; Xaman then offers to switch networks if it is set
to another one. The buttons for browser wallets and wallet apps are not shown on a Xahau payment page.
XAH is priced from Coingecko and Bitrue, the one exchange it trades on, averaged like every oracle set;
Bitrue quotes USDT only, so a euro price rests on Coingecko alone.

**LedgerDirect – Stellar (Preview)**

Stellar support is complete and tested on the testnet, but shipped as a **preview**: not for
production use yet, and on the testnet only: the card's testnet toggle cannot be switched off while
Stellar is a preview, and a card that already says mainnet offers nothing there (open orders still
settle where they were paid). Until the card's switch is on, nothing of it shows anywhere — no payment
methods under Settings → Payment methods, nothing at checkout. Switching it on creates the XLM, USDC
and EURC payment methods; switching it off hides them at checkout again. The card can be removed from
the preview without a change for anyone who never switched it on.

| Setting | |
|---|---|
| Accept payments on Stellar (preview) | Off by default. On, with a receiving account, XLM is offered; USDC and EURC are offered as well once their switch below is on and the receiving account has a trust line to the issuer. |
| Use testnet | On by default. |
| Receiving account, mainnet and testnet | The public key of your Stellar account (`G…`). Checked when saved. |
| Enable USDC payments, Enable EURC payments | Circle's USDC and EURC. Off by default. Offered at checkout only while the receiving account has a trust line to the issuer; the plugin checks that through Horizon, cached. |

A payment method is offered at checkout only while its chain is on, has a receiving address and the
asset is enabled — and, for a Stellar issued asset, while the receiving account has its trust line.
The assets, the payment methods and the address format come from the core's `ChainCatalog`. On
Stellar the customer puts the order's **memo id** (memo type ID) on the payment where the XRPL uses a
destination tag; the QR code carries a SEP-7 payment request.

**LedgerDirect – Payment page**

| Setting | |
|---|---|
| Logo | What the payment page shows in its header: the theme's shop logo, a picture from the media library, or the first letter of the shop name. |
| Accent colour | The one colour of the payment page — buttons, countdown bar, destination tag — with white text on it, so it must be dark enough (contrast 4.5:1). Default `#1f5eff`; a lighter colour falls back to the default. |
| Xaman API key, WalletConnect project id | Public identifiers, optional. With the Xaman key, customers on a phone get an "Open in wallet app" button. With the WalletConnect project id, every customer paying on the XRP Ledger gets a "Pay with a wallet app (WalletConnect)" button (the wallet section is the XRP Ledger's: none on Xahau or Stellar, and none once the amount has expired): it shows a code to scan with a wallet app such as Joey Wallet, and the app is told the shop's name and favicon. Restrict both to your shop domain in the respective dashboard. Setup: [Setting up WalletConnect](#setting-up-walletconnect). |

Issuer addresses are not configurable. They are fixed in the core: a wrong issuer would send
customer funds to a dead trustline.

Then assign the payment methods to the sales channels that should offer them, under Settings →
Shop → Payment methods (and switch them on there if the plugin was installed without `--activate`).

The scheduled task `ledger_direct.settle_open_transactions` runs every five minutes on Shopware's
message queue, so a worker (`messenger:consume` or the admin worker) has to be running. Without it,
a customer who closes the payment page before their transaction confirms is only settled the next
time someone visits their payment page.

### EURGH

EURGH is a euro stablecoin issued by GateHub, on the XRP Ledger and on Xahau. One EURGH counts as one euro.

- **The receiving account needs a trustline to the issuer**, on each chain you take EURGH on: the one on the
  XRP Ledger does not count on Xahau. Until it is there, the payment method is not offered, and the
  configuration names the issuer's address under the receiving account.
- **Only for orders in euros.** EURGH has a price in euros and in no other currency, so a shop in another
  currency does not offer it, and neither does one whose customer switched to another currency.
- **Changing EURGH back into euros:** see GateHub.

EURGH is off until you switch it on: *Enable EURGH payments* on the chain's card. After an update, look at
the payment method itself too, under Settings → Shop → Payment methods: a new one can be inactive there.

### Setting up WalletConnect

With a WalletConnect project ID, XRP Ledger payment pages show "Pay with a wallet app (WalletConnect)" above the
browser wallets. The customer scans the code in WalletConnect's dialog with a wallet app on the phone, and the app
signs the payment. The project ID is your shop's own: LedgerDirect does not ship one, and every shop needs its own.
It comes from Reown, the company behind WalletConnect.

1. Sign in at [dashboard.reown.com](https://dashboard.reown.com), or create an account there.
2. Create a project with **New Project** and give it your shop's name.
3. Copy the project's **Project ID**, paste it into **WalletConnect project ID** in Settings → Extensions → My
   extensions → LedgerDirect → Configure, card "LedgerDirect – Payment page", and click **Save**. The ID is read from
   the global configuration (All Sales Channels) and applies to every sales channel: with several on different
   domains, put every domain on the project's allowlist (step 4).
4. In the project, open **Configuration**, go to **Domain**, click **+ Domain**, enter your shop's address as scheme
   and host (`https://shop.example.com`, a port only if the shop uses one) and click **Allowlist**. Add every other
   address the payment page is served from, such as a staging shop. Reown then refuses requests from other origins
   ("Invalid App Configuration"), so other sites cannot use your project ID; only `localhost` is always allowed, and
   while the list is empty, every origin is. A change to the list takes up to 15 minutes to apply.
5. Check it, at least 15 minutes after the last change to the allowlist: place an order, open the payment page and
   click **Pay with a wallet app (WalletConnect)**. A dialog with a code opens; scan it with a wallet app that
   supports the XRP Ledger over WalletConnect, such as Joey Wallet. The app shows your shop's name and the theme's
   favicon.

The project ID is public, like the Xaman API key: it is in the page source of every payment page. Without one, the
WalletConnect button is not shown; the Xaman code, the address and destination tag, and the browser wallets work as
before.

## Test payments

Leave *Use testnet* on and enter a testnet account as the testnet wallet address. Test accounts
come from the [XRP Testnet faucet](https://xrpl.org/xrp-testnet-faucet.html) for XRP, the
[RLUSD faucet](https://tryrlusd.com/) for RLUSD and the [Circle faucet](https://faucet.circle.com/)
for USDC; the receiving account needs the trustlines, the paying wallet needs the tokens.

For the Stellar preview, a testnet account comes from [Friendbot](https://laboratory.stellar.org/#account-creator?network=test)
(10 000 XLM); Circle's faucet above also serves USDC and EURC on the Stellar testnet. The customer
puts the order's **memo id** on the payment where the XRPL uses a destination tag; the QR code is a
SEP-7 payment request that a Stellar wallet reads with address, memo and amount.

For Xahau, a testnet account comes from the [Xahau testnet faucet](https://xahau-test.net)
(1 000 XAH). Set Xaman to the Xahau testnet to pay; it reads the QR code with address, destination
tag and amount.

## The payment page

After checkout the customer lands on `/ledger-direct/payment/{orderId}?deepLinkCode=…`, a storefront
page that keeps the theme's `<head>` and stylesheets but replaces the body: no header, navigation or
footer. The same controller answers the "check now"
button and the quote refresh; the page polls
`/store-api/ledger-direct/payment/check/{orderId}?deepLinkCode=…`, which returns the same payload as
every other LedgerDirect plugin (`INVARIANTS.md` in the core, "Payment status"), plus a `redirect`
URL once the order no longer waits for payment.

The page is about the order's current transaction, the newest one. When a customer changes the
payment method after the order (Shopware's "Change payment method" in the account, or the second try
after a failed payment), Shopware cancels the transaction and creates a new one: the page then shows
the new payment, with its own destination tag and amount. After a change to a payment method that is
not LedgerDirect's there is nothing left to pay here, and page and status send the customer to the
order page. The page's address carries the transaction it is for as `orderTransactionId`, and so do
its status check and its forms. A tab that still shows the payment from before the change is sent to
the order's payment page at its next check or reload, instead of going on with the address, tag and
amount of a cancelled attempt. An address without the parameter (a bookmark, the link in a mail) is
about the current transaction.

Behaviour and design come from [`@ledger-direct/payment-ui`](https://github.com/ledger-direct/ledger-direct-payment-ui),
the package every LedgerDirect plugin shares: the five payment states, the countdown, polling,
copy buttons, the QR code with address, destination tag and amount, the address and the tag as QR codes of their own, and browser wallets over
XRPL Connect (Crossmark, GemWallet, MetaMask Snap, Ledger, Otsu, Xyra, and Joey through the package's own adapter; Xaman and WalletConnect
with the identifiers above). `src/Resources/app/storefront/src/package.json` pins the package's
tag; `main.js` is the Shopware hull that registers the page as a storefront plugin, and the
template renders the package's markup contract (`src/README.md` there). Every sentence a customer
reads is in the template and the snippet files; nothing is rounded or reformatted in the browser.

The package's stylesheet is committed as `scss/payment-page.css` next to the plugin's SCSS: Shopware
compiles a plugin's SCSS on the server, in the merchant's shop, where `node_modules` does not exist.
To move to a new package version: change the tag in `package.json`, run `npm install` and
`npm run sync` in that directory, rebuild the storefront with Shopware's `bin/build-storefront.sh`
(after `bundle:dump`, or the plugin bundle is silently skipped) and commit
`src/Resources/app/storefront/dist/` together with the stylesheet copy. A unit test compares the
copy with the installed package.

The administration takes one module from the same package, the QR code of a refund's payment
request (`src/Resources/app/administration/package.json`). `src/Resources/public/administration/`
holds two builds of the same sources, both committed: Shopware 6.7 loads the Vite build (`.vite/` and
`assets/`), Shopware 6.6 the webpack build (`js/ledger-direct.js` and `css/ledger-direct.css`), and
neither loads the other's. After changing the tag there, or anything in the administration's sources
or snippets, run `npm install` in that directory and rebuild both, in this order: Shopware's
`bin/build-administration.sh` in a 6.7 shop, then in a 6.6 shop (the 6.7 build empties the directory
first; the 6.6 build leaves the Vite files alone, and `SHOPWARE_ADMIN_BUILD_ONLY_EXTENSIONS=1` spares
it rebuilding Shopware's own administration). Commit the directory. Unit tests check selected parts of
both built scripts against the sources (component names, routes, some texts), not all of it, and fail
when the 6.6 build is missing.

Without JavaScript the page still works: the amount, address and tag are server-rendered, and the
"Check payment now" button is a plain form. The QR code is drawn on the server with BaconQrCode, as
an SVG image inside `[data-ld-qr]`, from the payment request the page carries in
`data-ld-payment-uri`; with JavaScript the script draws its own code of the same request in its
place. The address and the tag as QR codes of their own need JavaScript.

## Headless / external front end

A shop whose front end is not Shopware's storefront — Shopware Frontends, a React or Nuxt app, an app —
places the order through the Store API and renders its own payment page. The plugin's Store API routes
answer it, under the sales channel's `sw-access-key` like every Store API call:

| Route | Answers |
|---|---|
| `GET /store-api/ledger-direct/payment/quote/{orderId}?deepLinkCode=…` | the values the payment page is built from: the flat fields from the first release and, under `page` (`schema_version` 1), the complete set — state, seconds left, the amounts as the page shows them, account, destination tag or memo id, issuer and currency code for a token, the payment request for the QR code, explorer base, accent colour, wallet-app identifiers. The same set the storefront's own page renders from |
| `POST /store-api/ledger-direct/payment/refresh/{orderId}?deepLinkCode=…` | a current quote, re-quoting an order whose quote has expired — the "quote expired" button; an order with a payment on record gets its current quote back unchanged; account and tag stay as they were unless the merchant changed the receiving account in between |
| `GET /store-api/ledger-direct/payment/check/{orderId}?deepLinkCode=…` | the payment status (`INVARIANTS.md` in the core, "Payment status", schema 2) plus `hash` once a payment is on record and `redirect` once the order no longer waits; polls the ledger, throttled |

Access is the order's `deepLinkCode` — the code behind the guest order link in the confirmation mail —
or the customer of the session, no login. A wrong code and another customer's order are answered
alike with 403; an order never quoted with LedgerDirect gets 404; a `quote` or `refresh` for an order
that no longer waits for a payment 410 (`check` carries the `redirect` for it). An expired quote is
handed out as the page shows it, `page.state` `expired`, and `refresh` makes a current one. All three
are about the order's current transaction: after the customer changed to a payment method that is not
LedgerDirect's, `quote` and `refresh` answer 410 and `check` a `redirect` to the order page. They take
an optional `orderTransactionId`, the id of the order transaction a page was built for. When that
transaction is no longer the order's current one, `check` answers a `redirect` to the order's payment
page (yours, where one is configured, with an empty `{returnUrl}`), and `quote` and `refresh` answer
410. `quote` and `refresh` name the transaction they answer for, as `orderTransactionId` next to
`orderId`. Keep it with the page you build from the quote and send it back on `check` (and on `quote`
and `refresh`, when you call them for that page). A page that is still open when the customer changes
the payment method elsewhere is then told so: its next `check` carries a `redirect` to the order's
payment page (yours, where one is configured), where a new `quote`, asked without the old id, is the
new payment with a new id. Without the id
a `check` is always about the current transaction, and an old page would show the status of the new
payment under the address, tag and amount of the cancelled one. While a refund of the order's money
is open or was paid out and the order still waits for payment, `quote` and `refresh` answer 409
`LEDGER_DIRECT__REFUND_IN_PROGRESS` (with `state` `open` or `executed`): show a notice instead of
payment instructions and do not poll. An order that no longer waits answers 410 as before, also once
the refund is booked and the transaction is "refunded". A page
that is already open is told by `check`, which then answers the state `refund` (with `refund` `open` or
`executed`, what arrived and nothing due) and a `redirect` to your order page. The three routes are described in the
Store API's OpenAPI document, `/store-api/_info/openapi3.json`, under the tag LedgerDirect. The Store API answers cross-origin requests with
Shopware's CORS headers, on these routes as on the core's.

The payment page package renders from `page` and polls `check`; pass the access key with
`startPaymentPage(root, { headers: { 'sw-access-key': … } })` (package 0.3.0), because the Store API
needs it where the storefront route did not.

**Where the customer is sent.** By default `handle-payment` answers the storefront's payment page
(`/ledger-direct/payment/{orderId}?returnUrl=…&deepLinkCode=…&orderTransactionId=…`, a relative path) and a payment arriving
after Shopware's payment token has expired lands on the storefront's order page. The card
"LedgerDirect - External front end" in the configuration moves both to your front end, **per sales
channel**: two URL templates, filled in URL-encoded, empty by default.

| Setting | Placeholders | Used |
|---|---|---|
| Payment page of the external front end | `{orderId}`, `{deepLinkCode}` required, `{returnUrl}` optional | the redirect `handle-payment` answers after the order |
| Order page of the external front end | `{deepLinkCode}` required, `{orderId}` optional | the `redirect` of `check` once the order no longer waits and the payment token has expired; while the token lives, `redirect` is Shopware's finalize route, which lands on the `finishUrl` you gave `handle-payment`, whatever its origin |

A template that is not an absolute `https://` URL or lacks a required placeholder is refused when saved:
without the code a guest could never open the page, and over plain `http://` the code and the payment
token in `{returnUrl}` would cross the wire in the clear (`http://` is accepted for `localhost`, `127.0.0.1`
and `.localhost`/`.test` names, a front end on the developer's own machine). Both targets come from the configuration alone, never from
the request or the payment token, so the payment page cannot become an open redirect. Set the templates
on the headless sales channel only; the storefront's channels keep their own pages.

## External services

Exchange rates come from the public APIs of Coingecko, Binance and Kraken, through the core. No
personal or payment data is sent to them; only the current rate is requested when a payment is
quoted or displayed, and rates are cached in the shop's object cache so a short outage of one
source does not interrupt checkout.

- Coingecko API: [Terms of Service](https://www.coingecko.com/en/terms), [Privacy Policy](https://www.coingecko.com/en/privacy)
- Binance API: [Terms of Use](https://www.binance.com/en/terms), [Privacy Policy](https://www.binance.com/en/privacy)
- Kraken API: [Terms of Service](https://www.kraken.com/legal), [Privacy Policy](https://www.kraken.com/privacy)

## Development

How the whole of LedgerDirect is tested across the core, the shared page package and the four
plugins — the layers, what each catches, the nightly end-to-end runs and the manual cases — is in
[`docs/testing.md` of the core](https://github.com/ledger-direct/ledger-direct-core-php/blob/master/docs/testing.md).
The manual cases for this plugin, by the core's case IDs, are in `tests/Manual/payment-status.md`.

The plugin is developed inside a Shopware installation (a dockware container in CI and locally);
the tests run with the shop's PHPUnit, from the plugin directory:

```
/var/www/html/vendor/bin/phpunit --testsuite Unit
/var/www/html/vendor/bin/phpunit --testsuite Integration
make phpstan
```

The unit suite builds the real core services and stubs only the edges the platform provides (a
PSR-18 client, the port implementations); the integration suite needs the booted shop and its
database and is offline by design. After a version bump in `composer.json`, run
`APP_ENV=test bin/console plugin:refresh` as well: the test environment has its own plugin registry.

To work against a local core checkout instead of the released version, add a path repository to the
*shop's* `composer.json` and require the branch; keep the plugin's own constraint on the released
version:

```
composer config repositories.ledger-direct-core path ../LedgerDirectCorePHP/ledger-direct-core-php
composer require hardcastle/ledger-direct-core:dev-master
```

### A cache that survives the request

The payment-status endpoint throttles ledger syncs per receiving account through `cache.object`, and
the core caches exchange rates in the same pool. Shopware's own `dev` configuration backs that pool
with the in-memory array adapter, so in a dev shop both are silently void: every poll is a node
request. Set `framework.cache.app` to `cache.adapter.filesystem` (or Redis) in
`config/packages/dev/` when you test the payment page in `APP_ENV=dev`. Production configurations
are unaffected. Each actual sync is logged at debug level as `LedgerDirect: ledger synced`, which
is how you see whether the throttle holds.

### Continuous integration and release

What runs depends on what changed: a `changes` job (`.github/actions/changes`, the same in every
LedgerDirect plugin repository) classifies the diff of a push or pull request. Every push and pull
request runs `.github/workflows/ci.yml`: `shopware-cli extension validate` (basic and
store-compliance checks as a gate, the full validation non-blocking) always, and both PHPUnit suites
in a dockware container unless only documentation changed: with Shopware 6.7 twice, with the newest
core the plugin allows and with the oldest, its own dependencies at their lowest versions, and with
Shopware 6.6 once, with the newest core. `try.yml` builds the try
stack in `dev/try` from the checkout when something the shop runs changed (code, Composer, `dev/try`),
smoke-tests it (`dev/try/smoke.sh`: catalogue, guest order, payment page, PS-01 and PS-07) and walks
the storefront in a real browser with XRP, RLUSD, USDC, EURGH and XAH (`dev/try/browser/visitor.mjs`); it
publishes no image. `e2e.yml` runs the end-to-end harness against that try stack, on the XRPL testnet
(every case but PS-10 a second time with the orders in EURGH) and then on the Xahau testnet (the harness switches the chain on for its run; PS-04 is skipped
there, Xahau having one issued asset and not two): on a version tag (every case but PS-10's 35-minute wait),
weekly on Monday at 02:17 UTC (every case on the XRPL testnet, on Xahau every case but PS-10) and
by hand. One CI treasury per chain, as repository
secrets (`LEDGERDIRECT_CI_XRPL_TREASURY_*`, `LEDGERDIRECT_CI_XAHAU_TREASURY_*`). It is not a merge
gate: the testnets are not deterministic. The stack also serves the
end-to-end harness locally as its `shopware` target (see the comment in `dev/try/compose.yaml`).

A release is a git tag that matches the `version` in `composer.json` (Shopware reads that field
for a plugin under `custom/plugins`; Packagist reads the tag). Pushing the tag runs `release.yml`:
it refuses a tag that does not match `composer.json`, builds the store zip from that commit with
`shopware-cli extension zip`, validates it, and publishes a GitHub release with the zip as its asset
and the tag's section of `CHANGELOG_en-GB.md` as its notes. Packagist picks the tag up on its own.
`.shopware-extension.yml` tells shopware-cli to ship the committed bundles as they are rather than
building the assets again, and leaves tests and tooling out; `.gitattributes` does the same for the
Composer dist archive. `CHANGELOG_en-GB.md` and `CHANGELOG_de-DE.md` are the changelogs the store
shows, so the English one needs its `# <version>` section before the tag.

`ci.yml` and `try.yml` each end in one job that sums up the others, *CI passed* and *Try passed*.
These two are the checks a merge into `master` requires. A job skipped on purpose (a pull request
that changes only documentation) counts as passed, a failed or cancelled one does not. `ci.yml` also
runs the whole suite every Monday.

The rules for `master` are a GitHub ruleset, kept in `.github/rulesets/master.json`: changes only
through a pull request, no approval needed, *CI passed* and *Try passed* green on its last commit,
merged as a squash or a merge commit; no force push, no deletion. Repository admins may merge a pull
request without the checks, never push to `master` directly. A change to the rules is a pull request
that changes the file; after the merge it is applied on GitHub (`gh api -X PUT
repos/<owner>/<repo>/rulesets/<id> --input .github/rulesets/master.json`, the first time `-X POST
repos/<owner>/<repo>/rulesets`). Every Monday, and on demand, `ci.yml` checks that the ruleset on
GitHub matches the file (`.github/rulesets/check.sh`). Who may bypass the rules is not part of that
check: GitHub shows the bypass list only to admins of the repository.

Tags have a ruleset of their own, `.github/rulesets/tags.json`: a tag can be created, never moved
or deleted, so a version on Packagist always stands for the same commit. It is applied and checked
the same way.

## Translations

English and German, as snippet files under `src/Resources/snippet/`.

## License

MIT — see [LICENSE.md](LICENSE.md).
