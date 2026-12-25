=== BreakTopup for WooCommerce ===
Contributors: breaktopup, emoncht
Tags: woocommerce, game top-up, digital vouchers, automated fulfillment, breaktopup, reseller api, pubg uc, mlbb diamonds, hpos
Requires at least: 6.2
Tested up to: 6.8
Requires PHP: 8.0
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automate instant game top-ups, prepaid vouchers, and digital delivery in WooCommerce with one-click product/variation attaching, USD-to-BDT auto-pricing, and signed webhooks.

== Description ==

**BreakTopup for WooCommerce** integrates your WooCommerce store with the **BreakTopup Reseller API** (`https://breaktopup.com/api/v1`) for fully automated digital fulfillment of game top-ups (PUBG Mobile UC, Mobile Legends Diamonds, Free Fire, Valorant, Roblox), voucher PINs, and email-delivered digital codes.

Built for high-volume digital stores with WooCommerce HPOS compatibility, zero-double-charge idempotency, and production security hardening.

**Key Features**

* **One-Click Pack Attach & Import:** Link any BreakTopup pack directly onto an existing WooCommerce simple product or specific variation, or create a new published/draft product with category and image sideloading.
* **Selective Game Import & Auto-Match:** Import only the packs you want as variations, or attach a whole BreakTopup game onto an existing variable product with automatic variation matching and one-click ID/price adjustment.
* **Dynamic USD → BDT Pricing:** Automatically converts BreakTopup USD costs using your USDT→BDT rate, optional markup, and rounding rule (`none`, `whole`, `ending_9`), clears stale sale prices when configured, syncs variable parent price ranges, and respects per-item manual price locks.
* **Scheduled Price, Stock & Pack Sync:** Background Action Scheduler sync refreshes USD costs, BDT prices, `_bt_pack_id`, game rules/servers, marks unavailable packs `outofstock`, restores them on return, and optionally adds newly released packs as variations.
* **Delivery-Type Aware Checkout Fields:** Renders only required player inputs (`User ID`, `Zone/Server` dropdown or text, `Character Name`, `Player Email`), enforces cumulative `maxQuantity` across cart lines, and provides an optional rate-limited "Check Player" lookup.
* **Zero-Double-Charge Order Engine:** Persists unique per-site `orderid`s (`BT-{site_token}-{order_id}-{item_id}`) before every `POST /order`, guarded by atomic token-owned database locks, strict paid-order checks (`date_paid` + non-refunded), safe timeout recovery (`GET /order/:orderid`), and optional margin-checked auto-approval on `409 price_changed`.
* **Signed Webhooks & Multi-Site Callback Router:** Verifies HMAC-SHA256 signatures over `timestamp.raw_body` with ±5-minute skew checks, 72-hour SHA-256 event deduplication, strict UTC `updatedAt` ordering, and encrypted async forwarding across multiple sites.
* **Voucher Code Delivery:** Displays delivered codes/PINs whole in My Account, order-received pages, and customer fulfillment emails (never in admin emails, unpaid orders, or refunded/cancelled orders).
* **Security-Hardened Architecture:** Scoped 429 rate-limit cooldowns, `wp_safe_remote_request()` with redirects disabled, `autoload = 'no'` secret storage, redacted rotating logs (`uploads/breaktopup-logs/` or `BREAKTOPUP_LOG_DIR` outside web root), and HPOS (`custom_order_tables`) compatibility.
* **Optional Name-Check Admin Suite:** Quota checks, player validation, MLBB region/double-diamonds, Roblox lookup, and level upgrades.

**External service**

This plugin connects to the BreakTopup Reseller API at `https://breaktopup.com/api/v1`. A reseller account, API key, IP whitelist entry, and funded USD wallet are required. Requests transmit your API key server-side in the `x-api-key` header. See https://breaktopup.com/developer for API documentation and terms.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/breaktopup-api/` or install the ZIP via **Plugins → Add New → Upload Plugin**.
2. Activate **BreakTopup for WooCommerce** (requires WordPress 6.2+, WooCommerce 8.0+, PHP 8.0+).
3. Go to **WooCommerce → BreakTopup** (or click **Settings** on the Plugins screen).

