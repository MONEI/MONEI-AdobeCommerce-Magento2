# MONEI Payments for Adobe Commerce (Magento 2)

[![Magento Marketplace](https://img.shields.io/badge/Magento-Marketplace-orange.svg)](https://marketplace.magento.com/monei-module-monei-payment.html)
[![Latest Version](https://img.shields.io/packagist/v/monei/module-monei-payment.svg)](https://packagist.org/packages/monei/module-monei-payment)
[![Minimum PHP Version](https://img.shields.io/badge/php-%3E%3D%208.1-8892BF.svg)](https://php.net/)

Accept payments through [MONEI](https://monei.com) in your Adobe Commerce (Magento 2) store with our official extension.

## Table of Contents

- [MONEI Payments for Adobe Commerce (Magento 2)](#monei-payments-for-adobe-commerce-magento-2)
  - [Table of Contents](#table-of-contents)
  - [Overview](#overview)
  - [Features](#features)
  - [Requirements](#requirements)
  - [Installation](#installation)
    - [Via Composer (Recommended)](#via-composer-recommended)
    - [Manual Installation](#manual-installation)
    - [Bitnami Installation](#bitnami-installation)
    - [Before You Begin](#before-you-begin)
  - [Sell through AI agents](#sell-through-ai-agents)

## Overview

MONEI Payments for Adobe Commerce (Magento 2) allows you to seamlessly integrate MONEI's payment processing capabilities into your Magento store. This official module provides a secure, reliable, and user-friendly payment experience for your customers.

## Features

- Accept payments via credit cards, Apple Pay, Google Pay, and more
- Seamless checkout experience with embedded payment forms
- Secure payment processing with full PCI compliance
- Real-time payment notifications and order status updates
- Detailed transaction reporting in your MONEI dashboard
- Customizable payment experience to match your store's design
- Integration with the official MONEI PHP SDK for reliable API communication
- Automatic Apple Pay domain verification through configuration settings
- Connect with MONEI: the store gets its own scoped API key and signing secret, per configuration scope, without copying keys by hand
- Sell through AI agents: AI shopping agents buy through MONEI, and the store serves an OpenAI product feed
- Payments of logged-in customers link to a MONEI customer
- Deleting a saved card in Magento also deletes it at MONEI (only cards saved after the customer link)
- Deleting a Magento customer also deletes the linked MONEI customer and the cards saved under it
- MONEI customer errors go to `var/log/monei.log` with the prefix `[MONEI Customers]`. If a MONEI customer delete fails, the log line gives the MONEI customer ID, account ID and mode. Delete that customer by hand in the MONEI Dashboard.

## Requirements

- PHP: ^8.1.0
- Magento: >=2.4.4 (Support for Magento 2.4.0-2.4.3 release line ended on November 28, 2022) ([Adobe Commerce Release Versions](https://experienceleague.adobe.com/en/docs/commerce-operations/release/versions))
- MONEI Account ([Sign up here](https://monei.com/signup))
- MONEI PHP SDK: ^2.18.3 (automatically installed with Composer)

## Installation

### Via Composer (Recommended)

Go to your Adobe Commerce (Magento 2) root directory and run the following commands:

1. Add the package to your Magento installation:

```bash
composer require monei/module-monei-payment
```

2. Enable the module:

```bash
bin/magento module:enable Monei_MoneiPayment
```

3. Run the following commands to upgrade and compile the module:

```bash
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:clean
```

### Manual Installation

Go to your Adobe Commerce (Magento 2) root directory.

1. Download the latest release from the [GitHub repository](https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/releases)
2. Extract the contents to your `app/code/Monei/MoneiPayment` directory
3. Install the MONEI PHP SDK:

```bash
composer require monei/monei-php-sdk:^2.21.4
```

4. Go to your Adobe Commerce (Magento 2) root directory and run:

```bash
bin/magento module:enable Monei_MoneiPayment
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:clean
```

Alternatively, you can use this one-line command to download and extract the latest release:

```bash
curl -L https://github.com/MONEI/MONEI-AdobeCommerce-Magento2/releases/latest/download/monei-module-monei-payment.zip -o monei.zip && \
mkdir -p app/code/Monei/MoneiPayment && \
unzip monei.zip -d app/code/Monei/MoneiPayment && \
rm monei.zip
```

### Bitnami Installation

If you're running Magento on a Bitnami server, you'll need to use the `magento-cli` tool instead of the regular `magento` command. Follow these steps:

1. First, install the module using one of the methods above (Composer or Manual)
2. Navigate to your Magento installation directory:

```bash
cd ~/stack/magento
```

3. Run the required commands using `magento-cli`:

```bash
sudo bin/magento-cli module:enable Monei_MoneiPayment
sudo bin/magento-cli setup:upgrade
sudo bin/magento-cli setup:di:compile
sudo bin/magento-cli setup:static-content:deploy
sudo bin/magento-cli cache:clean
```

Note: The `magento-cli` tool is provided by Bitnami to handle permissions and ownership issues correctly in their server setup.

### Before You Begin

When testing your integration:

- Use your [test mode](https://docs.monei.com/docs/testing) API Key from [MONEI Dashboard → Settings → API Access](https://dashboard.monei.com/settings/api)
- Check the status of test payments in your [MONEI Dashboard → Payments](https://dashboard.monei.com/payments) (in test mode)

### Connect with MONEI

In **Stores → Configuration → Sales → Payment Methods → MONEI**, pick the scope and click **Connect with MONEI**. Sign in to MONEI in the new tab and approve. The store then uses its own scoped key (`mk_`) and verifies callbacks with its signing secret. **Disconnect** clears the connected credentials of that scope and keeps manual keys; revoke the old keys in [MONEI Dashboard → Settings → API Access](https://dashboard.monei.com/settings/api).

The button needs an `https` store URL that MONEI accepts. Otherwise the page shows "Use manual keys", and the manual key fields work as before.

For development, point the module at another broker with the `MONEI_CONNECT_BASE_URL` environment variable (or a PHP constant of that name). The broker accepts only a public `https` callback URL, so a local store needs a tunnel.

### Payment methods from MONEI

The checkout shows a MONEI method only when it is on in Magento and on in MONEI. The store keeps the list from MONEI for 5 minutes. To use a change sooner, wait one minute after it, open **Stores → Configuration → Sales → Payment Methods → MONEI**, pick the scope and click **Refresh payment methods**.

- **Settings save.** A save does not change the switch of a method. When you change the keys, the Account ID, the mode or a switch, a notice names the methods that are on in Magento and off in MONEI.
- **No answer or a rejected API key.** The checkout uses the last list for up to 1 hour, then hides the MONEI methods. Other payment methods keep working. When MONEI rejects the key at the checkout, a system message in the admin names the store views that have a MONEI method on.

## Sell through AI agents

AI shopping agents can buy from your store through MONEI. MONEI asks the store for prices and stock, the store places a guest order, and the buyer pays it with MONEI Card or Bizum. The MONEI payment callback pays the order. A cron job cancels agent orders that have no payment 24 hours after the last attempt.

### Turn it on

1. Connect the scope with **Connect with MONEI** (see above). Manual API keys cannot sell through agents.
2. In **Stores → Configuration → Sales → Payment Methods → MONEI**, at the connected scope, set **Sell through AI agents** to **Yes** and save.
3. Keep **MONEI Card Insite** and **MONEI Bizum Insite** enabled for the methods that agents can use.
4. Keep Magento cron running. A cron job sends a failed registration again every 5 minutes. Another cron job cancels unpaid agent orders every hour.

The field shows only at a connected scope and only while MONEI offers AI agent checkout. When it is on, the field shows a link to the agent shop profile and the product feed URL.

The setting registers the store with MONEI in the scope's current mode. In test mode, agents make test payments. When you change the mode, the module registers the store in the new mode. If you change the mode with `bin/magento config:set`, open the Payment Methods page once after it: this registers the new mode. **No** removes the registration. **Disconnect** removes it and sets the field to **No**. A connected website or store view that inherits the field then also stops agent sales, and the module removes its registration. To sell there again, set the field to **Yes** at that scope. If the field shows **Reconnect with MONEI**, connect the scope again.

### Product feed

The store serves an OpenAI product feed. Its URL is the base URL of the scope's default store view and the file name:

```text
{store view base URL}monei-agent-feed.jsonl.gz
```

For example, `https://shop.example/default/monei-agent-feed.jsonl.gz` when the store code is in the URL. Use the URL that the field shows. Other store views of the scope answer 404 at this path. The feed lists the products that a guest can buy on that store view: simple and virtual products, and the variants of configurable products. It leaves out a product with no image. It needs no login. The feed is cached for 60 seconds. When **Sell through AI agents** is **No**, the URL answers 404.

### Web server, Varnish and CDN

- **Web server.** The feed URL must reach PHP. A rule that sends every `.gz` URL to static files (for example an nginx `location ~* \.gz$` block outside `/static/` and `/media/`) answers 404 for the feed. Magento's `nginx.conf.sample` is correct.
- **Varnish.** Include `etc/varnish-config.vcl` before Magento's subroutines. Otherwise Magento's `vcl_deliver` changes the feed's `Cache-Control` to `no-store`.
- **CDN.** A CDN in front of the store can cache the feed. Cloudflare caches every `.gz` URL by default. After you set **Sell through AI agents** to **No**, it can serve the feed for up to 60 seconds, or longer with an edge cache rule. Its Browser Cache TTL lets a client keep the feed for up to 4 hours. Bypass the CDN cache for the feed URL.

### Known limits

- **Last unit with MSI.** An agent checkout can make a new attempt after an earlier one failed. When the earlier order held the last unit of a product, an immediate retry can answer "out of stock": MSI updates salability later, through a queue consumer. A retry after Magento cron runs that consumer works.
- **Changed store URL.** A change of the store URL path (URL rewrites, store code in URLs or the base URL) registers a new agent shop at MONEI. The old one stays active. Set **Sell through AI agents** to **No** before the change, and to **Yes** after it.
- **One order per attempt.** Each attempt of an agent checkout has its own Magento order. Before a new attempt, the module checks the payment of the latest earlier attempt only. If an older card payment of the same checkout goes on to 3D Secure after a newer attempt failed, a second payment can start. If both payments succeed, the order of the second success is not paid, and its comment names the payment to refund.
- **Hold and cancel.** A hold or a cancel stops new attempts only when it is on one of the latest orders of the checkout. A hold or a cancel on an older order does not.
- **Payment by hand.** A failed agent payment cancels its order, and Magento cannot invoice a cancelled order. To take a payment outside MONEI, invoice the order before its payment fails.
- **Currencies.** Agents can buy only in EUR, USD, GBP, CHF, SEK, DKK and PLN. The base currency of the store view must be one of them. Otherwise the store refuses every agent order.
- **Product types.** Agents cannot buy bundle, grouped or downloadable products, or products with a required custom option. The feed does not list them.
- **Virtual products.** An order of only virtual products needs a billing address from the agent. Without one, the store answers that the total changed.
- **Orders to review.** Some agent payments need a decision from you. An AUTHORIZED payment, or a payment whose amount, currency or lines differ from its order, puts the order on hold. A second successful payment of the same checkout leaves its order cancelled. Each case adds an order comment. Check these orders, then invoice the order or refund the payment by hand.
- **Unpaid orders.** The cleanup cron job runs every hour, so an unpaid agent order can hold its stock for up to 25 hours. The job checks attempts of the last 7 days only. If cron stops for longer, cancel the old unpaid agent orders by hand.
- **Feed build.** The store builds the feed in the request that asks for it, at most once a minute. On a large catalog this request is slow. If the build takes longer than the PHP time limit, the store cannot serve the feed.
- **Settings in env.php.** Set the mode, **Sell through AI agents** and the API keys in the admin. The module reads them from the database. If `env.php` or `config.php` sets another mode than the database, the store refuses agent orders.
- **API keys of a lower scope.** A website or a store view can have its own API keys and the same storefront URL as a parent scope that sells through agents. Then the store refuses agent orders on that storefront. Use one set of API keys for each storefront.
- **Connect to another MONEI account.** After a connect with new API keys, the store refuses agent orders until MONEI accepts the agent shop for the new keys. If MONEI refuses it because another account has the same store URL, contact MONEI support.
- **Two changes at one time.** Do not change the agent settings of two scopes with one storefront URL at the same time. Also do not save an API key by hand while a connect with MONEI runs for the same scope. If you do, MONEI can stop the agent shop while the admin shows **Sell through AI agents** as **Yes**. To correct this, set **Sell through AI agents** to **No**, then to **Yes**.
- **Disconnect of a website or store view.** After **Disconnect** at a website or a store view, that scope does not sell through agents, also when a parent scope sells. To sell there again, connect that scope again.
- **OpenAI.** OpenAI has not yet confirmed the feed format and URL. OpenAI's standard upload targets the US.
