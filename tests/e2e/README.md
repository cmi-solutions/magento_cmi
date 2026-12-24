# Test bench

Two Magento shops (the lowest and highest version of this branch's package) and a mock of CMI, to test the module end to end without CMI credentials:

| Service | Address | |
| --- | --- | --- |
| `m2211` | http://localhost:8097 (admin: `/admin`) | Magento 2.2.11, PHP 7.1, MySQL 5.6 |
| `m2018` | http://localhost:8098 (admin: `/admin`) | Magento 2.0.18, PHP 5.6, MySQL 5.6 |
| `cmi-app` | http://localhost:8090/fim/est3Dgate | mock payment page (Approve / Decline / Cancel) |
| `cmi` | https://cmi.test/fim/api (inside the network) | mock XML API, HTTPS with a local CA the shops trust |

Admin login: `admin` / `Test-admin-2026` (test values of this bench only).

The shops are built from Magento's GitHub releases with Composer (no repo.magento.com keys). Magento 2.0 to 2.2 predate Composer 2, and Packagist no longer serves Composer 1: the images install with Composer 2 (2.2 LTS, the last one for PHP before 7.2.5) and `--no-plugins`, after `lock-plugins.php` lets the lock file's Composer 1 plugins (`magento-composer-installer`) declare Composer 2's plugin API (`COMPOSER_PREPARE`); they never run, and every package stays as Magento released it. These Magento versions read `vendor/composer/installed.json` with their own Composer library (1.0 to 1.4), so `install.sh` first writes it in Composer 1's format (`installed-v1.php`). PHP before 7.2 gets the `mcrypt` extension Magento 2.0 to 2.2 require. Older PHP images use Debian releases that are now only on archive.debian.org. The shops have no sample data and no search engine: the search modules are disabled, so category pages and the storefront search don't work, but product pages, the cart, the checkout, orders and the admin do. The test product is at `/cmi-test-product.html`.

The mock signs its results with its own implementation of CMI's ver3 signature (`mock/signature.php`, written from CMI's specification, not the module's code), echoes the form's fields as CMI does, replaces `rnd`, puts `callbackCall=true` under its signature in both copies of a result (the customer's browser copy and its server callback, which differ only by `rnd` and the signature, as on CMI's platform in December 2026; `gateway_fix=1` on `/mock/pay` puts it in the server callback only, as the change requested from CMI would), ends its server callback's body with a line feed outside the signature as CMI does, sends the same message again on `/mock/callback` (CMI's "Reessayer"), and keeps its transactions in a file inside its container, so captures, voids, refunds and status queries behave like CMI's. Never deploy it.

`configure.php` writes the bench's addresses into the deployment's allow-list (`app/etc/env.php`, `cmi_payment/allowed_hosts`: `cmi.test` and `http://localhost:8090`): the module uses no other host than CMI's unless the deployment lists it.

## Use

```
cd tests/e2e
docker compose up -d --build     # first start builds the two images (several minutes each)
./install.sh m2211               # once per shop: installs Magento (also m2018)
./run.sh                         # deploy the working tree, configure, run every scenario on both shops
./run.sh m2211                   # one shop
docker compose exec -u www-data m2211 php /cmi-tests/harness.php manual currency   # some scenarios
CMI_PACKAGE=/path/to/cmi_magento_v2.0.0-magento2.0.zip ./run.sh   # test a release zip instead of the working tree
CMI_LEGACY_ZIP=/path/to/magento2_ecom_cmi_v1.3.zip ./upgrade.sh m2018   # upgrade test from 1.3 (CMI's kit for Magento 2.0 to 2.2)
docker compose down -v           # remove everything
```

`configure.php` sets the module up against the mock (Complete Kit, automatic confirmation; pass `mode=manual`, `kit=standard` to change it), MAD base currency with EUR (1 EUR = 10.8 MAD), Morocco, flat-rate shipping, e-mails off, and the test product.

## Scenarios (`harness.php`)

| Scenario | Checks |
| --- | --- |
| `automatic` | order awaiting payment, order number with the Order ID prefix = CMI OrderId, payment record, signed form accepted by the mock, `ACTION=POSTAUTH`, invoice paid, order e-mail after payment, repeated / tampered / unsigned callbacks, the browser's copy posted to the callback address after payment changes nothing, result page and its link, partial refund (status and grid: Partially refunded) then full refund with credit memos |
| `manual` | pre-authorization with an open authorization, Invoice > Capture Online (PostAuth), second capture refused, Cancel voids on CMI |
| `decline` | declined payment, Pay again (a POST form with the form key), approved retry, late decline ignored |
| `browser-first` | lost callback, the customer's return records the result: automatic (captured through the API, then CMI's late callback answered APPROVED), manual (pre-authorized), declined (Pay again; a repeated decline adds nothing), Standard Kit (pre-authorized) |
| `cancel` | Cancel on CMI's page: a confirmation page, the order cancelled only by its POST (form key); not once paid; wrong key |
| `foreign` | another website's transaction under the same OrderId is reported, never used |
| `pending` | lost callback found by the automatic check, abandoned order cancelled, next check planned |
| `back-office` | refund made in the CMI back office blocks a refund until Check CMI records it; capture made in the back office invoices the order and closes Magento's authorization |
| `currency` | EUR order charged in MAD, only the MAD amount sent, credit memo in the base currency |
| `names` | names in Arabic only refused at checkout |
| `availability` | CMI offered, and hidden when disabled |
| `standard-kit` | Standard Kit: no automatic checks, callback captures, Capture Online and online refunds refused with guidance, Cancel only in Magento |
| `void` | the order page's Void button voids on CMI and closes Magento's authorization |
| `late-approval` | a payment approved after the order was cancelled is not captured, and Void at CMI voids it |
| `pay-again-account` | Pay again in the customer's order details, not once paid |
| `replay` | the customer's copy of CMI's result reaches the callback first: CMI's own callback still gets `ACTION=POSTAUTH` and captures; capture check captures through the API, or puts the order on hold |
| `test-mode` | test platform shown at checkout, on the paid order and in an admin system message; none of it in production |
| `settings-hosts` | only CMI's https hosts accepted for its addresses; others only when `app/etc/env.php` lists them or allows custom hosts (never the database alone) |
| `encoded-oid` | an OrderId rewritten with HTML entities keeps its signature but resolves only to its own order; malformed OrderIds refused |
| `admin-actions` | the CMI actions (orders grid, CMI tab): actions offered per payment state, Confirm (captured, invoiced, refused twice), Refund of 50 (Partially refunded) then of the rest (order closed), over-refund refused, Void (voided, order cancelled), Refund of everything at once (items refunded, order closed) |
| `captured-status` | "Order status after capture": the choices (Suspected Fraud never), Custom refused without a name, created in the Processing state, renamed; captured orders get the chosen status, also when confirmed later; without an Order ID prefix the CMI OrderId is the order number |

