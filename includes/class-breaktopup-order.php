<?php
/**
 * BreakTopup Order — submission state machine, safe retries, polling, locks and
 * remote status application for WooCommerce order items.
 *
 * PHP 8.0+, WordPress 6.2+, WooCommerce 8.0+ (HPOS compatible via WC CRUD APIs).
 * Decisions are always made from BreakTopup order.status; HTTP 2xx / success is
 * never treated as delivery. orderid is persisted before any POST /order call.
 *
 * @package BreakTopup_API
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Breaktopup_Order {

	const LOCK_TTL             = 1800;
	const MAX_RETRY_ATTEMPTS   = 8;
	const MAX_RECOVER_ATTEMPTS = 3;
	const MAX_COOLDOWN_DEFERS  = 12;
	const MAX_POLL_AGE_SECONDS = 604800; // 7 days.
	const POLL_FAST_INTERVAL   = 15;
	const POLL_FAST_POLLS     = 20;
	const POLL_MEDIUM_POLLS   = 40;
	const POLL_MEDIUM_INTERVAL = 60;
	const POLL_SLOW_INTERVAL  = 120;
	const RECOVER_404_WAIT    = 180;
	const RECOVER_404_POLLS   = 2;
	const MAX_AUTO_REPRICE    = 2;

	/** @var Breaktopup_Order|null */
	private static $instance = null;

	/**
	 * Singleton.
	 *
	 * @return Breaktopup_Order
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function __construct() {
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_paid_order' ), 20, 2 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_paid_order' ), 20, 2 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'on_refunded_order' ), 10, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_refunded_order' ), 10, 2 );

		// Action Scheduler / WP-Cron handlers. Third arg defaults keep legacy 2-arg scheduling safe.
		add_action( 'breaktopup_submit_item', array( $this, 'handle_submit_action' ), 10, 3 );
		add_action( 'breaktopup_poll_order', array( $this, 'handle_poll_action' ), 10, 3 );
		add_action( 'breaktopup_apply_order_update', array( $this, 'handle_webhook_update' ), 10, 4 );
		add_action( 'breaktopup_retry_awaiting_balance', array( $this, 'retry_awaiting_balance_items' ) );
	}

	// ==================================================================
	// Small helpers
	// ==================================================================

	/**
	 * Typed setting reader from Breaktopup_Settings (falls back to get_option).
	 *
	 * @param string $key     Key without prefix.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	protected function setting( $key, $default = null ) {
		if ( class_exists( 'Breaktopup_Settings' ) && method_exists( 'Breaktopup_Settings', 'instance' ) ) {
			try {
				$settings = Breaktopup_Settings::instance();
				if ( $settings && method_exists( $settings, 'get' ) ) {
					return $settings->get( $key, $default );
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		return get_option( 'breaktopup_' . $key, $default );
	}

	/**
	 * API client.
	 *
	 * @return Breaktopup_API
	 */
	protected function api() {
		return Breaktopup_API::instance();
	}

	/**
	 * Product mapping helper.
	 *
	 * @return Breaktopup_Product
	 */
	protected function product() {
		return Breaktopup_Product::instance();
	}

	/**
	 * Redacted plugin logger.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @param array  $context Context (never codes, secrets or player PII).
	 */
	protected function log( $level, $message, $context = array() ) {
		if ( class_exists( 'Breaktopup_Logger' ) && method_exists( 'Breaktopup_Logger', 'log' ) ) {
			try {
				Breaktopup_Logger::log( $level, $message, is_array( $context ) ? $context : array() );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
	}

	/**
	 * Truthy value check (bool, 1/0, yes/no, true/false, on).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	protected function is_truthy( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( ! is_scalar( $value ) ) {
			return false;
		}
		if ( is_numeric( $value ) ) {
			return is_finite( (float) $value ) && ( (float) $value ) > 0;
		}
		$value = strtolower( trim( (string) $value ) );
		return in_array( $value, array( 'yes', '1', 'true', 'on' ), true );
	}

	/**
	 * Multibyte-safe string length.
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	protected function text_length( $value ) {
		if ( ! is_scalar( $value ) ) {
			return 0;
		}
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $value, 'UTF-8' ) : strlen( (string) $value );
	}

	/**
	 * Whether the value contains control, C1, bidi or invisible formatting characters (fail-closed).
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	protected function has_invisible_chars( $value ) {
		if ( ! is_scalar( $value ) ) {
			return true;
		}
		$matched = preg_match(
			'/[\x00-\x1F\x7F]|[\x{0080}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u',
			(string) $value
		);
		return false === $matched || 1 === $matched;
	}

	/**
	 * Trim, strip tags/invisible chars and cap a message for storage in item meta.
	 *
	 * @param mixed $message Message.
	 * @param int   $max     Max characters.
	 * @return string
	 */
	protected function sanitize_message( $message, $max = 500 ) {
		$max = (int) $max;
		if ( $max <= 0 || ! is_scalar( $message ) ) {
			return '';
		}
		$message = preg_replace(
			'/[\x00-\x1F\x7F]|[\x{0080}-\x{009F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u',
			'',
			(string) $message
		);
		$message = is_string( $message ) ? $message : '';
		$message = trim( sanitize_text_field( $message ) );
		if ( $this->text_length( $message ) > $max ) {
			$message = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, $max, 'UTF-8' ) : substr( $message, 0, $max );
		}
		return $message;
	}

	/**
	 * Sanitize an API or internal error code for safe meta/note storage.
	 *
	 * @param mixed $code Error code.
	 * @return string
	 */
	protected function sanitize_error_code( $code ) {
		if ( ! is_scalar( $code ) ) {
			return '';
		}
		$clean = preg_replace( '/[^A-Za-z0-9_.:-]/', '', trim( (string) $code ) );
		$clean = is_string( $clean ) ? $clean : '';
		return substr( $clean, 0, 64 );
	}

	/**
	 * Format a USD amount compactly.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	protected function money( $amount ) {
		$out = number_format( (float) $amount, 4, '.', '' );
		$out = rtrim( rtrim( $out, '0' ), '.' );
		return '' === $out ? '0' : $out;
	}

	/**
	 * Format a BDT selling price for notes/messages.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	protected function bdt( $amount ) {
		return 'BDT ' . number_format( (float) $amount, 2, '.', '' );
	}

	/**
	 * Add a BreakTopup-prefixed order note.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $note  Note text.
	 */
	protected function add_note( $order, $note ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'add_order_note' ) ) {
			return;
		}
		$order->add_order_note( 'BreakTopup: ' . $note );
	}

	/**
	 * Whether the WooCommerce order is in a paid/processable status and not fully refunded.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	protected function order_is_paid( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_status' ) ) {
			return false;
		}
		if ( ! in_array( (string) $order->get_status(), array( 'processing', 'completed' ), true ) ) {
			return false;
		}
		$date_paid = method_exists( $order, 'get_date_paid' ) ? $order->get_date_paid() : null;
		if ( empty( $date_paid ) ) {
			$gateway          = method_exists( $order, 'get_payment_method' ) ? (string) $order->get_payment_method() : '';
			$allowed_gateways = function_exists( 'apply_filters' )
				? (array) apply_filters( 'breaktopup_allow_unpaid_gateway', array(), $order )
				: array();
			if ( '' === $gateway || ! in_array( $gateway, $allowed_gateways, true ) ) {
				return false;
			}
		}
		$total          = method_exists( $order, 'get_total' ) ? (float) $order->get_total() : 0.0;
		$total_refunded = method_exists( $order, 'get_total_refunded' ) ? (float) $order->get_total_refunded() : 0.0;
		if ( $total > 0.0 && $total_refunded >= $total - 0.00001 ) {
			return false;
		}
		if ( $total <= 0.0 && $total_refunded > 0.0 ) {
			return false;
		}
		return true;
	}

	/**
	 * Whether an order item has been fully refunded.
	 *
	 * @param WC_Order      $order Order.
	 * @param WC_Order_Item $item  Item.
	 * @return bool
	 */
	protected function item_is_fully_refunded( $order, $item ) {
		if ( ! is_object( $order ) || ! is_object( $item ) ) {
			return false;
		}
		$item_id = (int) $item->get_id();
		$qty     = max( 1, (int) $item->get_quantity() );
		if ( method_exists( $order, 'get_qty_refunded_for_item' ) ) {
			$refunded_qty = abs( (int) $order->get_qty_refunded_for_item( $item_id ) );
			if ( $refunded_qty >= $qty ) {
				return true;
			}
		}
		if ( method_exists( $order, 'get_total_refunded_for_item' ) && method_exists( $item, 'get_total' ) ) {
			$line_total    = (float) $item->get_total();
			$refunded_amt  = (float) $order->get_total_refunded_for_item( $item_id );
			if ( $line_total > 0.0 && $refunded_amt >= $line_total - 0.00001 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fetch a specific order item safely.
	 *
	 * @param WC_Order $order   Order.
	 * @param int      $item_id Item ID.
	 * @return WC_Order_Item_Product|false
	 */
	protected function get_order_item( $order, $item_id ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_item' ) ) {
			return false;
		}
		$item = $order->get_item( absint( $item_id ) );
		if ( ! $item || ! is_object( $item ) ) {
			return false;
		}
		return $item;
	}

	/**
	 * Whether an order item belongs to BreakTopup (snapshot productId or live mapping).
	 *
	 * @param WC_Order_Item $item Item.
	 * @return bool
	 */
	protected function item_is_bt( $item ) {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
			return false;
		}
		if ( '' !== trim( (string) $item->get_meta( '_bt_product_id', true ) ) ) {
			return true;
		}
		if ( '' !== trim( (string) $item->get_meta( '_bt_orderid', true ) ) ) {
			return true;
		}
		try {
			$mapping = $this->product()->get_mapping( (int) $item->get_product_id(), (int) $item->get_variation_id() );
			return ! empty( $mapping['mapped'] );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Normalized item BreakTopup status.
	 *
	 * @param WC_Order_Item $item Item.
	 * @return string
	 */
	protected function item_status( $item ) {
		$status = is_object( $item ) && method_exists( $item, 'get_meta' ) ? trim( (string) $item->get_meta( '_bt_status', true ) ) : '';
		return '' === $status ? 'not_submitted' : $status;
	}

	/**
	 * Allowed statuses per process_item() context.
	 *
	 * @param string $context Context.
	 * @return string[]
	 */
	protected function allowed_statuses_for_context( $context ) {
		switch ( $context ) {
			case 'approve':
				return array( 'repriced_needs_review' );
			case 'recover':
				return array( 'unknown', 'queued' );
			case 'retry':
				return array( 'failed', 'awaiting_balance', 'not_submitted', '' );
			case 'submit':
				return array( 'failed', 'awaiting_balance', 'not_submitted', 'queued', '' );
			case 'auto':
			default:
				return array( 'not_submitted', 'queued', '' );
		}
	}

	/**
	 * Whether a status is final.
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	protected function is_final_status( $status ) {
		return in_array( (string) $status, array( 'success', 'partial', 'failed' ), true );
	}

	/**
	 * Whether a status is non-final remote processing state.
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	protected function is_remote_nonfinal_status( $status ) {
		return in_array( (string) $status, array( 'pending', 'processing', 'review' ), true );
	}

	/**
	 * Persist status + last error fields on an item.
	 *
	 * @param WC_Order_Item $item        Item.
	 * @param string        $status      Status.
	 * @param string        $code        Error code.
	 * @param string        $message     Error message.
	 * @param int           $http_status HTTP status.
	 */
	protected function set_item_error_state( $item, $status, $code, $message, $http_status = 0 ) {
		$item->update_meta_data( '_bt_status', (string) $status );
		$item->update_meta_data( '_bt_last_error_code', $this->sanitize_error_code( $code ) );
		$item->update_meta_data( '_bt_last_error_message', $this->sanitize_message( $message ) );
		$item->update_meta_data( '_bt_last_http_status', (int) $http_status );
		$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
		$item->save_meta_data();
	}

	/**
	 * Mark an item failed and add an order note.
	 *
	 * @param WC_Order      $order       Order.
	 * @param WC_Order_Item $item        Item.
	 * @param string        $code        Error code.
	 * @param string        $message     Message.
	 * @param int           $http_status HTTP status.
	 * @param string        $note        Optional note (defaults to message).
	 */
	protected function mark_item_failed( $order, $item, $code, $message, $http_status = 0, $note = '' ) {
		$this->set_item_error_state( $item, 'failed', $code, $message, $http_status );
		if ( '' === $note ) {
			$note = sprintf( 'BreakTopup item "%s" failed (%s): %s', $item->get_name(), $code, $this->sanitize_message( $message, 250 ) );
		}
		$this->add_note( $order, $note );
		$this->log(
			'warning',
			'BreakTopup item marked failed.',
			array(
				'order_id'    => $order->get_id(),
				'item_id'     => $item->get_id(),
				'orderid'     => (string) $item->get_meta( '_bt_orderid', true ),
				'error_code'  => (string) $code,
				'http_status' => (int) $http_status,
			)
		);
	}

	// ==================================================================
	// Atomic option-based locks (wp_options unique key)
	// ==================================================================

	/**
	 * Acquire a lock atomically. Returns the lock ownership token string ("{expiry}:{token}") or false on failure.
	 *
	 * @param string $name Full option name (breaktopup_lock_...).
	 * @param int    $ttl  Lock TTL seconds.
	 * @return string|false
	 */
	public function acquire_lock( $name, $ttl = 1800 ) {
		$name = is_string( $name ) ? trim( $name ) : '';
		if ( '' === $name ) {
			return false;
		}
		global $wpdb;
		if ( ! $wpdb || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return false;
		}

		$name   = substr( $name, 0, 191 );
		$ttl    = max( 1, (int) $ttl );
		$now    = time();
		$expiry = (string) ( $now + $ttl );
		try {
			$rand = bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			$rand = function_exists( 'wp_generate_password' )
				? md5( wp_generate_password( 32, true, true ) . microtime( true ) )
				: md5( uniqid( (string) mt_rand(), true ) );
		}
		$lock_token = $expiry . ':' . $rand;
		$prev       = $wpdb->suppress_errors( true );

		try {
			$inserted = $wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
					$name,
					$lock_token
				)
			);
			if ( (int) $inserted > 0 ) {
				$wpdb->suppress_errors( $prev );
				return $lock_token;
			}

			for ( $attempt = 0; $attempt < 2; $attempt++ ) {
				$current = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
						$name
					)
				);

				if ( null === $current ) {
					$inserted = $wpdb->query(
						$wpdb->prepare(
							"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
							$name,
							$lock_token
						)
					);
					if ( (int) $inserted > 0 ) {
						$wpdb->suppress_errors( $prev );
						return $lock_token;
					}
					continue;
				}

				$parts          = explode( ':', (string) $current, 2 );
				$current_expiry = (int) $parts[0];
				if ( $current_expiry > $now ) {
					$wpdb->suppress_errors( $prev );
					return false;
				}

				$updated = $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND option_value = %s",
						$lock_token,
						$name,
						(string) $current
					)
				);
				if ( (int) $updated > 0 ) {
					$wpdb->suppress_errors( $prev );
					return $lock_token;
				}
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}

		$wpdb->suppress_errors( $prev );
		return false;
	}

	/**
	 * Release a lock option conditionally using its ownership token.
	 *
	 * @param string      $name  Full option name.
	 * @param string|null $token Ownership token returned by acquire_lock().
	 * @return bool
	 */
	public function release_lock( $name, $token = null ) {
		$name = is_string( $name ) ? substr( trim( $name ), 0, 191 ) : '';
		if ( '' === $name ) {
			return false;
		}
		global $wpdb;
		if ( ! $wpdb || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return false;
		}
		$prev = $wpdb->suppress_errors( true );
		if ( is_string( $token ) && '' !== $token ) {
			$deleted = $wpdb->delete(
				$wpdb->options,
				array(
					'option_name'  => $name,
					'option_value' => $token,
				),
				array( '%s', '%s' )
			);
		} else {
			$deleted = $wpdb->delete( $wpdb->options, array( 'option_name' => $name ), array( '%s' ) );
		}
		$wpdb->suppress_errors( $prev );
		return (int) $deleted > 0;
	}

	/**
	 * Item lock option name.
	 *
	 * @param int $order_id Order ID.
	 * @param int $item_id  Item ID.
	 * @return string
	 */
	public function item_lock_name( $order_id, $item_id ) {
		return 'breaktopup_lock_item_' . absint( $order_id ) . '_' . absint( $item_id );
	}

	/**
	 * Apply a BreakTopup remote order object under the item lock.
	 *
	 * @param int    $order_id     WooCommerce order ID.
	 * @param int    $item_id      WooCommerce order item ID.
	 * @param array  $remote_order BreakTopup order object.
	 * @param string $source       submit|poll|webhook|manual.
	 * @return bool
	 */
	public function apply_remote_order_locked( $order_id, $item_id, $remote_order, $source = 'webhook' ) {
		$order_id = absint( $order_id );
		$item_id  = absint( $item_id );
		if ( ! $order_id || ! $item_id || ! is_array( $remote_order ) ) {
			return false;
		}
		$lock       = $this->item_lock_name( $order_id, $item_id );
		$lock_token = $this->acquire_lock( $lock, self::LOCK_TTL );
		if ( false === $lock_token ) {
			return false;
		}
		try {
			return $this->apply_remote_order( $order_id, $item_id, $remote_order, $source );
		} finally {
			$this->release_lock( $lock, $lock_token );
		}
	}

	/**
	 * Order ID lock option name.
	 *
	 * @param string $orderid Partner orderid.
	 * @return string
	 */
	protected function orderid_lock_name( $orderid ) {
		return 'breaktopup_lock_orderid_' . md5( (string) $orderid );
	}

	// ==================================================================
	// Action Scheduler / WP-Cron scheduling
	// ==================================================================

	/**
	 * Whether an identical pending action is scheduled.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 * @return bool
	 */
	protected function has_scheduled( $hook, $args = array() ) {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			try {
				if ( as_has_scheduled_action( $hook, $args, 'breaktopup' ) ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		} elseif ( function_exists( 'as_next_scheduled_action' ) ) {
			try {
				$next = as_next_scheduled_action( $hook, $args, 'breaktopup' );
				if ( false !== $next && null !== $next ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		if ( function_exists( 'wp_next_scheduled' ) ) {
			$next = wp_next_scheduled( $hook, $args );
			if ( $next ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Schedule an async/single action via Action Scheduler, falling back to WP-Cron.
	 *
	 * @param string   $hook            Hook.
	 * @param array    $args            Arguments.
	 * @param int|null $timestamp       Unix time (null/now => async immediate).
	 * @param bool     $check_duplicate Skip if identical pending action exists.
	 * @return bool True when scheduled (not when skipped as duplicate).
	 */
	public function schedule_async( $hook, $args = array(), $timestamp = null, $check_duplicate = true ) {
		$hook = is_string( $hook ) ? trim( $hook ) : '';
		if ( '' === $hook ) {
			return false;
		}
		$args      = is_array( $args ) ? array_values( $args ) : array( $args );
		$timestamp = null === $timestamp ? time() : (int) $timestamp;
		if ( $timestamp < time() ) {
			$timestamp = time();
		}

		if ( $check_duplicate && $this->has_scheduled( $hook, $args ) ) {
			return false;
		}

		$scheduled = false;

		if ( function_exists( 'as_enqueue_async_action' ) && $timestamp <= time() + 1 ) {
			try {
				$action_id = as_enqueue_async_action( $hook, $args, 'breaktopup', false );
				if ( ! empty( $action_id ) && ! is_wp_error( $action_id ) ) {
					$scheduled = true;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		if ( ! $scheduled && function_exists( 'as_schedule_single_action' ) ) {
			try {
				$action_id = as_schedule_single_action( $timestamp, $hook, $args, 'breaktopup', false );
				if ( ! empty( $action_id ) && ! is_wp_error( $action_id ) ) {
					$scheduled = true;
				}
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		if ( ! $scheduled && function_exists( 'wp_schedule_single_event' ) ) {
			if ( $check_duplicate && function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( $hook, $args ) ) {
				return false;
			}
			$scheduled = (bool) wp_schedule_single_event( $timestamp, $hook, $args );
		}

		if ( ! $scheduled ) {
			$this->log( 'warning', 'Could not schedule BreakTopup action.', array( 'hook' => $hook ) );
		}
		return $scheduled;
	}

	/**
	 * Remove all scheduled actions for a hook + exact args.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 */
	protected function unschedule_actions( $hook, $args = array() ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			try {
				as_unschedule_all_actions( $hook, $args, 'breaktopup' );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			try {
				wp_clear_scheduled_hook( $hook, $args );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
	}

	/**
	 * Whether any submit action is pending for this item (any context).
	 *
	 * @param int $order_id Order ID.
	 * @param int $item_id  Item ID.
	 * @return bool
	 */
	protected function has_pending_submit( $order_id, $item_id ) {
		foreach ( array( 'auto', 'retry', 'approve', 'submit', 'recover' ) as $context ) {
			if ( $this->has_scheduled( 'breaktopup_submit_item', array( (int) $order_id, (int) $item_id, $context ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Queue a submit action for an item.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $item_id  Item ID.
	 * @param string $context  auto|retry|approve|submit|recover.
	 * @param int    $delay    Delay seconds.
	 * @return string scheduled|exists|failed
	 */
	protected function schedule_submit( $order_id, $item_id, $context = 'auto', $delay = 0 ) {
		$context = in_array( $context, array( 'auto', 'retry', 'approve', 'submit', 'recover' ), true ) ? $context : 'auto';
		if ( $this->has_pending_submit( $order_id, $item_id ) ) {
			return 'exists';
		}
		$ok = $this->schedule_async(
			'breaktopup_submit_item',
			array( (int) $order_id, (int) $item_id, $context ),
			time() + max( 0, (int) $delay ),
			true
		);
		return $ok ? 'scheduled' : 'failed';
	}

	/**
	 * Schedule an internal resend retry (429/503-with-code). Called from the running action.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $item_id  Item ID.
	 * @param int    $delay    Delay seconds.
	 * @param string $context  Preserved submission context.
	 * @return bool
	 */
	protected function schedule_submit_retry( $order_id, $item_id, $delay, $context = 'auto' ) {
		$context = in_array( (string) $context, array( 'auto', 'retry', 'approve', 'submit', 'recover' ), true ) ? (string) $context : 'auto';
		return $this->schedule_async(
			'breaktopup_submit_item',
			array( (int) $order_id, (int) $item_id, $context ),
			time() + max( 5, (int) $delay ),
			false
		);
	}

	/**
	 * Unschedule any pending submit actions for an item.
	 *
	 * @param int $order_id Order ID.
	 * @param int $item_id  Item ID.
	 */
	protected function unschedule_submit_actions( $order_id, $item_id ) {
		foreach ( array( 'auto', 'retry', 'approve', 'submit', 'recover' ) as $context ) {
			$this->unschedule_actions( 'breaktopup_submit_item', array( (int) $order_id, (int) $item_id, $context ) );
		}
	}

	/**
	 * Schedule a status poll.
	 *
	 * @param int    $order_id        Order ID.
	 * @param int    $item_id         Item ID.
	 * @param string $orderid         Partner orderid.
	 * @param int    $delay           Delay seconds.
	 * @param bool   $check_duplicate Skip when pending.
	 * @return bool
	 */
	protected function schedule_poll( $order_id, $item_id, $orderid, $delay = 15, $check_duplicate = true ) {
		$orderid = trim( (string) $orderid );
		if ( '' === $orderid ) {
			return false;
		}
		return $this->schedule_async(
			'breaktopup_poll_order',
			array( (int) $order_id, (int) $item_id, $orderid ),
			time() + max( 1, (int) $delay ),
			$check_duplicate
		);
	}

	/**
	 * Ensure a poll is scheduled for non-final remote processing states.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $item_id  Item ID.
	 * @param string $orderid  Partner orderid.
	 * @return bool
	 */
	protected function ensure_poll( $order_id, $item_id, $orderid ) {
		$orderid = trim( (string) $orderid );
		if ( '' === $orderid ) {
			return false;
		}
		if ( $this->has_scheduled( 'breaktopup_poll_order', array( (int) $order_id, (int) $item_id, $orderid ) ) ) {
			return true;
		}
		return $this->schedule_poll( $order_id, $item_id, $orderid, 15, true );
	}

	/**
	 * Unschedule poll actions for one orderid.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $item_id  Item ID.
	 * @param string $orderid  Partner orderid.
	 */
	protected function unschedule_poll_actions( $order_id, $item_id, $orderid ) {
		$orderid = trim( (string) $orderid );
		if ( '' === $orderid ) {
			return;
		}
		$this->unschedule_actions( 'breaktopup_poll_order', array( (int) $order_id, (int) $item_id, $orderid ) );
	}

	// ==================================================================
	// WooCommerce lifecycle hooks
	// ==================================================================

	/**
	 * Auto-enqueue BreakTopup items once an order is paid (processing/completed).
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Order object (optional).
	 */
	public function on_paid_order( $order_id, $order = null ) {
		$order_id = absint( $order_id );
		$order    = ( is_object( $order ) && method_exists( $order, 'get_items' ) ) ? $order : wc_get_order( $order_id );
		if ( ! $order || ! $this->order_is_paid( $order ) ) {
			return;
		}
		$order_id = (int) $order->get_id();

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
				continue;
			}
			$mapping       = $this->product()->get_mapping( (int) $item->get_product_id(), (int) $item->get_variation_id() );
			$bt_product_id = trim( (string) $item->get_meta( '_bt_product_id', true ) );
			if ( '' === $bt_product_id && empty( $mapping['mapped'] ) ) {
				continue;
			}

			$status = trim( (string) $item->get_meta( '_bt_status', true ) );
			if ( '' === $status ) {
				$item->update_meta_data( '_bt_status', 'not_submitted' );
				$item->save_meta_data();
				$status = 'not_submitted';
			}

			if ( $this->item_is_fully_refunded( $order, $item ) ) {
				continue;
			}

			if ( ! in_array( $status, array( 'not_submitted', 'queued' ), true ) ) {
				continue;
			}
			$this->enqueue_item( $order_id, (int) $item_id );
		}
	}

	/**
	 * Public enqueue helper.
	 *
	 * With default context 'auto', only items in not_submitted/queued are enqueued.
	 * Manual flows should use the manual_* methods or pass context submit/retry/approve.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $item_id  Item ID.
	 * @param int    $delay    Delay seconds.
	 * @param string $context  auto|retry|approve|submit|recover.
	 * @return bool True if scheduled or already pending (for allowed status).
	 */
	public function enqueue_item( $order_id, $item_id, $delay = 0, $context = 'auto' ) {
		$order_id = absint( $order_id );
		$item_id  = absint( $item_id );
		if ( ! $order_id || ! $item_id ) {
			return false;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $this->order_is_paid( $order ) ) {
			return false;
		}
		$item = $this->get_order_item( $order, $item_id );
		if ( ! $item || ! $this->item_is_bt( $item ) ) {
			return false;
		}

		$status  = $this->item_status( $item );
		$context = in_array( (string) $context, array( 'auto', 'retry', 'approve', 'submit', 'recover' ), true ) ? (string) $context : 'auto';

		if ( 'auto' === $context ) {
			if ( ! in_array( $status, array( 'not_submitted', 'queued' ), true ) ) {
				return false;
			}
		} elseif ( in_array( $status, array( 'submitting', 'success', 'partial', 'pending', 'processing', 'review' ), true ) ) {
			return false;
		}

		$result = $this->schedule_submit( $order_id, $item_id, $context, max( 0, (int) $delay ) );
		return in_array( $result, array( 'scheduled', 'exists' ), true );
	}

	/**
	 * Admin note and unscheduling when a WooCommerce order is refunded/cancelled.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Order.
	 */
	public function on_refunded_order( $order_id, $order = null ) {
		$order_id = absint( $order_id );
		$order    = ( is_object( $order ) && method_exists( $order, 'get_items' ) ) ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$order_id = (int) $order->get_id();

		$has_remote_activity = false;
		$submitted_orderid   = '';
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
				continue;
			}
			if ( $this->item_is_bt( $item ) ) {
				$this->unschedule_submit_actions( $order_id, (int) $item_id );
			}
			$status  = trim( (string) $item->get_meta( '_bt_status', true ) );
			$orderid = trim( (string) $item->get_meta( '_bt_orderid', true ) );
			$active  = in_array(
				$status,
				array( 'submitting', 'unknown', 'pending', 'processing', 'review', 'success', 'partial' ),
				true
			);
			if ( ! $active && '' !== $orderid && ! in_array( $status, array( '', 'not_submitted', 'failed', 'awaiting_balance', 'repriced_needs_review', 'queued' ), true ) ) {
				$active = true;
			}
			if ( $active ) {
				$has_remote_activity = true;
				if ( '' === $submitted_orderid && '' !== $orderid ) {
					$submitted_orderid = $orderid;
				}
			}
		}

		if ( 'yes' === (string) $order->get_meta( '_bt_refund_note_added', true ) || ! $has_remote_activity ) {
			return;
		}

		$wc_status = (string) $order->get_status();
		$note      = sprintf(
			'WooCommerce order status is now %s after BreakTopup item(s) were submitted%s. BreakTopup has no cancel endpoint; check the BreakTopup dashboard and order status for this item.',
			$wc_status,
			'' !== $submitted_orderid ? ' (orderid ' . $submitted_orderid . ')' : ''
		);
		$this->add_note( $order, $note );
		$order->update_meta_data( '_bt_refund_note_added', 'yes' );
		$order->save_meta_data();
	}

	// ==================================================================
	// Order ID / remote meta helpers
	// ==================================================================

	/**
	 * Persistent random 8-hex-char per-site prefix for partnerOrderId uniqueness across stores.
	 *
	 * @return string
	 */
	protected function site_order_prefix() {
		$prefix = get_option( 'breaktopup_site_order_prefix', '' );
		$prefix = is_scalar( $prefix ) ? strtolower( trim( (string) $prefix ) ) : '';
		if ( 1 === preg_match( '/^[a-f0-9]{8}$/', $prefix ) ) {
			return $prefix;
		}
		try {
			$prefix = bin2hex( random_bytes( 4 ) );
		} catch ( \Throwable $e ) {
			$prefix = substr( md5( ( function_exists( 'home_url' ) ? home_url() : '' ) . microtime( true ) . uniqid( '', true ) ), 0, 8 );
		}
		if ( function_exists( 'add_option' ) ) {
			add_option( 'breaktopup_site_order_prefix', $prefix, '', 'no' );
			$stored = get_option( 'breaktopup_site_order_prefix', '' );
			$stored = is_scalar( $stored ) ? strtolower( trim( (string) $stored ) ) : '';
			if ( 1 === preg_match( '/^[a-f0-9]{8}$/', $stored ) ) {
				return $stored;
			}
		}
		update_option( 'breaktopup_site_order_prefix', $prefix, false );
		return $prefix;
	}

	/**
	 * Base partner orderid: BT-{site_token}-{order_id}-{item_id} sanitized to [A-Za-z0-9_-], max 64.
	 *
	 * @param int $order_id Order ID.
	 * @param int $item_id  Item ID.
	 * @return string
	 */
	protected function generate_orderid( $order_id, $item_id ) {
		$site_token = $this->site_order_prefix();
		$raw        = 'BT-' . $site_token . '-' . absint( $order_id ) . '-' . absint( $item_id );
		$clean      = preg_replace( '/[^A-Za-z0-9_-]/', '', $raw );
		$clean      = is_string( $clean ) ? $clean : '';
		if ( '' === $clean ) {
			$clean = 'BT-' . $site_token . '-' . absint( $order_id ) . '-' . absint( $item_id );
		}
		return substr( $clean, 0, 64 );
	}

	/**
	 * New orderid for a definitively failed/consumed prior orderid:
	 * keeps immutable base BT-{site_token}-{order_id}-{item_id} and appends -R{seq}-{rand4}.
	 *
	 * @param string             $orderid  Existing orderid.
	 * @param int                $order_id Order ID.
	 * @param int                $item_id  Item ID.
	 * @param WC_Order_Item|null $item     Order item (to track _bt_orderid_seq).
	 * @return string
	 */
	protected function rotate_orderid( $orderid, $order_id = 0, $item_id = 0, $item = null ) {
		$orderid = (string) $orderid;
		$base    = ( $order_id > 0 && $item_id > 0 )
			? $this->generate_orderid( $order_id, $item_id )
			: preg_replace( '/-R[0-9]+(?:-[a-f0-9]+)?$/i', '', $orderid );
		$base    = is_string( $base ) && '' !== $base ? $base : $orderid;

		$seq = ( $item && is_object( $item ) && method_exists( $item, 'get_meta' ) )
			? ( (int) $item->get_meta( '_bt_orderid_seq', true ) + 1 )
			: 1;
		if ( $item && is_object( $item ) && method_exists( $item, 'update_meta_data' ) ) {
			$item->update_meta_data( '_bt_orderid_seq', $seq );
		}

		try {
			$rand4 = bin2hex( random_bytes( 2 ) );
		} catch ( \Throwable $e ) {
			$rand4 = substr( md5( uniqid( (string) mt_rand(), true ) ), 0, 4 );
		}

		$suffix    = '-R' . $seq . '-' . $rand4;
		$max       = max( 1, 64 - strlen( $suffix ) );
		$candidate = substr( $base, 0, $max ) . $suffix;
		return substr( $candidate, 0, 64 );
	}

	/**
	 * Clear remote result tracking when a new orderid/purchase starts.
	 *
	 * @param WC_Order_Item $item Item.
	 */
	protected function clear_remote_meta( $item ) {
		$keys = array(
			'_bt_remote_id',
			'_bt_reference',
			'_bt_amount',
			'_bt_refunded_amount',
			'_bt_codes_json',
			'_bt_username',
			'_bt_remote_message',
			'_bt_updated_at_remote',
			'_bt_last_checked_at',
			'_bt_old_cost_usd',
			'_bt_new_cost_usd',
			'_bt_review_reason',
			'_bt_review_resolved',
		);
		foreach ( $keys as $key ) {
			$item->update_meta_data( $key, '' );
		}
	}

	/**
	 * Read a boolean item snapshot flag, falling back to the live mapping value when absent.
	 *
	 * @param WC_Order_Item $item     Item.
	 * @param string        $meta_key Meta key.
	 * @param bool          $fallback Fallback mapping flag.
	 * @return bool
	 */
	protected function flag_from_item( $item, $meta_key, $fallback ) {
		$raw = $item->get_meta( $meta_key, true );
		if ( '' === $raw || null === $raw ) {
			return (bool) $fallback;
		}
		return $this->is_truthy( $raw );
	}

	// ==================================================================
	// Balance guard + cost refresh
	// ==================================================================

	/**
	 * Cached (auto context, within TTL) or fresh wallet balance. Null when unavailable.
	 *
	 * @param string $context  Submission context.
	 * @param int    $order_id Order ID (log only).
	 * @param int    $item_id  Item ID (log only).
	 * @return float|null
	 */
	protected function get_balance_for_guard( $context, $order_id = 0, $item_id = 0 ) {
		$ttl = max( 0, (int) $this->setting( 'balance_cache_ttl', 60 ) );
		if ( 'auto' === $context ) {
			$cached = get_transient( 'breaktopup_balance_cache' );
			if (
				is_array( $cached )
				&& isset( $cached['balance'], $cached['ts'] )
				&& is_numeric( $cached['balance'] )
				&& is_numeric( $cached['ts'] )
				&& ( time() - (int) $cached['ts'] ) >= 0
				&& ( time() - (int) $cached['ts'] ) <= $ttl
			) {
				return (float) $cached['balance'];
			}
		}

		$result = $this->api()->get_balance();
		if ( ! empty( $result['ok'] ) && isset( $result['data'] ) && is_array( $result['data'] ) && isset( $result['data']['balance'] ) && is_numeric( $result['data']['balance'] ) ) {
			$balance  = (float) $result['data']['balance'];
			$currency = ( isset( $result['data']['currency'] ) && is_scalar( $result['data']['currency'] ) ) ? sanitize_text_field( (string) $result['data']['currency'] ) : 'USD';
			set_transient(
				'breaktopup_balance_cache',
				array(
					'balance'  => $balance,
					'currency' => $currency,
					'ts'       => time(),
				),
				max( 1, $ttl )
			);
			return $balance;
		}

		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;
		$this->log(
			'warning',
			'BreakTopup balance guard could not read balance; continuing to POST /order.',
			array(
				'order_id'    => (int) $order_id,
				'item_id'     => (int) $item_id,
				'http_status' => $status,
			)
		);
		return null;
	}

	/**
	 * Refresh per-one USD cost from GET /products (then GET /games/:game_id packs).
	 *
	 * @param string $bt_product_id Preferred productId.
	 * @param string $game_id       Game ID fallback.
	 * @param string $pack_id       Pack ID fallback.
	 * @return float 0.0 when unavailable.
	 */
	protected function refresh_cost_from_api( $bt_product_id, $game_id, $pack_id ) {
		$bt_product_id = trim( (string) $bt_product_id );
		$game_id       = trim( (string) $game_id );
		$pack_id       = trim( (string) $pack_id );
		$cost          = 0.0;

		if ( '' !== $bt_product_id ) {
			$result = $this->api()->get_products();
			if ( ! empty( $result['ok'] ) && isset( $result['data'] ) && is_array( $result['data'] ) && isset( $result['data']['products'] ) && is_array( $result['data']['products'] ) ) {
				foreach ( $result['data']['products'] as $product ) {
					if ( ! is_array( $product ) || ! isset( $product['productId'], $product['price'] ) ) {
						continue;
					}
					if ( is_scalar( $product['productId'] ) && 0 === strcasecmp( (string) $product['productId'], $bt_product_id ) && is_numeric( $product['price'] ) ) {
						$cost = round( max( 0.0, (float) $product['price'] ), 4 );
						break;
					}
				}
			}
		}

		if ( $cost <= 0 && '' !== $game_id ) {
			$result = $this->api()->get_game( $game_id );
			if ( ! empty( $result['ok'] ) && isset( $result['data'] ) && is_array( $result['data'] ) && isset( $result['data']['game'] ) && is_array( $result['data']['game'] ) && isset( $result['data']['game']['packs'] ) && is_array( $result['data']['game']['packs'] ) ) {
				foreach ( $result['data']['game']['packs'] as $pack ) {
					if ( ! is_array( $pack ) || ! isset( $pack['price'] ) || ! is_numeric( $pack['price'] ) ) {
						continue;
					}
					$match = false;
					if ( '' !== $bt_product_id && isset( $pack['productId'] ) && is_scalar( $pack['productId'] ) && 0 === strcasecmp( (string) $pack['productId'], $bt_product_id ) ) {
						$match = true;
					}
					if ( ! $match && '' !== $pack_id && isset( $pack['id'] ) && is_scalar( $pack['id'] ) && 0 === strcasecmp( (string) $pack['id'], $pack_id ) ) {
						$match = true;
					}
					if ( $match ) {
						$cost = round( max( 0.0, (float) $pack['price'] ), 4 );
						break;
					}
				}
			}
		}

		if ( $cost <= 0 ) {
			$this->log(
				'warning',
				'BreakTopup cost refresh did not find a price.',
				array(
					'product_id' => $bt_product_id,
					'game_id'    => $game_id,
					'pack_id'    => $pack_id,
				)
			);
		}
		return $cost;
	}

	/**
	 * Auto-complete a processing WooCommerce order when every line item is a BreakTopup item with status success and zero refunds.
	 *
	 * @param WC_Order $order Order.
	 */
	protected function maybe_auto_complete( $order ) {
		if ( ! $this->is_truthy( $this->setting( 'auto_complete_paid_orders', true ) ) ) {
			return;
		}
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_status' ) || 'processing' !== (string) $order->get_status() ) {
			return;
		}
		if ( method_exists( $order, 'get_total_refunded' ) && (float) $order->get_total_refunded() > 0.0 ) {
			return;
		}

		$items = $order->get_items();
		if ( empty( $items ) ) {
			return;
		}

		$has_bt = false;
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
				return;
			}
			if ( ! $this->item_is_bt( $item ) ) {
				return;
			}
			$has_bt = true;
			if ( 'success' !== trim( (string) $item->get_meta( '_bt_status', true ) ) ) {
				return;
			}
		}
		if ( ! $has_bt ) {
			return;
		}

		try {
			$order->update_status( 'completed', 'BreakTopup: all BreakTopup items delivered.' );
		} catch ( \Throwable $e ) {
			$this->log(
				'warning',
				'BreakTopup auto-complete failed.',
				array(
					'order_id' => $order->get_id(),
					'error'    => $e->getMessage(),
				)
			);
		}
	}

	// ==================================================================
	// Submission state machine
	// ==================================================================

	/**
	 * Scheduled action handler: breaktopup_submit_item.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $item_id  Item ID.
	 * @param string $context  Submission context.
	 * @return bool
	 */
	public function handle_submit_action( $order_id, $item_id, $context = 'auto' ) {
		return $this->process_item( $order_id, $item_id, $context );
	}

	/**
	 * Process one BreakTopup order item under item + orderid locks.
	 *
	 * Contexts:
	 *  - auto:    not_submitted/queued (scheduled retry safe resend with same orderid).
	 *  - retry:   failed (rotates orderid), awaiting_balance (rotates only if 402 consumed), not_submitted.
	 *  - submit:  not_submitted/failed/awaiting_balance/queued (manual Submit now).
	 *  - approve: repriced_needs_review only, reuses the same orderid.
	 *  - recover: unknown/queued after 404 wait, reuses the same orderid.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $item_id  Item ID.
	 * @param string $context  Context.
	 * @return bool
	 */
	public function process_item( $order_id, $item_id, $context = 'auto' ) {
		$order_id = absint( $order_id );
		$item_id  = absint( $item_id );
		$context  = in_array( (string) $context, array( 'auto', 'retry', 'approve', 'submit', 'recover' ), true ) ? (string) $context : 'auto';

		$order = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || ! $this->order_is_paid( $order ) ) {
			$this->log( 'warning', 'Skipped BreakTopup submission: order missing or not in a paid status.', array( 'order_id' => $order_id, 'item_id' => $item_id ) );
			return false;
		}
		$item = $this->get_order_item( $order, $item_id );
		if ( ! $item || ! $this->item_is_bt( $item ) ) {
			return false;
		}

		$item_lock       = $this->item_lock_name( $order_id, $item_id );
		$item_lock_token = $this->acquire_lock( $item_lock, self::LOCK_TTL );
		if ( false === $item_lock_token ) {
			$this->log( 'info', 'BreakTopup item lock busy; submission skipped.', array( 'order_id' => $order_id, 'item_id' => $item_id ) );
			return false;
		}

		$orderid_lock       = '';
		$orderid_lock_token = false;
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order || ! $this->order_is_paid( $order ) ) {
				return false;
			}
			$item = $this->get_order_item( $order, $item_id );
			if ( ! $item || $this->item_is_fully_refunded( $order, $item ) ) {
				return false;
			}

			$status = $this->item_status( $item );
			if ( ! in_array( $status, $this->allowed_statuses_for_context( $context ), true ) ) {
				$this->log( 'info', 'BreakTopup submission skipped: status not allowed for context.', array( 'order_id' => $order_id, 'item_id' => $item_id, 'status' => $status, 'context' => $context ) );
				return false;
			}

			if ( 'recover' === $context ) {
				$recover_count = (int) $item->get_meta( '_bt_recover_count', true );
				if ( $recover_count >= self::MAX_RECOVER_ATTEMPTS ) {
					$this->set_item_error_state(
						$item,
						'unknown_needs_review',
						'recover_exhausted',
						sprintf( 'Automatic recovery exhausted after %d attempts; manual verification required.', $recover_count ),
						0
					);
					$this->add_note(
						$order,
						sprintf(
							'BreakTopup item "%s" reached %d recovery attempts and was escalated to unknown_needs_review. Verify in BreakTopup dashboard before any manual action.',
							$item->get_name(),
							$recover_count
						)
					);
					return true;
				}
			}

			// 1) Resolve target orderid and acquire orderid lock BEFORE persisting rotated ID or clearing remote meta.
			$existing_orderid = trim( (string) $item->get_meta( '_bt_orderid', true ) );
			$is_new_id        = false;
			$rotate           = false;
			$target_orderid   = $existing_orderid;

			if ( '' === $existing_orderid ) {
				$target_orderid = $this->generate_orderid( $order_id, $item_id );
				$is_new_id      = true;
			} elseif ( in_array( $context, array( 'retry', 'submit' ), true ) ) {
				$last_code = trim( (string) $item->get_meta( '_bt_last_error_code', true ) );
				if ( 'failed' === $status || ( 'awaiting_balance' === $status && 'insufficient_balance' === $last_code ) ) {
					$target_orderid = $this->rotate_orderid( $existing_orderid, $order_id, $item_id, $item );
					if ( $target_orderid !== $existing_orderid ) {
						$rotate    = true;
						$is_new_id = true;
					}
				}
			}

			$orderid_lock       = $this->orderid_lock_name( $target_orderid );
			$orderid_lock_token = $this->acquire_lock( $orderid_lock, self::LOCK_TTL );
			if ( false === $orderid_lock_token ) {
				$this->log( 'info', 'BreakTopup orderid lock busy; submission skipped.', array( 'order_id' => $order_id, 'item_id' => $item_id, 'orderid' => $target_orderid ) );
				$orderid_lock = '';
				return false;
			}

			$orderid = $target_orderid;
			if ( $rotate || $is_new_id ) {
				$item->update_meta_data( '_bt_orderid', $orderid );
				$this->clear_remote_meta( $item );
				$item->save_meta_data();
			}

			// 2) Re-check state under both locks.
			$item            = $this->get_order_item( $order, $item_id );
			$recheck_status  = $item ? $this->item_status( $item ) : '';
			$recheck_orderid = $item ? trim( (string) $item->get_meta( '_bt_orderid', true ) ) : '';
			if (
				! $item
				|| $this->item_is_fully_refunded( $order, $item )
				|| ! in_array( $recheck_status, $this->allowed_statuses_for_context( $context ), true )
				|| $recheck_orderid !== $orderid
			) {
				$this->log( 'info', 'BreakTopup submission re-check failed under locks.', array( 'order_id' => $order_id, 'item_id' => $item_id, 'orderid' => $orderid ) );
				return false;
			}
			$status = $recheck_status;

			// 3) Resolve mapping snapshot + fallbacks.
			$mapping       = $this->product()->get_mapping( (int) $item->get_product_id(), (int) $item->get_variation_id() );
			$bt_product_id = trim( (string) $item->get_meta( '_bt_product_id', true ) );
			if ( '' === $bt_product_id && ! empty( $mapping['bt_product_id'] ) ) {
				$bt_product_id = trim( (string) $mapping['bt_product_id'] );
			}
			$game_id = trim( (string) $item->get_meta( '_bt_game_id_snapshot', true ) );
			if ( '' === $game_id && ! empty( $mapping['game_id'] ) ) {
				$game_id = trim( (string) $mapping['game_id'] );
			}
			$pack_id = trim( (string) $item->get_meta( '_bt_pack_id', true ) );
			if ( '' === $pack_id && ! empty( $mapping['pack_id'] ) ) {
				$pack_id = trim( (string) $mapping['pack_id'] );
			}
			$product_name = trim( (string) $item->get_meta( '_bt_product_name', true ) );
			if ( '' === $product_name ) {
				$product_name = trim( (string) $item->get_name() );
			}

			$item->update_meta_data( '_bt_product_id', $bt_product_id );
			$item->update_meta_data( '_bt_game_id_snapshot', $game_id );
			$item->update_meta_data( '_bt_pack_id', $pack_id );
			if ( '' !== $product_name ) {
				$item->update_meta_data( '_bt_product_name', $product_name );
			}

			// 4) Validate references, quantity and required player fields.
			if ( '' === $bt_product_id && ( '' === $game_id || '' === $pack_id ) ) {
				$this->mark_item_failed( $order, $item, 'validation_failed', 'BreakTopup mapping is incomplete: productId or game + packId is required.', 0 );
				return true;
			}

			$raw_quantity = $item->get_quantity();
			$quantity     = (int) $raw_quantity;
			if ( $quantity < 1 || abs( (float) $raw_quantity - (float) $quantity ) > 0.00001 ) {
				$this->mark_item_failed( $order, $item, 'validation_failed', 'Quantity must be a whole number of at least 1.', 0 );
				return true;
			}
			$max_meta = $item->get_meta( '_bt_max_quantity', true );
			if ( '' !== $max_meta && null !== $max_meta && (int) $max_meta > 0 ) {
				$max_qty = (int) $max_meta;
			} elseif ( ! empty( $mapping['max_quantity'] ) ) {
				$max_qty = (int) $mapping['max_quantity'];
			} else {
				$max_qty = 1;
			}
			$max_qty = max( 1, $max_qty );
			if ( $quantity > $max_qty ) {
				$this->mark_item_failed(
					$order,
					$item,
					'validation_failed',
					sprintf( 'Quantity %d exceeds the BreakTopup maxQuantity of %d for this pack.', $quantity, $max_qty ),
					0
				);
				return true;
			}

			$req_userid       = $this->flag_from_item( $item, '_bt_requires_userid', ! empty( $mapping['requires_userid'] ) );
			$req_zoneid       = $this->flag_from_item( $item, '_bt_requires_zoneid', ! empty( $mapping['requires_zoneid'] ) );
			$req_charname     = $this->flag_from_item( $item, '_bt_requires_charname', ! empty( $mapping['requires_charname'] ) );
			$req_player_email = $this->flag_from_item( $item, '_bt_requires_player_email', ! empty( $mapping['requires_player_email'] ) );

			$userid       = trim( (string) $item->get_meta( '_bt_userid', true ) );
			$zoneid       = trim( (string) $item->get_meta( '_bt_zoneid', true ) );
			$charname     = trim( (string) $item->get_meta( '_bt_charname', true ) );
			$player_email = trim( (string) $item->get_meta( '_bt_player_email', true ) );

			if ( $req_userid ) {
				if ( '' === $userid ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Player ID is required for this product.', 0 );
					return true;
				}
				if ( $this->text_length( $userid ) > 60 ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Player ID must be 60 characters or fewer.', 0 );
					return true;
				}
				if ( false !== strpos( $userid, '|' ) ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Player ID cannot contain the | character.', 0 );
					return true;
				}
				if ( $this->has_invisible_chars( $userid ) ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Player ID contains invisible characters.', 0 );
					return true;
				}
			}
			if ( $req_zoneid ) {
				if ( '' === $zoneid ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Zone ID / Server is required for this product.', 0 );
					return true;
				}
				if ( $this->has_invisible_chars( $zoneid ) ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Zone ID / Server contains invisible characters.', 0 );
					return true;
				}
				if ( ! empty( $mapping['servers'] ) && is_array( $mapping['servers'] ) ) {
					$allowed_servers = array();
					foreach ( $mapping['servers'] as $srv ) {
						if ( is_array( $srv ) && isset( $srv['value'] ) && is_scalar( $srv['value'] ) ) {
							$allowed_servers[] = (string) $srv['value'];
						}
					}
					if ( ! empty( $allowed_servers ) && ! in_array( $zoneid, $allowed_servers, true ) ) {
						$this->mark_item_failed( $order, $item, 'validation_failed', 'Zone ID / Server is not one of the allowed server values for this game.', 0 );
						return true;
					}
				}
			}
			if ( $req_charname ) {
				if ( '' === $charname ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Character name is required for this product.', 0 );
					return true;
				}
				if ( $this->text_length( $charname ) > 60 ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Character name must be 60 characters or fewer.', 0 );
					return true;
				}
				if ( $this->has_invisible_chars( $charname ) ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Character name contains invisible characters.', 0 );
					return true;
				}
			}
			if ( $req_player_email ) {
				if ( '' === $player_email ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Player email is required for this product.', 0 );
					return true;
				}
				if ( $this->has_invisible_chars( $player_email ) ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Player email contains invisible characters.', 0 );
					return true;
				}
				if ( ! is_email( $player_email ) ) {
					$this->mark_item_failed( $order, $item, 'validation_failed', 'Player email is not a valid email address.', 0 );
					return true;
				}
			}

			// 5) Resolve per-one USD cost; expectedPrice is ALWAYS USD cost for one.
			$raw_cost = $item->get_meta( '_bt_cost_usd', true );
			$cost     = ( is_numeric( $raw_cost ) && is_finite( (float) $raw_cost ) ) ? round( max( 0.0, (float) $raw_cost ), 4 ) : 0.0;
			if ( $cost <= 0 && ! empty( $mapping['cost_usd'] ) && is_numeric( $mapping['cost_usd'] ) && is_finite( (float) $mapping['cost_usd'] ) ) {
				$cost = round( max( 0.0, (float) $mapping['cost_usd'] ), 4 );
			}
			if ( $cost <= 0 ) {
				$cost = $this->refresh_cost_from_api( $bt_product_id, $game_id, $pack_id );
			}
			if ( ! is_finite( $cost ) || $cost <= 0 ) {
				$this->mark_item_failed(
					$order,
					$item,
					'cost_unavailable',
					'BreakTopup cost (USD) is missing and could not be refreshed. Sync prices or set the product cost, then retry.',
					0
				);
				return true;
			}
			$expected_price = round( $cost, 4 );
			if ( '' === trim( (string) $item->get_meta( '_bt_original_cost_usd', true ) ) ) {
				$item->update_meta_data( '_bt_original_cost_usd', $expected_price );
			}

			// 6) Soft wallet balance guard BEFORE recording attempt/submitted_at. Guard never consumes orderid; POST 402 remains source of truth.
			if ( $this->is_truthy( $this->setting( 'enable_balance_guard', true ) ) ) {
				$balance = $this->get_balance_for_guard( $context, $order_id, $item_id );
				if ( null !== $balance ) {
					$need = $expected_price * $quantity;
					if ( $balance + 0.00001 < $need ) {
						$item->update_meta_data( '_bt_cost_usd', $cost );
						$item->update_meta_data( '_bt_expected_price', $expected_price );
						$item->save_meta_data();

						$msg = sprintf(
							'BreakTopup wallet balance $%s is below item cost $%s; top up then click Retry/Submit.',
							$this->money( $balance ),
							$this->money( $need )
						);
						$this->set_item_error_state( $item, 'awaiting_balance', 'insufficient_balance_guard', $msg, 0 );
						$this->add_note(
							$order,
							sprintf(
								'BreakTopup item "%s" was not submitted: wallet balance $%s is below the item cost $%s. Top up, then click Retry/Submit (same orderid is kept).',
								$item->get_name(),
								$this->money( $balance ),
								$this->money( $need )
							)
						);
						$this->log(
							'info',
							'BreakTopup submission paused: wallet balance below item cost.',
							array(
								'order_id' => $order_id,
								'item_id'  => $item_id,
								'orderid'  => $orderid,
								'balance'  => $balance,
								'required' => $need,
							)
						);
						return true;
					}
				}
			}

			// Respect global HTTP 429 cooldown for orders before mutating POST /order.
			if ( class_exists( 'Breaktopup_API' ) && method_exists( 'Breaktopup_API', 'get_rate_limit_cooldown_remaining' ) ) {
				$cooldown = Breaktopup_API::get_rate_limit_cooldown_remaining( 'orders' );
				if ( $cooldown > 0 ) {
					$defers = (int) $item->get_meta( '_bt_cooldown_defers', true ) + 1;
					$item->update_meta_data( '_bt_cooldown_defers', $defers );
					if ( $defers > self::MAX_COOLDOWN_DEFERS ) {
						if ( 'recover' === $context ) {
							$this->set_item_error_state( $item, 'unknown_needs_review', 'rate_limit_exhausted', 'Exceeded maximum 429 cooldown deferrals during recovery; manual verification required.', 429 );
						} else {
							$this->mark_item_failed( $order, $item, 'rate_limit_exhausted', 'Exceeded maximum 429 cooldown deferrals; click Retry to try again.', 429 );
						}
						return true;
					}
					$delay       = max( 5, $cooldown );
					$next_status = ( 'recover' === $context ) ? 'unknown' : 'queued';
					$this->set_item_error_state( $item, $next_status, 'rate_limited_cooldown', sprintf( 'BreakTopup orders rate-limit cooldown active; retrying in %ds (%d/%d).', $delay, $defers, self::MAX_COOLDOWN_DEFERS ), 429 );
					$this->schedule_submit_retry( $order_id, $item_id, $delay, $context );
					return true;
				}
			}

			// 7) Save submitting + attempt state BEFORE any remote mutation call.
			$attempts = (int) $item->get_meta( '_bt_attempt_count', true ) + 1;
			$item->update_meta_data( '_bt_cooldown_defers', 0 );
			if ( 'recover' === $context ) {
				$item->update_meta_data( '_bt_recover_count', (int) $item->get_meta( '_bt_recover_count', true ) + 1 );
			}
			$item->update_meta_data( '_bt_cost_usd', $cost );
			$item->update_meta_data( '_bt_expected_price', $expected_price );
			$item->update_meta_data( '_bt_status', 'submitting' );
			$item->update_meta_data( '_bt_attempt_count', $attempts );
			$item->update_meta_data( '_bt_last_http_status', 0 );
			$item->update_meta_data( '_bt_last_error_code', '' );
			$item->update_meta_data( '_bt_last_error_message', '' );
			$item->update_meta_data( '_bt_review_reason', '' );
			$item->update_meta_data( '_bt_submitted_at', time() );
			$item->update_meta_data( '_bt_404_count', 0 );
			$item->update_meta_data( '_bt_first_404_at', 0 );
			$item->update_meta_data( '_bt_poll_count', 0 );
			$item->update_meta_data( '_bt_last_checked_at', '' );
			$item->save_meta_data();

			// 8) Build payload (no player PII in logs).
			$payload = array( 'orderid' => $orderid );
			if ( '' !== $bt_product_id ) {
				$payload['productId'] = $bt_product_id;
			} else {
				$payload['game']   = $game_id;
				$payload['packId'] = $pack_id;
			}
			$payload['quantity'] = $quantity;
			if ( $req_userid && '' !== $userid ) {
				$payload['userid'] = $userid;
			}
			if ( $req_zoneid && '' !== $zoneid ) {
				$payload['zoneid'] = $zoneid;
			}
			if ( $req_charname && '' !== $charname ) {
				$payload['charname'] = $charname;
			}
			if ( $req_player_email && '' !== $player_email ) {
				$payload['playerEmail'] = $player_email;
			}
			$payload['expectedPrice'] = $expected_price;

			$this->log(
				'info',
				'Submitting BreakTopup order.',
				array(
					'order_id'       => $order_id,
					'item_id'        => $item_id,
					'orderid'        => $orderid,
					'product_id'     => $bt_product_id,
					'quantity'       => $quantity,
					'expected_price' => $expected_price,
					'attempt'        => $attempts,
					'context'        => $context,
				)
			);

			// 9) POST /order (>=190s timeout inside API client) and handle result by HTTP status/code/order.status.
			$result = $this->api()->create_order( $payload );
			if ( ! is_array( $result ) ) {
				$result = array(
					'ok'          => false,
					'status'      => 0,
					'data'        => null,
					'code'        => null,
					'message'     => 'BreakTopup API returned an invalid result.',
					'retry_after' => null,
					'headers'     => array(),
					'raw'         => '',
				);
			}
			return $this->handle_create_order_result( $order, $item, $orderid, $expected_price, $payload, $result, $context );
		} catch ( \Throwable $e ) {
			$this->log(
				'error',
				'BreakTopup submission exception.',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
					'error'    => $e->getMessage(),
				)
			);
			try {
				if ( isset( $item ) && is_object( $item ) && method_exists( $item, 'get_meta' ) && 'submitting' === $this->item_status( $item ) ) {
					$this->set_item_error_state( $item, 'unknown', 'internal_error', 'Submission interrupted; checking BreakTopup order status.', 0 );
					if ( isset( $order ) && is_object( $order ) && method_exists( $order, 'get_id' ) ) {
						$oid = trim( (string) $item->get_meta( '_bt_orderid', true ) );
						if ( '' !== $oid ) {
							$this->schedule_poll( $order->get_id(), $item->get_id(), $oid, 10, false );
						}
					}
				}
			} catch ( \Throwable $e2 ) {
				unset( $e2 );
			}
			return false;
		} finally {
			if ( '' !== $orderid_lock && false !== $orderid_lock_token ) {
				$this->release_lock( $orderid_lock, $orderid_lock_token );
			}
			$this->release_lock( $item_lock, $item_lock_token );
		}
	}

	/**
	 * Interpret POST /order result by HTTP status, error code and order.status only.
	 *
	 * @param WC_Order      $order          Order.
	 * @param WC_Order_Item $item           Item.
	 * @param string        $orderid        Partner orderid.
	 * @param float         $expected_price Per-one USD expectedPrice.
	 * @param array         $payload        Payload (kept for context; not logged).
	 * @param array         $result         Normalized API result.
	 * @param string        $context        Submission context.
	 * @return bool
	 */
	protected function handle_create_order_result( $order, $item, $orderid, $expected_price, $payload, $result, $context ) {
		unset( $payload );
		$order_id = (int) $order->get_id();
		$item_id  = (int) $item->get_id();
		$status   = isset( $result['status'] ) ? (int) $result['status'] : 0;
		$ok       = ! empty( $result['ok'] );
		$code     = ( isset( $result['code'] ) && is_scalar( $result['code'] ) ) ? $this->sanitize_error_code( (string) $result['code'] ) : '';
		$message  = ( isset( $result['message'] ) && is_scalar( $result['message'] ) ) ? trim( (string) $result['message'] ) : '';
		$remote   = ( isset( $result['data'] ) && is_array( $result['data'] ) && isset( $result['data']['order'] ) && is_array( $result['data']['order'] ) )
			? $result['data']['order']
			: null;

		// a/b) 200 duplicate:true and 201/200 order object: order.status decides (not success flag).
		if ( $ok && null !== $remote ) {
			$this->apply_remote_order( $order_id, $item_id, $remote, 'submit' );
			return true;
		}

		// Per BreakTopup safe-retry rules: if a retry ('recover') returns ANY error,
		// the earlier attempt may still have succeeded. Always verify via GET /order/:orderid
		// rather than marking failed (which would rotate orderid) or blindly re-POSTing.
		if ( 'recover' === $context ) {
			$err_code = '' !== $code ? $code : ( $status > 0 ? 'http_' . $status : 'recover_error' );
			$err_msg  = '' !== $message ? $message : 'Retry returned an error; verifying order status via GET before any further action.';
			$delay    = max( 15, $this->retry_delay_from_result( $result, 30, 5 ) );
			$this->set_item_error_state( $item, 'unknown', $err_code, $err_msg, $status );
			$this->add_note(
				$order,
				sprintf(
					'BreakTopup recover retry for item "%s" (orderid %s) returned HTTP %d (%s). Keeping status unknown and polling GET /order/%s rather than risking a duplicate charge.',
					$item->get_name(),
					$orderid,
					$status,
					$err_code,
					$orderid
				)
			);
			$this->schedule_poll( $order_id, $item_id, $orderid, $delay, false );
			return true;
		}

		// c) 402 insufficient balance — orderid consumed; admin must top up and retry with a new orderid.
		if ( Breaktopup_API::is_orderid_consumed_402( $result ) ) {
			$msg  = 'Insufficient BreakTopup balance. Top up, then Retry to use a new orderid.';
			$note = sprintf( 'BreakTopup item "%s" failed: insufficient balance (orderid %s is closed). Top up the wallet, then click Retry (a new orderid will be used).', $item->get_name(), $orderid );
			$this->mark_item_failed( $order, $item, 'insufficient_balance', $msg, $status ? $status : 402, $note );
			return true;
		}

		// d) 409 price_changed — nothing charged, same orderid remains usable.
		if ( 409 === $status && 'price_changed' === $code ) {
			$this->handle_price_changed( $order, $item, $orderid, $expected_price, $message );
			return true;
		}

		// e) 409 duplicate_order — poll same orderid via GET; never blindly resend.
		if ( 409 === $status && 'duplicate_order' === $code ) {
			$msg = '' !== $message ? $message : 'The same orderid arrived twice at the same moment; checking order status.';
			$this->set_item_error_state( $item, 'unknown', 'duplicate_order', $msg, 409 );
			$this->add_note(
				$order,
				sprintf( 'BreakTopup reported duplicate_order for item "%s" (orderid %s); checking status via GET instead of resubmitting.', $item->get_name(), $orderid )
			);
			$this->schedule_poll( $order_id, $item_id, $orderid, 5, false );
			$this->log(
				'warning',
				'BreakTopup duplicate_order; polling order status.',
				array(
					'order_id'    => $order_id,
					'item_id'     => $item_id,
					'orderid'     => $orderid,
					'http_status' => 409,
				)
			);
			return true;
		}

		// f) 409 stock/availability errors — mark failed, update availability meta.
		if ( 409 === $status && in_array( $code, array( 'out_of_stock', 'delisted', 'not_available', 'unpriced' ), true ) ) {
			$msg = '' !== $message ? $message : 'BreakTopup refused the order: ' . $code . '.';
			$this->update_availability_for_stock_error( $item, $code );
			$this->mark_item_failed(
				$order,
				$item,
				$code,
				$msg,
				409,
				sprintf( 'BreakTopup item "%s" failed (%s): %s', $item->get_name(), $code, $this->sanitize_message( $msg, 250 ) )
			);
			return true;
		}

		// h) 429 or 503-with-code — nothing charged, same orderid safe to resend after Retry-After/backoff.
		if ( 429 === $status || ( 503 === $status && '' !== $code ) ) {
			$attempts = (int) $item->get_meta( '_bt_attempt_count', true );
			if ( $attempts >= self::MAX_RETRY_ATTEMPTS ) {
				$msg = sprintf(
					'BreakTopup is still unavailable after %d attempts%s. Click Retry to try again.',
					$attempts,
					'' !== $code ? ' (' . $code . ')' : ''
				);
				$this->mark_item_failed( $order, $item, 'retry_exhausted', $msg, $status );
				return true;
			}
			$delay    = $this->retry_delay_from_result( $result, 60 );
			$err_code = '' !== $code ? $code : ( 429 === $status ? 'rate_limited' : 'service_unavailable' );
			$err_msg  = '' !== $message ? $message : 'BreakTopup is temporarily unavailable; retry scheduled.';
			$this->set_item_error_state( $item, 'queued', $err_code, $err_msg, $status );
			$this->add_note(
				$order,
				sprintf(
					'BreakTopup item "%s" queued for retry in %ds (%s, attempt %d/%d, same orderid %s).',
					$item->get_name(),
					$delay,
					$err_code,
					$attempts,
					self::MAX_RETRY_ATTEMPTS,
					$orderid
				)
			);
			$this->schedule_submit_retry( $order_id, $item_id, $delay, $context );
			$this->log(
				'warning',
				'BreakTopup submission temporarily refused; queued for retry with same orderid.',
				array(
					'order_id'    => $order_id,
					'item_id'     => $item_id,
					'orderid'     => $orderid,
					'http_status' => $status,
					'error_code'  => $err_code,
					'retry_in'    => $delay,
					'attempt'     => $attempts,
				)
			);
			return true;
		}

		// g) Remaining 4xx responses with/without code: definitive failed, nothing charged, no automatic spend loop.
		if ( $status >= 400 && $status < 500 ) {
			$err_code = '' !== $code ? $code : 'http_' . $status;
			$err_msg  = '' !== $message ? $message : 'BreakTopup rejected the order.';
			$note     = sprintf(
				'BreakTopup item "%s" failed (%s, HTTP %d): %s',
				$item->get_name(),
				$err_code,
				$status,
				$this->sanitize_message( $err_msg, 250 )
			);
			if ( 403 === $status && 'blocked' === $code ) {
				$note .= ' Account blocked while ordering; check the BreakTopup account status.';
			}
			$this->mark_item_failed( $order, $item, $err_code, $err_msg, $status, $note );
			return true;
		}

		// i) Unknown outcome (transport error, 500/502/504, malformed 2xx, 503 without code): poll GET, never blind POST.
		if ( 0 === $status || $status >= 500 || ( ! $ok && $status >= 200 && $status < 300 ) ) {
			$err_code = '' !== $code ? $code : ( $status > 0 ? 'http_' . $status : 'no_response' );
			$err_msg  = '' !== $message ? $message : 'No valid response from BreakTopup; outcome unknown.';
			$this->set_item_error_state( $item, 'unknown', $err_code, $err_msg, $status );
			$this->add_note(
				$order,
				sprintf(
					'BreakTopup outcome unknown for item "%s" (orderid %s, HTTP %d): %s Checking order status via GET; not resubmitting automatically.',
					$item->get_name(),
					$orderid,
					$status,
					$this->sanitize_message( $err_msg, 200 )
				)
			);
			$this->schedule_poll( $order_id, $item_id, $orderid, 10, false );
			$this->log(
				'warning',
				'BreakTopup outcome unknown; polling order status.',
				array(
					'order_id'    => $order_id,
					'item_id'     => $item_id,
					'orderid'     => $orderid,
					'http_status' => $status,
					'error_code'  => $err_code,
				)
			);
			return true;
		}

		// j) 2xx without an order object — poll to resolve safely.
		if ( $ok && null === $remote ) {
			$msg = sprintf( 'BreakTopup returned HTTP %d without an order object.', $status );
			$this->set_item_error_state( $item, 'unknown', 'unexpected_response', $msg, $status );
			$this->add_note(
				$order,
				sprintf( 'BreakTopup returned an unexpected response for item "%s" (orderid %s). Checking status; not resubmitting.', $item->get_name(), $orderid )
			);
			$this->schedule_poll( $order_id, $item_id, $orderid, 10, false );
			$this->log(
				'warning',
				'BreakTopup 2xx response without order object; polling.',
				array(
					'order_id'    => $order_id,
					'item_id'     => $item_id,
					'orderid'     => $orderid,
					'http_status' => $status,
				)
			);
			return true;
		}

		// Final fallback: unknown/unsupported response — do not auto-resubmit.
		$err_code = '' !== $code ? $code : ( $status > 0 ? 'http_' . $status : 'request_failed' );
		$err_msg  = '' !== $message ? $message : 'BreakTopup order request failed.';
		$this->mark_item_failed( $order, $item, $err_code, $err_msg, $status );
		return true;
	}

	/**
	 * Compute retry delay from Retry-After or fallback (seconds).
	 *
	 * @param array $result  Normalized result.
	 * @param int   $default Default delay.
	 * @param int   $min     Minimum delay.
	 * @return int
	 */
	protected function retry_delay_from_result( $result, $default = 60, $min = 5 ) {
		$retry_after = ( isset( $result['retry_after'] ) && null !== $result['retry_after'] ) ? (int) $result['retry_after'] : 0;
		if ( $retry_after > 0 ) {
			return max( (int) $min, min( $retry_after, 86400 ) );
		}
		return max( (int) $min, (int) $default );
	}

	/**
	 * Update mapped product/variation availability for out_of_stock/delisted errors.
	 *
	 * @param WC_Order_Item $item Item.
	 * @param string        $code Error code.
	 */
	protected function update_availability_for_stock_error( $item, $code ) {
		if ( ! in_array( $code, array( 'out_of_stock', 'delisted' ), true ) ) {
			return;
		}
		$variation_id = (int) $item->get_variation_id();
		$product_id   = (int) $item->get_product_id();
		$target       = $variation_id > 0 ? $variation_id : $product_id;
		if ( $target <= 0 ) {
			return;
		}
		$post_type = function_exists( 'get_post_type' ) ? get_post_type( $target ) : '';
		if ( ! in_array( $post_type, array( 'product', 'product_variation' ), true ) ) {
			return;
		}
		$item_bt_pid = trim( (string) $item->get_meta( '_bt_product_id', true ) );
		$post_bt_pid = trim( (string) get_post_meta( $target, '_bt_product_id', true ) );
		if ( '' === $item_bt_pid || '' === $post_bt_pid || 0 !== strcmp( $item_bt_pid, $post_bt_pid ) ) {
			return;
		}
		$availability = 'out_of_stock' === $code ? 'out_of_stock' : 'delisted';
		update_post_meta( $target, '_bt_availability', $availability );

		$stock_set = false;
		if ( function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $target );
			if ( $product ) {
				try {
					$product->set_stock_status( 'outofstock' );
					$product->save();
					$stock_set = true;
				} catch ( \Throwable $e ) {
					unset( $e );
				}
			}
		}
		if ( $stock_set ) {
			update_post_meta( $target, '_bt_auto_stock', 'yes' );
		}
		$this->log(
			'info',
			'BreakTopup availability updated after order refusal.',
			array(
				'post_id'      => $target,
				'availability' => $availability,
				'error_code'   => $code,
			)
		);
	}

	/**
	 * Handle 409 price_changed: fetch new USD cost, update product BDT price,
	 * and auto-approve/requeue when zero-review auto-reprice is enabled (within optional cap).
	 *
	 * @param WC_Order      $order          Order.
	 * @param WC_Order_Item $item           Item.
	 * @param string        $orderid        Partner orderid (unused; remains valid).
	 * @param float         $expected_price Price sent in expectedPrice.
	 * @param string        $api_message    API message (for log only).
	 */
	protected function handle_price_changed( $order, $item, $orderid, $expected_price, $api_message = '' ) {
		$order_id = (int) $order->get_id();
		$item_id  = (int) $item->get_id();

		$old_cost = ( is_numeric( $expected_price ) && is_finite( (float) $expected_price ) ) ? round( max( 0.0, (float) $expected_price ), 4 ) : 0.0;
		if ( $old_cost <= 0 ) {
			$raw_item_cost = $item->get_meta( '_bt_cost_usd', true );
			$old_cost      = ( is_numeric( $raw_item_cost ) && is_finite( (float) $raw_item_cost ) ) ? round( max( 0.0, (float) $raw_item_cost ), 4 ) : 0.0;
		}

		$orig_raw  = $item->get_meta( '_bt_original_cost_usd', true );
		$orig_cost = ( is_numeric( $orig_raw ) && is_finite( (float) $orig_raw ) ) ? round( max( 0.0, (float) $orig_raw ), 4 ) : 0.0;
		if ( $orig_cost <= 0 && $old_cost > 0 ) {
			$orig_cost = $old_cost;
			$item->update_meta_data( '_bt_original_cost_usd', $orig_cost );
		}

		$bt_product_id = trim( (string) $item->get_meta( '_bt_product_id', true ) );
		$game_id       = trim( (string) $item->get_meta( '_bt_game_id_snapshot', true ) );
		$pack_id       = trim( (string) $item->get_meta( '_bt_pack_id', true ) );
		$new_cost      = $this->refresh_cost_from_api( $bt_product_id, $game_id, $pack_id );
		$new_bdt       = 0.0;

		$item->update_meta_data( '_bt_old_cost_usd', $old_cost );

		if ( is_finite( $new_cost ) && $new_cost > 0 ) {
			$item->update_meta_data( '_bt_new_cost_usd', $new_cost );
			$item->update_meta_data( '_bt_cost_usd', $new_cost );
			$item->update_meta_data( '_bt_expected_price', $new_cost );

			$price_post_id = (int) $item->get_variation_id() > 0 ? (int) $item->get_variation_id() : (int) $item->get_product_id();
			$manual_lock   = false;
			if ( $price_post_id > 0 ) {
				try {
					$manual_lock = method_exists( $this->product(), 'is_manual_price' ) ? (bool) $this->product()->is_manual_price( $price_post_id ) : false;
					$bdt         = $this->product()->update_price_from_cost( $price_post_id, $new_cost );
					if ( is_numeric( $bdt ) && is_finite( (float) $bdt ) ) {
						$new_bdt = (float) $bdt;
					}
				} catch ( \Throwable $e ) {
					$this->log(
						'warning',
						'BreakTopup price_changed could not update selling price.',
						array(
							'order_id' => $order_id,
							'item_id'  => $item_id,
							'error'    => $e->getMessage(),
						)
					);
				}
			}

			if ( $new_bdt > 0 && $manual_lock ) {
				$bdt_label = 'manual price lock active — WooCommerce price left unchanged (computed ' . $this->bdt( $new_bdt ) . ')';
			} elseif ( $new_bdt > 0 ) {
				$bdt_label = $this->bdt( $new_bdt );
			} else {
				$bdt_label = 'not recalculated (check USDT → BDT exchange rate)';
			}

			// Guarded auto-approval: explicit opt-in, positive cap (or explicit filter), no manual lock, valid rate, cumulative % check, and net-paid margin check.
			$auto_approve    = $this->is_truthy( $this->setting( 'auto_approve_price_changes', false ) );
			$raw_cap         = $this->setting( 'auto_approve_max_increase_pct', 0.0 );
			$max_inc_pct     = ( is_numeric( $raw_cap ) && is_finite( (float) $raw_cap ) ) ? max( 0.0, (float) $raw_cap ) : 0.0;
			$allow_unlimited = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'breaktopup_allow_unlimited_auto_reprice', false, $order, $item ) : false;
			$raw_rate        = $this->setting( 'usdt_bdt_rate', 0.0 );
			$rate            = ( is_numeric( $raw_rate ) && is_finite( (float) $raw_rate ) ) ? (float) $raw_rate : 0.0;
			$reprice_count   = (int) $item->get_meta( '_bt_auto_reprice_count', true );

			$quantity      = max( 1, (int) $item->get_quantity() );
			$line_total    = method_exists( $item, 'get_total' ) ? (float) $item->get_total() : 0.0;
			$item_refunded = method_exists( $order, 'get_total_refunded_for_item' ) ? (float) $order->get_total_refunded_for_item( $item_id ) : 0.0;
			$net_paid_bdt  = max( 0.0, $line_total - $item_refunded );
			$new_cost_bdt  = ( $rate > 0 ) ? ( $new_cost * $quantity * $rate ) : 0.0;

			$base_cost    = $orig_cost > 0 ? $orig_cost : $old_cost;
			$pct_increase = ( $base_cost > 0 && $new_cost > $base_cost ) ? ( ( $new_cost - $base_cost ) / $base_cost ) * 100.0 : 0.0;

			$can_auto_approve = true;
			$block_reason     = '';
			if ( ! $auto_approve ) {
				$can_auto_approve = false;
			} elseif ( $manual_lock ) {
				$can_auto_approve = false;
				$block_reason     = ' (manual price lock active)';
			} elseif ( $rate <= 0.0 ) {
				$can_auto_approve = false;
				$block_reason     = ' (USDT to BDT rate is not configured)';
			} elseif ( $max_inc_pct <= 0.0 && ! $allow_unlimited ) {
				$can_auto_approve = false;
				$block_reason     = ' (auto-approve max increase % must be > 0)';
			} elseif ( $max_inc_pct > 0.0 && $pct_increase > $max_inc_pct + 0.0001 ) {
				$can_auto_approve = false;
				$block_reason     = sprintf( ' (auto-approve cap %.1f%% exceeded: +%.1f%% vs original $%s)', $max_inc_pct, $pct_increase, $this->money( $base_cost ) );
			} elseif ( $net_paid_bdt <= 0.0 || $new_cost_bdt > $net_paid_bdt + 0.01 ) {
				$can_auto_approve = false;
				$block_reason     = sprintf( ' (new cost %s exceeds net paid %s)', $this->bdt( $new_cost_bdt ), $this->bdt( $net_paid_bdt ) );
			} elseif ( $reprice_count >= self::MAX_AUTO_REPRICE ) {
				$can_auto_approve = false;
				$block_reason     = sprintf( ' (max auto-reprice attempts %d reached)', self::MAX_AUTO_REPRICE );
			}

			if ( $can_auto_approve ) {
				$item->update_meta_data( '_bt_status', 'repriced_needs_review' );
				$item->update_meta_data( '_bt_review_reason', 'price_changed_auto_approved' );
				$item->update_meta_data( '_bt_review_resolved', 'auto_approved' );
				$item->update_meta_data( '_bt_last_error_code', 'price_changed_auto_approved' );
				$item->update_meta_data(
					'_bt_last_error_message',
					$this->sanitize_message(
						sprintf(
							'Price changed ($%s -> $%s); product updated to %s and retry queued automatically.',
							$this->money( $old_cost ),
							$this->money( $new_cost ),
							$bdt_label
						)
					)
				);
				$item->update_meta_data( '_bt_last_http_status', 409 );
				$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
				$item->save_meta_data();

				$scheduled = $this->schedule_submit( $order_id, $item_id, 'approve', 0 );
				if ( 'scheduled' === $scheduled || 'exists' === $scheduled ) {
					$item->update_meta_data( '_bt_auto_reprice_count', $reprice_count + 1 );
					$item->save_meta_data();
					$this->add_note(
						$order,
						sprintf(
							'BreakTopup price changed for item "%s" (orderid %s): $%s -> $%s/unit; store price adjusted to %s. Auto-approved & retry queued (same orderid).',
							$item->get_name(),
							$orderid,
							$this->money( $old_cost ),
							$this->money( $new_cost ),
							$bdt_label
						)
					);
					$this->log(
						'info',
						'BreakTopup price_changed auto-approved and requeued with same orderid.',
						array(
							'order_id'     => $order_id,
							'item_id'      => $item_id,
							'orderid'      => $orderid,
							'old_cost_usd' => $old_cost,
							'new_cost_usd' => $new_cost,
							'new_bdt'      => $new_bdt,
							'attempt'      => $reprice_count + 1,
						)
					);
					return;
				}
			}

			$cap_note = $block_reason;

			$msg  = sprintf(
				'BreakTopup price changed: expected $%s per unit, latest price is $%s per unit. Selling price: %s%s. No order was placed; approve retry (same orderid) or mark failed.',
				$this->money( $old_cost ),
				$this->money( $new_cost ),
				$bdt_label,
				$cap_note
			);
			$note = sprintf(
				'BreakTopup price changed for item "%s" (orderid %s): old $%s/unit -> new $%s/unit; selling price: %s%s. No order was placed. Approve & retry (same orderid) or mark failed.',
				$item->get_name(),
				$orderid,
				$this->money( $old_cost ),
				$this->money( $new_cost ),
				$bdt_label,
				$cap_note
			);
		} else {
			$item->update_meta_data( '_bt_new_cost_usd', 0 );
			$msg  = sprintf(
				'BreakTopup price changed (expected $%s per unit), but the latest price could not be fetched. Selling price was not changed. No order was placed; sync prices, then approve retry (same orderid) or mark failed.',
				$this->money( $old_cost )
			);
			$note = sprintf(
				'BreakTopup price changed for item "%s" (orderid %s): expected $%s/unit; latest price could not be fetched. No order was placed. Sync/refresh prices, then approve retry (same orderid) or mark failed.',
				$item->get_name(),
				$orderid,
				$this->money( $old_cost )
			);
		}

		$item->update_meta_data( '_bt_status', 'repriced_needs_review' );
		$item->update_meta_data( '_bt_review_reason', 'price_changed' );
		$item->update_meta_data( '_bt_review_resolved', '' );
		$item->update_meta_data( '_bt_last_error_code', 'price_changed' );
		$item->update_meta_data( '_bt_last_error_message', $this->sanitize_message( $msg ) );
		$item->update_meta_data( '_bt_last_http_status', 409 );
		$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
		$item->save_meta_data();

		$this->add_note( $order, $note );
		$this->log(
			'warning',
			'BreakTopup price_changed; item marked repriced_needs_review (no rebuy).',
			array(
				'order_id'      => $order_id,
				'item_id'       => $item_id,
				'orderid'       => $orderid,
				'old_cost_usd'  => $old_cost,
				'new_cost_usd'  => $new_cost,
				'new_bdt'       => $new_bdt,
				'api_message'   => $this->sanitize_message( $api_message, 200 ),
			)
		);
	}

	// ==================================================================
	// Remote status application (shared by submit / poll / webhook)
	// ==================================================================

	/**
	 * Apply a BreakTopup order object to a WooCommerce order item.
	 *
	 * Public: used by poll, submit responses and the webhook async action.
	 * Stale updates (older order.updatedAt) are ignored. Notes are added only on
	 * meaningful status change or first remote application.
	 *
	 * @param int    $order_id     WooCommerce order ID.
	 * @param int    $item_id      WooCommerce order item ID.
	 * @param array  $remote_order BreakTopup order object.
	 * @param string $source       submit|poll|webhook|manual.
	 * @return bool True when applied.
	 */
	public function apply_remote_order( $order_id, $item_id, $remote_order, $source = '' ) {
		$order_id = absint( $order_id );
		$item_id  = absint( $item_id );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order ) {
			return false;
		}
		$item = $this->get_order_item( $order, $item_id );
		if ( ! $item || ! is_array( $remote_order ) ) {
			return false;
		}

		$status = ( isset( $remote_order['status'] ) && is_scalar( $remote_order['status'] ) ) ? strtolower( trim( (string) $remote_order['status'] ) ) : '';
		$allowed = array( 'pending', 'processing', 'review', 'success', 'partial', 'failed' );
		if ( ! in_array( $status, $allowed, true ) ) {
			$this->log(
				'warning',
				'BreakTopup remote update ignored: unsupported order status.',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
					'status'   => $status,
				)
			);
			return false;
		}

		$partner        = ( isset( $remote_order['partnerOrderId'] ) && is_scalar( $remote_order['partnerOrderId'] ) ) ? trim( (string) $remote_order['partnerOrderId'] ) : '';
		$stored_orderid = trim( (string) $item->get_meta( '_bt_orderid', true ) );
		if ( '' !== $stored_orderid && ( '' === $partner || 0 !== strcmp( $partner, $stored_orderid ) ) ) {
			$this->log(
				'info',
				'BreakTopup remote update ignored: partnerOrderId missing or does not match item orderid.',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
				)
			);
			return false;
		}
		if ( '' === $stored_orderid && '' !== $partner ) {
			$stored_orderid = substr( $partner, 0, 64 );
			$item->update_meta_data( '_bt_orderid', $stored_orderid );
		}

		$updated_raw        = ( isset( $remote_order['updatedAt'] ) && is_scalar( $remote_order['updatedAt'] ) ) ? substr( trim( (string) $remote_order['updatedAt'] ), 0, 64 ) : '';
		$stored_updated_raw = trim( (string) $item->get_meta( '_bt_updated_at_remote', true ) );
		$parse_utc_dt       = static function ( $raw ) {
			if ( ! is_string( $raw ) || '' === $raw ) {
				return false;
			}
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/', $raw ) ) {
				return false;
			}
			try {
				$dt = new \DateTimeImmutable( $raw, new \DateTimeZone( 'UTC' ) );
				if ( $dt->getTimestamp() > time() + 300 ) {
					return false;
				}
				return $dt;
			} catch ( \Throwable $e ) {
				return false;
			}
		};

		$incoming_dt = $parse_utc_dt( $updated_raw );
		$stored_dt   = $parse_utc_dt( $stored_updated_raw );

		if ( '' !== $updated_raw && false === $incoming_dt ) {
			$this->log(
				'warning',
				'BreakTopup remote update ignored: invalid or far-future updatedAt.',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
					'source'   => (string) $source,
				)
			);
			return false;
		}
		if ( '' !== $stored_updated_raw && false === $incoming_dt ) {
			$this->log(
				'info',
				'BreakTopup remote update ignored: missing updatedAt after initial remote timestamp.',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
					'source'   => (string) $source,
				)
			);
			return false;
		}
		if ( false !== $incoming_dt && false !== $stored_dt && $incoming_dt < $stored_dt ) {
			$this->log(
				'info',
				'BreakTopup stale update ignored (older updatedAt).',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
					'status'   => $status,
					'source'   => (string) $source,
				)
			);
			return false;
		}
		$effective_updated = '' !== $updated_raw ? $updated_raw : ( '' !== $stored_updated_raw ? $stored_updated_raw : gmdate( 'c' ) );

		$previous_status = $this->item_status( $item );
		$first_remote    = ( '' === $stored_updated_raw );
		$meaningful      = $first_remote || ( $previous_status !== $status );

		$cap_str = function ( $val, $max ) {
			$clean = $this->sanitize_message( $val, $max );
			return $clean;
		};
		$remote_id      = ( isset( $remote_order['id'] ) && is_scalar( $remote_order['id'] ) && ! is_bool( $remote_order['id'] ) ) ? $cap_str( (string) $remote_order['id'], 128 ) : '';
		$reference      = ( isset( $remote_order['reference'] ) && is_scalar( $remote_order['reference'] ) && ! is_bool( $remote_order['reference'] ) ) ? $cap_str( (string) $remote_order['reference'], 128 ) : '';
		$amount         = ( isset( $remote_order['amount'] ) && is_numeric( $remote_order['amount'] ) && is_finite( (float) $remote_order['amount'] ) ) ? round( max( 0.0, (float) $remote_order['amount'] ), 4 ) : 0.0;
		$refunded       = ( isset( $remote_order['refundedAmount'] ) && is_numeric( $remote_order['refundedAmount'] ) && is_finite( (float) $remote_order['refundedAmount'] ) ) ? round( max( 0.0, (float) $remote_order['refundedAmount'] ), 4 ) : 0.0;
		$username       = ( isset( $remote_order['username'] ) && is_scalar( $remote_order['username'] ) && ! is_bool( $remote_order['username'] ) ) ? $cap_str( (string) $remote_order['username'], 128 ) : '';
		$remote_message = ( isset( $remote_order['message'] ) && is_scalar( $remote_order['message'] ) && ! is_bool( $remote_order['message'] ) ) ? $this->sanitize_message( (string) $remote_order['message'] ) : '';

		$codes_json = null;
		$codes      = array();
		if ( array_key_exists( 'codes', $remote_order ) && is_array( $remote_order['codes'] ) ) {
			foreach ( $remote_order['codes'] as $raw_code ) {
				if ( count( $codes ) >= 100 ) {
					break;
				}
				$code_value = '';
				if ( is_string( $raw_code ) || ( is_numeric( $raw_code ) && ! is_bool( $raw_code ) ) ) {
					$code_value = (string) $raw_code;
				} elseif ( is_array( $raw_code ) && isset( $raw_code['code'] ) && ( is_string( $raw_code['code'] ) || is_numeric( $raw_code['code'] ) ) && ! is_bool( $raw_code['code'] ) ) {
					$code_value = (string) $raw_code['code'];
				}
				$code_value = preg_replace( '/[\x00-\x1F\x7F]/', '', trim( $code_value ) );
				$code_value = is_string( $code_value ) ? trim( $code_value ) : '';
				if ( '' !== $code_value ) {
					if ( $this->text_length( $code_value ) > 512 ) {
						$code_value = function_exists( 'mb_substr' ) ? mb_substr( $code_value, 0, 512, 'UTF-8' ) : substr( $code_value, 0, 512 );
					}
					$codes[] = $code_value;
				}
			}
			$encoded    = function_exists( 'wp_json_encode' ) ? wp_json_encode( array_values( $codes ) ) : json_encode( array_values( $codes ) );
			$codes_json = is_string( $encoded ) ? $encoded : '[]';
		}

		// Block transitions out of final statuses (allow only idempotent enrichment of empty codes/reference).
		if ( $this->is_final_status( $previous_status ) ) {
			$enriched           = false;
			$existing_ref       = trim( (string) $item->get_meta( '_bt_reference', true ) );
			$existing_codes_raw = trim( (string) $item->get_meta( '_bt_codes_json', true ) );
			$existing_codes     = '' !== $existing_codes_raw ? json_decode( $existing_codes_raw, true ) : array();
			if ( '' === $existing_ref && '' !== $reference ) {
				$item->update_meta_data( '_bt_reference', $reference );
				$enriched = true;
			}
			if ( empty( $existing_codes ) && ! empty( $codes ) && null !== $codes_json ) {
				$item->update_meta_data( '_bt_codes_json', $codes_json );
				$enriched = true;
			}
			if ( $enriched ) {
				$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
				$item->save_meta_data();
			} elseif ( $previous_status !== $status ) {
				$this->log(
					'info',
					'BreakTopup remote update blocked: cannot transition out of final status.',
					array(
						'order_id'        => $order_id,
						'item_id'         => $item_id,
						'previous_status' => $previous_status,
						'incoming_status' => $status,
						'source'          => (string) $source,
					)
				);
			}
			return $enriched;
		}

		$item->update_meta_data( '_bt_status', $status );
		if ( '' !== $remote_id ) {
			$item->update_meta_data( '_bt_remote_id', $remote_id );
		}
		if ( '' !== $reference ) {
			$item->update_meta_data( '_bt_reference', $reference );
		}
		$item->update_meta_data( '_bt_amount', $amount );
		$item->update_meta_data( '_bt_refunded_amount', $refunded );
		if ( null !== $codes_json ) {
			$existing_codes_raw = trim( (string) $item->get_meta( '_bt_codes_json', true ) );
			$existing_codes     = '' !== $existing_codes_raw ? json_decode( $existing_codes_raw, true ) : array();
			if ( ! empty( $codes ) || empty( $existing_codes ) ) {
				$item->update_meta_data( '_bt_codes_json', $codes_json );
			}
		}
		if ( '' !== $username ) {
			$item->update_meta_data( '_bt_username', $username );
		}
		$item->update_meta_data( '_bt_remote_message', $remote_message );
		$item->update_meta_data( '_bt_updated_at_remote', $effective_updated );
		$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
		$item->update_meta_data( '_bt_last_http_status', 200 );
		$item->update_meta_data( '_bt_404_count', 0 );
		$item->update_meta_data( '_bt_first_404_at', 0 );

		if ( 'failed' === $status ) {
			$item->update_meta_data( '_bt_last_error_code', 'remote_failed' );
			$item->update_meta_data( '_bt_last_error_message', '' !== $remote_message ? $remote_message : 'BreakTopup order failed.' );
		} else {
			$item->update_meta_data( '_bt_last_error_code', '' );
			$item->update_meta_data( '_bt_last_error_message', '' );
		}
		if ( in_array( $status, array( 'success', 'partial' ), true ) ) {
			$item->update_meta_data( '_bt_review_reason', '' );
		}
		$item->save_meta_data();

		$final_orderid  = '' !== $stored_orderid ? $stored_orderid : $partner;
		$item_name      = $item->get_name();
		$reference_text = '' !== $reference ? $reference : '-';
		$source_key     = sanitize_key( (string) $source );
		$source_label   = '' !== $source_key ? ' via ' . $source_key : '';
		$item_id_now    = (int) $item->get_id();

		if ( $meaningful ) {
			if ( 'success' === $status ) {
				$note = sprintf(
					'item "%s"%s: status success — Delivered (reference %s, orderid %s, amount $%s, refunded $%s).',
					$item_name,
					$source_label,
					$reference_text,
					$final_orderid,
					$this->money( $amount ),
					$this->money( $refunded )
				);
			} elseif ( 'partial' === $status ) {
				$note = sprintf(
					'item "%s"%s: status partial — partly delivered; refunded $%s to the BreakTopup wallet (reference %s, orderid %s, amount $%s).',
					$item_name,
					$source_label,
					$this->money( $refunded ),
					$reference_text,
					$final_orderid,
					$this->money( $amount )
				);
			} elseif ( 'failed' === $status ) {
				$note = sprintf(
					'item "%s"%s: status failed — not delivered; refunded $%s to the BreakTopup wallet (reference %s, orderid %s, amount $%s). No automatic retry.',
					$item_name,
					$source_label,
					$this->money( $refunded ),
					$reference_text,
					$final_orderid,
					$this->money( $amount )
				);
			} elseif ( 'review' === $status ) {
				$note = sprintf(
					'item "%s"%s: status review — BreakTopup team is checking delivery (reference %s, orderid %s). Polling continues; do not re-order.',
					$item_name,
					$source_label,
					$reference_text,
					$final_orderid
				);
			} else {
				$note = sprintf(
					'item "%s"%s: status %s (reference %s, orderid %s, amount $%s, refunded $%s).',
					$item_name,
					$source_label,
					$status,
					$reference_text,
					$final_orderid,
					$this->money( $amount ),
					$this->money( $refunded )
				);
			}
			$this->add_note( $order, $note );
		}

		$this->log(
			'info',
			'BreakTopup remote order applied.',
			array(
				'order_id'        => $order_id,
				'item_id'         => $item_id_now,
				'orderid'         => $final_orderid,
				'status'          => $status,
				'previous_status' => $previous_status,
				'source'          => $source_key,
				'meaningful'      => $meaningful ? 1 : 0,
			)
		);

		if ( $this->is_final_status( $status ) ) {
			$this->unschedule_poll_actions( $order_id, $item_id_now, $final_orderid );
			if ( '' !== $partner && $partner !== $final_orderid ) {
				$this->unschedule_poll_actions( $order_id, $item_id_now, $partner );
			}
			$this->unschedule_submit_actions( $order_id, $item_id_now );
			if ( 'success' === $status ) {
				$this->maybe_auto_complete( $order );
			}
		} else {
			// Poll handler owns its own backoff scheduling; other callers ensure polling is queued.
			if ( 'poll' !== $source_key ) {
				$this->ensure_poll( $order_id, $item_id_now, $final_orderid );
			}
		}

		return true;
	}

	// ==================================================================
	// Polling (GET /order/:orderid — never creates a purchase)
	// ==================================================================

	/**
	 * Compute next poll delay for a poll count: 15s first 5 min, then 60s, then 120s.
	 *
	 * @param int $poll_count Poll count.
	 * @return int
	 */
	protected function poll_delay_for_count( $poll_count ) {
		$poll_count = (int) $poll_count;
		if ( $poll_count <= self::POLL_FAST_POLLS ) {
			return self::POLL_FAST_INTERVAL;
		}
		if ( $poll_count <= self::POLL_MEDIUM_POLLS ) {
			return self::POLL_MEDIUM_INTERVAL;
		}
		return self::POLL_SLOW_INTERVAL;
	}

	/**
	 * Scheduled action handler: breaktopup_poll_order.
	 *
	 * @param int    $order_id Order ID.
	 * @param int    $item_id  Item ID.
	 * @param string $orderid  Partner orderid.
	 * @return bool
	 */
	public function handle_poll_action( $order_id, $item_id, $orderid = '' ) {
		$order_id = absint( $order_id );
		$item_id  = absint( $item_id );
		$orderid  = trim( (string) $orderid );
		if ( ! $order_id || ! $item_id || '' === $orderid ) {
			return false;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return false;
		}
		$item = $this->get_order_item( $order, $item_id );
		if ( ! $item || trim( (string) $item->get_meta( '_bt_orderid', true ) ) !== $orderid ) {
			return false;
		}

		$lock       = $this->item_lock_name( $order_id, $item_id );
		$lock_token = $this->acquire_lock( $lock, self::LOCK_TTL );
		if ( false === $lock_token ) {
			$this->log(
				'info',
				'BreakTopup item lock busy; status poll skipped.',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
					'orderid'  => $orderid,
				)
			);
			return false;
		}

		$out             = false;
		$recover         = false;
		$recover_orderid = '';
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				return false;
			}
			$item = $this->get_order_item( $order, $item_id );
			if ( ! $item || trim( (string) $item->get_meta( '_bt_orderid', true ) ) !== $orderid ) {
				return false;
			}

			$status = $this->item_status( $item );
			if ( ! in_array( $status, array( 'unknown', 'pending', 'processing', 'review' ), true ) ) {
				if ( $this->is_final_status( $status ) ) {
					$this->unschedule_poll_actions( $order_id, $item_id, $orderid );
				}
				return false;
			}

			$submitted_at = (int) $item->get_meta( '_bt_submitted_at', true );
			if ( $submitted_at > 0 && ( time() - $submitted_at ) > self::MAX_POLL_AGE_SECONDS ) {
				if ( 'unknown' === $status ) {
					$this->set_item_error_state( $item, 'unknown_needs_review', 'poll_expired', 'Polling stopped after 7 days; manual verification required.', 0 );
				} else {
					$item->update_meta_data( '_bt_last_error_code', 'poll_expired' );
					$item->update_meta_data( '_bt_last_error_message', 'Automatic polling stopped after 7 days; use Check status to refresh manually.' );
					$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
					$item->save_meta_data();
				}
				$this->add_note(
					$order,
					sprintf( 'BreakTopup automatic polling for item "%s" (orderid %s) stopped after 7 days. Use Check status to verify manually.', $item->get_name(), $orderid )
				);
				$this->unschedule_poll_actions( $order_id, $item_id, $orderid );
				return true;
			}

			// Respect global HTTP 429 cooldown for orders across workers before polling.
			if ( class_exists( 'Breaktopup_API' ) && method_exists( 'Breaktopup_API', 'get_rate_limit_cooldown_remaining' ) ) {
				$cooldown = Breaktopup_API::get_rate_limit_cooldown_remaining( 'orders' );
				if ( $cooldown > 0 ) {
					$this->schedule_poll( $order_id, $item_id, $orderid, max( 5, $cooldown ), true );
					$out = true;
					return true;
				}
			}

			$result = $this->api()->get_order( $orderid );
			if ( ! is_array( $result ) ) {
				$result = array(
					'ok'          => false,
					'status'      => 0,
					'data'        => null,
					'code'        => null,
					'message'     => 'BreakTopup API returned an invalid status result.',
					'retry_after' => null,
					'headers'     => array(),
					'raw'         => '',
				);
			}

			$http    = isset( $result['status'] ) ? (int) $result['status'] : 0;
			$ok      = ! empty( $result['ok'] );
			$code    = ( isset( $result['code'] ) && is_scalar( $result['code'] ) ) ? $this->sanitize_error_code( (string) $result['code'] ) : '';
			$message = ( isset( $result['message'] ) && is_scalar( $result['message'] ) ) ? trim( (string) $result['message'] ) : '';
			$remote  = ( $ok && isset( $result['data'] ) && is_array( $result['data'] ) && isset( $result['data']['order'] ) && is_array( $result['data']['order'] ) )
				? $result['data']['order']
				: null;

			// Order found: apply status (idempotent, stale-guarded) and schedule next poll if still non-final.
			if ( $ok && null !== $remote ) {
				$item->update_meta_data( '_bt_auth_fail_count', 0 );
				$item->save_meta_data();
				$applied = $this->apply_remote_order( $order_id, $item_id, $remote, 'poll' );
				$order   = wc_get_order( $order_id );
				$item    = $order ? $this->get_order_item( $order, $item_id ) : false;
				$current = $item ? $this->item_status( $item ) : '';
				if ( $this->is_final_status( $current ) ) {
					$out = true;
					return true;
				}
				$poll_count = (int) ( $item ? $item->get_meta( '_bt_poll_count', true ) : 0 ) + 1;
				if ( $item ) {
					$item->update_meta_data( '_bt_poll_count', $poll_count );
					$item->save_meta_data();
				}
				$delay = $this->poll_delay_for_count( $poll_count );
				$this->schedule_poll( $order_id, $item_id, $orderid, $delay, true );
				$out = $applied;
				return $out;
			}

			// 404: wait >=3 minutes from the FIRST 404, at least two 404 polls, then enqueue recover resend (SAME orderid).
			if ( 404 === $http || ( ! $ok && 'not_found' === $code ) ) {
				$now          = time();
				$first_404_at = (int) $item->get_meta( '_bt_first_404_at', true );
				if ( $first_404_at <= 0 ) {
					$first_404_at = $now;
					$item->update_meta_data( '_bt_first_404_at', $first_404_at );
				}
				$count_404  = (int) $item->get_meta( '_bt_404_count', true ) + 1;
				$poll_count = (int) $item->get_meta( '_bt_poll_count', true ) + 1;
				$item->update_meta_data( '_bt_auth_fail_count', 0 );
				$item->update_meta_data( '_bt_404_count', $count_404 );
				$item->update_meta_data( '_bt_poll_count', $poll_count );
				$item->update_meta_data( '_bt_last_http_status', 404 );
				$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
				$item->update_meta_data( '_bt_last_error_code', 'order_not_found_yet' );
				$item->update_meta_data( '_bt_last_error_message', 'BreakTopup has not found this orderid yet; waiting before any safe re-send.' );
				$item->save_meta_data();

				$elapsed = max( 0, $now - $first_404_at );

				if ( $elapsed >= self::RECOVER_404_WAIT && $count_404 >= self::RECOVER_404_POLLS && 'unknown' === $status ) {
					$recover_count = (int) $item->get_meta( '_bt_recover_count', true );
					if ( $recover_count >= self::MAX_RECOVER_ATTEMPTS ) {
						$this->set_item_error_state(
							$item,
							'unknown_needs_review',
							'recover_exhausted',
							sprintf( 'Automatic recovery exhausted after %d attempts; manual verification required.', $recover_count ),
							404
						);
						$this->add_note(
							$order,
							sprintf(
								'BreakTopup item "%s" (orderid %s) exhausted %d recovery attempts and requires manual verification.',
								$item->get_name(),
								$orderid,
								$recover_count
							)
						);
						$out = true;
					} else {
						$recover         = true;
						$recover_orderid = $orderid;
						$out             = true;
						$this->log(
							'info',
							'BreakTopup order still 404 after wait window; queueing recover resend with same orderid.',
							array(
								'order_id'  => $order_id,
								'item_id'   => $item_id,
								'orderid'   => $orderid,
								'elapsed'   => $elapsed,
								'count_404' => $count_404,
							)
						);
					}
				} else {
					if ( 'unknown' === $status ) {
						$remaining = max( 0, self::RECOVER_404_WAIT - $elapsed );
						$delay     = $remaining > 0 ? max( 30, min( 60, $remaining ) ) : 30;
					} else {
						$delay = $this->poll_delay_for_count( $poll_count );
					}
					$this->schedule_poll( $order_id, $item_id, $orderid, $delay, true );
					$this->log(
						'info',
						'BreakTopup order 404; polling again without resending.',
						array(
							'order_id'  => $order_id,
							'item_id'   => $item_id,
							'orderid'   => $orderid,
							'elapsed'   => $elapsed,
							'count_404' => $count_404,
							'next_in'   => $delay,
						)
					);
					$out = true;
				}
				return $out;
			}

			// 429: respect Retry-After, keep status.
			if ( 429 === $http ) {
				$delay    = $this->retry_delay_from_result( $result, 60, 5 );
				$err_code = '' !== $code ? $code : 'rate_limited';
				$err_msg  = '' !== $message ? $message : 'BreakTopup rate limit while checking order status; retrying.';
				$this->set_item_error_state( $item, $this->item_status( $item ), $err_code, $err_msg, 429 );
				$this->schedule_poll( $order_id, $item_id, $orderid, $delay, true );
				$this->log(
					'warning',
					'BreakTopup status poll rate-limited; rescheduled.',
					array(
						'order_id'    => $order_id,
						'item_id'     => $item_id,
						'orderid'     => $orderid,
						'http_status' => 429,
						'retry_in'    => $delay,
					)
				);
				$out = true;
				return true;
			}

			// Transport/5xx/other retryable status check failures: keep non-final state, backoff and re-poll.
			if ( $http <= 0 || $http >= 500 || Breaktopup_API::is_unknown_outcome( $result ) || Breaktopup_API::is_retryable( $result ) ) {
				$poll_count = (int) $item->get_meta( '_bt_poll_count', true ) + 1;
				$err_code   = '' !== $code ? $code : ( $http > 0 ? 'http_' . $http : 'poll_failed' );
				$err_msg    = '' !== $message ? $message : 'BreakTopup status check failed; retrying.';
				$item->update_meta_data( '_bt_poll_count', $poll_count );
				$item->update_meta_data( '_bt_last_error_code', $err_code );
				$item->update_meta_data( '_bt_last_error_message', $this->sanitize_message( $err_msg ) );
				$item->update_meta_data( '_bt_last_http_status', $http );
				$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
				$item->save_meta_data();
				$delay = max( 30, $this->retry_delay_from_result( $result, $this->poll_delay_for_count( $poll_count ), 5 ) );
				$this->schedule_poll( $order_id, $item_id, $orderid, $delay, true );
				$this->log(
					'warning',
					'BreakTopup status poll failed; retrying without resubmitting.',
					array(
						'order_id'    => $order_id,
						'item_id'     => $item_id,
						'orderid'     => $orderid,
						'http_status' => $http,
						'error_code'  => $err_code,
						'retry_in'    => $delay,
					)
				);
				$out = true;
				return true;
			}

			// Persistent 401/403: pause polling after 3 consecutive auth failures to avoid hammering with invalid credentials.
			if ( in_array( $http, array( 401, 403 ), true ) ) {
				$auth_fails = (int) $item->get_meta( '_bt_auth_fail_count', true ) + 1;
				$poll_count = (int) $item->get_meta( '_bt_poll_count', true ) + 1;
				$err_code   = '' !== $code ? $code : 'http_' . $http;
				$err_msg    = '' !== $message ? $message : 'BreakTopup authentication/permission error while checking status.';
				$item->update_meta_data( '_bt_auth_fail_count', $auth_fails );
				$item->update_meta_data( '_bt_poll_count', $poll_count );
				$item->update_meta_data( '_bt_last_error_code', $err_code );
				$item->update_meta_data( '_bt_last_error_message', $this->sanitize_message( $err_msg ) );
				$item->update_meta_data( '_bt_last_http_status', $http );
				$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
				$item->save_meta_data();
				if ( $auth_fails >= 3 ) {
					$this->add_note(
						$order,
						sprintf( 'BreakTopup polling paused for item "%s" (orderid %s) after %d consecutive HTTP %d responses. Check API key and use Check status manually.', $item->get_name(), $orderid, $auth_fails, $http )
					);
					$this->unschedule_poll_actions( $order_id, $item_id, $orderid );
					$out = true;
					return true;
				}
				$this->schedule_poll( $order_id, $item_id, $orderid, 300, true );
				$out = true;
				return true;
			}

			// Other non-ok responses (e.g. 400): keep current non-final state, record error, retry slowly.
			$poll_count = (int) $item->get_meta( '_bt_poll_count', true ) + 1;
			$err_code   = '' !== $code ? $code : ( $http > 0 ? 'http_' . $http : 'poll_failed' );
			$err_msg    = '' !== $message ? $message : 'BreakTopup status check returned an error; retrying.';
			$item->update_meta_data( '_bt_poll_count', $poll_count );
			$item->update_meta_data( '_bt_last_error_code', $err_code );
			$item->update_meta_data( '_bt_last_error_message', $this->sanitize_message( $err_msg ) );
			$item->update_meta_data( '_bt_last_http_status', $http );
			$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
			$item->save_meta_data();
			$delay = max( 60, $this->retry_delay_from_result( $result, $this->poll_delay_for_count( $poll_count ), 5 ) );
			$this->schedule_poll( $order_id, $item_id, $orderid, $delay, true );
			$this->log(
				'warning',
				'BreakTopup status poll returned an error; retrying.',
				array(
					'order_id'    => $order_id,
					'item_id'     => $item_id,
					'orderid'     => $orderid,
					'http_status' => $http,
					'error_code'  => $err_code,
					'retry_in'    => $delay,
				)
			);
			$out = true;
			return true;
		} catch ( \Throwable $e ) {
			$this->log(
				'error',
				'BreakTopup status poll exception.',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
					'orderid'  => $orderid,
					'error'    => $e->getMessage(),
				)
			);
			try {
				$this->schedule_poll( $order_id, $item_id, $orderid, 60, true );
			} catch ( \Throwable $e2 ) {
				unset( $e2 );
			}
			return false;
		} finally {
			$this->release_lock( $lock, $lock_token );
			if ( $recover && '' !== $recover_orderid ) {
				// Enqueue recover asynchronously instead of blocking the poll worker with a 200s POST.
				$scheduled = $this->schedule_submit( $order_id, $item_id, 'recover', 0 );
				if ( 'scheduled' !== $scheduled && 'exists' !== $scheduled ) {
					// Keep polling so the item cannot get stranded in 'unknown'.
					$this->schedule_poll( $order_id, $item_id, $recover_orderid, 60, true );
				}
			}
		}
	}

	// ==================================================================
	// Webhook async handler + lookups
	// ==================================================================

	/**
	 * Scheduled action handler: breaktopup_apply_order_update.
	 *
	 * Applies a webhook order object under the item lock (or fetches via GET /order/:orderid
	 * when the scheduled payload was minimized). Defers with exponential backoff up to 10 attempts.
	 *
	 * @param int        $order_id     WooCommerce order ID.
	 * @param int        $item_id      WooCommerce order item ID.
	 * @param array|null $remote_order BreakTopup order object (or null/empty to fetch).
	 * @param int        $attempt      Deferral attempt counter.
	 * @return bool
	 */
	public function handle_webhook_update( $order_id, $item_id, $remote_order = null, $attempt = 0 ) {
		$order_id = absint( $order_id );
		$item_id  = absint( $item_id );
		$attempt  = max( 0, (int) $attempt );
		if ( ! $order_id || ! $item_id ) {
			return false;
		}
		if ( null !== $remote_order && ! is_array( $remote_order ) ) {
			return false;
		}

		$lock       = $this->item_lock_name( $order_id, $item_id );
		$lock_token = $this->acquire_lock( $lock, self::LOCK_TTL );
		if ( false === $lock_token ) {
			if ( $attempt >= 10 ) {
				$this->log(
					'warning',
					'BreakTopup webhook update dropped after 10 busy-lock deferrals.',
					array(
						'order_id' => $order_id,
						'item_id'  => $item_id,
						'attempt'  => $attempt,
					)
				);
				return false;
			}
			$next_attempt = $attempt + 1;
			$delay        = 5 * ( 2 ** min( 5, $attempt ) );
			$rescheduled  = $this->schedule_async(
				'breaktopup_apply_order_update',
				array( $order_id, $item_id, $remote_order, $next_attempt ),
				time() + $delay,
				false
			);
			$this->log(
				'info',
				'BreakTopup item lock busy; webhook update deferred.',
				array(
					'order_id'    => $order_id,
					'item_id'     => $item_id,
					'attempt'     => $next_attempt,
					'delay'       => $delay,
					'rescheduled' => $rescheduled ? 1 : 0,
				)
			);
			return false;
		}

		try {
			if ( empty( $remote_order ) ) {
				$order = wc_get_order( $order_id );
				$item  = $order ? $this->get_order_item( $order, $item_id ) : false;
				$oid   = $item ? trim( (string) $item->get_meta( '_bt_orderid', true ) ) : '';
				if ( '' === $oid ) {
					return false;
				}
				if ( class_exists( 'Breaktopup_API' ) && method_exists( 'Breaktopup_API', 'get_rate_limit_cooldown_remaining' ) ) {
					$cooldown = Breaktopup_API::get_rate_limit_cooldown_remaining( 'orders' );
					if ( $cooldown > 0 ) {
						if ( $attempt < 10 ) {
							$this->schedule_async(
								'breaktopup_apply_order_update',
								array( $order_id, $item_id, null, $attempt + 1 ),
								time() + max( 5, $cooldown ),
								false
							);
						}
						return false;
					}
				}
				$res = $this->api()->get_order( $oid );
				if ( ! is_array( $res ) || empty( $res['ok'] ) || ! isset( $res['data']['order'] ) || ! is_array( $res['data']['order'] ) ) {
					return false;
				}
				$remote_order = $res['data']['order'];
			}

			$applied = $this->apply_remote_order( $order_id, $item_id, $remote_order, 'webhook' );
			if ( $applied ) {
				$order = wc_get_order( $order_id );
				if ( $order && method_exists( $order, 'update_meta_data' ) ) {
					$order->update_meta_data( '_bt_last_event_at', gmdate( 'c' ) );
					$order->save_meta_data();
				}
			}
			return (bool) $applied;
		} catch ( \Throwable $e ) {
			$this->log(
				'error',
				'BreakTopup webhook update exception.',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
					'error'    => $e->getMessage(),
				)
			);
			return false;
		} finally {
			$this->release_lock( $lock, $lock_token );
		}
	}

	/**
	 * Locate a WooCommerce order item by its stored partner orderid (case-sensitive exact match).
	 *
	 * Works with both posts and HPOS storage because it queries the shared order
	 * item tables (woocommerce_order_items / woocommerce_order_itemmeta).
	 *
	 * @param string $orderid Partner orderid stored in item meta _bt_orderid.
	 * @return array{order_id:int,item_id:int}|null
	 */
	public function find_item_by_orderid( $orderid ) {
		$orderid = is_scalar( $orderid ) ? trim( (string) $orderid ) : '';
		if ( '' === $orderid ) {
			return null;
		}
		global $wpdb;
		if ( ! $wpdb || ! is_object( $wpdb ) ) {
			return null;
		}

		$items_table = $wpdb->prefix . 'woocommerce_order_items';
		$meta_table  = $wpdb->prefix . 'woocommerce_order_itemmeta';
		$array_a     = defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A';
		$prev        = $wpdb->suppress_errors( true );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT oi.order_id, oi.order_item_id, oim.meta_value
				FROM {$items_table} oi
				INNER JOIN {$meta_table} oim ON oim.order_item_id = oi.order_item_id
				WHERE oi.order_item_type = 'line_item'
					AND oim.meta_key = '_bt_orderid'
					AND oim.meta_value = %s
				ORDER BY oi.order_item_id DESC
				LIMIT 10",
				$orderid
			),
			$array_a
		);
		$wpdb->suppress_errors( $prev );

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return null;
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['order_id'] ) || empty( $row['order_item_id'] ) ) {
				continue;
			}
			$stored = isset( $row['meta_value'] ) ? trim( (string) $row['meta_value'] ) : '';
			if ( 0 === strcmp( $stored, $orderid ) ) {
				return array(
					'order_id' => (int) $row['order_id'],
					'item_id'  => (int) $row['order_item_id'],
				);
			}
		}
		return null;
	}

	// ==================================================================
	// Manual (admin) actions — return true|array{ok,message}|WP_Error
	// ==================================================================

	/**
	 * Shared loader/validator for manual actions.
	 *
	 * @param int $order_id Order ID.
	 * @param int $item_id  Item ID.
	 * @return array{0:WC_Order|null,1:WC_Order_Item|null,2:WP_Error|null}
	 */
	protected function load_manual_item( $order_id, $item_id ) {
		$order_id = absint( $order_id );
		$item_id  = absint( $item_id );
		if ( ! $order_id || ! $item_id ) {
			return array( null, null, new WP_Error( 'bt_invalid', 'Missing or invalid order ID or item ID.' ) );
		}
		if ( ! function_exists( 'wc_get_order' ) ) {
			return array( null, null, new WP_Error( 'bt_no_wc', 'WooCommerce order functions are unavailable.' ) );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return array( null, null, new WP_Error( 'bt_order_missing', 'Order not found.' ) );
		}
		$item = $this->get_order_item( $order, $item_id );
		if ( ! $item || ! $this->item_is_bt( $item ) ) {
			return array( null, null, new WP_Error( 'bt_item_missing', 'BreakTopup order item not found on this order.' ) );
		}
		return array( $order, $item, null );
	}

	/**
	 * Manual "Check status": synchronous GET /order/:orderid with lock.
	 *
	 * @param int $order_id Order ID.
	 * @param int $item_id  Item ID.
	 * @return array|WP_Error
	 */
	public function manual_check_status( $order_id, $item_id ) {
		$order_id = absint( $order_id );
		$item_id  = absint( $item_id );
		list( $order, $item, $err ) = $this->load_manual_item( $order_id, $item_id );
		if ( $err ) {
			return $err;
		}

		$status = $this->item_status( $item );
		if ( 'repriced_needs_review' === $status ) {
			return new WP_Error( 'bt_no_remote_order', 'No remote order was placed; approve retry or mark failed.' );
		}
		if ( 'submitting' === $status ) {
			return new WP_Error( 'bt_busy', 'Submission is in progress. Check again in a few seconds.' );
		}
		if ( in_array( $status, array( 'not_submitted', 'queued', 'awaiting_balance' ), true ) ) {
			return new WP_Error( 'bt_not_submitted', 'This item has not been submitted to BreakTopup yet.' );
		}
		$orderid = trim( (string) $item->get_meta( '_bt_orderid', true ) );
		if ( '' === $orderid ) {
			return new WP_Error( 'bt_no_orderid', 'This item has no BreakTopup orderid yet.' );
		}

		$lock       = $this->item_lock_name( $order_id, $item_id );
		$lock_token = $this->acquire_lock( $lock, self::LOCK_TTL );
		if ( false === $lock_token ) {
			return new WP_Error( 'bt_locked', 'Another BreakTopup operation is already running for this item. Try again shortly.' );
		}

		try {
			$order = wc_get_order( $order_id );
			$item  = $order ? $this->get_order_item( $order, $item_id ) : false;
			if ( ! $order || ! $item ) {
				return new WP_Error( 'bt_item_missing', 'The order or item could not be loaded.' );
			}
			$current_orderid = trim( (string) $item->get_meta( '_bt_orderid', true ) );
			if ( '' === $current_orderid || $current_orderid !== $orderid ) {
				return new WP_Error( 'bt_changed', 'This item changed while checking its status. Try again.' );
			}
			$status = $this->item_status( $item );
			if ( 'repriced_needs_review' === $status ) {
				return new WP_Error( 'bt_no_remote_order', 'No remote order was placed; approve retry or mark failed.' );
			}
			if ( ! in_array( $status, array( 'unknown', 'unknown_needs_review', 'pending', 'processing', 'review', 'success', 'partial', 'failed' ), true ) ) {
				return new WP_Error( 'bt_not_submitted', 'This item has not been submitted to BreakTopup yet.' );
			}

			// Respect global HTTP 429 cooldown for orders across workers before polling.
			if ( class_exists( 'Breaktopup_API' ) && method_exists( 'Breaktopup_API', 'get_rate_limit_cooldown_remaining' ) ) {
				$cooldown = Breaktopup_API::get_rate_limit_cooldown_remaining( 'orders' );
				if ( $cooldown > 0 ) {
					$delay = max( 5, $cooldown );
					$this->schedule_poll( $order_id, $item_id, $orderid, $delay, true );
					return new WP_Error( 'bt_rate_limited', sprintf( 'BreakTopup rate-limit cooldown active. Try again in about %d seconds.', $delay ) );
				}
			}

			$result = $this->api()->get_order( $orderid );
			if ( ! is_array( $result ) ) {
				$result = array(
					'ok'          => false,
					'status'      => 0,
					'data'        => null,
					'code'        => null,
					'message'     => 'BreakTopup API returned an invalid status result.',
					'retry_after' => null,
					'headers'     => array(),
					'raw'         => '',
				);
			}
			$http    = isset( $result['status'] ) ? (int) $result['status'] : 0;
			$ok      = ! empty( $result['ok'] );
			$code    = ( isset( $result['code'] ) && is_scalar( $result['code'] ) ) ? $this->sanitize_error_code( (string) $result['code'] ) : '';
			$message = ( isset( $result['message'] ) && is_scalar( $result['message'] ) ) ? trim( (string) $result['message'] ) : '';
			$remote  = ( $ok && isset( $result['data'] ) && is_array( $result['data'] ) && isset( $result['data']['order'] ) && is_array( $result['data']['order'] ) )
				? $result['data']['order']
				: null;

			if ( $ok && null !== $remote ) {
				$applied = $this->apply_remote_order( $order_id, $item_id, $remote, 'manual' );
				$order   = wc_get_order( $order_id );
				$item    = $order ? $this->get_order_item( $order, $item_id ) : false;
				$current = $item ? $this->item_status( $item ) : '';
				if ( ! $applied ) {
					return array(
						'ok'      => true,
						'message' => 'Remote status was older than the stored update (or did not match); nothing changed.',
					);
				}
				return array(
					'ok'      => true,
					'message' => sprintf( 'BreakTopup status checked: %s.', '' !== $current ? $current : 'updated' ),
				);
			}

			if ( 404 === $http || ( ! $ok && 'not_found' === $code ) ) {
				// Do not advance the automatic recovery 404 counter from manual admin clicks.
				$manual_checks = (int) $item->get_meta( '_bt_manual_404_count', true ) + 1;
				$item->update_meta_data( '_bt_manual_404_count', $manual_checks );
				$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
				$item->update_meta_data( '_bt_last_http_status', 404 );
				$item->update_meta_data( '_bt_last_error_code', 'order_not_found_yet' );
				$item->update_meta_data( '_bt_last_error_message', 'BreakTopup has not found this orderid yet; no resend was attempted.' );
				$item->save_meta_data();
				if ( in_array( $status, array( 'unknown', 'pending', 'processing', 'review' ), true ) ) {
					$this->schedule_poll( $order_id, $item_id, $orderid, 30, true );
				}
				return new WP_Error(
					'bt_not_found',
					sprintf( 'BreakTopup returned 404 for orderid %s (manual check %d). Nothing was resent; safe polling continues.', $orderid, $manual_checks )
				);
			}

			if ( 429 === $http ) {
				$delay = $this->retry_delay_from_result( $result, 60, 5 );
				$this->schedule_poll( $order_id, $item_id, $orderid, $delay, true );
				return new WP_Error( 'bt_rate_limited', sprintf( 'BreakTopup rate limit (429). Try again in about %d seconds.', $delay ) );
			}

			$err_code = '' !== $code ? $code : ( $http > 0 ? 'http_' . $http : 'check_failed' );
			$err_msg  = '' !== $message ? $message : 'BreakTopup status check failed; try again shortly.';
			$item->update_meta_data( '_bt_last_checked_at', gmdate( 'c' ) );
			$item->update_meta_data( '_bt_last_http_status', $http );
			$item->update_meta_data( '_bt_last_error_code', $err_code );
			$item->update_meta_data( '_bt_last_error_message', $this->sanitize_message( $err_msg ) );
			$item->save_meta_data();
			if ( in_array( $status, array( 'unknown', 'pending', 'processing', 'review' ), true ) ) {
				$this->schedule_poll( $order_id, $item_id, $orderid, 60, true );
			}
			return new WP_Error(
				'bt_check_failed',
				sprintf( 'BreakTopup status check failed (%s): %s', $err_code, $this->sanitize_message( $err_msg, 200 ) )
			);
		} catch ( \Throwable $e ) {
			$this->log(
				'error',
				'BreakTopup manual status check exception.',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
					'error'    => $e->getMessage(),
				)
			);
			return new WP_Error( 'bt_check_error', 'Unexpected error while checking BreakTopup status.' );
		} finally {
			$this->release_lock( $lock, $lock_token );
		}
	}

	/**
	 * Manual "Submit now" — queue async submission (context submit).
	 *
	 * @param int $order_id Order ID.
	 * @param int $item_id  Item ID.
	 * @return array|WP_Error
	 */
	public function manual_submit_now( $order_id, $item_id ) {
		$order_id = absint( $order_id );
		$item_id  = absint( $item_id );
		list( $order, $item, $err ) = $this->load_manual_item( $order_id, $item_id );
		if ( $err ) {
			return $err;
		}
		if ( ! $this->order_is_paid( $order ) ) {
			return new WP_Error( 'bt_not_paid', 'BreakTopup only submits items for paid orders (processing or completed).' );
		}

		$status = $this->item_status( $item );
		if ( 'repriced_needs_review' === $status ) {
			return new WP_Error( 'bt_reprice', 'This item is waiting for price approval. Use Approve & retry or Mark failed.' );
		}
		if ( 'unknown' === $status ) {
			return new WP_Error( 'bt_unknown', 'Outcome unknown — use Check status. The same orderid will not be resubmitted blindly.' );
		}
		if ( in_array( $status, array( 'submitting', 'pending', 'processing', 'review', 'success', 'partial' ), true ) ) {
			return new WP_Error( 'bt_bad_status', sprintf( 'Item status is %s; it cannot be submitted again.', $status ) );
		}
		if ( ! in_array( $status, array( 'not_submitted', 'queued', 'failed', 'awaiting_balance' ), true ) ) {
			return new WP_Error( 'bt_bad_status', sprintf( 'Item status is %s; Submit now is not available.', $status ) );
		}

		if ( $this->has_pending_submit( $order_id, $item_id ) ) {
			return array(
				'ok'      => true,
				'message' => 'A submission for this item is already queued.',
			);
		}
		$result = $this->schedule_submit( $order_id, $item_id, 'submit', 0 );
		if ( 'exists' === $result ) {
			return array(
				'ok'      => true,
				'message' => 'A submission for this item is already queued.',
			);
		}
		if ( 'scheduled' !== $result ) {
			return new WP_Error( 'bt_schedule_failed', 'Could not queue the submission. Check Action Scheduler / WP-Cron and try again.' );
		}
		$this->log(
			'info',
			'BreakTopup manual Submit now queued.',
			array(
				'order_id' => $order_id,
				'item_id'  => $item_id,
				'status'   => $status,
			)
		);
		return array(
			'ok'      => true,
			'message' => 'Submission queued. Refresh in a moment to see the result.',
		);
	}

	/**
	 * Manual "Retry" — queue async retry (failed/awaiting_balance). Failed items get a new orderid.
	 *
	 * @param int $order_id Order ID.
	 * @param int $item_id  Item ID.
	 * @return array|WP_Error
	 */
	public function manual_retry( $order_id, $item_id ) {
		$order_id = absint( $order_id );
		$item_id  = absint( $item_id );
		list( $order, $item, $err ) = $this->load_manual_item( $order_id, $item_id );
		if ( $err ) {
			return $err;
		}
		if ( ! $this->order_is_paid( $order ) ) {
			return new WP_Error( 'bt_not_paid', 'BreakTopup only submits items for paid orders (processing or completed).' );
		}

		$status = $this->item_status( $item );
		if ( 'repriced_needs_review' === $status ) {
			return new WP_Error( 'bt_reprice', 'This item is waiting for price approval. Use Approve & retry or Mark failed.' );
		}
		if ( ! in_array( $status, array( 'failed', 'awaiting_balance' ), true ) ) {
			return new WP_Error( 'bt_bad_status', sprintf( 'Retry is only available for failed or awaiting-balance items (current status: %s).', $status ) );
		}

		if ( $this->has_pending_submit( $order_id, $item_id ) ) {
			return array(
				'ok'      => true,
				'message' => 'A submission for this item is already queued.',
			);
		}
		$result = $this->schedule_submit( $order_id, $item_id, 'retry', 0 );
		if ( 'exists' === $result ) {
			return array(
				'ok'      => true,
				'message' => 'A submission for this item is already queued.',
			);
		}
		if ( 'scheduled' !== $result ) {
			return new WP_Error( 'bt_schedule_failed', 'Could not queue the retry. Check Action Scheduler / WP-Cron and try again.' );
		}
		$this->log(
			'info',
			'BreakTopup manual retry queued.',
			array(
				'order_id' => $order_id,
				'item_id'  => $item_id,
				'status'   => $status,
			)
		);
		return array(
			'ok'      => true,
			'message' => 'Retry queued. Refresh in a moment to see the result.',
		);
	}

	/**
	 * Manual "Approve & retry" for a 409 price_changed item (same orderid, new price).
	 *
	 * @param int $order_id Order ID.
	 * @param int $item_id  Item ID.
	 * @return array|WP_Error
	 */
	public function approve_repriced( $order_id, $item_id ) {
		$order_id   = absint( $order_id );
		$item_id    = absint( $item_id );
		$lock       = $this->item_lock_name( $order_id, $item_id );
		$lock_token = $this->acquire_lock( $lock, self::LOCK_TTL );
		if ( false === $lock_token ) {
			return new WP_Error( 'bt_locked', 'Another BreakTopup operation is already running for this item. Try again shortly.' );
		}

		try {
			list( $order, $item, $err ) = $this->load_manual_item( $order_id, $item_id );
			if ( $err ) {
				return $err;
			}
			if ( ! $this->order_is_paid( $order ) ) {
				return new WP_Error( 'bt_not_paid', 'BreakTopup only submits items for paid orders (processing or completed).' );
			}
			if ( 'repriced_needs_review' !== $this->item_status( $item ) ) {
				return new WP_Error( 'bt_not_repriced', 'This item is not waiting for price approval.' );
			}

			$raw_new_cost = $item->get_meta( '_bt_new_cost_usd', true );
			$new_cost     = ( is_numeric( $raw_new_cost ) && is_finite( (float) $raw_new_cost ) ) ? round( max( 0.0, (float) $raw_new_cost ), 4 ) : 0.0;
			if ( $new_cost <= 0 ) {
				$bt_pid  = trim( (string) $item->get_meta( '_bt_product_id', true ) );
				$game_id = trim( (string) $item->get_meta( '_bt_game_id_snapshot', true ) );
				$pack_id = trim( (string) $item->get_meta( '_bt_pack_id', true ) );
				$fetched = $this->refresh_cost_from_api( $bt_pid, $game_id, $pack_id );
				if ( is_finite( $fetched ) && $fetched > 0 ) {
					$new_cost = round( $fetched, 4 );
					$item->update_meta_data( '_bt_new_cost_usd', $new_cost );
				}
			}
			if ( ! is_finite( $new_cost ) || $new_cost <= 0 ) {
				return new WP_Error( 'bt_no_new_cost', 'The latest BreakTopup price is not known yet. Sync prices (or check the API), then approve again.' );
			}
			if ( $this->has_pending_submit( $order_id, $item_id ) ) {
				return array(
					'ok'      => true,
					'message' => 'A submission for this item is already queued.',
				);
			}

			$orderid = trim( (string) $item->get_meta( '_bt_orderid', true ) );
			$item->update_meta_data( '_bt_cost_usd', $new_cost );
			$item->update_meta_data( '_bt_expected_price', $new_cost );
			$item->update_meta_data( '_bt_review_resolved', 'approved' );
			$item->save_meta_data();
			$this->add_note(
				$order,
				sprintf(
					'Price change approved for item "%s": retry queued with the same orderid %s at $%s per unit (nothing was charged on the refused attempt).',
					$item->get_name(),
					$orderid,
					$this->money( $new_cost )
				)
			);

			$result = $this->schedule_submit( $order_id, $item_id, 'approve', 0 );
			if ( 'exists' === $result ) {
				return array(
					'ok'      => true,
					'message' => 'A submission for this item is already queued.',
				);
			}
			if ( 'scheduled' !== $result ) {
				return new WP_Error( 'bt_schedule_failed', 'Could not queue the approved retry. Check Action Scheduler / WP-Cron and try again.' );
			}
			$this->log(
				'info',
				'BreakTopup repriced item approved; retry queued with same orderid.',
				array(
					'order_id' => $order_id,
					'item_id'  => $item_id,
					'orderid'  => $orderid,
					'new_cost' => $new_cost,
				)
			);
			return array(
				'ok'      => true,
				'message' => 'Repriced item approved. Retry queued with the same orderid.',
			);
		} finally {
			$this->release_lock( $lock, $lock_token );
		}
	}

	/**
	 * Manual "Mark failed" for a 409 price_changed item (no remote order exists).
	 *
	 * @param int $order_id Order ID.
	 * @param int $item_id  Item ID.
	 * @return array|WP_Error
	 */
	public function mark_failed_repriced( $order_id, $item_id ) {
		$order_id   = absint( $order_id );
		$item_id    = absint( $item_id );
		$lock       = $this->item_lock_name( $order_id, $item_id );
		$lock_token = $this->acquire_lock( $lock, self::LOCK_TTL );
		if ( false === $lock_token ) {
			return new WP_Error( 'bt_locked', 'Another BreakTopup operation is already running for this item. Try again shortly.' );
		}

		try {
			list( $order, $item, $err ) = $this->load_manual_item( $order_id, $item_id );
			if ( $err ) {
				return $err;
			}
			if ( 'repriced_needs_review' !== $this->item_status( $item ) ) {
				return new WP_Error( 'bt_not_repriced', 'This item is not waiting for price approval.' );
			}

			$item->update_meta_data( '_bt_review_resolved', 'marked_failed' );
			$this->unschedule_submit_actions( $order_id, $item_id );
			$this->mark_item_failed(
				$order,
				$item,
				'price_changed_rejected',
				'Admin declined the BreakTopup price change; no remote order was placed.',
				0,
				sprintf( 'BreakTopup item "%s" marked failed after a price change. No remote order was placed and nothing was charged.', $item->get_name() )
			);
			return array(
				'ok'      => true,
				'message' => 'Item marked failed. No remote order was placed.',
			);
		} finally {
			$this->release_lock( $lock, $lock_token );
		}
	}

	/**
	 * Automatically re-queue items paused in awaiting_balance once wallet funds recover.
	 *
	 * @param int $limit Max paid items to inspect per pass.
	 * @return int Number of items re-queued.
	 */
	public function retry_awaiting_balance_items( $limit = 15 ) {
		if ( ! $this->is_truthy( $this->setting( 'auto_retry_awaiting_balance', true ) ) ) {
			return 0;
		}
		if ( ! function_exists( 'wc_get_order' ) ) {
			return 0;
		}
		if ( class_exists( 'Breaktopup_API' ) && method_exists( 'Breaktopup_API', 'get_rate_limit_cooldown_remaining' ) ) {
			if ( Breaktopup_API::get_rate_limit_cooldown_remaining( 'orders' ) > 0 ) {
				return 0;
			}
		}
		global $wpdb;
		if ( ! $wpdb || ! is_object( $wpdb ) || empty( $wpdb->prefix ) ) {
			return 0;
		}

		$lock       = 'breaktopup_awaiting_balance_lock';
		$lock_token = $this->acquire_lock( $lock, 300 );
		if ( false === $lock_token ) {
			return 0;
		}

		try {
			$api_res = $this->api()->get_balance();
			if ( empty( $api_res['ok'] ) || ! isset( $api_res['data']['balance'] ) || ! is_numeric( $api_res['data']['balance'] ) ) {
				return 0;
			}
			$balance = (float) $api_res['data']['balance'];
			if ( ! is_finite( $balance ) || $balance <= 0.0 ) {
				return 0;
			}

			$items_tbl    = $wpdb->prefix . 'woocommerce_order_items';
			$itemmeta_tbl = $wpdb->prefix . 'woocommerce_order_itemmeta';
			$limit        = max( 1, min( 50, (int) $limit ) );
			$batch_size   = 50;
			$last_id      = 0;
			$inspected    = 0;
			$queued       = 0;
			$array_a      = defined( 'ARRAY_A' ) ? ARRAY_A : 'ARRAY_A';

			for ( $page = 0; $page < 10 && $inspected < $limit; $page++ ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT oi.order_id, oi.order_item_id
						FROM {$items_tbl} oi
						INNER JOIN {$itemmeta_tbl} im ON im.order_item_id = oi.order_item_id
						WHERE oi.order_item_type = 'line_item'
							AND im.meta_key = '_bt_status'
							AND im.meta_value = 'awaiting_balance'
							AND oi.order_item_id > %d
						ORDER BY oi.order_item_id ASC
						LIMIT %d",
						$last_id,
						$batch_size
					),
					$array_a
				);
				if ( ! is_array( $rows ) || empty( $rows ) ) {
					break;
				}

				foreach ( $rows as $row ) {
					$order_id = isset( $row['order_id'] ) ? (int) $row['order_id'] : 0;
					$item_id  = isset( $row['order_item_id'] ) ? (int) $row['order_item_id'] : 0;
					$last_id  = max( $last_id, $item_id );
					if ( $order_id <= 0 || $item_id <= 0 ) {
						continue;
					}
					$order = wc_get_order( $order_id );
					if ( ! $order || ! $this->order_is_paid( $order ) ) {
						continue;
					}
					$item = $this->get_order_item( $order, $item_id );
					if ( ! $item || $this->item_is_fully_refunded( $order, $item ) || 'awaiting_balance' !== $this->item_status( $item ) ) {
						continue;
					}
					$inspected++;

					$raw_cost = $item->get_meta( '_bt_cost_usd', true );
					$cost     = ( is_numeric( $raw_cost ) && is_finite( (float) $raw_cost ) ) ? (float) $raw_cost : 0.0;
					if ( $cost <= 0.0 ) {
						continue;
					}
					$qty  = max( 1, (int) $item->get_quantity() );
					$need = $cost * $qty;
					if ( $balance + 0.00001 < $need ) {
						continue;
					}
					if ( $this->has_pending_submit( $order_id, $item_id ) ) {
						continue;
					}
					$res = $this->schedule_submit( $order_id, $item_id, 'retry', 0 );
					if ( 'scheduled' === $res ) {
						$balance = max( 0.0, $balance - $need );
						$queued++;
						$this->add_note(
							$order,
							sprintf(
								'BreakTopup wallet balance recovered; automatically queued retry for item "%s".',
								$item->get_name()
							)
						);
					}
					if ( $inspected >= $limit ) {
						break;
					}
				}

				if ( count( $rows ) < $batch_size ) {
					break;
				}
			}

			return $queued;
		} finally {
			$this->release_lock( $lock, $lock_token );
		}
	}
}
