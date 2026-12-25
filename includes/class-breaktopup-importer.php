<?php
/**
 * BreakTopup importer and price/availability sync.
 *
 * Imports BreakTopup games/packs as WooCommerce products (variable product per
 * game, variation per pack; simple product per pack) and keeps mapped
 * products' BDT selling prices and availability in sync with BreakTopup.
 *
 * @package BreakTopup_API
 */

if (!defined('ABSPATH')) {
    exit;
}

class Breaktopup_Importer {

    private const SYNC_HOOK          = 'breaktopup_sync_prices';
    private const SYNC_GROUP         = 'breaktopup';
    private const CRON_SCHEDULE_KEY  = 'breaktopup_sync_interval';
    private const GAME_DETAIL_BATCH  = 25;

    /** @var Breaktopup_Importer|null */
    private static $instance = null;

    /**
     * @return Breaktopup_Importer
     */
    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /** @var bool */
    private $hooks_registered = false;

    private function __construct() {
        $this->init();
    }

    /**
     * Register hooks (idempotent).
     */
    public function init() {
        if ($this->hooks_registered) {
            return;
        }
        $this->hooks_registered = true;

        add_action(self::SYNC_HOOK, [$this, 'run_scheduled_sync']);
        add_filter('cron_schedules', [$this, 'add_cron_schedule']);

        add_action('init', [$this, 'maybe_schedule_sync']);
        if (did_action('init')) {
            $this->maybe_schedule_sync();
        }
    }

    /* ---------------------------------------------------------------------
     * Scheduling
     * ------------------------------------------------------------------ */

    /**
     * Add the custom WP-Cron interval used by the fallback scheduler.
     *
     * @param array $schedules Existing schedules.
     * @return array
     */
    public function add_cron_schedule($schedules) {
        if (!is_array($schedules)) {
            $schedules = [];
        }
        $schedules[self::CRON_SCHEDULE_KEY] = [
            'interval' => $this->get_sync_interval_seconds(),
            'display'  => __('BreakTopup Sync', 'breaktopup-api'),
        ];
        return $schedules;
    }

    /**
     * @return int Sync interval in seconds.
     */
    private function get_sync_interval_seconds() {
        $interval = (string) Breaktopup_Settings::instance()->get('sync_interval', '30m');
        $map = [
            '15m'    => 900,
            '30m'    => 1800,
            'hourly' => 3600,
            '6h'     => 21600,
            'daily'  => 86400,
        ];
        return isset($map[$interval]) ? (int) $map[$interval] : 1800;
    }

    /**
     * Clear previous schedule and schedule the recurring sync when enabled.
     *
     * @param bool $force Force rescheduling even when a schedule already exists.
     */
    public function reschedule_sync($force = false) {
        $enabled = (bool) Breaktopup_Settings::instance()->get('auto_update_prices', true);
        $seconds = $this->get_sync_interval_seconds();

        $has_as = function_exists('as_schedule_recurring_action')
            && function_exists('as_next_scheduled_action')
            && function_exists('as_unschedule_all_actions');

        if ($has_as) {
            $next = as_next_scheduled_action(self::SYNC_HOOK, [], self::SYNC_GROUP);

            if (!$enabled) {
                as_unschedule_all_actions(self::SYNC_HOOK, [], self::SYNC_GROUP);
                wp_clear_scheduled_hook(self::SYNC_HOOK);
                return;
            }

            if (!$next || $force) {
                as_unschedule_all_actions(self::SYNC_HOOK, [], self::SYNC_GROUP);
                wp_clear_scheduled_hook(self::SYNC_HOOK);
                as_schedule_recurring_action(time() + 60, $seconds, self::SYNC_HOOK, [], self::SYNC_GROUP);
            }
            return;
        }

        // WP-Cron fallback.
        wp_clear_scheduled_hook(self::SYNC_HOOK);
        if (!$enabled) {
            return;
        }
        wp_schedule_event(time() + 60, self::CRON_SCHEDULE_KEY, self::SYNC_HOOK);
    }

    /**
     * Schedule on init when auto sync is enabled and nothing is scheduled.
     */
    public function maybe_schedule_sync() {
        $enabled = (bool) Breaktopup_Settings::instance()->get('auto_update_prices', true);

        if (function_exists('as_next_scheduled_action')) {
            $next = as_next_scheduled_action(self::SYNC_HOOK, [], self::SYNC_GROUP);
            if ($enabled && !$next) {
                $this->reschedule_sync(false);
            } elseif (!$enabled && $next) {
                $this->reschedule_sync(false);
            }
            return;
        }

        $next = wp_next_scheduled(self::SYNC_HOOK);
        if ($enabled && !$next) {
            $this->reschedule_sync(false);
        } elseif (!$enabled && $next) {
            $this->reschedule_sync(false);
        }
    }

    /**
     * Action Scheduler / WP-Cron callback for the recurring sync.
     *
     * @return array
     */
    public function run_scheduled_sync() {
        return $this->sync_prices(false);
    }

    /* ---------------------------------------------------------------------
     * Import: games (variable product + variations)
     * ------------------------------------------------------------------ */

    /**
     * Import one BreakTopup game as a variable product (supports selective packs, publish status, category & image).
     *
     * @param string $game_id BreakTopup game ID.
     * @param array  $options Optional overrides: pack_ids, status, title, attribute_name, category_id, sideload_image.
     * @return array
     */
    public function import_game($game_id, $options = []) {
        $options = is_array($options) ? $options : [];
        $game_id = sanitize_text_field((string) $game_id);
        if ($game_id === '') {
            return $this->import_failure('Game ID is required.');
        }

        if (!class_exists('WC_Product_Variable') || !class_exists('WC_Product_Variation') || !class_exists('WC_Product_Attribute')) {
            return $this->import_failure('WooCommerce is not active.');
        }

        $api_result = Breaktopup_API::instance()->get_game($game_id);
        if (empty($api_result['ok'])) {
            return $this->import_failure('Could not load game from BreakTopup: ' . $this->format_api_error($api_result));
        }

        $game = $api_result['data']['game'] ?? null;
        if (!is_array($game)) {
            return $this->import_failure(sprintf('BreakTopup did not return game details for "%s".', $game_id));
        }

        $rate = (float) Breaktopup_Settings::instance()->get('usdt_bdt_rate', 0);
        if ($rate <= 0) {
            return $this->import_failure('Configure the USDT→BDT exchange rate before importing products.');
        }

        $existing_id = $this->find_existing_game_product($game_id);
        if ($existing_id > 0) {
            return [
                'ok'                  => true,
                'message'             => sprintf('Game "%s" is already imported (product #%d).', $game_id, $existing_id),
                'product_id'          => $existing_id,
                'created'             => 0,
                'skipped'             => 1,
                'skipped_product_ids' => [],
                'status'              => 'skipped',
            ];
        }

        $game_name = (isset($options['title']) && is_scalar($options['title']) && trim((string) $options['title']) !== '')
            ? sanitize_text_field((string) $options['title'])
            : ((isset($game['name']) && is_scalar($game['name'])) ? sanitize_text_field((string) $game['name']) : '');
        if ($game_name === '') {
            $game_name = $game_id;
        }

        $post_status = $this->resolve_import_status($options['status'] ?? null);
        $attr_name   = (isset($options['attribute_name']) && is_scalar($options['attribute_name']) && trim((string) $options['attribute_name']) !== '')
            ? sanitize_text_field((string) $options['attribute_name'])
            : 'Pack';
        $category_id = isset($options['category_id']) ? absint($options['category_id']) : 0;
        $sideload_img = !empty($options['sideload_image']);

        $selected_filter = [];
        if (!empty($options['pack_ids']) && is_array($options['pack_ids'])) {
            foreach ($options['pack_ids'] as $sel_pid) {
                if (is_scalar($sel_pid) && trim((string) $sel_pid) !== '') {
                    $selected_filter[strtolower(trim((string) $sel_pid))] = true;
                }
            }
        }

        $delivery             = (isset($game['delivery']) && is_scalar($game['delivery'])) ? sanitize_text_field((string) $game['delivery']) : '';
        $requires_userid      = $this->to_yes_no($game['requiresUserId'] ?? false);
        $requires_zoneid      = $this->to_yes_no($game['requiresZoneId'] ?? false);
        $requires_charname    = $this->to_yes_no($game['requiresCharName'] ?? false);
        $requires_playeremail = $this->to_yes_no($game['requiresPlayerEmail'] ?? false);
        $user_id_label        = (isset($game['userIdLabel']) && is_scalar($game['userIdLabel'])) ? sanitize_text_field((string) $game['userIdLabel']) : '';
        $servers              = $this->sanitize_servers($game['servers'] ?? []);
        $servers_json         = wp_json_encode($servers);
        if (!is_string($servers_json)) {
            $servers_json = '[]';
        }
        $max_quantity = max(1, isset($game['maxQuantity']) ? (int) $game['maxQuantity'] : 1);
        $image_url    = (isset($game['image']) && is_scalar($game['image'])) ? esc_url_raw((string) $game['image'], ['https']) : '';
        $prices_at    = (isset($game['pricesAt']) && is_scalar($game['pricesAt'])) ? sanitize_text_field((string) $game['pricesAt']) : '';
        $stale_flag   = $this->to_yes_no($game['stale'] ?? false);
        $last_sync_at = gmdate('c');

        $packs_raw           = (isset($game['packs']) && is_array($game['packs'])) ? $game['packs'] : [];
        $valid_packs         = [];
        $skipped_product_ids = [];
        $seen_pids           = [];

        foreach ($packs_raw as $pack) {
            if (!is_array($pack)) {
                continue;
            }
            $pack_pid  = (isset($pack['productId']) && is_scalar($pack['productId'])) ? sanitize_text_field((string) $pack['productId']) : '';
            $pack_name = (isset($pack['name']) && is_scalar($pack['name'])) ? sanitize_text_field((string) $pack['name']) : '';

            if ($pack_pid === '' || $pack_name === '') {
                if ($pack_pid !== '') {
                    $skipped_product_ids[] = $pack_pid;
                }
                continue;
            }

            $pid_key = strtolower($pack_pid);
            if (!empty($selected_filter) && !isset($selected_filter[$pid_key])) {
                continue;
            }
            if (isset($seen_pids[$pid_key])) {
                $skipped_product_ids[] = $pack_pid;
                continue;
            }
            $seen_pids[$pid_key] = true;

            $valid_packs[] = [
                'product_id' => $pack_pid,
                'pack_id'    => (isset($pack['id']) && is_scalar($pack['id'])) ? sanitize_text_field((string) $pack['id']) : '',
                'name'       => $pack_name,
                'price'      => (isset($pack['price']) && is_numeric($pack['price'])) ? (float) $pack['price'] : 0.0,
            ];
        }

        // Filter out packs already mapped elsewhere before creating the parent product & attributes.
        $packs_to_create = [];
        foreach ($valid_packs as $pack) {
            if ($this->find_existing_product_by_product_id($pack['product_id']) > 0) {
                $skipped_product_ids[] = $pack['product_id'];
                continue;
            }
            $packs_to_create[] = $pack;
        }

        if (empty($packs_to_create)) {
            return [
                'ok'                  => true,
                'message'             => sprintf('All packs for game "%s" are already mapped. Skipped.', $game_name),
                'product_id'          => 0,
                'created'             => 0,
                'skipped'             => count($skipped_product_ids),
                'skipped_product_ids' => $skipped_product_ids,
                'status'              => 'skipped',
            ];
        }

        $attribute_key = sanitize_title($attr_name);
        $pack_names    = [];
        foreach ($packs_to_create as $pack) {
            $pack_names[] = $pack['name'];
        }

        $attribute = new WC_Product_Attribute();
        $attribute->set_id(0);
        $attribute->set_name($attr_name);
        $attribute->set_options($pack_names);
        $attribute->set_visible(true);
        $attribute->set_variation(true);

        $product = new WC_Product_Variable();
        $product->set_name($game_name);
        $product->set_status($post_status);
        $product->set_virtual(true);
        $product->set_attributes([$attribute_key => $attribute]);
        if (!empty($pack_names)) {
            $product->set_default_attributes([$attribute_key => $pack_names[0]]);
        }
        if ($category_id > 0 && method_exists($product, 'set_category_ids')) {
            $product->set_category_ids([$category_id]);
        }

        $parent_id = (int) $product->save();
        if ($parent_id <= 0) {
            return $this->import_failure(sprintf('Failed to create the WooCommerce product for game "%s".', $game_name));
        }

        update_post_meta($parent_id, '_bt_game_id', $game_id);
        update_post_meta($parent_id, '_bt_delivery', $delivery);
        update_post_meta($parent_id, '_bt_requires_userid', $requires_userid);
        update_post_meta($parent_id, '_bt_requires_zoneid', $requires_zoneid);
        update_post_meta($parent_id, '_bt_requires_charname', $requires_charname);
        update_post_meta($parent_id, '_bt_requires_player_email', $requires_playeremail);
        update_post_meta($parent_id, '_bt_user_id_label', $user_id_label);
        update_post_meta($parent_id, '_bt_servers_json', $servers_json);
        update_post_meta($parent_id, '_bt_max_quantity', $max_quantity);
        update_post_meta($parent_id, '_bt_image_url', $image_url);
        update_post_meta($parent_id, '_bt_prices_at', $prices_at);
        update_post_meta($parent_id, '_bt_stale', $stale_flag);
        update_post_meta($parent_id, '_bt_last_sync_at', $last_sync_at);

        if ($sideload_img && $image_url !== '') {
            $this->maybe_sideload_image($parent_id, $image_url, $game_name);
        }

        $settings = Breaktopup_Settings::instance();
        $created  = 0;

        foreach ($packs_to_create as $pack) {
            $cost_usd      = (float) $pack['price'];
            $price         = (float) $settings->calculate_sell_price_bdt($cost_usd);
            $valid_pricing = is_finite($cost_usd) && $cost_usd > 0 && is_finite($price) && $price > 0;

            $variation = new WC_Product_Variation();
            $variation->set_parent_id($parent_id);
            $variation->set_attributes([$attribute_key => $pack['name']]);
            $variation->set_virtual(true);
            if ($valid_pricing) {
                $variation->set_status('publish');
                $variation->set_regular_price(wc_format_decimal($price, wc_get_price_decimals()));
            } else {
                $variation->set_status('draft');
                $variation->set_stock_status('outofstock');
            }

            $variation_id = (int) $variation->save();
            if ($variation_id <= 0) {
                $skipped_product_ids[] = $pack['product_id'];
                $this->log('warning', 'Failed to create variation during BreakTopup game import.', [
                    'game_id'    => $game_id,
                    'product_id' => $pack['product_id'],
                ]);
                continue;
            }

            update_post_meta($variation_id, '_bt_product_id', $pack['product_id']);
            update_post_meta($variation_id, '_bt_pack_id', $pack['pack_id']);
            update_post_meta($variation_id, '_bt_game_id', $game_id);
            update_post_meta($variation_id, '_bt_cost_usd', $cost_usd);
            update_post_meta($variation_id, '_bt_availability', 'available');
            update_post_meta($variation_id, '_bt_auto_price', 'yes');
            update_post_meta($variation_id, '_bt_manual_price', 'no');
            update_post_meta($variation_id, '_bt_sell_price_bdt', $price);
            update_post_meta($variation_id, '_bt_usdt_rate_used', $rate);
            update_post_meta($variation_id, '_bt_last_price_sync', $last_sync_at);

            $created++;
        }

        if (class_exists('Breaktopup_Product') && method_exists(Breaktopup_Product::instance(), 'sync_variable_parent_prices')) {
            Breaktopup_Product::instance()->sync_variable_parent_prices($parent_id);
        }

        $skipped_count = count($skipped_product_ids);
        $message       = $created > 0
            ? sprintf('Imported "%s" with %d pack(s).', $game_name, $created)
            : sprintf('Created "%s" but no packs were imported.', $game_name);
        if ($skipped_count > 0) {
            $message .= ' ' . sprintf('Skipped %d pack(s).', $skipped_count);
        }

        $this->log('info', 'Imported BreakTopup game.', [
            'game_id'    => $game_id,
            'product_id' => $parent_id,
            'created'    => $created,
            'skipped'    => $skipped_count,
        ]);

        return [
            'ok'                  => true,
            'message'             => $message,
            'product_id'          => $parent_id,
            'created'             => $created,
            'skipped'             => $skipped_count,
            'skipped_product_ids' => array_values($skipped_product_ids),
            'status'              => 'imported',
        ];
    }