`admin-acl.php` (run in a shop: `docker compose exec -u www-data m2211 php /cmi-tests/admin-acl.php`) logs in temporary admin users: a role that may only view orders is denied Check CMI, Void at CMI and credit memos, and Magento's Void does not void on CMI; a role allowed to cancel orders can; with every CMI permission, the orders grid draws the CMI actions as buttons (Check CMI and Refund for a captured payment), the Refund window loads its form, and a refund from it makes the order Partially refunded.

## Security scenarios (`security.php`)

`docker compose exec -u www-data m2211 php /cmi-tests/security.php [scenario ...]` — every check states the safe behaviour, so on a vulnerable module it fails and its detail shows what happened instead. A known gap that only CMI can close is printed as `GAP` and counted apart ("known gaps (need CMI)"); it does not fail the run while it reproduces. They build what a customer can obtain (their own signed payment form, their own signed results) and try to make an order look paid with it; against this bench only.

| Scenario | Checks |
| --- | --- |
| `forged-form` | the shop's payment form, its fields renamed into an approval (the signature still valid), refused at `/cmi/payment/callback`, `/cmi/payment/return` and `/cmiecom/index/notify`, Standard and Complete Kit, automatic and manual |
| `forged-form-address` | the testing team's variant: the billing street "00" and company "504" renamed into `ProcReturnCode` and `currency`, `oid` into `ReturnOid`, at the three addresses in the four configurations; on the fixed module the values are labelled, so it cannot be built |
| `form-replay` | the payment form posted unchanged as a callback |
| `forged-decline` | a declined result renamed into an approval |
| `browser-copy` | CMI's result as the customer's browser receives it, posted to the server callback address when CMI's own callback never came. Standard Kit, automatic: **known gap** (H-1, needs CMI), reported as `GAP` while it reproduces and as a failure if it stops reproducing; Complete Kit, automatic: captured at CMI after the capture check; manual: no invoice without a capture |
| `browser-copy-gateway-fix` | the same with CMI's requested change (`callbackCall` in the server callback only): the copy is not taken as CMI's callback, and CMI's own callback still captures |
| `notify-browser` | a browser's post (Origin, Referer, Sec-Fetch-Mode) to the 1.x address `/cmiecom/index/notify` gets a page, never `ACTION=POSTAUTH`; a post without them (CMI's callback) still gets the text answer |
| `cross-order` | the approval of a cheap order used for a dearer one |
| `pay-less` | no customer value could be renamed into the amount CMI charges |
| `ownership-amount` | right TransId, wrong amount: Confirm refused, a partial back-office capture not recorded as payment in full |
| `lock-wait`, `lock-owner` | a callback while another operation holds the payment: retryable 503, nothing changed; an expired holder can neither write nor release the new holder's lock |
| `links` | result, cancel and Pay again tokens bound to their action, order and attempt, with an expiry; the result link redirects to a page without its token (no-store, no referrer); repeated wrong keys answered 429 |
| `runtime-url`, `migration-url` | an address that is not CMI's, written straight into the configuration or carried over from 1.x, is never used: no credentials sent |
| `duplicates`, `concurrent`, `earlier-attempt` | the same result again, four at once, or an earlier attempt's result: one invoice, nothing undone |
| `malformed`, `transid-reuse` | signed approvals with a bound field missing or sent twice, another merchant id, or another order's TransId |
| `unbound` | results of payments started before the update: read from CMI's API (Complete Kit), or left for the merchant (Standard Kit) |

`upgrade.sh` removes version 2 and its data from a shop, installs 1.x (1.3 here, CMI's kit for Magento 2.0 to 2.2; its zip holds `cmiecom/`, 1.4's `cmi/cmiecom/`) with 1.x settings (plain-text secrets, a website-level Client ID) and two 1.x orders, then updates as the README says (delete `app/code/cmi/cmiecom`, install 2.0.0, `setup:upgrade`) and checks the settings migration, the order statuses, Check CMI on the order paid with 1.x, and a 1.x payment answered by CMI after the update at the 1.x callback address.
