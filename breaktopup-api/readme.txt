=== BreakTopup for WooCommerce ===
Contributors: breaktopup
Tags: woocommerce, breaktopup, topup, game top-up, voucher, digital delivery
Requires at least: 6.2
Tested up to: 6.7
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automated digital fulfillment for WooCommerce using the BreakTopup Reseller API: game top-ups, vouchers and email delivery, with price sync, order tracking, webhooks and signed callbacks.

== Description ==

BreakTopup for WooCommerce connects your store to the BreakTopup Reseller API (`https://breaktopup.com/api/v1`) so paid WooCommerce orders are fulfilled automatically.

**Features**

* Import BreakTopup games (as variable products, one variation per pack) or single packs (as simple products), or map existing products manually.
* Automatic BDT selling prices derived from the BreakTopup USD cost, your USDT→BDT rate, optional markup and rounding rule. Manual price locks are respected.
* Scheduled price and availability sync using `GET /products` and `GET /games/:id` (records `pricesAt` and `stale`), plus a one-click "Recalculate all mapped prices" tool that needs no API call.
* Delivery-type aware checkout fields: player ID, zone/server, character name and player email, including `maxQuantity` enforcement.
* Safe order submission using Action Scheduler: order IDs are persisted before sending, per-item and per-orderid locks prevent double submission, and a soft wallet balance guard avoids unnecessary `402` responses.
* Full order lifecycle handling for `pending`, `processing`, `review`, `success`, `partial` and `failed`, with polling, webhook processing, duplicate-event protection and out-of-order protection.
* Signed webhook endpoint at `/wp-json/breaktopup/v1/webhook` (HMAC-SHA256 over `timestamp.rawbody`).
* Voucher code delivery to the buyer (My Account, order emails and order view) with per-setting visibility controls.
* Redacted logging to `uploads/breaktopup-logs/` (deny-all `.htaccess`) — API keys, webhook secrets and voucher codes are never written to logs.
* Optional name-check tools built on the BreakTopup `/name-check*` endpoints.
* HPOS (High-Performance Order Storage) compatible. Uses WooCommerce CRUD APIs for order data.

**External service**

This plugin relies on the BreakTopup Reseller API at `https://breaktopup.com/api/v1`. An account, API key and funded wallet are required to use it. Requests send your API key in the `x-api-key` header; catalog, balance, player-check, order and name-check data come from that service. See https://breaktopup.com/developer for the API documentation and terms.

== Installation ==

1. Upload the `breaktopup-api` folder to `/wp-content/plugins/` or install the ZIP through **Plugins → Add New → Upload Plugin**.
2. Activate **BreakTopup for WooCommerce** (WooCommerce must be installed and active).
3. Go to **WooCommerce → BreakTopup** (or click **Settings** on the Plugins screen) to configure the plugin.

== Setup ==

1. **API key** — Generate an API key on the BreakTopup developer page, add your server's public IP to the BreakTopup IP whitelist, and paste the key under **Connection**. The key is stored server-side only and is never shown to customers. You can also define `BREAKTOPUP_API_KEY` in `wp-config.php` to override the stored option.
2. **USDT → BDT rate** — Under **Pricing**, enter the required `usdt_bdt_rate` (BDT per 1 USDT/USD), optional markup percent and rounding rule. BreakTopup prices and wallet balance are USD; selling prices are computed as `cost_usd × usdt_bdt_rate × (1 + markup_percent / 100)` and rounded per your setting. Changing the rate or markup lets you recalculate all mapped prices from stored USD costs without calling the API.
3. **Webhook URL and secret** — Copy your site's webhook URL, `rest_url( 'breaktopup/v1/webhook' )` (for example `https://example.com/wp-json/breaktopup/v1/webhook`), into the **Order webhook** field on the BreakTopup developer page. The URL must be HTTPS on port 443 with a valid certificate and a public IPv4 address. Copy the signing secret (`whsec_...`) back into **Orders/Webhook → Webhook secret**. The plugin verifies `X-BreakTopup-Signature` (`sha256=` + HMAC-SHA256 of `timestamp + "." + raw body` using the whole secret) and rejects timestamps more than 5 minutes off. Use **Send test event** on the BreakTopup developer page (`event: webhook.test`) to confirm the connection.
4. **Test connection** — Click **Test connection** under **Connection** to call `GET /balance` and confirm your API key, wallet balance and server IP.
5. **Import products** — Open **Product Lookup / Import**, list games or products, inspect packs, servers and required player fields, then import a game (variable product with one variation per pack) or a single pack (simple product). You can also map an existing product or variation manually. Set a sync interval so prices and availability stay current.
6. **Order settings** — Review the order timeout (default 200 seconds, minimum 190), automatic completion, code visibility, balance guard and logging options. Action Scheduler (bundled with WooCommerce) is strongly recommended; WP-Cron fallback shows a warning.