    /* ---------------------------------------------------------------------
     * Import: single product (simple product)
     * ------------------------------------------------------------------ */

    /**
     * Import one BreakTopup product (pack) as a simple product.
     *
     * @param string $product_id BreakTopup productId.
     * @param array  $options    Optional overrides: status, title, category_id, sideload_image.
     * @return array
     */
    public function import_product($product_id, $options = []) {
        $options    = is_array($options) ? $options : [];
        $product_id = sanitize_text_field((string) $product_id);
        if ($product_id === '') {
            return $this->import_failure('Product ID is required.');
        }

        if (!class_exists('WC_Product_Simple')) {
            return $this->import_failure('WooCommerce is not active.');
        }

        $products_result = Breaktopup_API::instance()->get_products();
        if (empty($products_result['ok'])) {
            return $this->import_failure('Could not load products from BreakTopup: ' . $this->format_api_error($products_result));
        }

        $products = $products_result['data']['products'] ?? null;
        if (!is_array($products)) {
            return $this->import_failure('BreakTopup returned an invalid products list.');
        }

        $item = null;
        foreach ($products as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row_pid = (isset($row['productId']) && is_scalar($row['productId'])) ? sanitize_text_field((string) $row['productId']) : '';
            if ($row_pid !== '' && strcasecmp($row_pid, $product_id) === 0) {
                $item = $row;
                break;
            }
        }

        if ($item === null) {
            return $this->import_failure(sprintf('BreakTopup product "%s" was not found.', $product_id));
        }

        $canonical_pid = (isset($item['productId']) && is_scalar($item['productId'])) ? sanitize_text_field((string) $item['productId']) : $product_id;

        $existing_id = $this->find_existing_product_by_product_id($canonical_pid);
        if ($existing_id <= 0 && strcasecmp($canonical_pid, $product_id) !== 0) {
            $existing_id = $this->find_existing_product_by_product_id($product_id);
        }
        if ($existing_id > 0) {
            $reported_id = $existing_id;
            if (get_post_type($existing_id) === 'product_variation') {
                $parent_id = (int) wp_get_post_parent_id($existing_id);
                if ($parent_id > 0) {
                    $reported_id = $parent_id;
                }
            }
            return [
                'ok'                  => true,
                'message'             => sprintf('Product "%s" is already imported (product #%d).', $canonical_pid, $reported_id),
                'product_id'          => $reported_id,
                'created'             => 0,
                'skipped'             => 1,
                'skipped_product_ids' => [$canonical_pid],
                'status'              => 'skipped',
            ];
        }

        $settings = Breaktopup_Settings::instance();
        $rate     = (float) $settings->get('usdt_bdt_rate', 0);
        if ($rate <= 0) {
            return $this->import_failure('Configure the USDT→BDT exchange rate before importing products.');
        }

        $game_id = (isset($item['gameId']) && is_scalar($item['gameId'])) ? sanitize_text_field((string) $item['gameId']) : '';
        $game    = [];
        if ($game_id !== '') {
            $game_result = Breaktopup_API::instance()->get_game($game_id);
            if (!empty($game_result['ok']) && isset($game_result['data']['game']) && is_array($game_result['data']['game'])) {
                $game = $game_result['data']['game'];
            }
        }
        $detail = !empty($game) ? array_merge($item, $game) : $item;

        $item_name = (isset($item['name']) && is_scalar($item['name'])) ? sanitize_text_field((string) $item['name']) : '';
        if ($item_name === '') {
            $item_name = $canonical_pid;
        }

        $game_name = '';
        if (!empty($game['name']) && is_scalar($game['name'])) {
            $game_name = sanitize_text_field((string) $game['name']);
        } elseif (!empty($item['game']) && is_scalar($item['game'])) {
            $game_name = sanitize_text_field((string) $item['game']);
        }

        $name = (isset($options['title']) && is_scalar($options['title']) && trim((string) $options['title']) !== '')
            ? sanitize_text_field((string) $options['title'])
            : $item_name;
        if ((!isset($options['title']) || trim((string) $options['title']) === '') && $game_name !== '' && stripos($item_name, $game_name) === false) {
            $name = $game_name . ' - ' . $item_name;
        }

        $post_status = $this->resolve_import_status($options['status'] ?? null);
        $category_id = isset($options['category_id']) ? absint($options['category_id']) : 0;
        $sideload_img = !empty($options['sideload_image']);

        $cost_usd      = (isset($item['price']) && is_numeric($item['price'])) ? (float) $item['price'] : 0.0;
        $price         = (float) $settings->calculate_sell_price_bdt($cost_usd);
        $valid_pricing = is_finite($cost_usd) && $cost_usd > 0 && is_finite($price) && $price > 0;

        $pack_id = '';
        if (!empty($game['packs']) && is_array($game['packs'])) {
            foreach ($game['packs'] as $pack) {
                if (!is_array($pack)) {
                    continue;
                }
                $pack_pid = (isset($pack['productId']) && is_scalar($pack['productId'])) ? sanitize_text_field((string) $pack['productId']) : '';
                if ($pack_pid !== '' && strcasecmp($pack_pid, $canonical_pid) === 0) {
                    $pack_id = (isset($pack['id']) && is_scalar($pack['id'])) ? sanitize_text_field((string) $pack['id']) : '';
                    break;
                }
            }
        }
        if ($pack_id === '' && isset($item['packId']) && is_scalar($item['packId'])) {
            $pack_id = sanitize_text_field((string) $item['packId']);
        }

        $product = new WC_Product_Simple();
        $product->set_name($name);
        $product->set_virtual(true);
        if ($valid_pricing) {
            $product->set_status($post_status);
            $product->set_regular_price(wc_format_decimal($price, wc_get_price_decimals()));
        } else {
            $product->set_status('draft');
            $product->set_stock_status('outofstock');
        }
        if ($category_id > 0 && method_exists($product, 'set_category_ids')) {
            $product->set_category_ids([$category_id]);
        }

        $new_id = (int) $product->save();
        if ($new_id <= 0) {
            return $this->import_failure(sprintf('Failed to create the WooCommerce product for "%s".', $name));
        }

        $now      = gmdate('c');
        $servers  = $this->sanitize_servers($detail['servers'] ?? []);
        $servers_json = wp_json_encode($servers);
        if (!is_string($servers_json)) {
            $servers_json = '[]';
        }
        $prices_at = (isset($detail['pricesAt']) && is_scalar($detail['pricesAt'])) ? sanitize_text_field((string) $detail['pricesAt']) : '';
        $image_url = (isset($detail['image']) && is_scalar($detail['image'])) ? esc_url_raw((string) $detail['image'], ['https']) : '';

        update_post_meta($new_id, '_bt_product_id', $canonical_pid);
        update_post_meta($new_id, '_bt_pack_id', $pack_id);
        update_post_meta($new_id, '_bt_game_id', $game_id);
        update_post_meta($new_id, '_bt_cost_usd', $cost_usd);
        update_post_meta($new_id, '_bt_availability', 'available');
        update_post_meta($new_id, '_bt_auto_price', 'yes');
        update_post_meta($new_id, '_bt_manual_price', 'no');
        update_post_meta($new_id, '_bt_sell_price_bdt', $price);
        update_post_meta($new_id, '_bt_usdt_rate_used', $rate);
        update_post_meta($new_id, '_bt_last_price_sync', $now);

        update_post_meta($new_id, '_bt_delivery', (isset($detail['delivery']) && is_scalar($detail['delivery'])) ? sanitize_text_field((string) $detail['delivery']) : '');
        update_post_meta($new_id, '_bt_requires_userid', $this->to_yes_no($detail['requiresUserId'] ?? false));
        update_post_meta($new_id, '_bt_requires_zoneid', $this->to_yes_no($detail['requiresZoneId'] ?? false));
        update_post_meta($new_id, '_bt_requires_charname', $this->to_yes_no($detail['requiresCharName'] ?? false));
        update_post_meta($new_id, '_bt_requires_player_email', $this->to_yes_no($detail['requiresPlayerEmail'] ?? false));
        update_post_meta($new_id, '_bt_user_id_label', (isset($detail['userIdLabel']) && is_scalar($detail['userIdLabel'])) ? sanitize_text_field((string) $detail['userIdLabel']) : '');
        update_post_meta($new_id, '_bt_max_quantity', max(1, isset($detail['maxQuantity']) ? (int) $detail['maxQuantity'] : 1));
        update_post_meta($new_id, '_bt_servers_json', $servers_json);
        update_post_meta($new_id, '_bt_prices_at', $prices_at);
        update_post_meta($new_id, '_bt_stale', $this->to_yes_no($detail['stale'] ?? false));
        update_post_meta($new_id, '_bt_last_sync_at', $now);
        update_post_meta($new_id, '_bt_image_url', $image_url);

        if ($sideload_img && $image_url !== '') {
            $this->maybe_sideload_image($new_id, $image_url, $name);
        }

        $this->log('info', 'Imported BreakTopup product.', [
            'product_id' => $canonical_pid,
            'post_id'    => $new_id,
        ]);

        return [
            'ok'                  => true,
            'message'             => sprintf('Imported "%s".', $name),
            'product_id'          => $new_id,
            'created'             => 1,
            'skipped'             => 0,
            'skipped_product_ids' => [],
            'status'              => 'imported',
        ];
    }