== Setup ==

1. **API key** — Generate an API key on the BreakTopup developer page, whitelist your server's public IPv4 address, and paste the key under **Connection** (or define `BREAKTOPUP_API_KEY` in `wp-config.php`). Click **Test Connection** to verify wallet balance and server IP.
2. **USDT → BDT rate** — Under **Pricing**, enter your **USDT → BDT Rate**, optional markup percent, rounding mode, import status (`Published` or `Draft`), and sync interval. Changing pricing settings recalculates all mapped BDT prices immediately without calling the API.
3. **Webhook URL & secret** — Copy your webhook URL (`https://yourdomain.com/wp-json/breaktopup/v1/webhook`) into BreakTopup's **Order webhook** setting (must be HTTPS on port 443 with valid SSL and IPv4). Paste the full `whsec_...` signing secret into **Orders & Webhook** and verify using BreakTopup's **Send test event** (`webhook.test`).
4. **Import or attach products** — Under **Import & Sync**, load Games or Products, click **Import / Link Pack** to attach a pack to an existing WooCommerce product/variation (or create new), or click **Import / Setup** on a game for selective pack import and one-click variation auto-matching.

== Safety notes ==

* **No sandbox:** Every real `POST /order` spends live BreakTopup wallet balance. Test with the cheapest pack first.
* **Idempotency & locks:** One purchase equals one `orderid` persisted before `POST /order`, protected by atomic token-owned locks. Non-final statuses (`pending`, `processing`, `review`) are polled and never re-ordered with a new `orderid`.
* **Logs:** Redacted daily logs use a per-install random suffix and rotate at 5 MiB (14-day retention). For Nginx/Caddy, block `/wp-content/uploads/breaktopup-logs/` or define `BREAKTOPUP_LOG_DIR` outside the web root.
* **Uninstall:** Removes plugin options, transients, scheduled actions, and logs while keeping historical `_bt_*` order metadata by default unless explicitly opted in (or `BREAKTOPUP_DELETE_ORDER_META` is defined).

== Frequently Asked Questions ==

= Does this plugin support WooCommerce HPOS? =

Yes. `custom_order_tables` compatibility is declared and all order operations use WooCommerce CRUD APIs.

= Can I attach BreakTopup packs to my existing WooCommerce products and variations? =

Yes. Click **Import / Link Pack** on any pack (or **Import / Setup** on any game) to search your store products, select a variation or auto-match all variations at once, and automatically adjust IDs, player fields, and BDT prices.

= Can a single customer payment trigger duplicate BreakTopup orders? =

No. Each paid WooCommerce order item persists a unique per-site `orderid` before submission, runs under atomic token-owned locks, enforces paid/non-refunded checks, and relies on BreakTopup's server-side `orderid` deduplication.

= Can I lock a custom price on a specific product or variation? =

Yes. Enable **Manual price lock** (`_bt_manual_price = yes`) on the product or variation; sync will continue updating cost and stock status without overwriting your WooCommerce selling price.

== Changelog ==

= 1.1.0 =
* Added one-click **Import / Link Pack** modal to attach packs to existing WooCommerce products/variations or create new products.
* Added **Selective Whole-Game Importer** and **Smart Variation Auto-Matching** with one-click ID, metadata, and price adjustment.
* Added inline store-link badges, instant table filtering, variable parent min–max price sync (`WC_Product_Variable::sync()`), stale sale-price clearing, and optional new-variation sync.
* Added margin-checked optional auto-approval for `409 price_changed` and automatic re-queueing for `awaiting_balance` items when wallet funds recover.
* Completed production security hardening: per-site `orderid` prefixes, token-owned DB locks, SSRF/redirect guards, scoped 429 cooldowns, atomic public player-check rate limiting, encrypted async webhook forwarding, rotating random-suffix logs, and allowlisted multisite uninstall cleanup.
* Added `filemtime()` cache-busting for admin CSS/JS assets.

= 1.0.0 =
* Initial release with BreakTopup Reseller API client, Action Scheduler order engine, HMAC-SHA256 webhooks, USD→BDT pricing, checkout fields, voucher delivery, admin meta box, HPOS compatibility, and optional name-check tools.
