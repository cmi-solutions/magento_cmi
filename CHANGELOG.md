# Changelog

## 2.0.1

A security and reliability update over 2.0.0, recommended for all installations. It does not change how you use the module, and your settings are kept.

### Before you update

- Install over 2.0.0 as usual: unzip in Magento's root folder, then run `bin/magento setup:upgrade` and `bin/magento cache:flush`. `setup:upgrade` applies the database changes 2.0.1 needs for the new safeguards.
- After updating, test a payment, a confirmation and a refund on CMI's test platform.

### Security and reliability

- Stronger authentication of CMI payment results, so only a genuine CMI response can change an order's payment state, and a customer's browser return can no longer, on its own, mark an order paid.
- Protection against replayed, duplicated or out-of-order results, and against a result from one payment being reused for another.
- The amount authorised or captured at CMI is always checked against the order before it is recorded as paid, including when the transaction id matches.
- Result, cancel and "Pay again" customer links are single-purpose, expiring and rate-limited; cancelling from CMI's page asks for confirmation.
- Admin actions (Check CMI, Confirm, Void, Refund) are POST-only, with Magento form-key and ACL checks.
- Gateway and API URLs are validated at run time, not only when the setting is saved.
- Added the French and Arabic translations for the new messages.

## 2.0.0

A major update, rewritten from version 1.4.7 (`cmi_cmiecom`) with the features of the CMI WooCommerce and PrestaShop modules 2.0.0. Some things now work differently, so please read **Before you update** and **Changes to how the module works** before installing it.

### Before you update

- This package is for **Magento Open Source and Adobe Commerce 2.4.0 to 2.4.9**, on PHP 7.3, 7.4 or 8.1 to 8.5 (tested on 2.4.9 with PHP 8.5, 2.4.8-p5 with PHP 8.4, 2.4.6-p15 and 2.4.4-p13 with PHP 8.1, 2.4.0-p1 with PHP 7.4). For Magento 2.3 use the `-magento2.3` package (branch `version_2.3`), for 2.0 to 2.2 the `-magento2.0` package (branch `version_2.0`).
- The module is renamed **CMI_Payment** and lives in `app/code/CMI/Payment`. **Delete `app/code/cmi/cmiecom` first**: the two versions must never be installed together (see **Update from version 1.x** in the README).
- Your settings are kept: `setup:upgrade` moves them to the new settings. The payment method code is still `cmiecom`, so orders paid with 1.x keep their payment method.
- After updating, test a payment, a confirmation and a refund on CMI's test platform.
- With the Complete Kit, make sure Magento's cron runs: it makes the automatic checks.

### New

- **CMI actions in the orders grid (Complete Kit):** a **CMI actions** column shows, for each order, the buttons **Check CMI** (always), **Confirm** and **Void** for a pre-authorized payment, and **Refund** (a window to enter the amount, full or partial) for a captured one; the same buttons are in the order's **CMI payment** tab, and **Check CMI** is also a mass action. They use Magento's own invoice, cancellation and credit memo, so **Invoice > Capture Online**, **Cancel** and an online **Credit Memo** do the same.
- **Order status after capture of your choice:** Processing, Paid, Delivered, Waiting CMI validation, or **Custom**, your own status created and named from the settings.
- **Redirect page:** a loader while the customer is sent to CMI's payment page.
- **Refund statuses:** after a partial refund the order is **Partially refunded** (a new status); once fully refunded it is **Closed**, also when the refunds were made as amounts. The **CMI payment** column says **Partially refunded** too, and the order's total is shown struck through, followed by what remains after the refunds (orders grid and the order's CMI payment tab).
- **Safety checks before every action:** before confirming, voiding or refunding, the module checks with CMI that the payment belongs to the order, so it never acts on another website's payment.
- **Stays in sync with the CMI back office:** a payment confirmed, voided or refunded in the CMI back office updates the order when you click **Check CMI**. A refund from Magento is refused until the order is up to date, so it can't use a wrong balance.
- **Automatic status checks** (Complete Kit) of orders left awaiting payment, about 15 minutes, 1 h 15 and 7 h 15 after the customer was sent to CMI: a pre-authorized payment moves the order to **CMI payment authorized (to confirm)**, a captured one invoices it, and an order still not paid at the last check is cancelled.
- **Refunds of orders in other currencies** are calculated in MAD from the amounts recorded at payment.
- **One order number everywhere:** the CMI OrderId is the Magento order number, and the orders grid shows the payment's state in a **CMI payment** column. The optional **Order ID prefix** (for shops sharing one CMI account) starts the numbers of new orders, for example `SHOP1-000000123`, so the order has that number in Magento and at CMI.
- **CMI payment tab** on the order page: OrderId, amount charged in MAD, card, state at CMI and the payment's history (callbacks, actions, checks).
- **Old pre-authorization warning:** before confirming a pre-authorization older than 5 days, you're advised to inform the customer, to reduce the risk of chargebacks.
- **"Pay again"** for the customer when a card payment is declined or not completed, on the result page and in the order details of their account.
- **Clear payment result for customers:** Magento's order success page once the payment is captured or authorized, otherwise a page explaining the result.
- **Customer cancel on CMI's page:** cancels the order only when CMI shows no payment for it.
- **Test and production platforms:** a **CMI platform** setting fills in CMI's addresses; new installations start in test mode, shown on the settings page and on every order.
- **Settings page status:** what still prevents payments (credentials, Complete Kit without API credentials, no rate to MAD, no HTTPS, cron not running), and the callback address.
- **English, French and Arabic.**
- **Order statuses:** **Awaiting CMI payment**, **CMI payment declined** and **CMI payment authorized (to confirm)**.