    /* ---------------------------------------------------------------------
     * One-click attach & auto-match helpers
     * ------------------------------------------------------------------ */

    /**
     * Build a fast local lookup index of all BreakTopup-mapped products/variations and games.
     *
     * @return array{by_product_id:array,by_game_id:array}
     */
    public function get_local_mapping_index() {
        global $wpdb;
        $by_pid  = [];
        $by_game = [];

        if (!$wpdb || !is_object($wpdb) || empty($wpdb->postmeta)) {
            return ['by_product_id' => $by_pid, 'by_game_id' => $by_game];
        }

        $rows = $wpdb->get_results(
            "SELECT p.ID, p.post_parent, p.post_type, p.post_title, p.post_status, pm.meta_key, pm.meta_value
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key IN ('_bt_product_id', '_bt_game_id', '_bt_sell_price_bdt', '_bt_manual_price')
               AND p.post_type IN ('product', 'product_variation')
               AND p.post_status NOT IN ('trash', 'auto-draft')",
            defined('ARRAY_A') ? ARRAY_A : 'ARRAY_A'
        );

        $posts_meta = [];
        foreach ((array) $rows as $row) {
            $id = isset($row['ID']) ? (int) $row['ID'] : 0;
            if ($id <= 0) {
                continue;
            }
            if (!isset($posts_meta[$id])) {
                $posts_meta[$id] = [
                    'id'        => $id,
                    'parent_id' => isset($row['post_parent']) ? (int) $row['post_parent'] : 0,
                    'type'      => (string) ($row['post_type'] ?? 'product'),
                    'title'     => (string) ($row['post_title'] ?? ''),
                    'status'    => (string) ($row['post_status'] ?? ''),
                ];
            }
            $posts_meta[$id][$row['meta_key']] = (string) ($row['meta_value'] ?? '');
        }

        $game_pack_counts = [];
        foreach ($posts_meta as $id => $info) {
            $bt_pid = trim((string) ($info['_bt_product_id'] ?? ''));
            $gid    = trim((string) ($info['_bt_game_id'] ?? ''));
            if ($bt_pid !== '') {
                $edit_id = ($info['type'] === 'product_variation' && $info['parent_id'] > 0) ? $info['parent_id'] : $id;
                $by_pid[strtolower($bt_pid)] = [
                    'wc_id'          => $id,
                    'parent_id'      => $edit_id,
                    'is_variation'   => ($info['type'] === 'product_variation'),
                    'title'          => $info['title'],
                    'sell_price_bdt' => isset($info['_bt_sell_price_bdt']) && is_numeric($info['_bt_sell_price_bdt']) ? (float) $info['_bt_sell_price_bdt'] : 0.0,
                    'manual_price'   => (($info['_bt_manual_price'] ?? '') === 'yes'),
                ];
                if ($gid !== '') {
                    $game_pack_counts[$gid] = ($game_pack_counts[$gid] ?? 0) + 1;
                }
            }
        }

        foreach ($posts_meta as $id => $info) {
            if ($info['type'] !== 'product') {
                continue;
            }
            $gid = trim((string) ($info['_bt_game_id'] ?? ''));
            if ($gid !== '' && !isset($by_game[$gid])) {
                $by_game[$gid] = [
                    'wc_id'        => $id,
                    'title'        => $info['title'],
                    'status'       => $info['status'],
                    'mapped_packs' => (int) ($game_pack_counts[$gid] ?? 0),
                ];
            }
        }

        return [
            'by_product_id' => $by_pid,
            'by_game_id'    => $by_game,
        ];
    }

