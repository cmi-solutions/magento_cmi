# CMI payment module for Magento 2

A Magento 2 payment module for [CMI](https://www.cmi.co.ma/) (Centre Monétique Interbancaire, Morocco). Customers pay by bank card on CMI's secure 3-D Secure page, and merchants can confirm, void, refund and check payments directly from the Magento order page.

Updating from version 1.x (`cmi_cmiecom`)? Read [Update from version 1.x](#update-from-version-1x) and the [changelog](CHANGELOG.md) first: version 2.0.0 changes how some things work.

## Which version do I need?

There is one package per group of Magento versions. Download the one matching your shop from the **[releases](https://github.com/cmi-solutions/magento_cmi/releases)**: Magento (Composer) refuses to install a package made for other versions.

| Your Magento | PHP | Branch | Release | File to download |
| --- | --- | --- | --- | --- |
| 2.4.0 to 2.4.9 | 7.3, 7.4, 8.1 to 8.5 | [`version_2.4`](https://github.com/cmi-solutions/magento_cmi/tree/version_2.4) | `v2.0.0-magento2.4` | `cmi_magento_v2.0.0-magento2.4.zip` |
| 2.3.0 to 2.3.7 | 7.1 to 7.4 | [`version_2.3`](https://github.com/cmi-solutions/magento_cmi/tree/version_2.3) | `v2.0.0-magento2.3` | `cmi_magento_v2.0.0-magento2.3.zip` |
| 2.0.0 to 2.2.x | 5.6 to 7.2 | [`version_2.0`](https://github.com/cmi-solutions/magento_cmi/tree/version_2.0) | `v2.0.0-magento2.0` | `cmi_magento_v2.0.0-magento2.0.zip` |
| Magento 1 | | a separate module (coming) | | |

This branch is the **Magento 2.0.0 to 2.2.x** package (Magento Open Source / Community Edition and Magento Commerce), tested on Magento 2.2.11 (PHP 7.1) and 2.0.18 (PHP 5.6). Magento 2.0 also ran on PHP 5.5, which this package does not support: use PHP 5.6 or 7.0, which Magento 2.0 supports too.

## Features

- **Secure hosted payment:** customers enter their card details on CMI's 3-D Secure page, never on your shop.
- **Test and production platforms:** one setting switches between CMI's test platform and real payments; the settings page and every order show when the shop is in test mode.
- **Automatic or manual capture:** capture the payment immediately, or pre-authorize it and confirm it later.
- **CMI actions in the orders grid** (Complete Kit): a **CMI actions** column shows, for each order, the buttons **Check CMI** (always), **Confirm** and **Void** for a pre-authorized payment, and **Refund** for a captured one (a window to enter the amount: all of it or a part). The same buttons are in the order's **CMI payment** tab. They work through Magento's own invoice, cancellation and credit memo, so Magento's **Invoice > Capture Online**, **Cancel** and online **Credit Memo** do the same.
- **Order status after capture of your choice:** Processing, Paid, Delivered, Waiting CMI validation, or **Custom** (your own status, named in the settings).
- **Payments in MAD:** orders in other currencies are converted to MAD, show both amounts on CMI's page, and are refunded using the rate applied at payment.
- **One order number everywhere:** the CMI OrderId is the Magento order number. With an **Order ID prefix**, new orders are numbered with it (for example `SHOP1-000000123`), in Magento and at CMI alike.
- **Results recorded even when CMI can't call the shop:** the customer's return from CMI's page (signed by CMI) records a declined payment, a pre-authorization, or, in automatic confirmation with the Complete Kit, captures an approved payment through the CMI API.
- **Refund statuses:** after a partial refund the order is **Partially refunded**; once fully refunded it is **Closed**.
- **Redirect page:** a loader while the customer is sent to CMI's payment page.
- **Safe with several websites:** if one CMI account is used by several websites, the module never acts on another website's payment.
- **Stays in sync with the CMI back office:** a payment confirmed, voided or refunded in the CMI back office updates the order when you click **Check CMI**.
- **Automatic status checks** (Complete Kit) of orders left awaiting payment, with Magento's cron.
- **Old pre-authorization warning:** before confirming a pre-authorization older than 5 days, you're advised to inform the customer, to reduce the risk of chargebacks.
- **"Pay again"** for customers whose payment was declined or not completed, on the result page and in their account's order details.
- **English, French and Arabic.**
- **Multi-website:** each website has its own CMI credentials.

## Installation

### 1. Download the module

1. Open the **[releases](https://github.com/cmi-solutions/magento_cmi/releases)** and pick the newest one for your Magento version: for Magento 2.0 to 2.2, its name ends with **`-magento2.0`**.
2. Under **Assets**, click **`cmi_magento_vX.Y.Z-magento2.0.zip`** (for example `cmi_magento_v2.0.0-magento2.0.zip`) to download it.

> [!IMPORTANT]
> Don't download **Source code (zip)** or **Source code (tar.gz)**: they contain the whole project, not the module.

### 2. Install it in Magento

The zip contains the folder `app/code/CMI/Payment`. Unzip it **in your Magento root folder** (the folder that contains `app`, `bin` and `pub`), then run, from that folder:

```
php bin/magento module:enable CMI_Payment
php bin/magento setup:upgrade
php bin/magento setup:di:compile
php bin/magento setup:static-content:deploy
php bin/magento cache:flush
```

(`setup:di:compile` and `setup:static-content:deploy` are only needed in production mode. On Magento 2.2 in developer or default mode, `setup:static-content:deploy` needs `-f`.)

With Composer, the package is `cmi/module-payment`, from this repository.

## Configuration

Go to **Stores > Configuration > Sales > Payment Methods > CMI - bank card payment**. A new installation starts on CMI's **test** platform: see [Test mode](#test-mode) before taking real orders. The box at the top of the settings lists what still prevents payments (missing credentials, MAD rate, HTTPS, cron).

| Setting | |
| --- | --- |
| Enabled | Offers CMI at checkout. |
| Payment title, Payment description | Shown at checkout (per store view). |

### Connection to CMI

| Setting | |
| --- | --- |
| CMI platform | **Test** (no real payment) or **Production** (real payments). |
| Client ID | Provided by CMI, for example `600XXXXXX`. |
| Store key (hash key) | The secret key set in your CMI merchant center. It must not contain the word "SKS". Once saved, it is never shown again. |
| Payment page URL | Leave empty: the platform's address is used (`https://payment.cmi.co.ma/fim/est3Dgate` or `https://testpayment.cmi.co.ma/fim/est3Dgate`). Enter one only if CMI gives you another address. Only CMI's own addresses (`cmi.co.ma`) are accepted here and for the CMI API URL: card details and the API password go there. A developer can allow other hosts (a proxy, a test mock) in `app/etc/env.php` only: list them under `'cmi_payment' => ['allowed_hosts' => ['proxy.example.com']]` (https on port 443; a full origin such as `http://localhost:8090` for a test bench), or allow any https host with `php bin/magento config:set --lock-env payment/cmiecom/allow_custom_hosts 1`. The same setting in the database is ignored, and an address that is not allowed is never used, even if it is written straight into the configuration. |

### Payment setup

| Setting | |
| --- | --- |
| CMI kit | **Standard Kit:** the merchant manages payments in the CMI back office. **Complete Kit:** also confirm, void, refund and check payments from Magento, and orders left awaiting payment are checked automatically. It needs the API credentials provided by CMI. |
| CMI API URL, API username, API password | Complete Kit only, provided by CMI. Leave the URL empty to use the platform's (`https://payment.cmi.co.ma/fim/api`). |
| Payment confirmation | **Automatic:** the payment is captured as soon as the customer pays. **Manual:** the payment is only pre-authorized; confirm it later. |
| Order status after capture | Status of an order once its payment is captured: **Processing** (default), **Paid**, **Delivered**, **Waiting CMI validation**, any other status you assigned to the Processing state, or **Custom**: enter its name in **Custom status name** and save to create your own status (rename it there later). All are statuses of Magento's Processing state, so invoices, shipments and credit memos work as usual. |
| Automatic redirect | Sends customers back to the shop as soon as the payment is finished. |
| Payment page language | The store's language, or always French, English or Arabic. |
| Order ID prefix | Optional. Starts the numbers of new orders (all payment methods), for example `SHOP1-000000123`, which is also the OrderId in the CMI back office. Useful when several shops or websites use the same CMI account: give each a different prefix. Leave empty to keep Magento's order numbers. Orders placed before keep their numbers (CMI receives them with the prefix). |

### Currencies

CMI charges in MAD. With MAD as base currency, orders in other display currencies are charged their MAD amount. With another base currency, add MAD to the allowed currencies and set its rate in **Stores > Currency Rates**: CMI is not offered for an order whose amount can't be converted to MAD.

## How orders and payments work

| What happens | Order status |
| --- | --- |
| The customer clicks **Place Order**: the order is created and the customer is sent to CMI's page | **Awaiting CMI payment** (Pending Payment state). The order e-mail is sent once CMI approves the payment |
| CMI approves the payment, automatic confirmation | Invoiced and paid, status **Processing** (or the one chosen) |
| CMI approves the payment, manual confirmation | **CMI payment authorized (to confirm)**: **Confirm** it before shipping |
| CMI declines the payment | **CMI payment declined**: the customer can pay again |
| The customer clicks **Cancel** on CMI's page | Cancelled, if CMI shows no payment |

| To... | Do this (Complete Kit) | Standard Kit |
| --- | --- | --- |
| Confirm a pre-authorization | **Confirm** in the **CMI actions** column of the orders grid or in the order's CMI payment tab: the payment is captured on CMI and the order invoiced (same as **Invoice** with **Capture Online**) | Confirm it in the CMI back office, then Invoice with **Capture Offline** |
| Void a pre-authorization | **Void** in the CMI actions: voided on CMI and the order cancelled, items back in stock (same as **Cancel**) | Void it in the CMI back office, then **Cancel** |
| Refund | **Refund** in the CMI actions: a window to enter the amount (the whole remaining amount by default; less for a partial refund); a credit memo is created and the amount refunded on CMI. The order becomes **Partially refunded**, or **Closed** once all is refunded | Refund it in the CMI back office, then **Refund Offline** |
| Read the state at CMI | **Check CMI** in the CMI actions (or the mass action for several orders) | The CMI back office |

The CMI actions are shown to admin users with the **CMI payment** permission (Stores > User Roles: Sales > Operations > Orders > Actions); Confirm, Void and Refund also need Magento's own Invoice, Cancel and Credit Memos permissions. The **CMI payment** tab of each order shows its CMI OrderId, the amount charged in MAD, the card, the state at CMI and the payment's history.

## Test mode

Test the module on CMI's test platform before taking real orders. No card is charged.

1. Ask CMI for **test credentials** (test Client ID, store key and, for the Complete Kit, API credentials) and the **test cards** to use with them.
2. Choose **CMI platform: Test** and enter the test credentials. The settings page then shows a "Test mode" warning, and each order's CMI payment tab shows a **Test mode** badge.
3. Place orders and pay with the test cards: an approved payment, a declined payment, and a click on **Cancel** on CMI's page. With the Complete Kit, try the CMI actions: Confirm, Void, Refund (full and partial) and Check CMI.

   CMI's test platform should reach your shop too (see [Callback address](#callback-address)). On a shop it cannot reach, such as one on `localhost`, the result is recorded when the customer comes back from CMI's page; if the customer closes the page before, use **Check CMI** (Complete Kit).
4. When everything works, choose **CMI platform: Production**, enter your production credentials, and save.

> [!WARNING]
> Orders paid in test mode were not really paid. Cancel them before opening the shop.

## Callback address

CMI calls your shop after each payment to report the result (server to server). The module sends its addresses to CMI with every payment, so there is nothing to type in the CMI merchant center:

| Address | Used for |
| --- | --- |
| `https://<your-shop>/cmi/payment/callback` | CMI's callback (server to server) |
| `https://<your-shop>/cmi/payment/return` | The customer's return from CMI's page (shows the result) |
| `https://<your-shop>/cmi/payment/cancel` | The **Cancel** link on CMI's page |

Your shop must use **HTTPS** and be **reachable from the internet** (not behind a login or an IP filter). If CMI cannot reach it, orders stay **Awaiting CMI payment** until **Check CMI** or the automatic checks (Complete Kit) update them.

## Automatic checks

With the Complete Kit, an order left **Awaiting CMI payment** is checked with CMI about 15 minutes, 1 h 15 and 7 h 15 after the customer was sent to CMI, by Magento's cron (job `cmi_payment_pending_checks`, every 5 minutes): make sure [Magento's cron](https://experienceleague.adobe.com/en/docs/commerce-operations/configuration-guide/cli/configure-cron-jobs) runs. A pre-authorized payment moves the order to **CMI payment authorized (to confirm)**, a captured one invoices it, and an order still not paid at the last check is cancelled. These checks only read CMI's records: they never confirm, void or refund.

**Capture check.** In automatic confirmation, CMI captures a payment only when it receives the shop's answer to its callback. If that answer never reached CMI (for example the callback timed out), the order would be invoiced while the money is only reserved. So with the Complete Kit, every payment captured from a callback is checked with CMI about 5 minutes later (then 1 h and 6 h later if CMI can't be reached): a payment still only pre-authorized is captured through the CMI API, and one that can't be captured puts the order **On Hold** with a comment, so that it is not shipped unpaid. To answer CMI's callback quickly, turn on **Stores > Configuration > Sales > Sales Emails > General Settings > Asynchronous sending**.

Magento itself also cancels orders left in Pending Payment for 8 hours (Stores > Configuration > Sales > Sales > Orders Cron Settings > Pending Payment Order Lifetime).

## Update from version 1.x

Version 1.x was installed in `app/code/cmi/cmiecom` as the module `cmi_cmiecom`. Version 2.0.0 is the module `CMI_Payment`, in `app/code/CMI/Payment`. To update:

1. Put the shop in maintenance mode: `php bin/magento maintenance:enable`.
2. Delete the folder `app/code/cmi/cmiecom` (both versions must never be installed together).
3. Unzip version 2.0.0 in the Magento root folder and run the commands of [Installation](#2-install-it-in-magento).
4. `php bin/magento maintenance:disable`.

Your settings are moved to the new ones during `setup:upgrade` (the store key and API password are encrypted), and orders paid with 1.x keep working: **Check CMI**, refunds and the CMI payment tab work on them too. Payments started with 1.x just before the update are still recorded when CMI answers.

## Troubleshooting

- **CMI is not shown at checkout:** see the box at the top of the CMI settings. Usually the Client ID or store key is missing, or the cart's currency can't be converted to MAD.
- **"To pay by card with CMI, please enter your name in Latin letters":** CMI only receives names in Latin letters; the customer must edit their billing address.
- **CMI's page refuses the payment, or the payment history shows "invalid signature":** the store key is not the one set in your CMI merchant center, or the Client ID and store key are from different platforms (test and production).
- **The order stays Awaiting CMI payment:** CMI could not reach your shop and the customer did not come back from CMI's page. Check the [callback address](#callback-address) requirements, then use **Check CMI**.
- **Confirm, Void or Refund are missing or refused:** they need the Complete Kit with its API credentials. With the Standard Kit, do them in the CMI back office and use Magento's offline options.
- Technical messages are written to `var/log/cmi_payment.log`, and each payment's history is in the **CMI payment** tab of its order.

## Uninstallation

Disable the module (`php bin/magento module:disable CMI_Payment`, then `setup:upgrade`), and delete `app/code/CMI/Payment`. The CMI payment history and the order statuses stay in the database; orders always stay. With a Composer installation, `php bin/magento module:uninstall CMI_Payment --remove-data` also deletes the payment history and the CMI settings.

## Support

- **Your CMI merchant account** (credentials, test cards, store key): contact CMI through [www.cmi.co.ma](https://www.cmi.co.ma/).
- **The module:** open an issue on [github.com/cmi-solutions/magento_cmi](https://github.com/cmi-solutions/magento_cmi/issues), with your Magento and PHP versions, the module version and the messages of `var/log/cmi_payment.log` (never send your store key or API password).

## License

Released under the [Academic Free License 3.0 (AFL-3.0)](LICENSE).

## Development

```
php tests/run-tests.php
php tools/i18n-check.php
```

run the unit tests of the signature, API, payment-state, ownership and currency rules, and check that every text is translated (French and Arabic, same placeholders).

`tests/e2e` holds a test bench with Magento 2.2.11 and 2.0.18 and a mock of CMI (payment page and XML API); see [tests/e2e/README.md](tests/e2e/README.md).
