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

The mock signs callbacks with the module's own signature code and keeps its transactions in a file inside its container, so captures, voids, refunds and status queries behave like CMI's. Never deploy it.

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
| `automatic` | order awaiting payment, order number with the Order ID prefix = CMI OrderId, payment record, signed form accepted by the mock, `ACTION=POSTAUTH`, invoice paid, order e-mail after payment, repeated / tampered / unsigned callbacks, result page and its key, partial refund (status and grid: Partially refunded) then full refund with credit memos |
| `manual` | pre-authorization with an open authorization, Invoice > Capture Online (PostAuth), second capture refused, Cancel voids on CMI |
| `decline` | declined payment, Pay again, approved retry, late decline ignored |
| `browser-first` | lost callback, the customer's return records the result: automatic (captured through the API, then CMI's late callback answered APPROVED), manual (pre-authorized), declined (Pay again; a repeated decline adds nothing), Standard Kit (pre-authorized) |
| `cancel` | Cancel on CMI's page without and after payment, wrong key |
| `foreign` | another website's transaction under the same OrderId is reported, never used |
| `pending` | lost callback found by the automatic check, abandoned order cancelled, next check planned |
| `back-office` | refund made in the CMI back office blocks a refund until Check CMI records it; capture made in the back office invoices the order and closes Magento's authorization |
| `currency` | EUR order charged in MAD, both amounts sent, credit memo in the base currency |
| `names` | names in Arabic only refused at checkout |
| `availability` | CMI offered, and hidden when disabled |
| `standard-kit` | Standard Kit: no automatic checks, callback captures, Capture Online and online refunds refused with guidance, Cancel only in Magento |
| `void` | the order page's Void button voids on CMI and closes Magento's authorization |
| `late-approval` | a payment approved after the order was cancelled is not captured, and Void at CMI voids it |
| `pay-again-account` | Pay again in the customer's order details, not once paid |
| `replay` | the customer's copy of CMI's result reaches the callback first: CMI's own callback still gets `ACTION=POSTAUTH` and captures; capture check captures through the API, or puts the order on hold |
| `test-mode` | test platform shown at checkout, on the paid order and in an admin system message; none of it in production |
| `settings-hosts` | only CMI's https hosts accepted for its addresses, unless the deployment allows others |
| `encoded-oid` | an OrderId rewritten with HTML entities keeps its signature but resolves only to its own order; malformed OrderIds refused |
| `admin-actions` | the CMI actions (orders grid, CMI tab): actions offered per payment state, Confirm (captured, invoiced, refused twice), Refund of 50 (Partially refunded) then of the rest (order closed), over-refund refused, Void (voided, order cancelled), Refund of everything at once (items refunded, order closed) |
| `captured-status` | "Order status after capture": the choices (Suspected Fraud never), Custom refused without a name, created in the Processing state, renamed; captured orders get the chosen status, also when confirmed later; without an Order ID prefix the CMI OrderId is the order number |

`admin-acl.php` (run in a shop: `docker compose exec -u www-data m2211 php /cmi-tests/admin-acl.php`) logs in temporary admin users: a role that may only view orders is denied Check CMI, Void at CMI and credit memos, and Magento's Void does not void on CMI; a role allowed to cancel orders can; with every CMI permission, the orders grid draws the CMI actions as buttons (Check CMI and Refund for a captured payment), the Refund window loads its form, and a refund from it makes the order Partially refunded.

`upgrade.sh` removes version 2 and its data from a shop, installs 1.x (1.3 here, CMI's kit for Magento 2.0 to 2.2; its zip holds `cmiecom/`, 1.4's `cmi/cmiecom/`) with 1.x settings (plain-text secrets, a website-level Client ID) and two 1.x orders, then updates as the README says (delete `app/code/cmi/cmiecom`, install 2.0.0, `setup:upgrade`) and checks the settings migration, the order statuses, Check CMI on the order paid with 1.x, and a 1.x payment answered by CMI after the update at the 1.x callback address.