    /**
     * Attach a BreakTopup pack (productId) to an existing WooCommerce simple product or variation.
     *
     * @param string $bt_product_id BreakTopup 5-char productId.
     * @param int    $wc_target_id  Existing WC simple product ID or variation ID.
     * @param array  $options       Optional: keep_price (bool), sync_game_meta (bool), product_row (array), game (array).
     * @return array
     */
    public function attach_pack_to_wc($bt_product_id, $wc_target_id, $options = []) {
        $options       = is_array($options) ? $options : [];
        $bt_product_id = sanitize_text_field((string) $bt_product_id);
        $wc_target_id  = absint($wc_target_id);

        if ($bt_product_id === '' || $wc_target_id <= 0) {
            return $this->import_failure('BreakTopup product ID and target WooCommerce product/variation ID are required.');
        }

        if (!function_exists('wc_get_product')) {
            return $this->import_failure('WooCommerce is not active.');
        }

        $target_product = wc_get_product($wc_target_id);
        if (!$target_product) {
            return $this->import_failure(sprintf('WooCommerce product/variation #%d was not found.', $wc_target_id));
        }

        if (!method_exists($target_product, 'is_type') || !$target_product->is_type(['simple', 'variation'])) {
            return $this->import_failure('Target must be a simple product or a specific product variation.');
        }

        $target_status = method_exists($target_product, 'get_status') ? (string) $target_product->get_status() : '';
        if (in_array($target_status, ['trash', 'auto-draft'], true)) {
            return $this->import_failure('Cannot attach to a trashed or auto-draft product/variation.');
        }

        $parent_id = ($target_product->is_type('variation') && method_exists($target_product, 'get_parent_id'))
            ? (int) $target_product->get_parent_id()
            : $wc_target_id;

        if (function_exists('current_user_can') && ((function_exists('is_user_logged_in') && is_user_logged_in()) || (function_exists('wp_doing_ajax') && wp_doing_ajax()))) {
            if (!current_user_can('edit_post', $wc_target_id) || ($parent_id > 0 && $parent_id !== $wc_target_id && !current_user_can('edit_post', $parent_id))) {
                return $this->import_failure('You do not have permission to edit this WooCommerce product.');
            }
        }

        $item = !empty($options['product_row']) && is_array($options['product_row']) ? $options['product_row'] : null;
        if ($item === null) {
            $products_result = Breaktopup_API::instance()->get_products();
            if (empty($products_result['ok'])) {
                return $this->import_failure('Could not load products from BreakTopup: ' . $this->format_api_error($products_result));
            }
            $products = $products_result['data']['products'] ?? [];
            foreach ((array) $products as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $row_pid = (isset($row['productId']) && is_scalar($row['productId'])) ? sanitize_text_field((string) $row['productId']) : '';
                if ($row_pid !== '' && strcasecmp($row_pid, $bt_product_id) === 0) {
                    $item = $row;
                    break;
                }
            }
        }

        if (!is_array($item)) {
            return $this->import_failure(sprintf('BreakTopup product "%s" was not found.', $bt_product_id));
        }

        $canonical_pid = (isset($item['productId']) && is_scalar($item['productId'])) ? sanitize_text_field((string) $item['productId']) : $bt_product_id;
        $existing_pid  = $this->find_existing_product_by_product_id($canonical_pid);
        if ($existing_pid > 0 && $existing_pid !== $wc_target_id && empty($options['allow_relink'])) {
            return $this->import_failure(sprintf('BreakTopup product "%s" is already mapped to WooCommerce item #%d.', $canonical_pid, $existing_pid));
        }

        $game_id       = (isset($item['gameId']) && is_scalar($item['gameId'])) ? sanitize_text_field((string) $item['gameId']) : '';
        $game          = !empty($options['game']) && is_array($options['game']) ? $options['game'] : [];

        if (empty($game) && $game_id !== '') {
            $game_result = Breaktopup_API::instance()->get_game($game_id);
            if (!empty($game_result['ok']) && isset($game_result['data']['game']) && is_array($game_result['data']['game'])) {
                $game = $game_result['data']['game'];
            }
        }

        $pack_id = '';
        if (!empty($game['packs']) && is_array($game['packs'])) {
            foreach ($game['packs'] as $pack) {
                if (!is_array($pack)) {
                    continue;
                }
                $pack_pid = (isset($pack['productId']) && is_scalar($pack['productId'])) ? sanitize_text_field((string) $pack['productId']) : '';
                if ($pack_pid !== '' && strcasecmp($pack_pid, $canonical_pid) === 0) {
                    $pack_id = (isset($pack['id']) && is_scalar($pack['id'])) ? sanitize_text_field((string) $pack['id']) : '';
                    break;
                }
            }
        }
        if ($pack_id === '' && isset($item['packId']) && is_scalar($item['packId'])) {
            $pack_id = sanitize_text_field((string) $item['packId']);
        }

        $sync_game_meta = !array_key_exists('sync_game_meta', $options) || !empty($options['sync_game_meta']);

        if ($sync_game_meta && $parent_id > 0) {
            if ($game_id !== '') {
                $existing_parent_game = trim((string) get_post_meta($parent_id, '_bt_game_id', true));
                if ($existing_parent_game !== '' && strcasecmp($existing_parent_game, $game_id) !== 0 && empty($options['allow_relink'])) {
                    return $this->import_failure(sprintf('Parent product #%d is already mapped to game "%s".', $parent_id, $existing_parent_game));
                }
            }
            $detail = !empty($game) ? array_merge($item, $game) : $item;
            if ($game_id !== '' && empty($detail['id'])) {
                $detail['id'] = $game_id;
            }
            if (class_exists('Breaktopup_Product') && method_exists(Breaktopup_Product::instance(), 'apply_game_metadata')) {
                Breaktopup_Product::instance()->apply_game_metadata($parent_id, $detail);
            }
        }

        $keep_price = !empty($options['keep_price']);
        $cost_usd   = (isset($item['price']) && is_numeric($item['price'])) ? (float) $item['price'] : 0.0;
        $now        = gmdate('c');

        update_post_meta($wc_target_id, '_bt_product_id', $canonical_pid);
        update_post_meta($wc_target_id, '_bt_pack_id', $pack_id);
        if ($game_id !== '') {
            update_post_meta($wc_target_id, '_bt_game_id', $game_id);
        }
        update_post_meta($wc_target_id, '_bt_availability', 'available');
        update_post_meta($wc_target_id, '_bt_auto_price', $keep_price ? 'no' : 'yes');
        update_post_meta($wc_target_id, '_bt_manual_price', $keep_price ? 'yes' : 'no');
        update_post_meta($wc_target_id, '_bt_last_price_sync', $now);

        $sell_bdt = 0.0;
        if (class_exists('Breaktopup_Product') && method_exists(Breaktopup_Product::instance(), 'update_price_from_cost')) {
            $sell_bdt = (float) Breaktopup_Product::instance()->update_price_from_cost($wc_target_id, $cost_usd, true);
        }

        $target_title = method_exists($target_product, 'get_name') ? (string) $target_product->get_name() : ('#' . $wc_target_id);
        $this->log('info', 'Attached BreakTopup pack to existing WooCommerce product/variation.', [
            'product_id' => $canonical_pid,
            'pack_id'    => $pack_id,
            'game_id'    => $game_id,
            'wc_target'  => $wc_target_id,
            'parent_id'  => $parent_id,
            'cost_usd'   => $cost_usd,
            'sell_bdt'   => $sell_bdt,
        ]);

        return [
            'ok'             => true,
            'message'        => $sell_bdt > 0 && !$keep_price
                ? sprintf('Attached %s to "%s" and adjusted price to ৳%s.', $canonical_pid, $target_title, number_format($sell_bdt, 2, '.', ''))
                : sprintf('Attached %s to "%s".', $canonical_pid, $target_title),
            'product_id'     => $parent_id,
            'target_id'      => $wc_target_id,
            'bt_product_id'  => $canonical_pid,
            'pack_id'        => $pack_id,
            'game_id'        => $game_id,
            'cost_usd'       => $cost_usd,
            'sell_price_bdt' => $sell_bdt,
            'created'        => 0,
            'skipped'        => 0,
            'status'         => 'attached',
        ];
    }

    /**
     * Auto-match an existing WooCommerce variable product's variations against a BreakTopup game's packs.
     *
     * @param string $game_id      BreakTopup game ID.
     * @param int    $wc_parent_id Existing WooCommerce variable product ID.
     * @return array
     */
    public function auto_match_game_variations($game_id, $wc_parent_id = 0) {
        $game_id      = sanitize_text_field((string) $game_id);
        $wc_parent_id = absint($wc_parent_id);

        if ($game_id === '') {
            return ['ok' => false, 'message' => 'Game ID is required.'];
        }

        $game_result = Breaktopup_API::instance()->get_game($game_id);
        if (empty($game_result['ok'])) {
            return ['ok' => false, 'message' => 'Could not load game from BreakTopup: ' . $this->format_api_error($game_result)];
        }

        $game = $game_result['data']['game'] ?? null;
        if (!is_array($game)) {
            return ['ok' => false, 'message' => sprintf('BreakTopup did not return game details for "%s".', $game_id)];
        }

        $settings   = Breaktopup_Settings::instance();
        $packs_out  = [];
        foreach ((array) ($game['packs'] ?? []) as $pack) {
            if (!is_array($pack)) {
                continue;
            }
            $pid  = (isset($pack['productId']) && is_scalar($pack['productId'])) ? sanitize_text_field((string) $pack['productId']) : '';
            $name = (isset($pack['name']) && is_scalar($pack['name'])) ? sanitize_text_field((string) $pack['name']) : '';
            if ($pid === '' || $name === '') {
                continue;
            }
            $cost = (isset($pack['price']) && is_numeric($pack['price'])) ? (float) $pack['price'] : 0.0;
            $packs_out[] = [
                'productId'      => $pid,
                'packId'         => (isset($pack['id']) && is_scalar($pack['id'])) ? sanitize_text_field((string) $pack['id']) : '',
                'name'           => $name,
                'tag'            => (isset($pack['tag']) && is_scalar($pack['tag'])) ? sanitize_text_field((string) $pack['tag']) : '',
                'price'          => $cost,
                'sell_price_bdt' => (float) $settings->calculate_sell_price_bdt($cost),
            ];
        }

        $variations_out = [];
        if ($wc_parent_id > 0 && function_exists('wc_get_product')) {
            $parent = wc_get_product($wc_parent_id);
            if (!$parent || !method_exists($parent, 'is_type') || !$parent->is_type('variable')) {
                return ['ok' => false, 'message' => sprintf('Product #%d is not a WooCommerce variable product.', $wc_parent_id)];
            }

            $child_ids = method_exists($parent, 'get_children') ? $parent->get_children() : [];
            $used_pids = [];

            // Pass 1: score every variation vs every pack.
            $raw_vars = [];
            foreach ((array) $child_ids as $vid) {
                $vid = (int) $vid;
                $var = wc_get_product($vid);
                if (!$var) {
                    continue;
                }
                $attrs = method_exists($var, 'get_attributes') ? $var->get_attributes() : [];
                $label_parts = [];
                foreach ((array) $attrs as $val) {
                    if (is_scalar($val) && trim((string) $val) !== '') {
                        $label_parts[] = trim((string) $val);
                    }
                }
                $label = !empty($label_parts) ? implode(' / ', $label_parts) : (method_exists($var, 'get_name') ? (string) $var->get_name() : ('#' . $vid));
                $sku   = method_exists($var, 'get_sku') ? (string) $var->get_sku() : '';
                $cur_pid = trim((string) get_post_meta($vid, '_bt_product_id', true));
                $cur_pack = trim((string) get_post_meta($vid, '_bt_pack_id', true));

                $best_pid  = '';
                $best_conf = 'unmatched';
                $best_score = 0;

                foreach ($packs_out as $p) {
                    $p_key = strtolower($p['productId']);
                    $score = 0;
                    $conf  = 'unmatched';

                    if ($cur_pid !== '' && strcasecmp($cur_pid, $p['productId']) === 0) {
                        $score = 100;
                        $conf  = 'exact';
                    } elseif ($cur_pack !== '' && $p['packId'] !== '' && strcasecmp($cur_pack, $p['packId']) === 0) {
                        $score = 95;
                        $conf  = 'exact';
                    } elseif ($sku !== '' && strcasecmp($sku, $p['productId']) === 0) {
                        $score = 92;
                        $conf  = 'exact';
                    } else {
                        $v_norm = strtolower(preg_replace('/[^a-z0-9]+/i', ' ', $label));
                        $p_norm = strtolower(preg_replace('/[^a-z0-9]+/i', ' ', $p['name']));
                        if ($v_norm !== '' && $v_norm === $p_norm) {
                            $score = 90;
                            $conf  = 'exact';
                        } else {
                            preg_match_all('/\d+/', $label, $v_nums);
                            preg_match_all('/\d+/', $p['name'], $p_nums);
                            if (!empty($v_nums[0]) && !empty($p_nums[0]) && $v_nums[0] === $p_nums[0]) {
                                $score = 75;
                                $conf  = 'number';
                            } elseif ($v_norm !== '' && $p_norm !== '' && (strpos($v_norm, $p_norm) !== false || strpos($p_norm, $v_norm) !== false)) {
                                $score = 60;
                                $conf  = 'partial';
                            }
                        }
                    }

                    if ($score > $best_score && !isset($used_pids[$p_key])) {
                        $best_score = $score;
                        $best_pid   = $p['productId'];
                        $best_conf  = $conf;
                    }
                }

                if ($best_pid !== '') {
                    $used_pids[strtolower($best_pid)] = true;
                }

                $raw_vars[] = [
                    'variation_id'          => $vid,
                    'label'                 => $label,
                    'sku'                   => $sku,
                    'current_price'         => method_exists($var, 'get_regular_price') ? (string) $var->get_regular_price() : '',
                    'current_bt_product_id' => $cur_pid,
                    'matched_product_id'    => $best_pid,
                    'confidence'            => $best_conf,
                ];
            }
            $variations_out = $raw_vars;
        }

        return [
            'ok'         => true,
            'game'       => [
                'id'           => $game_id,
                'name'         => (string) ($game['name'] ?? $game_id),
                'delivery'     => (string) ($game['delivery'] ?? ''),
                'maxQuantity'  => max(1, (int) ($game['maxQuantity'] ?? 1)),
                'requiresUserId' => !empty($game['requiresUserId']),
                'requiresZoneId' => !empty($game['requiresZoneId']),
            ],
            'packs'      => $packs_out,
            'variations' => $variations_out,
            'existing_wc_id' => $this->find_existing_game_product($game_id),
        ];
    }

