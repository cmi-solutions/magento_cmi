# CMI payment module for Magento 2

A Magento 2 payment module for [CMI](https://www.cmi.co.ma/) (Centre Monétique Interbancaire, Morocco). Customers pay by bank card on CMI's secure 3-D Secure page, and merchants can confirm, void, refund and check payments directly from the Magento order page.

## Which version do I need?

There is one module package per group of Magento versions. Check your Magento version at the bottom right of any admin page ("Magento ver. 2.x.y"), or with `php bin/magento --version`, then download the matching package. Magento (Composer) refuses to install a package made for other versions.

| Your Magento | PHP | Module | Download | Code and documentation |
| --- | --- | --- | --- | --- |
| **2.4** (2.4.0 to 2.4.9) | 7.3, 7.4, 8.1 to 8.5 | 2.0.0 | Release **[CMI 2.0.0 for Magento 2.4](https://github.com/cmi-solutions/magento_cmi/releases/tag/v2.0.0-magento2.4)**: file `cmi_magento_v2.0.0-magento2.4.zip` | branch [`version_2.4`](https://github.com/cmi-solutions/magento_cmi/tree/version_2.4) |
| **2.3** (2.3.0 to 2.3.7) | 7.1 to 7.4 | 2.0.0 | Release **[CMI 2.0.0 for Magento 2.3](https://github.com/cmi-solutions/magento_cmi/releases/tag/v2.0.0-magento2.3)**: file `cmi_magento_v2.0.0-magento2.3.zip` | branch [`version_2.3`](https://github.com/cmi-solutions/magento_cmi/tree/version_2.3) |
| **2.0 to 2.2** (2.0.0 to 2.2.x) | 5.6 to 7.2 | 2.0.0 | Release **[CMI 2.0.0 for Magento 2.0 to 2.2](https://github.com/cmi-solutions/magento_cmi/releases/tag/v2.0.0-magento2.0)**: file `cmi_magento_v2.0.0-magento2.0.zip` | branch [`version_2.0`](https://github.com/cmi-solutions/magento_cmi/tree/version_2.0) |
| Magento 1 | | not available yet | | |

All releases: **[Releases](https://github.com/cmi-solutions/magento_cmi/releases)**. Newer module versions for the same Magento versions are released under the same naming: `vX.Y.Z-magento2.4`, `vX.Y.Z-magento2.3`, `vX.Y.Z-magento2.0`.

## Install or update

1. Open the release for your Magento version (table above).
2. Under **Assets**, download the `cmi_magento_...zip` file. Don't download **Source code (zip)** or **Source code (tar.gz)**: they contain the whole project, not an installable module.
3. Unzip it **in your Magento root folder** (the folder that contains `app`, `bin` and `pub`): it holds `app/code/CMI/Payment`.
4. From that folder, run `php bin/magento module:enable CMI_Payment`, then `php bin/magento setup:upgrade`, and in production mode `setup:di:compile` and `setup:static-content:deploy`, then `php bin/magento cache:flush`.
5. Go to **Stores > Configuration > Sales > Payment Methods > CMI - bank card payment** and enter the details provided by CMI.

Updating from version 1.x (module `cmi_cmiecom` in `app/code/cmi/cmiecom`)? **Delete `app/code/cmi/cmiecom` first**: the two versions must never be installed together. Your settings are kept, and orders paid with 1.x keep working. Read the changelog of your version first ([2.4](https://github.com/cmi-solutions/magento_cmi/blob/version_2.4/CHANGELOG.md), [2.3](https://github.com/cmi-solutions/magento_cmi/blob/version_2.3/CHANGELOG.md), [2.0 to 2.2](https://github.com/cmi-solutions/magento_cmi/blob/version_2.0/CHANGELOG.md)): version 2.0.0 changes how some things work. Then test a payment, a confirmation and a refund on CMI's test platform.

The configuration, the order statuses and the payment management are described in the README of each version ([2.4](https://github.com/cmi-solutions/magento_cmi/blob/version_2.4/README.md), [2.3](https://github.com/cmi-solutions/magento_cmi/blob/version_2.3/README.md), [2.0 to 2.2](https://github.com/cmi-solutions/magento_cmi/blob/version_2.0/README.md)).

## Features (2.0.0)

- Secure hosted payment on CMI's 3-D Secure page; automatic capture, or pre-authorization confirmed later.
- Test and production platforms, with test mode shown at checkout, on orders and in the admin.
- Confirm (**Invoice > Capture Online**), void (**Cancel**), refund (online **Credit Memo**, full or partial) and check payments (**Check CMI**, on the order page and in the orders grid) with the Complete Kit, after checking with CMI that the payment belongs to the order.
- CMI calls the shop after each payment (server callback); every result is checked: signature, amount and currency.
- Payments in MAD; orders in other currencies converted to MAD, refunded with the rate applied at payment.
- Sync with the CMI back office, automatic status checks of unpaid orders (Magento's cron), "Pay again" for customers.
- English, French and Arabic; multi-website.

## Older versions

Version 1.x (`cmi_cmiecom`) was distributed as zip kits and is no longer maintained. Version 2.0.0 replaces it on every Magento 2 version, and moves its settings when it is installed.