== Safety notes ==

* **No sandbox.** There is no test environment. Every successful `POST /order` is a real purchase that spends your BreakTopup wallet balance. Test with the cheapest pack first.
* **Real wallet spend.** The wallet balance is in USD. The soft balance guard only avoids predictable failures; a `402 insufficient_balance` response from `POST /order` is the source of truth.
* **Webhook secret.** Keep your `whsec_...` signing secret private and store it only in the plugin settings. Requests with missing or invalid signatures, or timestamps more than 5 minutes old, are rejected. Duplicate event IDs are ignored and stale `updatedAt` payloads do not overwrite newer state.
* **orderid idempotency.** One purchase equals one `orderid`. The order ID is saved before `POST /order` is sent, and repeating the same `orderid` never charges twice. After a timeout, network error, `500`, `502` or `504`, the plugin checks `GET /order/:orderid` before considering any retry. A `402` or a final `failed` order closes that `orderid`; a new one is used only for a deliberate new attempt. Never reuse an `orderid` for a different purchase.
* **Status, not `success`.** Only `order.status` decides the outcome. `pending`, `processing` and `review` are not final and are polled; the plugin never re-orders them.
* **Secrets and codes.** API keys and webhook secrets are kept server-side. Voucher/name-check codes are stored with the order item and shown according to your code visibility settings; logs redact secrets and codes, and raw callback bodies are never dumped into the plugin directory.
* **Logs.** Log files are written to `wp-content/uploads/breaktopup-logs/` with a deny-all `.htaccess` and `index.php`, and only when logging is enabled. On servers where `.htaccess` is ignored (for example nginx), block that path in your web server configuration.
* **Uninstall.** Uninstalling removes plugin options, transients, scheduled actions and the log directory. WooCommerce order and item meta (`_bt_*`) is kept as historical record by default; enable the uninstall cleanup option (or define `BREAKTOPUP_DELETE_ORDER_META` as `true`) only if you want it deleted.

== Frequently Asked Questions ==

= Does this plugin work with WooCommerce High-Performance Order Storage (HPOS)? =

Yes. Compatibility with `custom_order_tables` is declared and order data is read and updated through WooCommerce CRUD APIs.

= What happens if WooCommerce is deactivated? =

The plugin shows an admin notice and does not initialize. No PHP notices are emitted.

= Where do I find my webhook URL? =

It is `rest_url( 'breaktopup/v1/webhook' )`, shown on the plugin's Orders/Webhook settings tab. A query-string fallback (`?breaktopup_webhook=1`) is also available if the REST API is blocked.

= Can I prevent automatic price changes on a product? =

Yes. Set a manual price lock on the product or variation; the sync will update cost and availability metadata but will not overwrite its selling price.

== Changelog ==

= 1.0.0 =
* Initial release.
* BreakTopup Reseller API client with normalized responses, safe retry predicates and order timeout handling (minimum 190 seconds).
* Protected, redacted daily logger in `uploads/breaktopup-logs/`.
* Settings, product mapping, importer and scheduled USD→BDT price/availability sync.
* Checkout fields, validation, `maxQuantity` enforcement and voucher code delivery.
* Action Scheduler order submission with locks, polling, balance guard and `price_changed` review workflow.
* Signed REST webhook with dedupe and out-of-order protection.
* Admin order column, meta box, diagnostics and optional name-check tools.
* HPOS compatibility, multisite-aware uninstall cleanup and onboarding readme.