    /**
     * Attach a BreakTopup game & pack mappings onto an existing WooCommerce variable product,
     * adjusting all mapped variation IDs, pack IDs, game IDs, costs, BDT prices, and optionally creating missing variations.
     *
     * @param string $game_id      BreakTopup game ID.
     * @param int    $wc_parent_id Existing WC variable product ID.
     * @param array  $mappings     List of ['variation_id' => int, 'bt_product_id' => string].
     * @param array  $options      Optional: keep_prices (bool), create_missing (bool), pack_ids (string[]).
     * @return array
     */
    public function attach_game_to_wc($game_id, $wc_parent_id, $mappings = [], $options = []) {
        $options      = is_array($options) ? $options : [];
        $game_id      = sanitize_text_field((string) $game_id);
        $wc_parent_id = absint($wc_parent_id);

        if ($game_id === '' || $wc_parent_id <= 0) {
            return $this->import_failure('Game ID and WooCommerce variable product ID are required.');
        }
        if (!function_exists('wc_get_product')) {
            return $this->import_failure('WooCommerce is not active.');
        }

        $parent = wc_get_product($wc_parent_id);
        if (!$parent || !method_exists($parent, 'is_type') || !$parent->is_type('variable')) {
            return $this->import_failure(sprintf('Product #%d is not a WooCommerce variable product.', $wc_parent_id));
        }

        $parent_status = method_exists($parent, 'get_status') ? (string) $parent->get_status() : '';
        if (in_array($parent_status, ['trash', 'auto-draft'], true)) {
            return $this->import_failure('Cannot attach to a trashed or auto-draft variable product.');
        }

        if (function_exists('current_user_can') && ((function_exists('is_user_logged_in') && is_user_logged_in()) || (function_exists('wp_doing_ajax') && wp_doing_ajax()))) {
            if (!current_user_can('edit_post', $wc_parent_id)) {
                return $this->import_failure('You do not have permission to edit this WooCommerce product.');
            }
        }

        $game_result = Breaktopup_API::instance()->get_game($game_id);
        if (empty($game_result['ok'])) {
            return $this->import_failure('Could not load game from BreakTopup: ' . $this->format_api_error($game_result));
        }
        $game = $game_result['data']['game'] ?? null;
        if (!is_array($game)) {
            return $this->import_failure(sprintf('BreakTopup did not return game details for "%s".', $game_id));
        }

        if (empty($game['id'])) {
            $game['id'] = $game_id;
        }

        $packs_by_pid = [];
        foreach ((array) ($game['packs'] ?? []) as $pack) {
            if (!is_array($pack)) {
                continue;
            }
            $pid = (isset($pack['productId']) && is_scalar($pack['productId'])) ? sanitize_text_field((string) $pack['productId']) : '';
            if ($pid !== '') {
                $packs_by_pid[strtolower($pid)] = $pack;
            }
        }

        if (!is_array($mappings)) {
            $mappings = [];
        }
        if (count($mappings) > 500) {
            return $this->import_failure('Too many variation mappings supplied (maximum 500).');
        }

        $allow_relink   = !empty($options['allow_relink']);
        $validated_maps = [];
        $seen_vids      = [];
        $seen_pids      = [];
        $can_check_caps = function_exists('current_user_can') && ((function_exists('is_user_logged_in') && is_user_logged_in()) || (function_exists('wp_doing_ajax') && wp_doing_ajax()));

        foreach ($mappings as $map) {
            if (!is_array($map)) {
                continue;
            }
            $vid    = isset($map['variation_id']) ? absint($map['variation_id']) : 0;
            $bt_pid = isset($map['bt_product_id']) && is_scalar($map['bt_product_id']) ? sanitize_text_field((string) $map['bt_product_id']) : '';
            if ($vid <= 0 || $bt_pid === '') {
                continue;
            }
            if (isset($seen_vids[$vid])) {
                continue;
            }
            $pack = $packs_by_pid[strtolower($bt_pid)] ?? null;
            if (!is_array($pack)) {
                continue;
            }
            $canonical_pid = sanitize_text_field((string) $pack['productId']);
            $pid_lower     = strtolower($canonical_pid);
            if (isset($seen_pids[$pid_lower])) {
                continue;
            }

            $var = wc_get_product($vid);
            if (
                !$var
                || !method_exists($var, 'is_type')
                || !$var->is_type('variation')
                || !method_exists($var, 'get_parent_id')
                || (int) $var->get_parent_id() !== $wc_parent_id
                || in_array((string) $var->get_status(), ['trash', 'auto-draft'], true)
            ) {
                return $this->import_failure(sprintf('Variation #%d does not belong to product #%d or is invalid.', $vid, $wc_parent_id));
            }

            if ($can_check_caps && !current_user_can('edit_post', $vid)) {
                return $this->import_failure(sprintf('You do not have permission to edit variation #%d.', $vid));
            }

            $existing_pid = $this->find_existing_product_by_product_id($canonical_pid);
            if ($existing_pid > 0 && $existing_pid !== $vid && !$allow_relink) {
                return $this->import_failure(sprintf('BreakTopup product "%s" is already mapped to WooCommerce item #%d.', $canonical_pid, $existing_pid));
            }

            $seen_vids[$vid]       = true;
            $seen_pids[$pid_lower] = true;
            $validated_maps[]      = [
                'vid'           => $vid,
                'canonical_pid' => $canonical_pid,
                'pack_id'       => (isset($pack['id']) && is_scalar($pack['id'])) ? sanitize_text_field((string) $pack['id']) : '',
                'cost_usd'      => (isset($pack['price']) && is_numeric($pack['price'])) ? (float) $pack['price'] : 0.0,
            ];
        }

        if (class_exists('Breaktopup_Product') && method_exists(Breaktopup_Product::instance(), 'apply_game_metadata')) {
            Breaktopup_Product::instance()->apply_game_metadata($wc_parent_id, $game);
        }

        $keep_prices  = !empty($options['keep_prices']);
        $updated      = 0;
        $created      = 0;
        $mapped_pids  = [];
        $now          = gmdate('c');
        $prod_helper  = class_exists('Breaktopup_Product') ? Breaktopup_Product::instance() : null;

        foreach ($validated_maps as $vmap) {
            $vid           = $vmap['vid'];
            $canonical_pid = $vmap['canonical_pid'];
            $pack_id       = $vmap['pack_id'];
            $cost_usd      = $vmap['cost_usd'];

            update_post_meta($vid, '_bt_product_id', $canonical_pid);
            update_post_meta($vid, '_bt_pack_id', $pack_id);
            update_post_meta($vid, '_bt_game_id', $game_id);
            update_post_meta($vid, '_bt_availability', 'available');
            update_post_meta($vid, '_bt_auto_price', $keep_prices ? 'no' : 'yes');
            update_post_meta($vid, '_bt_manual_price', $keep_prices ? 'yes' : 'no');
            update_post_meta($vid, '_bt_last_price_sync', $now);

            if ($prod_helper && method_exists($prod_helper, 'update_price_from_cost')) {
                $prod_helper->update_price_from_cost($vid, $cost_usd, false);
            }
            $mapped_pids[strtolower($canonical_pid)] = true;
            $updated++;
        }

        if (!empty($options['create_missing']) && !empty($packs_by_pid)) {
            $wanted_filter = [];
            if (!empty($options['pack_ids']) && is_array($options['pack_ids'])) {
                foreach ($options['pack_ids'] as $sp) {
                    if (is_scalar($sp) && trim((string) $sp) !== '') {
                        $wanted_filter[strtolower(trim((string) $sp))] = true;
                    }
                }
            }
            foreach ($packs_by_pid as $pid_lower => $pack) {
                if (isset($mapped_pids[$pid_lower])) {
                    continue;
                }
                if (!empty($wanted_filter) && !isset($wanted_filter[$pid_lower])) {
                    continue;
                }
                $canonical_pid = sanitize_text_field((string) $pack['productId']);
                if ($this->find_existing_product_by_product_id($canonical_pid) > 0) {
                    continue;
                }
                if ($this->create_variation_for_parent($parent, $game_id, $pack, $now) > 0) {
                    $created++;
                }
            }
        }

        if ($prod_helper && method_exists($prod_helper, 'sync_variable_parent_prices')) {
            $prod_helper->sync_variable_parent_prices($wc_parent_id);
        }

        return [
            'ok'         => true,
            'message'    => sprintf('Attached "%s" to product #%d: %d variation(s) updated, %d new variation(s) created.', (string) ($game['name'] ?? $game_id), $wc_parent_id, $updated, $created),
            'product_id' => $wc_parent_id,
            'updated'    => $updated,
            'created'    => $created,
            'skipped'    => 0,
            'status'     => 'attached',
        ];
    }