### Changes to how the module works

| Change | What you may need to do |
| --- | --- |
| The **Callback** setting (*Server-to-server* / *Redirection automatique* / *Hybride*) is removed: CMI calls the shop after each payment (server to server), and the customer's return from CMI's page (signed by CMI) records the result when that call did not reach the shop. CMI captures only when its call is answered: a payment approved without it is captured through the CMI API in automatic confirmation (Complete Kit), otherwise it is recorded as pre-authorized | Make sure CMI can reach your shop over HTTPS (see **Callback address** in the README) |
| In **Manual** confirmation, an approved payment moves the order to **CMI payment authorized (to confirm)** and is not invoiced (1.x invoiced it although it was only pre-authorized) | Confirm the payment with **Confirm** in the CMI actions (Complete Kit) or in the CMI back office before shipping |
| The order e-mail is sent once CMI approves the payment, with the invoice e-mail for a captured payment | Nothing |
| The **Complete Kit** is a new setting. The API is used only with the Complete Kit and its credentials. Updated shops that had the API credentials start with the Complete Kit | Nothing, or choose the Standard Kit if you don't want the module to call the CMI API |
| The **Cardholder Authentication** setting is removed: every payment goes through CMI's 3-D Secure page, which CMI requires | Nothing |
| The **CMI platform** setting replaces typing the payment page address; **Payment page URL** and **CMI API URL** are only needed for an address CMI gives you | Nothing: updated shops keep their addresses, and their platform follows them |
| Payments are made in MAD only: orders in other currencies are converted with Magento's rates to MAD | With another base currency than MAD, set the MAD rate in Stores > Currency Rates |
| **Keep the cart on cancelled orders** is removed: the order is created before the payment, and the customer can **Pay again** | Nothing |
| With an **Order ID prefix**, new orders are numbered with it (for example `SHOP1-000000123`), for every payment method | Leave the prefix empty to keep Magento's numbers |
| **Status of a new order** is replaced by **Order status after capture**: Processing, Paid, Delivered, Waiting CMI validation, or your own (Custom), all statuses of the Processing state | Choose it again if you used another one than Processing |
| A store key containing the word "SKS" can't be saved | Ask CMI for a new key if yours contains it |
| A customer whose billing name has no Latin letter (for example typed in Arabic) is asked to enter it in Latin letters | Nothing |
| The settings page no longer loads Font Awesome | Nothing |

### Fixes and security

- A callback with a wrong signature is refused and never changes the order. Signatures are compared in constant time, with the store key of the order's own website.
- The module acts only on the values CMI signed (HTML entities decoded, as in CMI's signature), so a signed result rewritten with entities can't point to another order; a malformed OrderId is refused.
- In automatic confirmation, every approval of a payment not yet known as captured is answered `ACTION=POSTAUTH`, also when a copy of CMI's result (the customer's browser receives the same signed fields) arrived first. With the Complete Kit, a capture check confirms with CMI that the payment was captured, captures it through the API when CMI only pre-authorized it, and puts the order on hold when it can't.
- Magento's Void button only requires the right to view orders: voiding a CMI payment with it now requires the right to cancel orders.
- Test mode can't go unnoticed: the payment method shows "(TEST)" and a warning at checkout, every order paid on the test platform says so, and every admin page shows a system message while a store view is in test mode.
- Only CMI's own addresses (`cmi.co.ma`, https) are accepted for the payment page and the API, which receive card details and the API password; a developer can allow other hosts in `app/etc/env.php`.
- The amount and the currency approved by CMI are checked against those sent before an order is marked paid, including for payments started with 1.x just before the update.
- A late or repeated message from CMI can no longer change an order that was already paid, authorized, voided or refunded, and a callback and the customer's return arriving at the same time are processed one after the other.
- The CMI API is called over verified HTTPS only, with every XML value escaped, and its answer is checked: 1.x sent the API password in an unescaped XML and ignored the answer.
- The store key and the API password are stored encrypted (1.x kept them in plain text) and never written back into the settings page.
- The payment form is built only on the server, and every value of it is escaped (1.x could break on a quote in a name).
- The customer's name, address and phone are taken from the billing address of the order (1.x used the customer account, which guests don't have). The `+` of international phone numbers is kept.
- The amount is sent with a dot as decimal separator (1.x sent `150,00`).
- The card saved with the payment is the last four digits only.
- Payments are no longer rejected by CMI because another module added fields to the form, and no debugging output is printed in callbacks.
