# BreakTopup for WooCommerce — Automated Game Top-Up & Digital Voucher Fulfillment Plugin

[![WordPress](https://img.shields.io/badge/WordPress-6.2%2B-21759b?logo=wordpress&logoColor=white)](https://wordpress.org/)
[![WooCommerce](https://img.shields.io/badge/WooCommerce-8.0%2B-7f54b3?logo=woocommerce&logoColor=white)](https://woocommerce.com/)
[![PHP](https://img.shields.io/badge/PHP-8.0%2B-777bb4?logo=php&logoColor=white)](https://www.php.net/)
[![HPOS Compatible](https://img.shields.io/badge/WooCommerce%20HPOS-Compatible-00a32a)](https://woocommerce.com/document/high-performance-order-storage/)
[![Version](https://img.shields.io/badge/Version-1.1.0-blue)](breaktopup-api.php)
[![License: GPL v2+](https://img.shields.io/badge/License-GPL%20v2%2B-blue.svg)](https://www.gnu.org/licenses/gpl-2.0.html)

**Automate instant game top-ups, prepaid gift cards, voucher PINs, and email-delivered digital goods in WooCommerce with the BreakTopup Reseller API.**

BreakTopup for WooCommerce is a production-grade, security-hardened WordPress plugin engineered for digital top-up stores (PUBG Mobile UC, Mobile Legends Diamonds, Free Fire Diamonds, Valorant Points, Roblox, digital vouchers, and more). It handles one-click product/variation importing and attaching, automatic USD-to-BDT dynamic pricing, live stock synchronization, asynchronous Action Scheduler fulfillment, HMAC-SHA256 verified webhooks, and zero-double-charge idempotent order processing.

---

## Table of Contents

1. [Key Features](#key-features)
2. [Requirements](#requirements)
3. [Installation](#installation)
4. [Quick Start Configuration](#quick-start-configuration)
5. [Importing & Attaching Products (One-Click Setup)](#importing--attaching-products-one-click-setup)
6. [Automated USD → BDT Pricing & Sync](#automated-usd--bdt-pricing--sync)
7. [Order Fulfillment Lifecycle & Safe-Retry Architecture](#order-fulfillment-lifecycle--safe-retry-architecture)
8. [Webhooks & Multi-Site Callback Router](#webhooks--multi-site-callback-router)
9. [Player Check & Name-Check Tools](#player-check--name-check-tools)
10. [Security & Production Hardening](#security--production-hardening)
11. [Advanced `wp-config.php` Constants](#advanced-wp-configphp-constants)
12. [Directory Structure](#directory-structure)
13. [Troubleshooting & FAQ](#troubleshooting--faq)
14. [Changelog](#changelog)

---

## Key Features

| Area | Capabilities |
|---|---|
| **One-Click Product & Pack Setup** | Import whole games as variable products (with selective pack checklists) or attach BreakTopup packs directly onto existing WooCommerce simple products and variations in one click. |
| **Smart Variation Auto-Matching** | Automatically matches your existing WooCommerce variations to BreakTopup packs by ID, normalized name, or denomination number, then adjusts `_bt_product_id`, `_bt_pack_id`, `_bt_game_id`, costs, and BDT prices automatically. |
| **Dynamic USD → BDT Pricing** | Automatically converts BreakTopup USD pack costs into BDT selling prices (`cost_usd × usdt_bdt_rate × (1 + markup%)`) with configurable rounding (`none`, `whole`, `ending_9`), stale sale-price clearing, variable parent min–max sync, and per-item manual price locks. |
| **Scheduled Price & Stock Sync** | Background Action Scheduler sync refreshes USD costs, BDT prices, `_bt_pack_id`, game rules/servers, marks delisted/missing packs `outofstock`, restores them when back in stock, and optionally adds newly released packs as variations. |
| **Zero-Double-Charge Fulfillment** | Persists unique per-site idempotent `orderid`s (`BT-{site_token}-{order_id}-{item_id}`) before every `POST /order`, protected by atomic token-owned database locks, strict state transitions, and safe `GET /order/:orderid` timeout recovery. |
| **Delivery-Aware Checkout UX** | Renders only the exact player fields each game requires (`User ID`, `Zone/Server` dropdown or text, `Character Name`, `Player Email`), enforces `maxQuantity` across cart lines, and optionally verifies player names before checkout. |
| **Voucher Code Delivery** | Securely stores delivered voucher codes/PINs and displays them on My Account, Thank-You pages, and customer order emails (suppressed on unpaid, refunded, cancelled, or admin emails). |
| **Signed Webhooks & Multi-Site Router** | Verifies `X-BreakTopup-Signature` (HMAC-SHA256 over `timestamp.raw_body` with ±5-minute skew protection), deduplicates event IDs for 72 hours, guards against out-of-order updates via strict UTC `updatedAt`, and supports encrypted async forwarding across multiple sites. |
| **WooCommerce HPOS Ready** | Declares full `custom_order_tables` compatibility, uses WooCommerce CRUD APIs, and renders order status columns and interactive action meta boxes on both legacy and HPOS screens. |

---

## Requirements

- **WordPress:** 6.2 or higher
- **WooCommerce:** 8.0 or higher (HPOS supported; Action Scheduler bundled)
- **PHP:** 8.0 or higher (with `openssl`, `json`, `mbstring`)
- **HTTPS:** Valid SSL certificate on port 443 with a public IPv4 address (required by BreakTopup webhooks)
- **BreakTopup Reseller Account:** API key (`x-api-key`), IP whitelist entry, webhook signing secret (`whsec_...`), and funded USD wallet

---

## Installation

### Option 1: WordPress Admin Upload (Recommended)
1. Download the latest ZIP of this repository (`Code → Download ZIP`).
2. In WordPress Admin, go to **Plugins → Add New → Upload Plugin** and upload the ZIP.
3. Click **Activate Plugin** (WooCommerce must be active).
4. Open **WooCommerce → BreakTopup** to complete setup.

### Option 2: Manual / Git Deployment
Clone directly into your WordPress plugins directory:

```bash
cd /path/to/wordpress/wp-content/plugins
git clone https://github.com/Emoncht/Break-topup-Api-intigration-for-Woocommerce.git breaktopup-api
```

Then activate **BreakTopup for WooCommerce** under **Plugins** or via WP-CLI:

```bash
wp plugin activate breaktopup-api
```

---

## Quick Start Configuration

Navigate to **WooCommerce → BreakTopup**:

1. **Connection Tab**
   - Generate an API key in your BreakTopup developer dashboard and whitelist your server's public IPv4 address.
   - Paste your API key into **API Key** (or define `BREAKTOPUP_API_KEY` in `wp-config.php`) and click **Save Settings**.
   - Click **Test Connection** to verify your wallet balance, server public IP, Action Scheduler status, and WP-Cron configuration.

2. **Pricing Tab**
   - Set **USDT → BDT Rate** (e.g., `125.00` BDT per 1 USD).
   - Optionally set **Markup Percent** (e.g., `5` for 5%) and **Price Rounding** (`Round up to nearest whole BDT`, `Round up to price ending in 9`, or `Round to 2 decimals`).
   - Enable **Automatic Price Updates**, choose **One-Click Import Status** (`Published` or `Draft`), and select your **Sync Interval** (default: every 30 minutes).
   - Click **Save Settings**.

3. **Orders & Webhook Tab**
   - Copy the **Webhook URL** (`https://yourdomain.com/wp-json/breaktopup/v1/webhook`) into your BreakTopup dashboard under **Order webhook**.
   - Copy your BreakTopup signing secret (the full `whsec_...` string) into **Webhook Signing Secret** and save.
   - Click **Send test event** in BreakTopup (`webhook.test`) and verify delivery under the **Diagnostics & Logs** tab.

---

## Importing & Attaching Products (One-Click Setup)

Open **WooCommerce → BreakTopup → Import & Sync**:

### Attach a Single Pack to an Existing Product or Variation
1. Click **Load Products** under **Products / Packs** (or open **Game Detail** for any game).
2. Filter by game name, pack name, or 5-character `productId` (e.g., `pubg` or `60`).
3. Click **Import / Link Pack** on the desired pack row.
4. Choose **Yes — Attach to Existing Product**:
   - Search and select your existing WooCommerce **Simple** or **Variable** product.
   - If Variable, pick the exact target **Variation** (e.g., `60 UC`) from the second dropdown.
   - Leave **Sync game player fields & servers onto product** checked and **Keep existing store price** unchecked.
   - Click **Attach & Adjust Price**.
5. To create a brand-new simple product instead, switch to **No — Create New Product**, set title/status/category, and click **Create Product**.

### Import or Auto-Match a Whole Game
1. Click **Load Games** under **Games & Bulk Import**, filter for the game, and click **Import / Setup** (or click **Setup / Import Game** inside Game Detail).
2. **Create New Variable Product (Select Packs):** Check only the packs you want to sell, customize title, attribute name (`Pack`), status (`Published`/`Draft`), category, and optional image sideloading, then click **Import Selected Packs**.
3. **Attach to Existing Store Product (Auto-Match):** Pick an existing WooCommerce variable product. The plugin automatically matches your existing variations to BreakTopup packs (`Exact match`, `Number match`, `Partial`), lets you adjust any dropdown, optionally creates missing variations, and applies all IDs, metadata, and BDT prices with one click on **Attach All & Adjust Prices**.

---

## Automated USD → BDT Pricing & Sync

Selling prices are automatically calculated from BreakTopup's USD cost:

```text
BDT Sell Price = round( cost_usd × usdt_bdt_rate × (1 + markup_percent / 100) )
```

- **`expectedPrice` safety:** BreakTopup always receives `_bt_cost_usd` (per-unit USD cost) as `expectedPrice` — never the store's BDT selling price.
- **Variable parent cache:** Every variation price update calls `WC_Product_Variable::sync()` so shop and archive min–max ranges stay accurate.
- **Conflicting sale prices:** When **Clear conflicting WooCommerce sale price** is enabled, stale sale prices are cleared on auto-priced items so updated regular prices always take effect.
- **Manual price lock:** Enable **Manual price lock** (`_bt_manual_price = yes`) on any product or variation to keep your custom WooCommerce price untouched during syncs and recalculations.
- **Instant rate recalculation:** Updating `usdt_bdt_rate`, `markup_percent`, or `price_rounding` recalculates all mapped BDT prices immediately from stored `_bt_cost_usd` with zero API calls.
- **Availability & new packs:** Packs absent from `GET /products` are marked `outofstock` (`_bt_auto_stock = yes`) and automatically restored when they return (manual stock edits clear `_bt_auto_stock`). Enable **Automatically add newly released BreakTopup packs** to auto-create variations on linked games during sync.

---

## Order Fulfillment Lifecycle & Safe-Retry Architecture

1. **Paid Order Trigger:** Hooks `woocommerce_order_status_processing` and `woocommerce_order_status_completed`. Strictly requires `$order->get_date_paid()` and non-refunded quantities (unpaid COD, pending, on-hold, cancelled, or refunded orders are never fulfilled).
2. **Async Queueing:** Enqueues a background Action Scheduler job (`breaktopup_submit_item`, with WP-Cron fallback) so checkout never blocks on BreakTopup's up-to-190s `POST /order` execution window.
3. **4-Layer Double-Charge Protection:**
   - **Per-site idempotent `orderid`:** `BT-{site_token}-{order_id}-{item_id}` persisted *before* `POST /order` (unique across multi-site shared accounts and staging clones).
   - **Token-owned atomic locks:** Both item and `orderid` locks use `INSERT IGNORE` + random ownership tokens (`{expiry}:{token}`) and conditional `DELETE` so stale workers cannot release live locks.
   - **Status-driven outcomes:** Only `order.status` decides fulfillment (`success`, `partial`, `failed` are final; `pending`, `processing`, `review` are polled until final). Final statuses cannot be downgraded by stale updates.
   - **Safe recovery:** Timeouts, network errors, and 5xx responses enter `unknown` and poll `GET /order/:orderid`, waiting ≥ 3 minutes from the first `404` before resending the **same `orderid`** (capped at 3 attempts before escalating to `unknown_needs_review`). A new `orderid` (`-R{seq}-{rand4}`) is issued only when retrying a definitively `failed` or `402 insufficient_balance` item.
4. **Price Change (`409 price_changed`) Handling:**
   - Refreshes the latest USD cost and updates the catalog product/variation BDT price immediately.
   - By default, marks the order item `repriced_needs_review` (nothing charged; same `orderid` kept) for one-click **Approve & retry** or **Mark failed / refund**.
   - Optional **Auto-Approve Price Changes** mode (opt-in) automatically retries within your configured `max_increase_pct` cap (measured against immutable `_bt_original_cost_usd`), while automatically blocking approval if the new cost exceeds the customer's net paid line total, if `manual_price` is locked, or if the exchange rate is unset.
5. **Soft Balance Guard & Auto-Resume:** Optionally checks `GET /balance` prior to submission to pause items in `awaiting_balance` without consuming `orderid`. When **Auto-retry awaiting balance** is enabled, paused items automatically re-queue once wallet funds recover during sync.

---

## Webhooks & Multi-Site Callback Router

- **Primary Endpoint:** `POST /wp-json/breaktopup/v1/webhook` (query fallback `POST /?breaktopup_webhook=1` if REST is blocked)
- **Router Receive Endpoint:** `POST /wp-json/breaktopup/v1/webhook/receive` (fallback `POST /?breaktopup_webhook=receive`)
- **Verification Pipeline:**
  1. Enforces 1 MiB body size cap (`413` on overflow) before hashing or JSON decoding.
  2. Verifies `X-BreakTopup-Signature` (`sha256=` + HMAC-SHA256 of `{timestamp}.{raw_body}`) with `hash_equals()` and rejects timestamps skewed > 5 minutes.
  3. Uses the signed payload `$payload['id']` as canonical deduplication key (rejecting header/body ID mismatches) and deduplicates via SHA-256 hashed keys for 72 hours.
  4. Responds HTTP `200` within BreakTopup's 10-second window and processes updates asynchronously via Action Scheduler (storing only `($order_id, $item_id)` in job arguments — never plaintext voucher codes or PII).
- **Multi-Site Callback Router:** When multiple stores share one BreakTopup account, configure **Forwarding URLs** (`https://` only, max 5 URLs) and a shared **Router Secret** (`manage_options` required). Receive endpoints fail closed (`503`) if `router_secret` is empty. Outbound forwarding validates DNS `A`/`AAAA` records against private/loopback/reserved IP ranges and encrypts queued forwarding payloads with AES-256-GCM in short-lived transients deleted immediately after delivery.

---

## Player Check & Name-Check Tools

- **Storefront Player Check (`POST /check-player`):** Optional "Check Player" button on mapped product pages (free API call, never blocks checkout). Protected by atomic global (15/min) and per-IP (10/min) fixed-window rate limits, published-product validation, 5-minute result caching, and strict input sanitization.
- **Admin Name-Check Suite:** Optional toggleable admin tools (**WooCommerce → BreakTopup → Name Check**) for quota status, supported games/fields/servers, player validation, MLBB region & double-diamonds checks, Roblox lookup, and level upgrades (wallet-spending upgrades require `manage_options`, a dedicated nonce, explicit confirmation, and a concurrency lock).

---

## Security & Production Hardening

- **Capability & Ownership Controls:** All admin mutations enforce nonces, `manage_woocommerce`, and object-level `edit_post` / `edit_shop_order` checks. Security-critical settings (`api_base`, callback router, `namecheck_buy`) require `manage_options`.
- **Credential Protection:** Secrets are stored with `autoload = 'no'`, never echoed into HTML/AJAX/JS globals, never corrupted by `sanitize_text_field()`, and scrubbed from logs alongside URL tokens, `Authorization` headers, cookies, emails, and voucher codes.
- **SSRF & Redirect Protection:** Outbound API requests use `wp_safe_remote_request()` with `redirection => 0`, `reject_unsafe_urls => true`, `limit_response_size`, and strict HTTPS host allowlisting. Image sideloading verifies HTTPS, MIME/magic bytes (`getimagesize()`), and 5 MiB size limits.
- **Scoped Rate Limiting:** HTTP 429 cooldowns are isolated by endpoint class (`orders`, `catalog`, `check_player`), preventing public storefront lookups from pausing paid order fulfillment.
- **Protected Rotating Logs:** Daily logs use a per-install random filename suffix inside `uploads/breaktopup-logs/` (or a custom directory outside web root via `BREAKTOPUP_LOG_DIR`), ship with Apache 2.4 `.htaccess`, IIS `web.config`, and `index.php`, rotate at 5 MiB, prune after 14 days, and scrub ANSI/control/Unicode line-separator characters.

> **Nginx / Caddy Server Rule:** If logging is enabled and you do not use `BREAKTOPUP_LOG_DIR` outside the web root, add a web-server deny rule:
> ```nginx
> location ~* /wp-content/uploads/breaktopup-logs/ {
>     deny all;
>     return 404;
> }
> ```

---

## Advanced `wp-config.php` Constants

| Constant | Type | Purpose |
|---|---|---|
| `BREAKTOPUP_API_KEY` | `string` | Overrides the stored `breaktopup_api_key` option from server config (recommended for production). |
| `BREAKTOPUP_API_BASE` | `string` | Sets the API base URL (defaults to `https://breaktopup.com/api/v1`). DB overrides are ignored unless explicitly enabled. |
| `BREAKTOPUP_ALLOW_API_BASE_OVERRIDE` | `bool` | Set `true` to allow the admin Settings `api_base` field to override `BREAKTOPUP_API_BASE`. |
| `BREAKTOPUP_LOG_DIR` | `string` | Absolute directory path outside the web root for storing redacted daily log files. |
| `BREAKTOPUP_DELETE_ORDER_META` | `bool` | Set `true` to delete allowlisted BreakTopup `_bt_*` order/product meta on plugin uninstall (kept by default for historical records). |

---

## Directory Structure

```text
breaktopup-api/
├── breaktopup-api.php                  # Plugin bootstrap, HPOS declaration, lifecycle hooks
├── uninstall.php                       # Multisite-safe cleanup with symlink guard & meta allowlist
├── readme.txt                          # WordPress.org standard plugin readme
├── README.md                           # Full technical & operational documentation
├── includes/
│   ├── class-breaktopup-api.php        # Hardened REST client, scoped 429 cooldowns, error normalization
│   ├── class-breaktopup-logger.php     # Redacted rotating file logger (Apache/IIS/outside-root support)
│   ├── class-breaktopup-settings.php   # Admin tabs, pricing calculator, AJAX tools & diagnostics
│   ├── class-breaktopup-product.php    # Product/variation mapping, checkout fields, cart & voucher UI
│   ├── class-breaktopup-importer.php   # One-click pack attach, selective game import, auto-match & sync
│   ├── class-breaktopup-order.php      # Idempotent order engine, token locks, polling & auto-repricing
│   ├── class-breaktopup-webhook.php    # HMAC-SHA256 webhook receiver, dedupe & encrypted callback router
│   ├── class-breaktopup-admin.php      # HPOS & legacy order list column, interactive meta box & notices
│   └── class-breaktopup-namecheck.php  # Rate-limited storefront check-player & admin name-check tools
└── assets/
    ├── css/admin.css                   # Admin settings, modals, order column & meta box styles
    ├── css/frontend.css                # Product checkout fields & customer voucher box styles
    ├── js/admin.js                     # One-click attach/import modals, auto-match & order actions
    └── js/frontend.js                  # Storefront player check & dynamic variation sync
```

---

## Troubleshooting & FAQ

- **Orders aren't auto-submitting after checkout?**
  Check that the WooCommerce order has a `date_paid` timestamp and status `processing` or `completed` (unpaid COD/on-hold orders are intentionally skipped), Action Scheduler is running (or server cron hits `wp-cron.php`), and **USDT → BDT Rate** plus **API Key** are configured.
- **How do I test safely?**
  BreakTopup has no sandbox — every real `POST /order` spends wallet balance. Test connectivity with **Test Connection**, test webhooks with BreakTopup's `webhook.test`, and run your first live order using the lowest-cost pack.
- **Are existing WooCommerce order records deleted if I uninstall?**
  No. Uninstalling removes plugin options, transients, scheduled actions, and logs while keeping `_bt_*` order metadata intact by default. Enable the explicit uninstall cleanup option (or define `BREAKTOPUP_DELETE_ORDER_META`) only if you want allowlisted BreakTopup metadata removed as well.

---

## Changelog

### 1.1.0
- Added one-click **Import / Link Pack** modal (attach directly to existing simple products or variations, or create new products with status, category, and image options).
- Added **Selective Whole-Game Importer** and **Smart Variation Auto-Matching** for existing variable products.
- Added inline store-link status badges and instant search filters to Games and Products tables.
- Added full automatic metadata, `_bt_pack_id`, `_bt_game_id`, variable parent price-range (`WC_Product_Variable::sync()`), sale-price clearing, and optional new-variation sync.
- Added optional margin-checked auto-approve on `409 price_changed` and automatic re-queueing of `awaiting_balance` items when funds recover.
- Added `filemtime()` asset cache-busting and completed a full production security audit & hardening pass (per-site idempotent `orderid` prefixes, token-owned DB locks, SSRF/redirect blocking, scoped 429 cooldowns, atomic public rate limits, encrypted async webhook forwarding, HPOS/multisite uninstall allowlist).

### 1.0.0
- Initial release with BreakTopup Reseller API client, Action Scheduler order engine, HMAC-SHA256 webhooks, USD→BDT pricing, checkout fields, voucher code delivery, admin order meta box, HPOS support, and optional name-check tools.