    /**
     * Create a new variation on an existing variable product and ensure its variation attribute has the option.
     *
     * @param WC_Product_Variable $parent  Variable parent product.
     * @param string              $game_id BreakTopup game ID.
     * @param array               $pack    Pack array from BreakTopup API.
     * @param string              $now     Timestamp.
     * @return int New variation ID or 0.
     */
    private function create_variation_for_parent($parent, $game_id, $pack, $now) {
        if (!is_object($parent) || !class_exists('WC_Product_Variation') || !class_exists('WC_Product_Attribute')) {
            return 0;
        }
        $pack_pid  = (isset($pack['productId']) && is_scalar($pack['productId'])) ? sanitize_text_field((string) $pack['productId']) : '';
        $pack_name = (isset($pack['name']) && is_scalar($pack['name'])) ? sanitize_text_field((string) $pack['name']) : '';
        if ($pack_pid === '' || $pack_name === '') {
            return 0;
        }

        $attrs    = method_exists($parent, 'get_attributes') ? $parent->get_attributes() : [];
        $attr_key = '';
        $target_attr = null;
        foreach ((array) $attrs as $key => $attr_obj) {
            if (is_object($attr_obj) && method_exists($attr_obj, 'get_variation') && $attr_obj->get_variation()) {
                $attr_key    = (string) $key;
                $target_attr = $attr_obj;
                break;
            }
        }

        if ($target_attr === null) {
            $attr_key = sanitize_title('Pack');
            $target_attr = new WC_Product_Attribute();
            $target_attr->set_id(0);
            $target_attr->set_name('Pack');
            $target_attr->set_options([$pack_name]);
            $target_attr->set_visible(true);
            $target_attr->set_variation(true);
            $attrs[$attr_key] = $target_attr;
            $parent->set_attributes($attrs);
            $parent->save();
        } else {
            $opts = method_exists($target_attr, 'get_options') ? (array) $target_attr->get_options() : [];
            if (!in_array($pack_name, $opts, true)) {
                $opts[] = $pack_name;
                $target_attr->set_options($opts);
                $attrs[$attr_key] = $target_attr;
                $parent->set_attributes($attrs);
                $parent->save();
            }
        }

        $settings = Breaktopup_Settings::instance();
        $rate     = (float) $settings->get('usdt_bdt_rate', 0);
        $cost_usd = (isset($pack['price']) && is_numeric($pack['price'])) ? (float) $pack['price'] : 0.0;
        $price    = (float) $settings->calculate_sell_price_bdt($cost_usd);

        $variation = new WC_Product_Variation();
        $variation->set_parent_id((int) $parent->get_id());
        $variation->set_attributes([$attr_key => $pack_name]);
        $variation->set_virtual(true);
        $variation->set_status('publish');
        if ($price > 0) {
            $variation->set_regular_price(wc_format_decimal($price, wc_get_price_decimals()));
        }

        $vid = (int) $variation->save();
        if ($vid <= 0) {
            return 0;
        }

        $pack_id = (isset($pack['id']) && is_scalar($pack['id'])) ? sanitize_text_field((string) $pack['id']) : '';
        update_post_meta($vid, '_bt_product_id', $pack_pid);
        update_post_meta($vid, '_bt_pack_id', $pack_id);
        update_post_meta($vid, '_bt_game_id', $game_id);
        update_post_meta($vid, '_bt_cost_usd', $cost_usd);
        update_post_meta($vid, '_bt_availability', 'available');
        update_post_meta($vid, '_bt_auto_price', 'yes');
        update_post_meta($vid, '_bt_manual_price', 'no');
        update_post_meta($vid, '_bt_sell_price_bdt', $price);
        update_post_meta($vid, '_bt_usdt_rate_used', $rate);
        update_post_meta($vid, '_bt_last_price_sync', $now);

        return $vid;
    }

    /**
     * Resolve default import product status (publish or draft).
     *
     * @param mixed $requested Requested status override.
     * @return string
     */
    private function resolve_import_status($requested = null) {
        $status = '';
        if (is_scalar($requested) && trim((string) $requested) !== '') {
            $status = sanitize_key((string) $requested);
        } else {
            $status = sanitize_key((string) Breaktopup_Settings::instance()->get('default_import_status', 'publish'));
        }
        return in_array($status, ['publish', 'draft'], true) ? $status : 'publish';
    }

    /**
     * Best-effort featured image sideload for imported products.
     *
     * @param int    $post_id Product ID.
     * @param string $url     Image URL.
     * @param string $desc    Description.
     */
    private function maybe_sideload_image($post_id, $url, $desc = '') {
        $post_id = absint($post_id);
        $url     = esc_url_raw((string) $url, ['https']);
        if ($post_id <= 0 || $url === '') {
            return;
        }
        if (function_exists('wp_http_validate_url') && !wp_http_validate_url($url)) {
            $this->log('warning', 'Image sideload rejected invalid URL.', ['post_id' => $post_id]);
            return;
        }
        if (defined('ABSPATH')) {
            foreach (['media.php', 'file.php', 'image.php'] as $inc) {
                $path = ABSPATH . 'wp-admin/includes/' . $inc;
                if (file_exists($path)) {
                    require_once $path;
                }
            }
        }
        if (!function_exists('wp_safe_remote_get') || !function_exists('media_handle_sideload') || !function_exists('wp_tempnam')) {
            $this->log('warning', 'Image sideload skipped: WordPress media helpers unavailable.', ['post_id' => $post_id]);
            return;
        }

        $response = wp_safe_remote_get($url, [
            'timeout'             => 10,
            'redirection'         => 0,
            'limit_response_size' => 5242880,
        ]);
        if (is_wp_error($response)) {
            $this->log('warning', 'Image sideload download failed.', [
                'post_id' => $post_id,
                'error'   => $response->get_error_message(),
            ]);
            return;
        }
        if ((int) wp_remote_retrieve_response_code($response) !== 200) {
            $this->log('warning', 'Image sideload returned non-200 status.', [
                'post_id' => $post_id,
                'status'  => (int) wp_remote_retrieve_response_code($response),
            ]);
            return;
        }

        $body = wp_remote_retrieve_body($response);
        if (!is_string($body) || $body === '') {
            $this->log('warning', 'Image sideload returned empty body.', ['post_id' => $post_id]);
            return;
        }

        $url_path = (string) wp_parse_url($url, PHP_URL_PATH);
        $filename = sanitize_file_name(wp_basename($url_path));
        if ($filename === '' || strpos($filename, '.') === false) {
            $filename = 'breaktopup-image.jpg';
        }

        $tmp = wp_tempnam($filename);
        if (!$tmp || @file_put_contents($tmp, $body) === false) {
            if ($tmp && file_exists($tmp)) {
                @unlink($tmp);
            }
            $this->log('warning', 'Image sideload failed to write temporary file.', ['post_id' => $post_id]);
            return;
        }

        $allowed_mimes = [
            'jpg|jpeg|jpe' => 'image/jpeg',
            'png'          => 'image/png',
            'gif'          => 'image/gif',
            'webp'         => 'image/webp',
        ];
        $checked  = function_exists('wp_check_filetype_and_ext') ? wp_check_filetype_and_ext($tmp, $filename, $allowed_mimes) : ['type' => false, 'ext' => false];
        $img_info = @getimagesize($tmp);
        if (empty($checked['type']) || empty($checked['ext']) || !is_array($img_info) || empty($img_info[0]) || empty($img_info[1])) {
            @unlink($tmp);
            $this->log('warning', 'Image sideload rejected non-image or invalid image file.', ['post_id' => $post_id]);
            return;
        }

        $file_array = [
            'name'     => $filename,
            'tmp_name' => $tmp,
        ];
        $att_id = media_handle_sideload($file_array, $post_id, sanitize_text_field((string) $desc));
        if (is_wp_error($att_id)) {
            if (file_exists($tmp)) {
                @unlink($tmp);
            }
            $this->log('warning', 'Image sideload failed during media_handle_sideload.', [
                'post_id' => $post_id,
                'error'   => $att_id->get_error_message(),
            ]);
            return;
        }

        if (is_int($att_id) && $att_id > 0 && function_exists('set_post_thumbnail')) {
            set_post_thumbnail($post_id, $att_id);
        }
    }

    /* ---------------------------------------------------------------------
     * Bulk import
     * ------------------------------------------------------------------ */

    /**
     * Import several games and aggregate the per-game results.
     *
     * @param array $game_ids Game IDs.
     * @return array
     */
    public function bulk_import_games($game_ids) {
        $ids  = [];
        $seen = [];
        foreach ((array) $game_ids as $game_id) {
            if (!is_scalar($game_id)) {
                continue;
            }
            $game_id = sanitize_text_field((string) $game_id);
            if ($game_id === '' || isset($seen[$game_id])) {
                continue;
            }
            $seen[$game_id] = true;
            $ids[]          = $game_id;
            if (count($ids) >= 25) {
                break;
            }
        }

        $imported     = [];
        $skipped      = [];
        $failed       = [];
        $packs_created = 0;

        foreach ($ids as $game_id) {
            $result = $this->import_game($game_id);
            if (!empty($result['ok'])) {
                if ((int) $result['skipped'] > 0 && (int) $result['created'] === 0) {
                    $skipped[] = [
                        'game_id'    => $game_id,
                        'product_id' => (int) $result['product_id'],
                    ];
                } else {
                    $imported[] = [
                        'game_id'    => $game_id,
                        'product_id' => (int) $result['product_id'],
                        'created'    => (int) $result['created'],
                    ];
                    $packs_created += (int) $result['created'];
                }
            } else {
                $failed[] = [
                    'game_id' => $game_id,
                    'message' => (string) $result['message'],
                ];
            }
        }

        $summary = [
            'games'         => count($ids),
            'imported'      => count($imported),
            'skipped'       => count($skipped),
            'failed'        => count($failed),
            'packs_created' => $packs_created,
        ];

        if (count($ids) === 0) {
            $message = 'No games were selected for import.';
        } else {
            $message = sprintf(
                'Processed %d game(s): %d imported (%d pack(s) created), %d skipped, %d failed.',
                $summary['games'],
                $summary['imported'],
                $summary['packs_created'],
                $summary['skipped'],
                $summary['failed']
            );
        }

        return [
            'ok'       => true,
            'imported' => $imported,
            'skipped'  => $skipped,
            'failed'   => $failed,
            'summary'  => $summary,
            'message'  => $message,
        ];
    }

    /* ---------------------------------------------------------------------
     * Scheduled / manual price and availability sync
     * ------------------------------------------------------------------ */

    /**
     * Sync mapped product costs, BDT selling prices, availability and game detail meta.
     *
     * @param bool $force Reserved for callers forcing a fresh sync.
     * @return array
     */
    public function sync_prices($force = false) {
        $summary = [
            'ok'             => false,
            'message'        => '',
            'updated'        => 0,
            'manual_skipped' => 0,
            'out_of_stock'   => 0,
            'restored'       => 0,
            'errors'         => 0,
            'stale'          => false,
            'prices_at'      => '',
            'status'         => '',
        ];

        $lock_name  = 'breaktopup_sync_lock';
        $now_ts     = time();
        $lock_until = $now_ts + 600;
        $acquired   = add_option($lock_name, $lock_until, '', 'no');
        if (!$acquired) {
            $existing_lock = (int) get_option($lock_name, 0);
            if ($existing_lock > 0 && $existing_lock < $now_ts) {
                delete_option($lock_name);
                $acquired = add_option($lock_name, $lock_until, '', 'no');
            }
        }
        if (!$acquired) {
            $summary['message'] = 'Price sync is already running.';
            $summary['status']  = 'skipped: sync lock active';
            return $summary;
        }

        try {
            return $this->run_sync_prices_locked($force, $summary);
        } finally {
            delete_option($lock_name);
        }
    }

