<?php
/**
 * BreakTopup Product — product/variation meta, admin fields, frontend player fields,
 * quantity validation, cart persistence, order item hand-off, and customer code display.
 *
 * @package BreakTopup_API
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Breaktopup_Product {

	const DELIVERY_TYPES = array( 'userid', 'userid_zoneid', 'voucher', 'email' );

	/** Cart item snapshot keys copied from session and into order item meta. */
	const CART_SNAPSHOT_KEYS = array(
		'_bt_userid',
		'_bt_zoneid',
		'_bt_charname',
		'_bt_player_email',
		'_bt_product_id',
		'_bt_pack_id',
		'_bt_game_id_snapshot',
		'_bt_cost_usd',
		'_bt_expected_price',
		'_bt_product_name',
		'_bt_delivery',
		'_bt_user_id_label',
		'_bt_requires_userid',
		'_bt_requires_zoneid',
		'_bt_requires_charname',
		'_bt_requires_player_email',
		'_bt_cart_key',
	);

	/** @var Breaktopup_Product|null */
	private static $instance = null;

	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Admin: product data tab/panel + save.
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'add_product_data_tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'render_product_panel' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_fields' ), 10, 2 );

		// Admin: variation fields + save.
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'render_variation_fields' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation_fields' ), 10, 2 );

		// Frontend assets + product page fields.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'render_product_fields' ) );

		// Quantity caps.
		add_filter( 'woocommerce_quantity_input_args', array( $this, 'filter_quantity_input_args' ), 10, 2 );

		// Validation.
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add_to_cart' ), 10, 5 );
		add_filter( 'woocommerce_update_cart_validation', array( $this, 'validate_update_cart' ), 10, 4 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'validate_cart_items' ) );

		// Cart persistence.
		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'add_cart_item_data' ), 10, 3 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'restore_cart_item_from_session' ), 10, 3 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'display_cart_item_data' ), 10, 2 );

		// Order line item hand-off.
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'save_order_item_meta' ), 10, 4 );

		// Customer-facing delivered codes + player details.
		add_filter( 'woocommerce_available_variation', array( $this, 'add_variation_frontend_data' ), 10, 3 );
		add_action( 'woocommerce_order_item_meta_end', array( $this, 'display_player_meta_customer' ), 10, 4 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'display_codes_order_details' ), 10, 1 );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'display_codes_email' ), 10, 4 );

		// Clear auto-stock flag on manual stock status changes.
		add_action( 'woocommerce_product_set_stock_status', array( $this, 'clear_auto_stock_on_manual_edit' ), 10, 3 );
		add_action( 'woocommerce_variation_set_stock_status', array( $this, 'clear_auto_stock_on_manual_edit' ), 10, 3 );
	}

	public function clear_auto_stock_on_manual_edit( $product_id, $stock_status, $product = null ) {
		unset( $stock_status, $product );
		$product_id = absint( $product_id );
		if ( $product_id > 0 ) {
			update_post_meta( $product_id, '_bt_auto_stock', 'no' );
		}
	}

	// ==================================================================
	// Settings / small helpers
	// ==================================================================

	private function settings() {
		return class_exists( 'Breaktopup_Settings' ) ? Breaktopup_Settings::instance() : null;
	}

	private function setting( $key, $default = null ) {
		$settings = $this->settings();
		return $settings ? $settings->get( $key, $default ) : $default;
	}

	private function is_truthy( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_numeric( $value ) ) {
			return ( (float) $value ) > 0;
		}
		$value = strtolower( trim( (string) $value ) );
		return in_array( $value, array( 'yes', '1', 'true', 'on' ), true );
	}

	private function is_yes( $value ) {
		return $this->is_truthy( $value );
	}

	private function text_length( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $value ) : strlen( (string) $value );
	}

	private function has_invisible_chars( $value ) {
		$matched = preg_match( '/[\x00-\x1F\x7F]|[\x{0080}-\x{009F}]|[\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', (string) $value );
		return false === $matched || 1 === $matched;
	}

	private function parse_decimal( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = trim( str_replace( ',', '', $raw ) );
		}
		if ( $raw === '' || $raw === null || ! is_numeric( $raw ) ) {
			return 0.0;
		}
		$val = (float) $raw;
		if ( ! is_finite( $val ) ) {
			return 0.0;
		}
		return round( $val, 4 );
	}

	private function format_price_bdt( $price ) {
		$rounded = round( (float) $price, 2 );
		if ( function_exists( 'wc_format_decimal' ) ) {
			return wc_format_decimal( $rounded, 2 );
		}
		return number_format( $rounded, 2, '.', '' );
	}

	private function sanitize_product_id( $raw ) {
		$raw = is_scalar( $raw ) ? (string) $raw : '';
		return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', $raw ) );
	}

	private function clean_text( $raw, $max = 60 ) {
		$raw   = is_scalar( $raw ) ? (string) $raw : '';
		$value = sanitize_text_field( $raw );
		$value = trim( $value );
		if ( $this->text_length( $value ) > $max ) {
			$value = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
		}
		return $value;
	}

	/**
	 * Read meta from variation first, then parent/simple product.
	 */
	private function meta_first( $key, $product_id, $variation_id = 0 ) {
		if ( $variation_id ) {
			$v = get_post_meta( $variation_id, $key, true );
			if ( $v !== '' && $v !== null && $v !== false ) {
				return $v;
			}
		}
		if ( $product_id ) {
			$p = get_post_meta( $product_id, $key, true );
			if ( $p !== '' && $p !== null && $p !== false ) {
				return $p;
			}
		}
		return '';
	}

	/**
	 * Parse servers meta (JSON array or array) into a normalized list of {value,label}.
	 * Accepts JSON array of objects, JSON array of strings, or "value|label" lines as fallback.
	 */
	public function parse_servers( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = trim( $raw );
			if ( $raw === '' ) {
				return array();
			}
			if ( strlen( $raw ) > 65536 ) {
				$raw = substr( $raw, 0, 65536 );
			}
			$decoded = json_decode( $raw, true, 4 );
			if ( is_array( $decoded ) ) {
				$raw = $decoded;
			} elseif ( strpos( $raw, '|' ) !== false ) {
				$items = array();
				foreach ( preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
					if ( count( $items ) >= 200 ) {
						break;
					}
					$line = trim( $line );
					if ( $line === '' || strpos( $line, '|' ) === false ) {
						continue;
					}
					$parts   = explode( '|', $line, 2 );
					$items[] = array( 'value' => $parts[0], 'label' => isset( $parts[1] ) ? $parts[1] : $parts[0] );
				}
				$raw = $items;
			} else {
				return array();
			}
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$out = array();
		foreach ( $raw as $item ) {
			if ( count( $out ) >= 200 ) {
				break;
			}
			if ( is_string( $item ) || is_numeric( $item ) ) {
				$item_str = (string) $item;
				if ( strpos( $item_str, '|' ) !== false ) {
					$parts = explode( '|', $item_str, 2 );
					$item  = array( 'value' => $parts[0], 'label' => isset( $parts[1] ) ? $parts[1] : $parts[0] );
				} else {
					$item = array( 'value' => $item_str, 'label' => $item_str );
				}
			}
			if ( ! is_array( $item ) || ! isset( $item['value'] ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( (string) $item['value'] ) );
			if ( $value === '' ) {
				continue;
			}
			$label = isset( $item['label'] ) && $item['label'] !== '' ? trim( sanitize_text_field( (string) $item['label'] ) ) : $value;
			if ( $label === '' ) {
				$label = $value;
			}
			$out[] = array( 'value' => $value, 'label' => $label );
		}
		return $out;
	}

	/** Normalize arbitrary servers input to a JSON array string. Invalid input -> "[]". */
	public function sanitize_servers_json( $raw ) {
		$servers = $this->parse_servers( $raw );
		return function_exists( 'wp_json_encode' ) ? wp_json_encode( $servers ) : json_encode( $servers );
	}

	// ==================================================================
	// Mapping helpers (used by Importer / Order / frontend)
	// ==================================================================

	public function get_mapping( $product_id, $variation_id = 0 ) {
		$product_id   = absint( $product_id );
		$variation_id = absint( $variation_id );

		$bt_product_id = $this->sanitize_product_id( $this->meta_first( '_bt_product_id', $product_id, $variation_id ) );

		$delivery = sanitize_key( (string) $this->meta_first( '_bt_delivery', $product_id, $variation_id ) );
		if ( ! in_array( $delivery, self::DELIVERY_TYPES, true ) ) {
			$delivery = 'userid';
		}

		$max = (int) $this->meta_first( '_bt_max_quantity', $product_id, $variation_id );
		if ( $max < 1 ) {
			$max = 1;
		}

		$label = trim( sanitize_text_field( (string) $this->meta_first( '_bt_user_id_label', $product_id, $variation_id ) ) );

		return array(
			'product_id'             => $product_id,
			'variation_id'           => $variation_id,
			'mapped'                 => ( $bt_product_id !== '' ),
			'game_id'                => trim( sanitize_text_field( (string) $this->meta_first( '_bt_game_id', $product_id, $variation_id ) ) ),
			'pack_id'                => trim( sanitize_text_field( (string) $this->meta_first( '_bt_pack_id', $product_id, $variation_id ) ) ),
			'bt_product_id'          => $bt_product_id,
			'cost_usd'               => round( max( 0.0, (float) $this->meta_first( '_bt_cost_usd', $product_id, $variation_id ) ), 4 ),
			'delivery'               => $delivery,
			'requires_userid'        => $this->is_yes( $this->meta_first( '_bt_requires_userid', $product_id, $variation_id ) ),
			'requires_zoneid'        => $this->is_yes( $this->meta_first( '_bt_requires_zoneid', $product_id, $variation_id ) ),
			'requires_charname'      => $this->is_yes( $this->meta_first( '_bt_requires_charname', $product_id, $variation_id ) ),
			'requires_player_email'  => $this->is_yes( $this->meta_first( '_bt_requires_player_email', $product_id, $variation_id ) ),
			'user_id_label'          => $label,
			'servers'                => $this->parse_servers( $this->meta_first( '_bt_servers_json', $product_id, $variation_id ) ),
			'max_quantity'           => $max,
			'manual_price'           => $this->is_yes( $this->meta_first( '_bt_manual_price', $product_id, $variation_id ) ),
		);
	}

	public function is_mapped( $product_id, $variation_id = 0 ) {
		$mapping = $this->get_mapping( $product_id, $variation_id );
		return ! empty( $mapping['mapped'] );
	}

	/**
	 * Read manual-price flag from post meta; variations fall back to parent when unset.
	 */
	public function is_manual_price( $post_id ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return false;
		}
		$value = get_post_meta( $post_id, '_bt_manual_price', true );
		if ( $value === '' || $value === null || $value === false ) {
			$parent_id = function_exists( 'wp_get_post_parent_id' ) ? wp_get_post_parent_id( $post_id ) : 0;
			if ( $parent_id ) {
				$value = get_post_meta( $parent_id, '_bt_manual_price', true );
			}
		}
		return $this->is_yes( $value );
	}

	/**
	 * Store cost (USD, per one) and recompute the BDT selling price.
	 * Always updates _bt_cost_usd and (when rate > 0) _bt_sell_price_bdt + _bt_usdt_rate_used.
	 * Writes the computed BDT price to the WooCommerce regular price unless manual price lock is on.
	 * Optionally clears conflicting sale prices and syncs parent variable product range cache.
	 *
	 * @param int   $post_id     Product or variation ID.
	 * @param float $cost_usd    Per-unit USD cost.
	 * @param bool  $sync_parent Whether to sync parent variable product price cache immediately.
	 * @return float Computed BDT price, or 0.0 when the rate is missing.
	 */
	public function update_price_from_cost( $post_id, $cost_usd, $sync_parent = true ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return 0.0;
		}

		$cost = round( max( 0.0, (float) $cost_usd ), 4 );
		update_post_meta( $post_id, '_bt_cost_usd', $cost );

		$settings = $this->settings();
		$rate     = (float) $this->setting( 'usdt_bdt_rate', 0 );
		$markup   = (float) $this->setting( 'markup_percent', 0 );
		$rounding = (string) $this->setting( 'price_rounding', 'whole' );

		if ( $rate <= 0 ) {
			$computed = 0.0;
		} elseif ( $settings && method_exists( $settings, 'calculate_sell_price_bdt' ) ) {
			$computed = (float) $settings->calculate_sell_price_bdt( $cost, $rate, $markup, $rounding );
		} else {
			$computed = $cost * $rate * ( 1 + ( $markup / 100 ) );
		}
		$computed = round( max( 0.0, $computed ), 2 );

		update_post_meta( $post_id, '_bt_sell_price_bdt', $computed );
		update_post_meta( $post_id, '_bt_usdt_rate_used', $rate );

		if ( $computed > 0 && $rate > 0 && ! $this->is_manual_price( $post_id ) ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
			if ( $product ) {
				$formatted = $this->format_price_bdt( $computed );
				$clear_sale = $this->is_truthy( $this->setting( 'clear_sale_price_on_sync', true ) );
				if ( $clear_sale && method_exists( $product, 'get_sale_price' ) && '' !== (string) $product->get_sale_price( 'edit' ) ) {
					$product->set_sale_price( '' );
				}
				$product->set_regular_price( $formatted );
				if ( ! method_exists( $product, 'is_on_sale' ) || ! $product->is_on_sale() || $clear_sale ) {
					$product->set_price( $formatted );
				}
				$product->save();

				if ( $sync_parent && method_exists( $product, 'is_type' ) && $product->is_type( 'variation' ) && method_exists( $product, 'get_parent_id' ) ) {
					$parent_id = (int) $product->get_parent_id();
					if ( $parent_id > 0 ) {
						$this->sync_variable_parent_prices( $parent_id );
					}
				}
			}
		}

		return $computed > 0 ? $computed : 0.0;
	}

	/**
	 * Refresh WooCommerce variable parent cached min/max variation prices.
	 *
	 * @param int $parent_id Variable product ID.
	 * @return void
	 */
	public function sync_variable_parent_prices( $parent_id ) {
		$parent_id = absint( $parent_id );
		if ( ! $parent_id ) {
			return;
		}
		if ( class_exists( 'WC_Product_Variable' ) && method_exists( 'WC_Product_Variable', 'sync' ) ) {
			try {
				WC_Product_Variable::sync( $parent_id );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		if ( function_exists( 'wc_delete_product_transients' ) ) {
			wc_delete_product_transients( $parent_id );
		}
	}

	/**
	 * Apply normalized BreakTopup game metadata onto a simple or parent variable WooCommerce product.
	 *
	 * @param int   $post_id Product ID.
	 * @param array $game    Normalized game array from BreakTopup API.
	 * @return void
	 */
	public function apply_game_metadata( $post_id, $game ) {
		$post_id = absint( $post_id );
		if ( ! $post_id || ! is_array( $game ) ) {
			return;
		}

		if ( isset( $game['id'] ) && is_scalar( $game['id'] ) && '' !== trim( (string) $game['id'] ) ) {
			update_post_meta( $post_id, '_bt_game_id', sanitize_text_field( (string) $game['id'] ) );
		} elseif ( isset( $game['gameId'] ) && is_scalar( $game['gameId'] ) && '' !== trim( (string) $game['gameId'] ) ) {
			update_post_meta( $post_id, '_bt_game_id', sanitize_text_field( (string) $game['gameId'] ) );
		}

		if ( array_key_exists( 'delivery', $game ) && is_scalar( $game['delivery'] ) ) {
			$delivery = sanitize_key( (string) $game['delivery'] );
			if ( in_array( $delivery, self::DELIVERY_TYPES, true ) ) {
				update_post_meta( $post_id, '_bt_delivery', $delivery );
			}
		}

		if ( array_key_exists( 'requiresUserId', $game ) ) {
			update_post_meta( $post_id, '_bt_requires_userid', $this->is_yes( $game['requiresUserId'] ) ? 'yes' : 'no' );
		}
		if ( array_key_exists( 'requiresZoneId', $game ) ) {
			update_post_meta( $post_id, '_bt_requires_zoneid', $this->is_yes( $game['requiresZoneId'] ) ? 'yes' : 'no' );
		}
		if ( array_key_exists( 'requiresCharName', $game ) ) {
			update_post_meta( $post_id, '_bt_requires_charname', $this->is_yes( $game['requiresCharName'] ) ? 'yes' : 'no' );
		}
		if ( array_key_exists( 'requiresPlayerEmail', $game ) ) {
			update_post_meta( $post_id, '_bt_requires_player_email', $this->is_yes( $game['requiresPlayerEmail'] ) ? 'yes' : 'no' );
		}
		if ( array_key_exists( 'userIdLabel', $game ) && is_scalar( $game['userIdLabel'] ) ) {
			update_post_meta( $post_id, '_bt_user_id_label', sanitize_text_field( (string) $game['userIdLabel'] ) );
		}
		if ( array_key_exists( 'maxQuantity', $game ) ) {
			update_post_meta( $post_id, '_bt_max_quantity', max( 1, (int) $game['maxQuantity'] ) );
		}
		if ( array_key_exists( 'servers', $game ) && is_array( $game['servers'] ) ) {
			$servers = array();
			$seen    = array();
			foreach ( $game['servers'] as $srv ) {
				if ( ! is_array( $srv ) || ! isset( $srv['value'] ) || ! is_scalar( $srv['value'] ) ) {
					continue;
				}
				$val = sanitize_text_field( (string) $srv['value'] );
				if ( '' === $val || isset( $seen[ $val ] ) ) {
					continue;
				}
				$lbl          = ( isset( $srv['label'] ) && is_scalar( $srv['label'] ) ) ? sanitize_text_field( (string) $srv['label'] ) : $val;
				$seen[ $val ] = true;
				$servers[]    = array(
					'value' => $val,
					'label' => '' !== $lbl ? $lbl : $val,
				);
			}
			$encoded = wp_json_encode( $servers );
			if ( is_string( $encoded ) ) {
				update_post_meta( $post_id, '_bt_servers_json', $encoded );
			}
		}
		if ( array_key_exists( 'image', $game ) && is_scalar( $game['image'] ) && '' !== trim( (string) $game['image'] ) ) {
			update_post_meta( $post_id, '_bt_image_url', esc_url_raw( (string) $game['image'], array( 'https', 'http' ) ) );
		}
		if ( array_key_exists( 'pricesAt', $game ) && is_scalar( $game['pricesAt'] ) ) {
			update_post_meta( $post_id, '_bt_prices_at', sanitize_text_field( (string) $game['pricesAt'] ) );
		}
		if ( array_key_exists( 'stale', $game ) ) {
			update_post_meta( $post_id, '_bt_stale', $this->is_yes( $game['stale'] ) ? 'yes' : 'no' );
		}
		update_post_meta( $post_id, '_bt_last_sync_at', gmdate( 'c' ) );
	}

	// ==================================================================
	// Admin: product data tab/panel (simple + variable parent)
	// ==================================================================

	public function add_product_data_tab( $tabs ) {
		$tabs['breaktopup'] = array(
			'label'    => __( 'BreakTopup', 'breaktopup-api' ),
			'target'   => 'breaktopup_product_data',
			'class'    => array( 'show_if_simple', 'show_if_variable' ),
			'priority' => 65,
		);
		return $tabs;
	}

	public function render_product_panel() {
		global $post, $product_object;

		$product    = ( $product_object instanceof WC_Product ) ? $product_object : ( $post ? wc_get_product( $post->ID ) : null );
		$product_id = $product ? $product->get_id() : ( $post ? (int) $post->ID : 0 );
		if ( ! $product_id ) {
			return;
		}

		$game_id      = get_post_meta( $product_id, '_bt_game_id', true );
		$delivery     = get_post_meta( $product_id, '_bt_delivery', true );
		$delivery     = in_array( $delivery, self::DELIVERY_TYPES, true ) ? $delivery : 'userid';
		$user_label   = get_post_meta( $product_id, '_bt_user_id_label', true );
		$servers_json = get_post_meta( $product_id, '_bt_servers_json', true );
		$max_qty      = get_post_meta( $product_id, '_bt_max_quantity', true );
		$max_qty      = ( '' === $max_qty ) ? '' : max( 1, (int) $max_qty );
		$image_url    = get_post_meta( $product_id, '_bt_image_url', true );

		echo '<div id="breaktopup_product_data" class="panel woocommerce_options_panel">';
		wp_nonce_field( 'breaktopup_save_product', 'breaktopup_product_nonce' );

		echo '<div class="options_group">';
		echo '<p class="form-field"><strong>' . esc_html__( 'BreakTopup game mapping', 'breaktopup-api' ) . '</strong></p>';

		woocommerce_wp_text_input(
			array(
				'id'          => '_bt_game_id',
				'label'       => __( 'BreakTopup Game ID', 'breaktopup-api' ),
				'value'       => $game_id,
				'description' => __( 'Game ID used by BreakTopup, e.g. mobilelegends-br.', 'breaktopup-api' ),
				'desc_tip'    => true,
			)
		);

		woocommerce_wp_select(
			array(
				'id'          => '_bt_delivery',
				'label'       => __( 'Delivery type', 'breaktopup-api' ),
				'value'       => $delivery,
				'options'     => array(
					'userid'        => __( 'User ID', 'breaktopup-api' ),
					'userid_zoneid' => __( 'User ID + Zone/Server', 'breaktopup-api' ),
					'voucher'       => __( 'Voucher (codes)', 'breaktopup-api' ),
					'email'         => __( 'Email delivery', 'breaktopup-api' ),
				),
			)
		);

		foreach ( array(
			'_bt_requires_userid'       => __( 'Requires User ID', 'breaktopup-api' ),
			'_bt_requires_zoneid'       => __( 'Requires Zone / Server', 'breaktopup-api' ),
			'_bt_requires_charname'     => __( 'Requires Character Name', 'breaktopup-api' ),
			'_bt_requires_player_email' => __( 'Requires Player Email', 'breaktopup-api' ),
		) as $meta_key => $label ) {
			woocommerce_wp_checkbox(
				array(
					'id'          => $meta_key,
					'name'        => $meta_key,
					'label'       => $label,
					'value'       => $this->is_yes( get_post_meta( $product_id, $meta_key, true ) ) ? 'yes' : 'no',
					'cbvalue'     => 'yes',
				)
			);
		}

		woocommerce_wp_text_input(
			array(
				'id'          => '_bt_user_id_label',
				'label'       => __( 'User ID label', 'breaktopup-api' ),
				'value'       => $user_label,
				'placeholder' => 'Player ID',
				'description' => __( 'Label shown to customers; defaults to "Player ID".', 'breaktopup-api' ),
				'desc_tip'    => true,
			)
		);

		woocommerce_wp_textarea_input(
			array(
				'id'          => '_bt_servers_json',
				'label'       => __( 'Servers / Zones', 'breaktopup-api' ),
				'value'       => $servers_json,
				'rows'        => 3,
				'description' => __( 'JSON array of {"value":"...","label":"..."} entries. "value|label" lines are also accepted.', 'breaktopup-api' ),
				'desc_tip'    => false,
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => '_bt_max_quantity',
				'label'             => __( 'Max quantity per order', 'breaktopup-api' ),
				'value'             => $max_qty,
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '1',
					'step' => '1',
				),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'          => '_bt_image_url',
				'label'       => __( 'Image URL', 'breaktopup-api' ),
				'value'       => $image_url,
				'description' => __( 'Optional product image URL from BreakTopup.', 'breaktopup-api' ),
				'desc_tip'    => true,
			)
		);

		echo '</div>';

		// Simple-product pack fields; visible only for simple products.
		echo '<div class="options_group show_if_simple">';
		echo '<p class="form-field"><strong>' . esc_html__( 'BreakTopup pack mapping (simple product)', 'breaktopup-api' ) . '</strong></p>';

		woocommerce_wp_text_input(
			array(
				'id'                => '_bt_product_id',
				'label'             => __( 'BreakTopup Product ID', 'breaktopup-api' ),
				'value'             => get_post_meta( $product_id, '_bt_product_id', true ),
				'placeholder'       => 'K7M2Q',
				'description'       => __( '5-character product ID from BreakTopup.', 'breaktopup-api' ),
				'desc_tip'          => true,
				'wrapper_class'     => 'show_if_simple',
				'custom_attributes' => array( 'maxlength' => '12' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => '_bt_pack_id',
				'label'         => __( 'BreakTopup Pack ID', 'breaktopup-api' ),
				'value'         => get_post_meta( $product_id, '_bt_pack_id', true ),
				'description'   => __( 'Pack ID from the BreakTopup game detail.', 'breaktopup-api' ),
				'desc_tip'      => true,
				'wrapper_class' => 'show_if_simple',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => '_bt_cost_usd',
				'label'             => __( 'Cost (USD, per one)', 'breaktopup-api' ),
				'value'             => get_post_meta( $product_id, '_bt_cost_usd', true ),
				'type'              => 'number',
				'wrapper_class'     => 'show_if_simple',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '0.0001',
				),
				'description'     => __( 'BreakTopup price for one unit in USD (sent as expectedPrice).', 'breaktopup-api' ),
				'desc_tip'        => true,
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'            => '_bt_manual_price',
				'name'          => '_bt_manual_price',
				'label'         => __( 'Manual price lock', 'breaktopup-api' ),
				'value'         => $this->is_manual_price( $product_id ) ? 'yes' : 'no',
				'cbvalue'       => 'yes',
				'wrapper_class' => 'show_if_simple',
				'description'   => __( 'Keep my WooCommerce price; do not overwrite it from cost.', 'breaktopup-api' ),
			)
		);

		echo '</div>';
		echo '</div>';
	}

	public function save_product_fields( $post_id, $post = null ) {
		unset( $post );
		if ( ! current_user_can( 'edit_products' ) ) {
			return;
		}
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			return;
		}
		if ( ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $post_id ) ) || ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) ) {
			return;
		}
		if ( 'product' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! isset( $_POST['breaktopup_product_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['breaktopup_product_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'breaktopup_save_product' ) ) {
			return;
		}

		$game_id = isset( $_POST['_bt_game_id'] ) ? sanitize_text_field( wp_unslash( $_POST['_bt_game_id'] ) ) : '';
		update_post_meta( $post_id, '_bt_game_id', $game_id );

		$delivery = isset( $_POST['_bt_delivery'] ) ? sanitize_key( wp_unslash( $_POST['_bt_delivery'] ) ) : 'userid';
		if ( ! in_array( $delivery, self::DELIVERY_TYPES, true ) ) {
			$delivery = 'userid';
		}
		update_post_meta( $post_id, '_bt_delivery', $delivery );

		foreach ( array( '_bt_requires_userid', '_bt_requires_zoneid', '_bt_requires_charname', '_bt_requires_player_email' ) as $meta_key ) {
			update_post_meta( $post_id, $meta_key, isset( $_POST[ $meta_key ] ) ? 'yes' : 'no' );
		}

		$user_label = isset( $_POST['_bt_user_id_label'] ) ? sanitize_text_field( wp_unslash( $_POST['_bt_user_id_label'] ) ) : '';
		update_post_meta( $post_id, '_bt_user_id_label', $user_label );

		$servers_raw = isset( $_POST['_bt_servers_json'] ) ? wp_unslash( $_POST['_bt_servers_json'] ) : '';
		update_post_meta( $post_id, '_bt_servers_json', $this->sanitize_servers_json( $servers_raw ) );

		$max_qty = isset( $_POST['_bt_max_quantity'] ) ? absint( wp_unslash( $_POST['_bt_max_quantity'] ) ) : 1;
		if ( $max_qty < 1 ) {
			$max_qty = 1;
		}
		update_post_meta( $post_id, '_bt_max_quantity', $max_qty );

		$image_url = isset( $_POST['_bt_image_url'] ) ? esc_url_raw( wp_unslash( $_POST['_bt_image_url'] ), array( 'https', 'http' ) ) : '';
		update_post_meta( $post_id, '_bt_image_url', $image_url );

		// Pack-level fields only exist on the simple-product form.
		$product_obj = function_exists( 'wc_get_product' ) ? wc_get_product( $post_id ) : null;
		$is_simple   = $product_obj ? $product_obj->is_type( 'simple' ) : false;
		$has_pack_fields = $is_simple && ( isset( $_POST['_bt_product_id'] ) || isset( $_POST['_bt_pack_id'] ) || isset( $_POST['_bt_cost_usd'] ) );
		if ( $has_pack_fields ) {
			$product_id_meta = isset( $_POST['_bt_product_id'] ) ? $this->sanitize_product_id( wp_unslash( $_POST['_bt_product_id'] ) ) : '';
			update_post_meta( $post_id, '_bt_product_id', $product_id_meta );

			$pack_id = isset( $_POST['_bt_pack_id'] ) ? sanitize_text_field( wp_unslash( $_POST['_bt_pack_id'] ) ) : '';
			update_post_meta( $post_id, '_bt_pack_id', $pack_id );

			$manual = isset( $_POST['_bt_manual_price'] ) ? 'yes' : 'no';
			update_post_meta( $post_id, '_bt_manual_price', $manual );

			if ( isset( $_POST['_bt_cost_usd'] ) && is_scalar( $_POST['_bt_cost_usd'] ) && '' !== trim( (string) $_POST['_bt_cost_usd'] ) ) {
				$cost = $this->parse_decimal( wp_unslash( $_POST['_bt_cost_usd'] ) );
				$this->update_price_from_cost( $post_id, $cost );
			}
		}
	}

	// ==================================================================
	// Admin: variation fields
	// ==================================================================

	public function render_variation_fields( $loop, $variation_data, $variation ) {
		unset( $variation_data );
		$variation_id = is_object( $variation ) && isset( $variation->ID ) ? (int) $variation->ID : (int) $variation;
		$parent_id    = function_exists( 'wp_get_post_parent_id' ) ? (int) wp_get_post_parent_id( $variation_id ) : 0;
		$loop         = (int) $loop;

		echo '<div class="breaktopup-variation-fields">';
		echo '<input type="hidden" name="breaktopup_variation_nonce" value="' . esc_attr( wp_create_nonce( 'breaktopup_save_variation_' . $parent_id ) ) . '" />';
		echo '<p class="form-row form-row-full"><strong>' . esc_html__( 'BreakTopup pack mapping', 'breaktopup-api' ) . '</strong></p>';

		woocommerce_wp_text_input(
			array(
				'id'                => '_bt_product_id[' . $loop . ']',
				'name'              => '_bt_product_id[' . $loop . ']',
				'label'             => __( 'BreakTopup Product ID', 'breaktopup-api' ),
				'value'             => get_post_meta( $variation_id, '_bt_product_id', true ),
				'placeholder'       => 'K7M2Q',
				'desc_tip'          => true,
				'description'       => __( '5-character product ID from BreakTopup.', 'breaktopup-api' ),
				'wrapper_class'     => 'form-row form-row-first',
				'custom_attributes' => array( 'maxlength' => '12' ),
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'            => '_bt_pack_id[' . $loop . ']',
				'name'          => '_bt_pack_id[' . $loop . ']',
				'label'         => __( 'BreakTopup Pack ID', 'breaktopup-api' ),
				'value'         => get_post_meta( $variation_id, '_bt_pack_id', true ),
				'desc_tip'      => true,
				'description'   => __( 'Pack ID from the BreakTopup game detail.', 'breaktopup-api' ),
				'wrapper_class' => 'form-row form-row-last',
			)
		);

		woocommerce_wp_text_input(
			array(
				'id'                => '_bt_cost_usd[' . $loop . ']',
				'name'              => '_bt_cost_usd[' . $loop . ']',
				'label'             => __( 'Cost (USD, per one)', 'breaktopup-api' ),
				'value'             => get_post_meta( $variation_id, '_bt_cost_usd', true ),
				'type'              => 'number',
				'desc_tip'          => true,
				'description'       => __( 'BreakTopup price for one unit in USD (sent as expectedPrice).', 'breaktopup-api' ),
				'wrapper_class'     => 'form-row form-row-first',
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '0.0001',
				),
			)
		);

		woocommerce_wp_checkbox(
			array(
				'id'            => '_bt_manual_price[' . $loop . ']',
				'name'          => '_bt_manual_price[' . $loop . ']',
				'label'         => __( 'Manual price lock', 'breaktopup-api' ),
				'value'         => $this->is_manual_price( $variation_id ) ? 'yes' : 'no',
				'cbvalue'       => 'yes',
				'wrapper_class' => 'form-row form-row-last',
				'description'   => __( 'Keep my WooCommerce price; do not overwrite it from cost.', 'breaktopup-api' ),
			)
		);

		echo '</div>';
	}

	public function save_variation_fields( $variation_id, $loop ) {
		if ( ! current_user_can( 'edit_products' ) ) {
			return;
		}
		if ( ! isset( $_POST['breaktopup_variation_nonce'] ) ) {
			return;
		}
		$variation_id = absint( $variation_id );
		$loop         = (int) $loop;
		if ( ! $variation_id ) {
			return;
		}
		$variation = function_exists( 'wc_get_product' ) ? wc_get_product( $variation_id ) : null;
		if ( ! $variation || ! method_exists( $variation, 'is_type' ) || ! $variation->is_type( 'variation' ) ) {
			return;
		}
		$parent_id = method_exists( $variation, 'get_parent_id' ) ? (int) $variation->get_parent_id() : 0;
		if ( $parent_id <= 0 || 'product' !== get_post_type( $parent_id ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $variation_id ) || ! current_user_can( 'edit_post', $parent_id ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['breaktopup_variation_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'breaktopup_save_variation_' . $parent_id ) ) {
			return;
		}

		$posted_product_id = isset( $_POST['_bt_product_id'][ $loop ] ) && is_scalar( $_POST['_bt_product_id'][ $loop ] ) ? wp_unslash( $_POST['_bt_product_id'][ $loop ] ) : null;
		$posted_pack_id    = isset( $_POST['_bt_pack_id'][ $loop ] ) && is_scalar( $_POST['_bt_pack_id'][ $loop ] ) ? wp_unslash( $_POST['_bt_pack_id'][ $loop ] ) : null;
		$posted_cost       = isset( $_POST['_bt_cost_usd'][ $loop ] ) && is_scalar( $_POST['_bt_cost_usd'][ $loop ] ) ? wp_unslash( $_POST['_bt_cost_usd'][ $loop ] ) : null;
		$posted_manual     = isset( $_POST['_bt_manual_price'][ $loop ] ) && is_scalar( $_POST['_bt_manual_price'][ $loop ] ) ? wp_unslash( $_POST['_bt_manual_price'][ $loop ] ) : null;

		if ( null === $posted_product_id && null === $posted_pack_id && null === $posted_cost && null === $posted_manual ) {
			return;
		}

		$product_id = null !== $posted_product_id ? $this->sanitize_product_id( $posted_product_id ) : (string) $variation->get_meta( '_bt_product_id', true );
		$pack_id    = null !== $posted_pack_id ? sanitize_text_field( $posted_pack_id ) : (string) $variation->get_meta( '_bt_pack_id', true );

		$variation->update_meta_data( '_bt_product_id', $product_id );
		$variation->update_meta_data( '_bt_pack_id', $pack_id );
		if ( null !== $posted_manual || ( null !== $posted_product_id && isset( $_POST['_bt_manual_price'] ) ) ) {
			$manual = in_array( strtolower( (string) $posted_manual ), array( 'yes', '1', 'true', 'on' ), true ) ? 'yes' : 'no';
			$variation->update_meta_data( '_bt_manual_price', $manual );
		}
		$variation->save();

		if ( null !== $posted_cost && '' !== trim( (string) $posted_cost ) ) {
			$this->update_price_from_cost( $variation_id, $this->parse_decimal( $posted_cost ) );
		}
	}

	// ==================================================================
	// Frontend: assets + product page fields
	// ==================================================================

	private function asset_url( $relative ) {
		$relative = ltrim( $relative, '/' );
		if ( defined( 'BREAKTOPUP_PLUGIN_URL' ) ) {
			return trailingslashit( BREAKTOPUP_PLUGIN_URL ) . $relative;
		}
		return plugins_url( '../' . $relative, __FILE__ );
	}

	private function asset_version() {
		return defined( 'BREAKTOPUP_VERSION' ) ? BREAKTOPUP_VERSION : false;
	}

	public function enqueue_assets() {
		$is_product        = function_exists( 'is_product' ) && is_product();
		$is_account        = function_exists( 'is_account_page' ) && is_account_page();
		$is_order_received = function_exists( 'is_order_received_page' ) && is_order_received_page();

		if ( ! $is_product && ! $is_account && ! $is_order_received ) {
			return;
		}
		wp_enqueue_style( 'breaktopup-frontend', $this->asset_url( 'assets/css/frontend.css' ), array(), $this->asset_version() );
		if ( ! $is_product ) {
			return;
		}
		wp_enqueue_script( 'breaktopup-frontend', $this->asset_url( 'assets/js/frontend.js' ), array(), $this->asset_version(), true );
		wp_localize_script(
			'breaktopup-frontend',
			'BreaktopupFrontend',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			)
		);
	}

	/**
	 * Expose per-variation BreakTopup productId and maxQuantity to frontend.js.
	 */
	public function add_variation_frontend_data( $data, $parent, $variation ) {
		if ( ! is_array( $data ) || ! is_object( $variation ) || ! method_exists( $variation, 'get_id' ) ) {
			return $data;
		}
		$variation_id = (int) $variation->get_id();
		$parent_id    = ( is_object( $parent ) && method_exists( $parent, 'get_id' ) )
			? (int) $parent->get_id()
			: ( method_exists( $variation, 'get_parent_id' ) ? (int) $variation->get_parent_id() : 0 );
		$mapping      = $this->get_mapping( $parent_id, $variation_id );
		if ( is_array( $mapping ) && ! empty( $mapping['bt_product_id'] ) ) {
			$data['bt_product_id']   = (string) $mapping['bt_product_id'];
			$data['bt_max_quantity'] = isset( $mapping['max_quantity'] ) ? max( 1, (int) $mapping['max_quantity'] ) : 1;
		}
		return $data;
	}

	/**
	 * Display BreakTopup player fields cleanly on My Account, Thank-you, and customer emails.
	 */
	public function display_player_meta_customer( $item_id, $item, $order, $plain_text = false ) {
		unset( $item_id, $order );
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
			return;
		}
		$user_label = trim( (string) $item->get_meta( '_bt_user_id_label', true ) );
		if ( '' === $user_label ) {
			$user_label = __( 'Player ID', 'breaktopup-api' );
		}
		$fields = array(
			'_bt_userid'       => $user_label,
			'_bt_zoneid'       => __( 'Zone / Server', 'breaktopup-api' ),
			'_bt_charname'     => __( 'Character name', 'breaktopup-api' ),
			'_bt_player_email' => __( 'Player email', 'breaktopup-api' ),
		);
		$lines = array();
		foreach ( $fields as $meta_key => $label ) {
			$value = trim( (string) $item->get_meta( $meta_key, true ) );
			if ( '' !== $value ) {
				$lines[] = array( $label, $value );
			}
		}
		if ( empty( $lines ) ) {
			return;
		}
		if ( $plain_text ) {
			foreach ( $lines as $pair ) {
				$k = preg_replace( '/[\r\n\t]+/', ' ', wp_strip_all_tags( $pair[0] ) );
				$v = preg_replace( '/[\r\n\t]+/', ' ', wp_strip_all_tags( $pair[1] ) );
				echo "\n" . $k . ': ' . $v; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			return;
		}
		echo '<ul class="wc-item-meta breaktopup-player-meta">';
		foreach ( $lines as $pair ) {
			echo '<li><strong class="wc-item-meta-label">' . esc_html( $pair[0] ) . ':</strong> <p>' . esc_html( $pair[1] ) . '</p></li>';
		}
		echo '</ul>';
	}

	/**
	 * Resolve the mapping shown on a product form:
	 * product/variation meta first; for variable parents with no mapping, fall back to the
	 * first mapped variation so fields still render.
	 */
	private function get_form_mapping( $product ) {
		if ( ! $product || ! is_object( $product ) ) {
			return null;
		}
		$lookup_id    = $product->get_id();
		$variation_id = 0;

		if ( $product->is_type( 'variation' ) ) {
			$parent_id    = $product->get_parent_id();
			$lookup_id    = $parent_id ? $parent_id : $product->get_id();
			$variation_id = $product->get_id();
		}

		$mapping = $this->get_mapping( $lookup_id, $variation_id );

		if ( ! $mapping['mapped'] && $product->is_type( 'variable' ) && method_exists( $product, 'get_children' ) ) {
			foreach ( $product->get_children() as $child_id ) {
				$child_mapping = $this->get_mapping( $lookup_id, $child_id );
				if ( $child_mapping['mapped'] ) {
					$mapping = $child_mapping;
					break;
				}
			}
		}

		return $mapping;
	}

	/** Cart item mapping resolved from live product meta (with snapshot fallback detection). */
	private function get_cart_item_mapping( $cart_item ) {
		$product_id   = isset( $cart_item['product_id'] ) ? absint( $cart_item['product_id'] ) : 0;
		$variation_id = isset( $cart_item['variation_id'] ) ? absint( $cart_item['variation_id'] ) : 0;
		return $this->get_mapping( $product_id, $variation_id );
	}

	private function cart_item_is_bt( $cart_item, $mapping = null ) {
		if ( ! empty( $cart_item['_bt_product_id'] ) || ! empty( $cart_item['_bt_cart_key'] ) ) {
			return true;
		}
		return is_array( $mapping ) && ! empty( $mapping['mapped'] );
	}

	public function render_product_fields() {
		global $product;
		if ( ! $product || ! is_object( $product ) ) {
			return;
		}

		$mapping = $this->get_form_mapping( $product );
		if ( ! $mapping || empty( $mapping['mapped'] ) ) {
			return;
		}

		$label = '' !== $mapping['user_id_label'] ? $mapping['user_id_label'] : __( 'Player ID', 'breaktopup-api' );
		$has_fields = $mapping['requires_userid'] || $mapping['requires_zoneid'] || $mapping['requires_charname'] || $mapping['requires_player_email'];
		$show_check = $this->is_truthy( $this->setting( 'enable_player_check', 'yes' ) ) && ( $mapping['requires_userid'] || $mapping['requires_zoneid'] );
		if ( ! $has_fields && ! $show_check ) {
			return;
		}

		echo '<div class="breaktopup-fields" data-product-id="' . esc_attr( $mapping['bt_product_id'] ) . '">';

		if ( $has_fields ) {
			echo '<div class="breaktopup-fields-title">' . esc_html__( 'Player details', 'breaktopup-api' ) . '</div>';

			if ( $mapping['requires_userid'] ) {
				echo '<div class="breaktopup-field">';
				echo '<label for="breaktopup_userid">' . esc_html( $label ) . ' <span class="required" aria-hidden="true">*</span></label>';
				echo '<input type="text" id="breaktopup_userid" name="breaktopup_userid" class="breaktopup-input" maxlength="60" autocomplete="off" placeholder="' . esc_attr( sprintf( __( 'Enter your %s', 'breaktopup-api' ), $label ) ) . '" required />';
				echo '</div>';
			}

			if ( $mapping['requires_zoneid'] ) {
				echo '<div class="breaktopup-field">';
				echo '<label for="breaktopup_zoneid">' . esc_html__( 'Zone / Server', 'breaktopup-api' ) . ' <span class="required" aria-hidden="true">*</span></label>';
				if ( ! empty( $mapping['servers'] ) ) {
					echo '<select id="breaktopup_zoneid" name="breaktopup_zoneid" class="breaktopup-input" required>';
					echo '<option value="">' . esc_html__( 'Select server / zone', 'breaktopup-api' ) . '</option>';
					foreach ( $mapping['servers'] as $server ) {
						echo '<option value="' . esc_attr( $server['value'] ) . '">' . esc_html( $server['label'] ) . '</option>';
					}
					echo '</select>';
				} else {
					echo '<input type="text" id="breaktopup_zoneid" name="breaktopup_zoneid" class="breaktopup-input" maxlength="60" autocomplete="off" placeholder="' . esc_attr__( 'Enter your zone / server', 'breaktopup-api' ) . '" required />';
				}
				echo '</div>';
			}

			if ( $mapping['requires_charname'] ) {
				echo '<div class="breaktopup-field">';
				echo '<label for="breaktopup_charname">' . esc_html__( 'Character Name', 'breaktopup-api' ) . ' <span class="required" aria-hidden="true">*</span></label>';
				echo '<input type="text" id="breaktopup_charname" name="breaktopup_charname" class="breaktopup-input" maxlength="60" autocomplete="off" placeholder="' . esc_attr__( 'Enter character name', 'breaktopup-api' ) . '" required />';
				echo '</div>';
			}

			if ( $mapping['requires_player_email'] ) {
				echo '<div class="breaktopup-field">';
				echo '<label for="breaktopup_player_email">' . esc_html__( 'Player Email', 'breaktopup-api' ) . ' <span class="required" aria-hidden="true">*</span></label>';
				echo '<input type="email" id="breaktopup_player_email" name="breaktopup_player_email" class="breaktopup-input" maxlength="60" autocomplete="email" placeholder="' . esc_attr__( 'Enter player email', 'breaktopup-api' ) . '" required />';
				echo '</div>';
			}
		}

		if ( $show_check ) {
			echo '<div class="breaktopup-check-row">';
			echo '<button type="button" class="breaktopup-check-player-btn" data-product-id="' . esc_attr( $mapping['bt_product_id'] ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'breaktopup_check_player' ) ) . '">' . esc_html__( 'Check Player', 'breaktopup-api' ) . '</button>';
			echo '<div class="breaktopup-check-player-result" role="status" aria-live="polite"></div>';
			echo '</div>';
		}

		echo '</div>';
	}

	// ==================================================================
	// Quantity caps
	// ==================================================================

	public function filter_quantity_input_args( $args, $product ) {
		if ( ! $product || ! is_object( $product ) ) {
			return $args;
		}
		$mapping = $this->get_form_mapping( $product );
		if ( ! $mapping || empty( $mapping['mapped'] ) ) {
			return $args;
		}
		$max = max( 1, (int) $mapping['max_quantity'] );
		$args['max_value'] = $max;
		if ( isset( $args['input_value'] ) && (int) $args['input_value'] > $max ) {
			$args['input_value'] = $max;
		}
		if ( isset( $args['input_value'] ) && (int) $args['input_value'] < 1 ) {
			$args['input_value'] = 1;
		}
		return $args;
	}

	// ==================================================================
	// Validation
	// ==================================================================

	private function posted_fields() {
		$keys = array(
			'userid'       => 'breaktopup_userid',
			'zoneid'       => 'breaktopup_zoneid',
			'charname'     => 'breaktopup_charname',
			'player_email' => 'breaktopup_player_email',
		);
		$data = array();
		foreach ( $keys as $field => $post_key ) {
			if ( isset( $_POST[ $post_key ] ) && is_scalar( $_POST[ $post_key ] ) ) {
				$data[ $field ] = wp_unslash( (string) $_POST[ $post_key ] );
			} else {
				$data[ $field ] = '';
			}
		}
		return $data;
	}

	/**
	 * Validate player fields (and optionally quantity) against a mapping.
	 *
	 * @param array    $mapping  Mapping array from get_mapping().
	 * @param array    $data     Keys: userid, zoneid, charname, player_email.
	 * @param int|null $quantity Quantity to validate, or null to skip.
	 * @return string[] Error messages (plain text).
	 */
	private function validate_input( $mapping, $data, $quantity = null ) {
		$errors = array();
		$label  = '' !== $mapping['user_id_label'] ? $mapping['user_id_label'] : __( 'Player ID', 'breaktopup-api' );

		if ( null !== $quantity ) {
			$q      = (int) $quantity;
			$is_int = is_numeric( $quantity ) && abs( (float) $quantity - $q ) < 0.00001;
			if ( ! $is_int || $q < 1 || $q > (int) $mapping['max_quantity'] ) {
				$errors[] = sprintf(
					/* translators: %d: maximum quantity */
					__( 'Quantity must be a whole number between 1 and %d.', 'breaktopup-api' ),
					(int) $mapping['max_quantity']
				);
			}
		}

		// Player ID / User ID.
		$userid = isset( $data['userid'] ) ? trim( (string) $data['userid'] ) : '';
		if ( $mapping['requires_userid'] && '' === $userid ) {
			$errors[] = sprintf(
				/* translators: %s: user ID field label */
				__( '%s is required.', 'breaktopup-api' ),
				esc_html( $label )
			);
		}
		if ( '' !== $userid ) {
			if ( $this->text_length( $userid ) > 60 ) {
				$errors[] = sprintf( __( '%s must be 60 characters or fewer.', 'breaktopup-api' ), esc_html( $label ) );
			}
			if ( false !== strpos( $userid, '|' ) ) {
				$errors[] = sprintf( __( '%s must not contain the "|" character.', 'breaktopup-api' ), esc_html( $label ) );
			}
			if ( $this->has_invisible_chars( $userid ) ) {
				$errors[] = sprintf( __( '%s contains characters that are not allowed.', 'breaktopup-api' ), esc_html( $label ) );
			}
		}

		// Zone / Server.
		$zoneid = isset( $data['zoneid'] ) ? trim( (string) $data['zoneid'] ) : '';
		if ( $mapping['requires_zoneid'] && '' === $zoneid ) {
			$errors[] = __( 'Zone / Server is required.', 'breaktopup-api' );
		}
		if ( '' !== $zoneid ) {
			if ( $this->text_length( $zoneid ) > 60 ) {
				$errors[] = __( 'Zone / Server must be 60 characters or fewer.', 'breaktopup-api' );
			}
			if ( $this->has_invisible_chars( $zoneid ) ) {
				$errors[] = __( 'Zone / Server contains characters that are not allowed.', 'breaktopup-api' );
			}
			if ( ! empty( $mapping['servers'] ) ) {
				$allowed = array();
				foreach ( $mapping['servers'] as $server ) {
					$allowed[] = (string) $server['value'];
				}
				if ( ! in_array( $zoneid, $allowed, true ) ) {
					$errors[] = __( 'Please select a valid server / zone from the list.', 'breaktopup-api' );
				}
			}
		}

		// Character name.
		$charname = isset( $data['charname'] ) ? trim( (string) $data['charname'] ) : '';
		if ( $mapping['requires_charname'] && '' === $charname ) {
			$errors[] = __( 'Character Name is required.', 'breaktopup-api' );
		}
		if ( '' !== $charname ) {
			if ( $this->text_length( $charname ) > 60 ) {
				$errors[] = __( 'Character Name must be 60 characters or fewer.', 'breaktopup-api' );
			}
			if ( $this->has_invisible_chars( $charname ) ) {
				$errors[] = __( 'Character Name contains characters that are not allowed.', 'breaktopup-api' );
			}
		}

		// Player email.
		$email = isset( $data['player_email'] ) ? trim( (string) $data['player_email'] ) : '';
		if ( $mapping['requires_player_email'] && '' === $email ) {
			$errors[] = __( 'Player Email is required.', 'breaktopup-api' );
		}
		if ( '' !== $email ) {
			if ( $this->text_length( $email ) > 60 ) {
				$errors[] = __( 'Player Email must be 60 characters or fewer.', 'breaktopup-api' );
			}
			if ( $this->has_invisible_chars( $email ) || ! is_email( $email ) ) {
				$errors[] = __( 'Please enter a valid player email address.', 'breaktopup-api' );
			}
		}

		return $errors;
	}

	private function get_cart_mapped_quantity( $bt_product_id, $product_id, $variation_id, $exclude_cart_key = '' ) {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return 0;
		}
		$total = 0;
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			if ( '' !== $exclude_cart_key && $key === $exclude_cart_key ) {
				continue;
			}
			$item_mapping = $this->get_cart_item_mapping( $item );
			$item_bt_pid  = ! empty( $item_mapping['bt_product_id'] ) ? (string) $item_mapping['bt_product_id'] : '';
			if ( '' !== $bt_product_id && '' !== $item_bt_pid ) {
				if ( 0 === strcasecmp( $bt_product_id, $item_bt_pid ) ) {
					$total += isset( $item['quantity'] ) ? (int) $item['quantity'] : 0;
				}
			} elseif (
				isset( $item['product_id'], $item['variation_id'] )
				&& absint( $item['product_id'] ) === absint( $product_id )
				&& absint( $item['variation_id'] ) === absint( $variation_id )
			) {
				$total += isset( $item['quantity'] ) ? (int) $item['quantity'] : 0;
			}
		}
		return $total;
	}

	public function validate_add_to_cart( $passed, $product_id, $quantity, $variation_id = 0, $variations = array() ) {
		unset( $variations );
		$variation_id = $variation_id ? absint( $variation_id ) : 0;
		$mapping      = $this->get_mapping( $product_id, $variation_id );
		if ( empty( $mapping['mapped'] ) ) {
			return $passed;
		}
		$data   = $this->posted_fields();
		$errors = $this->validate_input( $mapping, $data, $quantity );
		if ( ! empty( $errors ) ) {
			foreach ( $errors as $error ) {
				wc_add_notice( $error, 'error' );
			}
			return false;
		}
		$max          = max( 1, (int) $mapping['max_quantity'] );
		$existing_qty = $this->get_cart_mapped_quantity( $mapping['bt_product_id'], $product_id, $variation_id );
		if ( $existing_qty + (int) $quantity > $max ) {
			wc_add_notice(
				sprintf(
					/* translators: %d: maximum quantity */
					__( 'You can order a maximum of %d total units of this pack per order.', 'breaktopup-api' ),
					$max
				),
				'error'
			);
			return false;
		}
		return $passed;
	}

	public function validate_update_cart( $passed, $cart_item_key, $values, $quantity ) {
		if ( empty( $values ) || ! is_array( $values ) ) {
			return $passed;
		}
		$mapping = $this->get_cart_item_mapping( $values );
		if ( ! $this->cart_item_is_bt( $values, $mapping ) ) {
			return $passed;
		}
		$max    = max( 1, (int) $mapping['max_quantity'] );
		$q      = (int) $quantity;
		$is_int = is_numeric( $quantity ) && abs( (float) $quantity - $q ) < 0.00001;
		if ( ! $is_int || $q < 1 || $q > $max ) {
			wc_add_notice(
				sprintf(
					/* translators: %d: maximum quantity */
					__( 'Quantity must be a whole number between 1 and %d.', 'breaktopup-api' ),
					$max
				),
				'error'
			);
			return false;
		}
		$product_id   = isset( $values['product_id'] ) ? absint( $values['product_id'] ) : 0;
		$variation_id = isset( $values['variation_id'] ) ? absint( $values['variation_id'] ) : 0;
		$other_qty    = $this->get_cart_mapped_quantity( $mapping['bt_product_id'], $product_id, $variation_id, (string) $cart_item_key );
		if ( $other_qty + $q > $max ) {
			wc_add_notice(
				sprintf(
					/* translators: %d: maximum quantity */
					__( 'You can order a maximum of %d total units of this pack per order.', 'breaktopup-api' ),
					$max
				),
				'error'
			);
			return false;
		}
		return $passed;
	}

	public function validate_cart_items() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		$totals_by_key = array();
		$max_by_key    = array();

		foreach ( WC()->cart->get_cart() as $cart_item ) {
			$mapping = $this->get_cart_item_mapping( $cart_item );
			if ( ! $this->cart_item_is_bt( $cart_item, $mapping ) ) {
				continue;
			}

			$data = array(
				'userid'       => isset( $cart_item['_bt_userid'] ) ? $cart_item['_bt_userid'] : '',
				'zoneid'       => isset( $cart_item['_bt_zoneid'] ) ? $cart_item['_bt_zoneid'] : '',
				'charname'     => isset( $cart_item['_bt_charname'] ) ? $cart_item['_bt_charname'] : '',
				'player_email' => isset( $cart_item['_bt_player_email'] ) ? $cart_item['_bt_player_email'] : '',
			);

			$qty    = isset( $cart_item['quantity'] ) ? (int) $cart_item['quantity'] : 0;
			$errors = $this->validate_input( $mapping, $data, $qty );
			foreach ( $errors as $error ) {
				wc_add_notice( $error, 'error' );
			}

			$group_key = '' !== $mapping['bt_product_id']
				? 'bt:' . strtoupper( $mapping['bt_product_id'] )
				: 'wc:' . absint( isset( $cart_item['product_id'] ) ? $cart_item['product_id'] : 0 ) . ':' . absint( isset( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : 0 );
			if ( ! isset( $totals_by_key[ $group_key ] ) ) {
				$totals_by_key[ $group_key ] = 0;
				$max_by_key[ $group_key ]    = max( 1, (int) $mapping['max_quantity'] );
			}
			$totals_by_key[ $group_key ] += $qty;
		}

		foreach ( $totals_by_key as $group_key => $total_qty ) {
			$max = $max_by_key[ $group_key ];
			if ( $total_qty > $max ) {
				wc_add_notice(
					sprintf(
						/* translators: %d: maximum quantity */
						__( 'You can order a maximum of %d total units of a pack per order.', 'breaktopup-api' ),
						$max
					),
					'error'
				);
			}
		}
	}

	// ==================================================================
	// Cart persistence
	// ==================================================================

	public function add_cart_item_data( $cart_item_data, $product_id, $variation_id = 0 ) {
		$product_id   = absint( $product_id );
		$variation_id = absint( $variation_id );
		$mapping      = $this->get_mapping( $product_id, $variation_id );
		if ( empty( $mapping['mapped'] ) ) {
			return $cart_item_data;
		}

		$raw = $this->posted_fields();

		$userid   = $this->clean_text( $raw['userid'], 60 );
		$zoneid   = $this->clean_text( $raw['zoneid'], 60 );
		$charname = $this->clean_text( $raw['charname'], 60 );
		$email    = '' !== trim( $raw['player_email'] ) ? sanitize_email( $raw['player_email'] ) : '';
		$email    = $this->clean_text( $email, 60 );

		if ( ! empty( $mapping['servers'] ) && '' !== $zoneid ) {
			$allowed = array();
			foreach ( $mapping['servers'] as $server ) {
				$allowed[] = (string) $server['value'];
			}
			if ( ! in_array( $zoneid, $allowed, true ) ) {
				$zoneid = '';
			}
		}

		$name_product_id = $variation_id ? $variation_id : $product_id;
		$product_obj     = function_exists( 'wc_get_product' ) ? wc_get_product( $name_product_id ) : null;
		$product_name    = $product_obj ? $product_obj->get_name() : get_the_title( $name_product_id );
		if ( '' === $product_name && $variation_id ) {
			$product_name = get_the_title( $product_id );
		}

		$label = '' !== $mapping['user_id_label'] ? $mapping['user_id_label'] : __( 'Player ID', 'breaktopup-api' );

		$cart_key = md5( uniqid( 'breaktopup', true ) . '|' . wp_rand() . '|' . $product_id . '|' . $variation_id );

		$cart_item_data['_bt_userid']                = $userid;
		$cart_item_data['_bt_zoneid']                = $zoneid;
		$cart_item_data['_bt_charname']              = $charname;
		$cart_item_data['_bt_player_email']          = $email;
		$cart_item_data['_bt_product_id']            = $mapping['bt_product_id'];
		$cart_item_data['_bt_pack_id']               = $mapping['pack_id'];
		$cart_item_data['_bt_game_id_snapshot']      = $mapping['game_id'];
		$cart_item_data['_bt_cost_usd']              = (float) $mapping['cost_usd'];
		$cart_item_data['_bt_expected_price']        = (float) $mapping['cost_usd'];
		$cart_item_data['_bt_product_name']          = $product_name;
		$cart_item_data['_bt_delivery']              = $mapping['delivery'];
		$cart_item_data['_bt_user_id_label']         = $label;
		$cart_item_data['_bt_requires_userid']       = $mapping['requires_userid'] ? 'yes' : 'no';
		$cart_item_data['_bt_requires_zoneid']       = $mapping['requires_zoneid'] ? 'yes' : 'no';
		$cart_item_data['_bt_requires_charname']     = $mapping['requires_charname'] ? 'yes' : 'no';
		$cart_item_data['_bt_requires_player_email'] = $mapping['requires_player_email'] ? 'yes' : 'no';
		$cart_item_data['_bt_cart_key']              = $cart_key;

		return $cart_item_data;
	}

	public function restore_cart_item_from_session( $cart_item, $values, $key ) {
		unset( $key );
		if ( ! is_array( $cart_item ) || ! is_array( $values ) ) {
			return $cart_item;
		}
		foreach ( self::CART_SNAPSHOT_KEYS as $meta_key ) {
			if ( isset( $values[ $meta_key ] ) ) {
				$cart_item[ $meta_key ] = $values[ $meta_key ];
			}
		}

		$mapping = $this->get_cart_item_mapping( $cart_item );
		if ( ! empty( $mapping['mapped'] ) ) {
			$cost = (float) $mapping['cost_usd'];
			$cost = is_finite( $cost ) ? round( max( 0.0, $cost ), 4 ) : 0.0;

			$delivery = isset( $mapping['delivery'] ) ? sanitize_key( (string) $mapping['delivery'] ) : 'userid';
			if ( ! in_array( $delivery, self::DELIVERY_TYPES, true ) ) {
				$delivery = 'userid';
			}

			$label = '' !== $mapping['user_id_label'] ? $mapping['user_id_label'] : __( 'Player ID', 'breaktopup-api' );

			$cart_item['_bt_product_id']            = $mapping['bt_product_id'];
			$cart_item['_bt_pack_id']               = $mapping['pack_id'];
			$cart_item['_bt_game_id_snapshot']      = $mapping['game_id'];
			$cart_item['_bt_cost_usd']              = $cost;
			$cart_item['_bt_expected_price']        = $cost;
			$cart_item['_bt_delivery']              = $delivery;
			$cart_item['_bt_user_id_label']         = $label;
			$cart_item['_bt_requires_userid']       = $mapping['requires_userid'] ? 'yes' : 'no';
			$cart_item['_bt_requires_zoneid']       = $mapping['requires_zoneid'] ? 'yes' : 'no';
			$cart_item['_bt_requires_charname']     = $mapping['requires_charname'] ? 'yes' : 'no';
			$cart_item['_bt_requires_player_email'] = $mapping['requires_player_email'] ? 'yes' : 'no';
		}

		return $cart_item;
	}

	public function display_cart_item_data( $item_data, $cart_item ) {
		if ( ! is_array( $cart_item ) ) {
			return $item_data;
		}

		$has_snapshot = false;
		foreach ( array( '_bt_userid', '_bt_zoneid', '_bt_charname', '_bt_player_email' ) as $key ) {
			if ( isset( $cart_item[ $key ] ) && '' !== trim( (string) $cart_item[ $key ] ) ) {
				$has_snapshot = true;
				break;
			}
		}
		if ( ! $has_snapshot ) {
			return $item_data;
		}

		$user_label = isset( $cart_item['_bt_user_id_label'] ) ? trim( (string) $cart_item['_bt_user_id_label'] ) : '';
		if ( '' === $user_label ) {
			$user_label = __( 'Player ID', 'breaktopup-api' );
		}

		$fields = array(
			'_bt_userid'       => $user_label,
			'_bt_zoneid'       => __( 'Zone / Server', 'breaktopup-api' ),
			'_bt_charname'     => __( 'Character Name', 'breaktopup-api' ),
			'_bt_player_email' => __( 'Player Email', 'breaktopup-api' ),
		);

		foreach ( $fields as $cart_key => $display_label ) {
			if ( ! isset( $cart_item[ $cart_key ] ) ) {
				continue;
			}
			$value = trim( (string) $cart_item[ $cart_key ] );
			if ( '' === $value ) {
				continue;
			}
			$item_data[] = array(
				'key'     => esc_html( $display_label ),
				'value'   => esc_html( $value ),
				'display' => esc_html( $value ),
			);
		}

		return $item_data;
	}

	// ==================================================================
	// Checkout: order item meta
	// ==================================================================

	public function save_order_item_meta( $item, $cart_item_key, $values, $order ) {
		unset( $cart_item_key );
		if ( ! is_array( $values ) ) {
			return;
		}
		$mapping = $this->get_cart_item_mapping( $values );
		if ( empty( $values['_bt_cart_key'] ) && empty( $values['_bt_product_id'] ) && empty( $mapping['mapped'] ) ) {
			return;
		}

		$is_mapped = ! empty( $mapping['mapped'] );

		$bt_product_id = $is_mapped
			? $mapping['bt_product_id']
			: ( isset( $values['_bt_product_id'] ) ? $this->sanitize_product_id( $values['_bt_product_id'] ) : '' );
		$pack_id = $is_mapped
			? $mapping['pack_id']
			: ( isset( $values['_bt_pack_id'] ) ? (string) $values['_bt_pack_id'] : '' );
		$game_id = $is_mapped
			? $mapping['game_id']
			: ( isset( $values['_bt_game_id_snapshot'] ) ? (string) $values['_bt_game_id_snapshot'] : '' );

		$raw_cost = $is_mapped
			? (float) $mapping['cost_usd']
			: (float) ( isset( $values['_bt_cost_usd'] ) ? $values['_bt_cost_usd'] : 0 );
		$cost_usd = is_finite( $raw_cost ) ? round( max( 0.0, $raw_cost ), 4 ) : 0.0;

		$delivery = $is_mapped
			? (string) $mapping['delivery']
			: ( isset( $values['_bt_delivery'] ) && is_scalar( $values['_bt_delivery'] ) ? sanitize_key( (string) $values['_bt_delivery'] ) : 'userid' );
		if ( ! in_array( $delivery, self::DELIVERY_TYPES, true ) ) {
			$delivery = 'userid';
		}

		$label = $is_mapped
			? ( '' !== $mapping['user_id_label'] ? $mapping['user_id_label'] : __( 'Player ID', 'breaktopup-api' ) )
			: ( isset( $values['_bt_user_id_label'] ) && '' !== trim( (string) $values['_bt_user_id_label'] ) ? trim( (string) $values['_bt_user_id_label'] ) : __( 'Player ID', 'breaktopup-api' ) );

		$item_meta = array(
			'_bt_userid'                => isset( $values['_bt_userid'] ) ? $this->clean_text( $values['_bt_userid'], 60 ) : '',
			'_bt_zoneid'                => isset( $values['_bt_zoneid'] ) ? $this->clean_text( $values['_bt_zoneid'], 60 ) : '',
			'_bt_charname'              => isset( $values['_bt_charname'] ) ? $this->clean_text( $values['_bt_charname'], 60 ) : '',
			'_bt_player_email'          => isset( $values['_bt_player_email'] ) && is_scalar( $values['_bt_player_email'] ) ? $this->clean_text( sanitize_email( (string) $values['_bt_player_email'] ), 60 ) : '',
			'_bt_product_id'            => $bt_product_id,
			'_bt_pack_id'               => $this->clean_text( $pack_id, 100 ),
			'_bt_game_id_snapshot'      => $this->clean_text( $game_id, 100 ),
			'_bt_cost_usd'              => $cost_usd,
			'_bt_original_cost_usd'     => $cost_usd,
			'_bt_expected_price'        => $cost_usd,
			'_bt_product_name'          => isset( $values['_bt_product_name'] ) && is_scalar( $values['_bt_product_name'] ) ? sanitize_text_field( (string) $values['_bt_product_name'] ) : '',
			'_bt_delivery'              => $delivery,
			'_bt_user_id_label'         => sanitize_text_field( $label ),
			'_bt_requires_userid'       => ( $is_mapped ? $mapping['requires_userid'] : $this->is_yes( isset( $values['_bt_requires_userid'] ) ? $values['_bt_requires_userid'] : '' ) ) ? 'yes' : 'no',
			'_bt_requires_zoneid'       => ( $is_mapped ? $mapping['requires_zoneid'] : $this->is_yes( isset( $values['_bt_requires_zoneid'] ) ? $values['_bt_requires_zoneid'] : '' ) ) ? 'yes' : 'no',
			'_bt_requires_charname'     => ( $is_mapped ? $mapping['requires_charname'] : $this->is_yes( isset( $values['_bt_requires_charname'] ) ? $values['_bt_requires_charname'] : '' ) ) ? 'yes' : 'no',
			'_bt_requires_player_email' => ( $is_mapped ? $mapping['requires_player_email'] : $this->is_yes( isset( $values['_bt_requires_player_email'] ) ? $values['_bt_requires_player_email'] : '' ) ) ? 'yes' : 'no',
			'_bt_status'                => 'not_submitted',
		);

		foreach ( $item_meta as $meta_key => $meta_value ) {
			$item->add_meta_data( $meta_key, $meta_value, true );
		}
		$order->update_meta_data( '_bt_has_items', 'yes' );
	}

	// ==================================================================
	// Customer display: delivered codes (My Account / thank-you / email)
	// ==================================================================

	/**
	 * Collect delivered codes for an order. Only items in final success/partial
	 * state with non-empty _bt_codes_json qualify.
	 *
	 * @return array[] Each: ['name','status','reference','codes' => string[]]
	 */
	private function get_order_code_groups( $order ) {
		if ( ! ( $order instanceof WC_Order ) ) {
			return array();
		}
		if ( in_array( (string) $order->get_status(), array( 'cancelled', 'failed', 'refunded', 'trash', 'pending', 'on-hold' ), true ) ) {
			return array();
		}
		if ( method_exists( $order, 'is_paid' ) && ! $order->is_paid() ) {
			return array();
		}

		$groups = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
				continue;
			}
			$status = (string) $item->get_meta( '_bt_status', true );
			if ( ! in_array( $status, array( 'success', 'partial' ), true ) ) {
				continue;
			}

			$raw = $item->get_meta( '_bt_codes_json', true );
			if ( empty( $raw ) ) {
				continue;
			}
			$decoded = $raw;
			if ( is_string( $decoded ) ) {
				$decoded = json_decode( $decoded, true );
			}
			if ( is_string( $decoded ) ) {
				$decoded = json_decode( $decoded, true );
			}
			if ( ! is_array( $decoded ) ) {
				continue;
			}

			$codes = array();
			foreach ( $decoded as $code ) {
				if ( is_string( $code ) || is_numeric( $code ) ) {
					$code = trim( (string) $code );
					if ( '' !== $code ) {
						$codes[] = $code;
					}
				} elseif ( is_array( $code ) && isset( $code['code'] ) && is_scalar( $code['code'] ) ) {
					$code = trim( (string) $code['code'] );
					if ( '' !== $code ) {
						$codes[] = $code;
					}
				}
			}
			if ( empty( $codes ) ) {
				continue;
			}

			$groups[] = array(
				'name'      => method_exists( $item, 'get_name' ) ? (string) $item->get_name() : '',
				'status'    => $status,
				'reference' => (string) $item->get_meta( '_bt_reference', true ),
				'codes'     => $codes,
			);
		}

		return $groups;
	}

	private function status_label( $status ) {
		return 'partial' === $status ? __( 'Partially delivered', 'breaktopup-api' ) : __( 'Delivered', 'breaktopup-api' );
	}

	private function render_code_groups_html( $groups, $inline_styles = false ) {
		if ( empty( $groups ) ) {
			return;
		}
		$sec_style  = $inline_styles ? ' style="margin:18px 0;padding:14px 16px;background:#f7f9fc;border:1px solid #d5dbe5;border-radius:6px;"' : '';
		$h3_style   = $inline_styles ? ' style="margin:0 0 10px;font-size:16px;color:#1d2327;"' : '';
		$item_style = $inline_styles ? ' style="margin:0 0 10px;"' : '';
		$meta_style = $inline_styles ? ' style="margin:0 0 6px;font-size:13px;color:#2c3338;"' : '';
		$ul_style   = $inline_styles ? ' style="margin:0;padding:0;list-style:none;"' : '';
		$li_style   = $inline_styles ? ' style="margin:4px 0;"' : '';
		$code_style = $inline_styles ? ' style="display:inline-block;padding:4px 8px;background:#fff;border:1px solid #c3c4c7;border-radius:3px;font-family:Consolas,Monaco,monospace;font-size:13px;word-break:break-all;"' : '';

		echo '<section class="breaktopup-codes" aria-label="' . esc_attr__( 'Delivered codes', 'breaktopup-api' ) . '"' . $sec_style . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<h3 class="breaktopup-codes-title"' . $h3_style . '>' . esc_html__( 'Delivered Codes', 'breaktopup-api' ) . '</h3>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		foreach ( $groups as $group ) {
			echo '<div class="breaktopup-codes-item"' . $item_style . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '<p class="breaktopup-codes-meta"' . $meta_style . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( '' !== $group['name'] ) {
				echo '<strong class="breaktopup-codes-item-name">' . esc_html( $group['name'] ) . '</strong> &mdash; ';
			}
			echo '<span class="breaktopup-codes-status">' . esc_html( $this->status_label( $group['status'] ) ) . '</span>';
			if ( '' !== $group['reference'] ) {
				echo ' <span class="breaktopup-codes-reference">(' . esc_html__( 'Reference:', 'breaktopup-api' ) . ' ' . esc_html( $group['reference'] ) . ')</span>';
			}
			echo '</p>';
			echo '<ul class="breaktopup-codes-list"' . $ul_style . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			foreach ( $group['codes'] as $code ) {
				echo '<li' . $li_style . '><code' . $code_style . '>' . esc_html( $code ) . '</code></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</ul>';
			echo '</div>';
		}
		echo '</section>';
	}

	/** My Account view order + order received (thank-you) page. */
	public function display_codes_order_details( $order ) {
		if ( ! $this->is_truthy( $this->setting( 'show_codes_to_customer', 'yes' ) ) ) {
			return;
		}
		$groups = $this->get_order_code_groups( $order );
		if ( empty( $groups ) ) {
			return;
		}
		$this->render_code_groups_html( $groups );
	}

	/** Customer order emails only; never admin emails. */
	public function display_codes_email( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		if ( $sent_to_admin ) {
			return;
		}
		if ( is_object( $email ) && isset( $email->id ) ) {
			$allowed_emails = array( 'customer_completed_order', 'customer_processing_order', 'customer_note' );
			if ( ! in_array( (string) $email->id, $allowed_emails, true ) ) {
				return;
			}
		}
		if ( ! $this->is_truthy( $this->setting( 'show_codes_in_email', 'yes' ) ) ) {
			return;
		}
		$groups = $this->get_order_code_groups( $order );
		if ( empty( $groups ) ) {
			return;
		}

		if ( $plain_text ) {
			$strip_ctrl = static function ( $str ) {
				return preg_replace( '/[\r\n\t]+/', ' ', wp_strip_all_tags( (string) $str ) );
			};
			echo "\n" . $strip_ctrl( __( 'Delivered Codes', 'breaktopup-api' ) ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text email, stripped above.
			foreach ( $groups as $group ) {
				$line = '';
				if ( '' !== $group['name'] ) {
					$line .= $strip_ctrl( $group['name'] ) . ' - ';
				}
				$line .= $strip_ctrl( $this->status_label( $group['status'] ) );
				if ( '' !== $group['reference'] ) {
					$line .= ' (' . $strip_ctrl( __( 'Reference:', 'breaktopup-api' ) ) . ' ' . $strip_ctrl( $group['reference'] ) . ')';
				}
				echo $line . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text email, stripped above.
				foreach ( $group['codes'] as $code ) {
					echo '  ' . $strip_ctrl( $code ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text email, stripped above.
				}
				echo "\n";
			}
			return;
		}

		$this->render_code_groups_html( $groups, true );
	}
}