    private function run_sync_prices_locked($force, $summary) {

        $settings = Breaktopup_Settings::instance();
        $rate     = (float) $settings->get('usdt_bdt_rate', 0);

        if ($rate <= 0) {
            $status = 'error: USDT→BDT rate not configured';
            $this->record_sync_diagnostics($status, false);
            $summary['message'] = 'USDT→BDT rate is not configured. Set the exchange rate before syncing prices.';
            $summary['status']  = $status;
            return $summary;
        }

        if (!function_exists('wc_get_product')) {
            $status = 'error: WooCommerce is not active';
            $this->record_sync_diagnostics($status, false);
            $summary['message'] = 'WooCommerce is not active.';
            $summary['status']  = $status;
            return $summary;
        }

        $api             = Breaktopup_API::instance();
        $products_result = $api->get_products();

        if (empty($products_result['ok'])) {
            $error  = $this->format_api_error($products_result);
            $status = 'error: ' . $error;
            $this->record_sync_diagnostics($status, true);
            $this->log('warning', 'Price sync failed: could not load /products.', [
                'status'      => isset($products_result['status']) ? (int) $products_result['status'] : 0,
                'api_error'   => isset($products_result['code']) ? (string) $products_result['code'] : '',
                'retry_after' => $products_result['retry_after'] ?? null,
            ]);
            $summary['message'] = 'Price sync failed: ' . $error;
            $summary['stale']   = true;
            $summary['status']  = $status;
            return $summary;
        }

        $products = $products_result['data']['products'] ?? null;
        if (!is_array($products)) {
            $status = 'error: invalid products payload';
            $this->record_sync_diagnostics($status, true);
            $summary['message'] = 'Price sync failed: BreakTopup returned an invalid products list.';
            $summary['stale']   = true;
            $summary['status']  = $status;
            return $summary;
        }

        $map_exact = [];
        $map_lower = [];
        foreach ($products as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pid = (isset($row['productId']) && is_scalar($row['productId'])) ? trim((string) $row['productId']) : '';
            if ($pid === '') {
                continue;
            }
            $map_exact[$pid] = $row;
            $lower = strtolower($pid);
            if (!isset($map_lower[$lower])) {
                $map_lower[$lower] = $row;
            }
        }

        global $wpdb;

        $post_ids = $wpdb->get_col(
            "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_bt_product_id' AND pm.meta_value <> '' AND p.post_status NOT IN ('trash','auto-draft')"
        );
        $post_ids = array_values(array_unique(array_map('intval', (array) $post_ids)));

        $updated            = 0;
        $manual_skipped     = 0;
        $out_of_stock       = 0;
        $restored           = 0;
        $new_variations     = 0;
        $errors             = 0;
        $game_ids           = [];
        $touched_parents    = [];
        $now                = gmdate('c');
        $auto_update_prices = (bool) $settings->get('auto_update_prices', true);
        $auto_new_vars      = (bool) $settings->get('auto_sync_new_variations', false);
        $prod_helper        = class_exists('Breaktopup_Product') ? Breaktopup_Product::instance() : null;

        foreach ($post_ids as $post_id) {
            if ($post_id <= 0) {
                continue;
            }

            $wc_product = wc_get_product($post_id);
            if (!$wc_product) {
                continue;
            }

            $stored_pid = trim((string) get_post_meta($post_id, '_bt_product_id', true));
            if ($stored_pid === '') {
                continue;
            }

            $row = $map_exact[$stored_pid] ?? ($map_lower[strtolower($stored_pid)] ?? null);

            if (is_array($row)) {
                $cost   = (isset($row['price']) && is_numeric($row['price'])) ? (float) $row['price'] : 0.0;
                $manual = $this->is_manual_price($post_id);

                if (!is_finite($cost) || $cost <= 0) {
                    $errors++;
                } elseif ($auto_update_prices) {
                    if ($prod_helper && method_exists($prod_helper, 'update_price_from_cost')) {
                        $prod_helper->update_price_from_cost($post_id, $cost, false);
                    }
                    if ($manual) {
                        $manual_skipped++;
                    } else {
                        $updated++;
                    }
                } else {
                    update_post_meta($post_id, '_bt_cost_usd', $cost);
                    $manual_skipped++;
                }

                $row_game_id = (isset($row['gameId']) && is_scalar($row['gameId'])) ? sanitize_text_field((string) $row['gameId']) : '';
                if ($row_game_id !== '') {
                    update_post_meta($post_id, '_bt_game_id', $row_game_id);
                    $game_ids[$row_game_id] = true;
                }

                update_post_meta($post_id, '_bt_availability', 'available');
                update_post_meta($post_id, '_bt_last_price_sync', $now);

                $auto_stock = (string) get_post_meta($post_id, '_bt_auto_stock', true);
                if ($auto_stock === 'yes') {
                    // Reload after the price update so saving stock cannot write stale price data.
                    $fresh_product = wc_get_product($post_id);
                    if ($fresh_product && $fresh_product->get_stock_status() === 'outofstock') {
                        $fresh_product->set_stock_status('instock');
                        $fresh_product->save();
                        $restored++;
                    }
                    update_post_meta($post_id, '_bt_auto_stock', 'no');
                }

                if (method_exists($wc_product, 'is_type') && $wc_product->is_type('variation') && method_exists($wc_product, 'get_parent_id')) {
                    $pid_parent = (int) $wc_product->get_parent_id();
                    if ($pid_parent > 0) {
                        $touched_parents[$pid_parent] = true;
                    }
                }
            } else {
                update_post_meta($post_id, '_bt_availability', 'out_of_stock');

                $fresh_oos    = wc_get_product($post_id);
                $stock_status = $fresh_oos ? $fresh_oos->get_stock_status() : $wc_product->get_stock_status();

                if ($fresh_oos && $stock_status !== 'outofstock') {
                    $fresh_oos->set_stock_status('outofstock');
                    $fresh_oos->save();
                    update_post_meta($post_id, '_bt_auto_stock', 'yes');
                    $out_of_stock++;
                    if (method_exists($fresh_oos, 'is_type') && $fresh_oos->is_type('variation') && method_exists($fresh_oos, 'get_parent_id')) {
                        $pid_parent = (int) $fresh_oos->get_parent_id();
                        if ($pid_parent > 0) {
                            $touched_parents[$pid_parent] = true;
                        }
                    }
                }
            }

            $stored_game_id = sanitize_text_field((string) get_post_meta($post_id, '_bt_game_id', true));
            if ($stored_game_id !== '') {
                $game_ids[$stored_game_id] = true;
            }
        }

        $any_stale        = false;
        $latest_prices_at = '';

        if (!empty($game_ids)) {
            $ids = array_keys($game_ids);
            sort($ids, SORT_STRING);
            $total = count($ids);

            $offset = $force ? 0 : max(0, (int) get_option('breaktopup_sync_game_offset', 0));
            if ($offset >= $total) {
                $offset = 0;
            }

            $batch_limit    = $force ? min(100, $total) : self::GAME_DETAIL_BATCH;
            $batch          = array_slice($ids, $offset, $batch_limit);
            $consumed       = 0;
            $stopped_early  = false;

            foreach ($batch as $game_id) {
                $game_result = $api->get_game($game_id);

                if (empty($game_result['ok'])) {
                    $errors++;
                    $status_code = isset($game_result['status']) ? (int) $game_result['status'] : 0;
                    $code        = (isset($game_result['code']) && is_scalar($game_result['code'])) ? (string) $game_result['code'] : '';

                    $this->log('warning', 'Price sync failed to load game detail.', [
                        'game_id'     => $game_id,
                        'status'      => $status_code,
                        'api_error'   => $code,
                        'retry_after' => $game_result['retry_after'] ?? null,
                    ]);

                    if ($status_code === 429 || $status_code === 503 || $code === 'rate_limited') {
                        $any_stale     = true;
                        $stopped_early = true;
                        break;
                    }

                    $consumed++;
                    continue;
                }

                $consumed++;
                $game = $game_result['data']['game'] ?? null;
                if (!is_array($game)) {
                    $errors++;
                    continue;
                }
                if (empty($game['id'])) {
                    $game['id'] = $game_id;
                }

                $prices_at = (isset($game['pricesAt']) && is_scalar($game['pricesAt'])) ? sanitize_text_field((string) $game['pricesAt']) : '';
                $is_stale  = $this->to_bool($game['stale'] ?? false);
                if ($is_stale) {
                    $any_stale = true;
                }
                if ($prices_at !== '' && ($latest_prices_at === '' || strcmp($prices_at, $latest_prices_at) > 0)) {
                    $latest_prices_at = $prices_at;
                }

                $parent_ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_bt_game_id' AND pm.meta_value = %s AND p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft')",
                    $game_id
                ));

                $packs_by_pid = [];
                foreach ((array) ($game['packs'] ?? []) as $pack) {
                    if (!is_array($pack)) {
                        continue;
                    }
                    $ppid = (isset($pack['productId']) && is_scalar($pack['productId'])) ? sanitize_text_field((string) $pack['productId']) : '';
                    if ($ppid !== '') {
                        $packs_by_pid[strtolower($ppid)] = $pack;
                    }
                }

                foreach ((array) $parent_ids as $parent_id) {
                    $parent_id = (int) $parent_id;
                    if ($parent_id <= 0) {
                        continue;
                    }
                    if ($prod_helper && method_exists($prod_helper, 'apply_game_metadata')) {
                        $prod_helper->apply_game_metadata($parent_id, $game);
                    }

                    $parent_wc = wc_get_product($parent_id);
                    if ($parent_wc && method_exists($parent_wc, 'is_type') && $parent_wc->is_type('variable') && method_exists($parent_wc, 'get_children')) {
                        $mapped_under_parent = [];
                        foreach ((array) $parent_wc->get_children() as $vid) {
                            $vid      = (int) $vid;
                            $var_pid  = trim((string) get_post_meta($vid, '_bt_product_id', true));
                            if ($var_pid === '') {
                                continue;
                            }
                            $mapped_under_parent[strtolower($var_pid)] = true;
                            update_post_meta($vid, '_bt_game_id', $game_id);
                            $matched_pack = $packs_by_pid[strtolower($var_pid)] ?? null;
                            if (is_array($matched_pack) && isset($matched_pack['id']) && is_scalar($matched_pack['id'])) {
                                update_post_meta($vid, '_bt_pack_id', sanitize_text_field((string) $matched_pack['id']));
                            }
                        }

                        if ($auto_new_vars && !empty($packs_by_pid)) {
                            foreach ($packs_by_pid as $pid_lower => $pack) {
                                if (isset($mapped_under_parent[$pid_lower])) {
                                    continue;
                                }
                                $canon_pid = sanitize_text_field((string) $pack['productId']);
                                if ($this->find_existing_product_by_product_id($canon_pid) > 0) {
                                    continue;
                                }
                                if ($this->create_variation_for_parent($parent_wc, $game_id, $pack, $now) > 0) {
                                    $new_variations++;
                                }
                            }
                        }
                        $touched_parents[$parent_id] = true;
                    }
                }
            }

            if (!$force) {
                $next_offset = $offset + $consumed;
                if ($next_offset >= $total) {
                    $next_offset = 0;
                }
                if ($stopped_early && $consumed === 0) {
                    $next_offset = $offset;
                }
                update_option('breaktopup_sync_game_offset', $next_offset);
            }
        }

        if ($prod_helper && method_exists($prod_helper, 'sync_variable_parent_prices')) {
            foreach (array_keys($touched_parents) as $tpid) {
                $prod_helper->sync_variable_parent_prices((int) $tpid);
            }
        }

        if (class_exists('Breaktopup_Order') && method_exists(Breaktopup_Order::instance(), 'retry_awaiting_balance_items')) {
            try {
                Breaktopup_Order::instance()->retry_awaiting_balance_items(10);
            } catch (\Throwable $e) {
                unset($e);
            }
        }

        $status_line = sprintf(
            'ok: updated %d, out_of_stock %d, restored %d, new_variations %d, errors %d',
            $updated,
            $out_of_stock,
            $restored,
            $new_variations,
            $errors
        );

        $this->record_sync_diagnostics($status_line, $any_stale, $latest_prices_at);

        $this->log('info', 'BreakTopup price sync completed.', [
            'updated'        => $updated,
            'manual_skipped' => $manual_skipped,
            'out_of_stock'   => $out_of_stock,
            'restored'       => $restored,
            'new_variations' => $new_variations,
            'errors'         => $errors,
            'stale'          => $any_stale,
        ]);

        return [
            'ok'             => true,
            'message'        => sprintf(
                'Price sync completed: %d updated, %d manual-price skipped, %d out of stock, %d restored, %d new variation(s), %d error(s).',
                $updated,
                $manual_skipped,
                $out_of_stock,
                $restored,
                $new_variations,
                $errors
            ),
            'updated'        => $updated,
            'manual_skipped' => $manual_skipped,
            'out_of_stock'   => $out_of_stock,
            'restored'       => $restored,
            'new_variations' => $new_variations,
            'errors'         => $errors,
            'stale'          => $any_stale,
            'prices_at'      => $latest_prices_at,
            'status'         => 'ok',
        ];
    }

    /**
     * Recalculate BDT selling prices from stored USD costs without API calls.
     *
     * @return array
     */
    public function recalculate_all_prices() {
        $result = [
            'ok'             => false,
            'message'        => '',
            'updated'        => 0,
            'manual_skipped' => 0,
            'skipped'        => 0,
        ];

        $settings = Breaktopup_Settings::instance();
        $rate     = (float) $settings->get('usdt_bdt_rate', 0);
        if ($rate <= 0) {
            $result['message'] = 'USDT→BDT rate is not configured. Set the exchange rate before recalculating prices.';
            return $result;
        }

        if (!class_exists('Breaktopup_Product')) {
            $result['message'] = 'BreakTopup product pricing class is not available.';
            return $result;
        }

        global $wpdb;

        $post_ids = $wpdb->get_col(
            "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_bt_product_id' AND pm.meta_value <> '' AND p.post_status NOT IN ('trash','auto-draft')"
        );
        $post_ids = array_values(array_unique(array_map('intval', (array) $post_ids)));

        $updated        = 0;
        $manual_skipped = 0;
        $skipped        = 0;
        $pricing        = Breaktopup_Product::instance();
        $touched_parents = [];

        foreach ($post_ids as $post_id) {
            if ($post_id <= 0) {
                $skipped++;
                continue;
            }

            $cost_raw = get_post_meta($post_id, '_bt_cost_usd', true);
            if ($cost_raw === '' || $cost_raw === null || !is_numeric($cost_raw)) {
                $skipped++;
                continue;
            }

            $manual = $this->is_manual_price($post_id);
            $pricing->update_price_from_cost($post_id, (float) $cost_raw, false);

            $parent_id = (int) wp_get_post_parent_id($post_id);
            if ($parent_id > 0) {
                $touched_parents[$parent_id] = true;
            }

            if ($manual) {
                $manual_skipped++;
            } else {
                $updated++;
            }
        }

        if (method_exists($pricing, 'sync_variable_parent_prices')) {
            foreach (array_keys($touched_parents) as $tpid) {
                $pricing->sync_variable_parent_prices((int) $tpid);
            }
        }

        $result['ok']             = true;
        $result['updated']        = $updated;
        $result['manual_skipped'] = $manual_skipped;
        $result['skipped']        = $skipped;
        $result['message']        = sprintf(
            'Recalculated prices: %d updated, %d manual-price skipped, %d without a stored cost skipped.',
            $updated,
            $manual_skipped,
            $skipped
        );

        $this->log('info', 'Recalculated all BreakTopup BDT prices.', [
            'updated'        => $updated,
            'manual_skipped' => $manual_skipped,
            'skipped'        => $skipped,
        ]);

        return $result;
    }

    /* ---------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------ */

    /**
     * @param string $message Failure message.
     * @return array
     */
    private function import_failure($message) {
        return [
            'ok'                  => false,
            'message'             => (string) $message,
            'product_id'          => 0,
            'created'             => 0,
            'skipped'             => 0,
            'skipped_product_ids' => [],
            'status'              => 'failed',
        ];
    }

    /**
     * Find an existing parent product mapped to a BreakTopup game ID.
     *
     * @param string $game_id Game ID.
     * @return int
     */
    private function find_existing_game_product($game_id) {
        $posts = get_posts([
            'post_type'        => 'product',
            'post_status'      => ['publish', 'draft', 'pending', 'private', 'future'],
            'posts_per_page'   => 1,
            'fields'           => 'ids',
            'no_found_rows'    => true,
            'meta_key'         => '_bt_game_id',
            'meta_value'       => $game_id,
            'tax_query'        => [
                [
                    'taxonomy' => 'product_type',
                    'field'    => 'slug',
                    'terms'    => 'variable',
                ],
            ],
            'orderby'          => 'ID',
            'order'            => 'ASC',
            'suppress_filters' => true,
        ]);

        if (empty($posts)) {
            return 0;
        }

        return (int) $posts[0];
    }

    /**
     * Find a product or variation already mapped to a BreakTopup productId.
     *
     * @param string $product_id BreakTopup productId.
     * @return int Post ID, or 0 when not mapped.
     */
    private function find_existing_product_by_product_id($product_id) {
        global $wpdb;

        $found = $wpdb->get_var($wpdb->prepare(
            "SELECT pm.post_id FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_bt_product_id' AND pm.meta_value = %s AND p.post_type IN ('product','product_variation') AND p.post_status NOT IN ('trash','auto-draft') ORDER BY pm.post_id ASC LIMIT 1",
            strtoupper((string) $product_id)
        ));

        return $found ? (int) $found : 0;
    }

    /**
     * Whether auto pricing is locked for a product/variation.
     *
     * Prefers Breaktopup_Product::is_manual_price() when available, otherwise
     * checks the variation meta and falls back to the parent product meta.
     *
     * @param int $post_id Product or variation ID.
     * @return bool
     */
    private function is_manual_price($post_id) {
        if (class_exists('Breaktopup_Product')) {
            $product_helper = Breaktopup_Product::instance();
            if (is_callable([$product_helper, 'is_manual_price'])) {
                return (bool) $product_helper->is_manual_price($post_id);
            }
        }

        if (get_post_meta($post_id, '_bt_manual_price', true) === 'yes') {
            return true;
        }

        $parent_id = (int) wp_get_post_parent_id($post_id);
        if ($parent_id > 0 && get_post_meta($parent_id, '_bt_manual_price', true) === 'yes') {
            return true;
        }

        return false;
    }

    /**
     * @param mixed $value Raw boolean-ish value.
     * @return bool
     */
    private function to_bool($value) {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if ($normalized === '') {
                return false;
            }
            return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
        }
        return !empty($value);
    }

    /**
     * @param mixed $value Raw boolean-ish value.
     * @return string 'yes' or 'no'.
     */
    private function to_yes_no($value) {
        return $this->to_bool($value) ? 'yes' : 'no';
    }

    /**
     * Sanitize a servers list into [{value,label}] entries.
     *
     * @param mixed $servers Raw servers list.
     * @return array
     */
    private function sanitize_servers($servers) {
        if (!is_array($servers)) {
            return [];
        }

        $out  = [];
        $seen = [];
        foreach ($servers as $server) {
            if (count($out) >= 200) {
                break;
            }
            if (!is_array($server) || !isset($server['value']) || !is_scalar($server['value'])) {
                continue;
            }
            $value = sanitize_text_field((string) $server['value']);
            if (function_exists('mb_substr')) {
                $value = mb_substr($value, 0, 100);
            } else {
                $value = substr($value, 0, 100);
            }
            if ($value === '' || isset($seen[$value])) {
                continue;
            }
            $label = (isset($server['label']) && is_scalar($server['label'])) ? sanitize_text_field((string) $server['label']) : '';
            if (function_exists('mb_substr')) {
                $label = mb_substr($label, 0, 100);
            } else {
                $label = substr($label, 0, 100);
            }
            if ($label === '') {
                $label = $value;
            }
            $seen[$value] = true;
            $out[]        = [
                'value' => $value,
                'label' => $label,
            ];
        }

        return $out;
    }

    /**
     * Build a human-readable API error string from a normalized API result.
     *
     * @param mixed $result Normalized Breaktopup_API result.
     * @return string
     */
    private function format_api_error($result) {
        if (!is_array($result)) {
            return 'Unknown BreakTopup API error';
        }

        $status      = isset($result['status']) ? (int) $result['status'] : 0;
        $code        = (isset($result['code']) && is_scalar($result['code'])) ? trim((string) $result['code']) : '';
        $message     = (isset($result['message']) && is_scalar($result['message'])) ? trim((string) $result['message']) : '';
        $retry_after = (isset($result['retry_after']) && $result['retry_after'] !== null) ? (int) $result['retry_after'] : null;

        $parts = [];
        if ($status > 0) {
            $parts[] = 'HTTP ' . $status;
        }
        if ($code !== '') {
            $parts[] = $code;
        }
        if ($retry_after !== null && $retry_after > 0) {
            $parts[] = 'Retry-After ' . $retry_after . 's';
        }

        $prefix = !empty($parts) ? implode(' ', $parts) . ': ' : '';
        if ($message === '') {
            $message = 'BreakTopup API request failed';
        }

        return $prefix . $message;
    }

    /**
     * Persist sync diagnostics options.
     *
     * @param string      $status    Status line.
     * @param bool        $stale     Whether data should be treated as stale.
     * @param string|null $prices_at Latest pricesAt timestamp, if any.
     */
    private function record_sync_diagnostics($status, $stale, $prices_at = null) {
        update_option('breaktopup_last_sync_at', gmdate('c'));
        update_option('breaktopup_last_sync_status', (string) $status);
        update_option('breaktopup_last_sync_stale', $stale ? 'yes' : 'no');
        if ($prices_at !== null && $prices_at !== '') {
            update_option('breaktopup_last_sync_prices_at', (string) $prices_at);
        }
    }

    /**
     * Log through Breaktopup_Logger when available.
     *
     * @param string $level   Log level.
     * @param string $message Log message.
     * @param array  $context Context data (never secrets or codes).
     */
    private function log($level, $message, $context = []) {
        if (class_exists('Breaktopup_Logger')) {
            Breaktopup_Logger::log($level, $message, $context);
        }
    }
}
