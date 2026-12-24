<?php
/**
 * BreakTopup Admin — order list column, order edit meta box, order AJAX actions,
 * shared admin assets and scoped admin notices.
 *
 * @package BreakTopup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Breaktopup_Admin
 */
class Breaktopup_Admin {

	/** @var Breaktopup_Admin|null */
	private static $instance = null;

	/**
	 * Per-order guard so the order list column content renders at most once per order,
	 * even when both legacy and HPOS column hooks fire on the same request.
	 *
	 * @var array<int|string,bool>
	 */
	private static $rendered_column_orders = array();

	/** @var bool Ensures the order action nonce field is printed only once per meta box render. */
	private $meta_box_nonce_rendered = false;

	/** @var array<string,string> Status slug => readable label. */
	private const STATUS_LABELS = array(
		'not_submitted'         => 'Not submitted',
		'queued'                => 'Queued',
		'submitting'            => 'Submitting',
		'awaiting_balance'      => 'Awaiting balance',
		'pending'               => 'Pending',
		'processing'            => 'Processing',
		'review'                => 'Review',
		'success'               => 'Success',
		'partial'               => 'Partial',
		'failed'                => 'Failed',
		'unknown'               => 'Unknown',
		'repriced_needs_review' => 'Price review',
	);

	/**
	 * Aggregation priority, worst / most informative first.
	 *
	 * @var string[]
	 */
	private const STATUS_PRIORITY = array(
		'failed',
		'repriced_needs_review',
		'awaiting_balance',
		'unknown',
		'partial',
		'review',
		'processing',
		'pending',
		'submitting',
		'queued',
		'success',
	);

	/** @var array<string,string> AJAX action key => Breaktopup_Order method. */
	private const AJAX_METHODS = array(
		'check'       => 'manual_check_status',
		'retry'       => 'manual_retry',
		'submit'      => 'manual_submit_now',
		'approve'     => 'approve_repriced',
		'mark_failed' => 'mark_failed_repriced',
	);

	/**
	 * Singleton.
	 *
	 * @return Breaktopup_Admin
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	private function __construct() {
		// Order list column: legacy CPT and HPOS list tables.
		add_filter( 'manage_edit-shop_order_columns', array( $this, 'add_order_column' ) );
		add_filter( 'woocommerce_shop_order_list_table_columns', array( $this, 'add_order_column' ) );
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( $this, 'add_order_column' ) );

		add_action( 'manage_shop_order_posts_custom_column', array( $this, 'render_legacy_order_column' ), 10, 2 );
		add_action( 'woocommerce_shop_order_list_table_custom_column', array( $this, 'render_hpos_order_column' ), 10, 2 );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( $this, 'render_hpos_order_column' ), 10, 2 );

		// Order edit meta box (legacy and HPOS screens).
		add_action( 'add_meta_boxes', array( $this, 'add_order_meta_box' ) );

		// Per-item order AJAX actions (nonce + capability checked inside each handler).
		add_action( 'wp_ajax_breaktopup_check_item_status', array( $this, 'ajax_check_item_status' ) );
		add_action( 'wp_ajax_breaktopup_retry_item', array( $this, 'ajax_retry_item' ) );
		add_action( 'wp_ajax_breaktopup_submit_item_now', array( $this, 'ajax_submit_item_now' ) );
		add_action( 'wp_ajax_breaktopup_approve_repriced', array( $this, 'ajax_approve_repriced' ) );
		add_action( 'wp_ajax_breaktopup_mark_failed', array( $this, 'ajax_mark_failed' ) );

		// Shared admin assets on BreakTopup settings and WooCommerce order screens.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// Scoped admin warnings (settings page + order screens only).
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
	}

	// ==================================================================
	// Order list column
	// ==================================================================

	/**
	 * Add the "BreakTopup" column header (idempotent across legacy and HPOS filters).
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_order_column( $columns ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		if ( isset( $columns['breaktopup_status'] ) ) {
			return $columns;
		}

		$new_columns = array();
		$inserted    = false;

		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$new_columns['breaktopup_status'] = 'BreakTopup';
				$inserted                         = true;
			}
		}

		if ( ! $inserted ) {
			$new_columns['breaktopup_status'] = 'BreakTopup';
		}

		return $new_columns;
	}

	/**
	 * Render the column on the legacy CPT orders list.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Order post ID.
	 */
	public function render_legacy_order_column( $column, $post_id ) {
		if ( 'breaktopup_status' !== $column ) {
			return;
		}
		$this->render_order_column( $this->normalize_order( $post_id ) );
	}

	/**
	 * Render the column on HPOS order list tables.
	 *
	 * @param string         $column Column key.
	 * @param WC_Order|mixed $order  Order object (or ID).
	 */
	public function render_hpos_order_column( $column, $order ) {
		if ( 'breaktopup_status' !== $column ) {
			return;
		}
		$this->render_order_column( $this->normalize_order( $order ) );
	}

	/**
	 * Output the aggregated BreakTopup badge for an order (at most once per order).
	 *
	 * @param WC_Order|object|null $order Order.
	 */
	private function render_order_column( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			return;
		}

		$order_id  = method_exists( $order, 'get_id' ) ? (int) $order->get_id() : 0;
		$guard_key = ( $order_id > 0 ) ? $order_id : 'obj_' . spl_object_id( $order );

		if ( isset( self::$rendered_column_orders[ $guard_key ] ) ) {
			return;
		}
		self::$rendered_column_orders[ $guard_key ] = true;

		$statuses = $this->collect_order_statuses( $order );
		if ( empty( $statuses ) ) {
			echo '<span class="breaktopup-muted breaktopup-col-empty" aria-label="No BreakTopup status">—</span>';
			return;
		}

		$primary = $this->primary_status( $statuses );
		$count   = count( $statuses );

		$counts = array_count_values( $statuses );
		$parts  = array();
		foreach ( $counts as $status => $n ) {
			$parts[] = $this->status_label( $status ) . ' ×' . (int) $n;
		}
		$summary = sprintf( '%d BreakTopup item(s): %s', $count, implode( ', ', $parts ) );

		echo '<span class="breaktopup-col-status" title="' . esc_attr( $summary ) . '">';
		echo $this->status_badge( $primary ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in status_badge().
		if ( $count > 1 ) {
			echo ' <span class="breaktopup-col-count">×' . esc_html( (string) $count ) . '</span>';
		}
		echo '</span>';
	}

	/**
	 * Collect non-empty, non-"not_submitted" BreakTopup statuses from order items.
	 *
	 * @param WC_Order|object $order Order.
	 * @return string[]
	 */
	private function collect_order_statuses( $order ) {
		$statuses = array();

		foreach ( $this->get_order_items_safe( $order ) as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
				continue;
			}
			$raw = $item->get_meta( '_bt_status', true );
			if ( ! is_scalar( $raw ) ) {
				continue;
			}
			$status = strtolower( trim( (string) $raw ) );
			if ( '' === $status || 'not_submitted' === $status ) {
				continue;
			}
			$statuses[] = $status;
		}

		return $statuses;
	}

	/**
	 * Pick the worst / most informative status from a list.
	 *
	 * @param string[] $statuses Raw statuses.
	 * @return string Status key.
	 */
	private function primary_status( $statuses ) {
		$priority  = array_flip( self::STATUS_PRIORITY );
		$best      = 'unknown';
		$best_rank = PHP_INT_MAX;

		foreach ( $statuses as $status ) {
			$key  = isset( self::STATUS_LABELS[ $status ] ) ? $status : 'unknown';
			$rank = isset( $priority[ $key ] ) ? (int) $priority[ $key ] : PHP_INT_MAX;
			if ( $rank < $best_rank ) {
				$best_rank = $rank;
				$best      = $key;
			}
		}

		return $best;
	}

	// ==================================================================
	// Order / item helpers and status badges
	// ==================================================================

	/**
	 * Normalize a WC_Order, WP_Post or numeric order ID to an order object.
	 *
	 * @param mixed $order_or_id Order object, post object or ID.
	 * @return WC_Order|object|null
	 */
	private function normalize_order( $order_or_id ) {
		if ( is_object( $order_or_id ) && method_exists( $order_or_id, 'get_items' ) && method_exists( $order_or_id, 'get_id' ) ) {
			return $order_or_id;
		}

		if ( $order_or_id instanceof WP_Post ) {
			return function_exists( 'wc_get_order' ) ? wc_get_order( $order_or_id->ID ) : null;
		}

		if ( is_numeric( $order_or_id ) ) {
			if ( ! function_exists( 'wc_get_order' ) ) {
				return null;
			}
			$order = wc_get_order( absint( $order_or_id ) );
			return $order ? $order : null;
		}

		return null;
	}

	/**
	 * Safely get order items via WC CRUD (HPOS-safe).
	 *
	 * @param WC_Order|object $order Order.
	 * @return array
	 */
	private function get_order_items_safe( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			return array();
		}
		try {
			$items = $order->get_items();
		} catch ( \Throwable $e ) {
			return array();
		}
		return is_array( $items ) ? $items : array();
	}

	/**
	 * Whether an order item carries BreakTopup meta.
	 *
	 * @param object $item Order item.
	 * @return bool
	 */
	private function is_bt_item( $item ) {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
			return false;
		}
		foreach ( array( '_bt_product_id', '_bt_status', '_bt_orderid' ) as $key ) {
			$value = $item->get_meta( $key, true );
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Read a scalar item meta value as a trimmed string.
	 *
	 * @param object $item Order item.
	 * @param string $key  Meta key.
	 * @return string
	 */
	private function meta_string( $item, $key ) {
		if ( ! is_object( $item ) || ! method_exists( $item, 'get_meta' ) ) {
			return '';
		}
		$value = $item->get_meta( $key, true );
		if ( is_string( $value ) ) {
			return trim( $value );
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return (string) $value;
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}
		return '';
	}

	/**
	 * Normalize a raw status to a known status key (empty => not_submitted, unknown => unknown).
	 *
	 * @param string $status Raw status.
	 * @return string
	 */
	private function normalize_status_key( $status ) {
		$raw = strtolower( trim( (string) $status ) );
		if ( '' === $raw ) {
			return 'not_submitted';
		}
		return isset( self::STATUS_LABELS[ $raw ] ) ? $raw : 'unknown';
	}

	/**
	 * Readable label for a raw status (known or unknown).
	 *
	 * @param string $status Raw status.
	 * @return string
	 */
	private function status_label( $status ) {
		$raw = strtolower( trim( (string) $status ) );
		if ( isset( self::STATUS_LABELS[ $raw ] ) ) {
			return self::STATUS_LABELS[ $raw ];
		}
		if ( '' === $raw ) {
			return self::STATUS_LABELS['not_submitted'];
		}
		return ucwords( str_replace( array( '_', '-' ), ' ', $raw ) );
	}

	/**
	 * Build an escaped status badge.
	 *
	 * @param string $status Raw status.
	 * @return string Escaped HTML.
	 */
	private function status_badge( $status ) {
		$raw   = strtolower( trim( (string) $status ) );
		$known = isset( self::STATUS_LABELS[ $raw ] );
		$key   = $known ? $raw : ( '' === $raw ? 'not_submitted' : 'unknown' );

		if ( $known ) {
			$label = self::STATUS_LABELS[ $raw ];
		} elseif ( '' === $raw ) {
			$label = self::STATUS_LABELS['not_submitted'];
		} else {
			$label = ucwords( str_replace( array( '_', '-' ), ' ', $raw ) );
		}

		$title = ( ! $known && '' !== $raw ) ? ' title="' . esc_attr( 'Unknown status: ' . $raw ) . '"' : '';

		return '<span class="breaktopup-badge breaktopup-badge-' . esc_attr( $key ) . '"' . $title . '>' . esc_html( $label ) . '</span>';
	}

	// ==================================================================
	// Order edit meta box
	// ==================================================================

	/**
	 * Register the BreakTopup meta box on legacy and HPOS order edit screens.
	 */
	public function add_order_meta_box() {
		if ( ! function_exists( 'add_meta_box' ) ) {
			return;
		}

		$screens = array( 'shop_order', 'wc-orders', 'woocommerce_page_wc-orders' );
		foreach ( $screens as $screen ) {
			add_meta_box(
				'breaktopup-order-meta',
				'BreakTopup Fulfillment',
				array( $this, 'render_meta_box' ),
				$screen,
				'normal',
				'high'
			);
		}
	}

	/**
	 * Render the BreakTopup Fulfillment meta box.
	 *
	 * @param WC_Order|WP_Post|int|null $post_or_order Order object, post object or order ID.
	 */
	public function render_meta_box( $post_or_order = null ) {
		$order = $this->normalize_order( $post_or_order );
		if ( ! $order || ! is_object( $order ) ) {
			echo '<p class="breaktopup-muted">Order not found.</p>';
			return;
		}

		$order_id = method_exists( $order, 'get_id' ) ? (int) $order->get_id() : 0;
		if ( $order_id > 0 && ! current_user_can( 'edit_shop_order', $order_id ) && ! current_user_can( 'edit_post', $order_id ) ) {
			echo '<p class="breaktopup-muted">You do not have permission to view this order.</p>';
			return;
		}

		$items = array();
		foreach ( $this->get_order_items_safe( $order ) as $item_id => $item ) {
			if ( $this->is_bt_item( $item ) ) {
				$items[ (int) $item_id ] = $item;
			}
		}

		if ( empty( $items ) ) {
			echo '<p class="breaktopup-muted">No BreakTopup items on this order.</p>';
			return;
		}

		$order_id = method_exists( $order, 'get_id' ) ? (int) $order->get_id() : 0;

		echo '<div class="breaktopup-order-meta" data-order-id="' . esc_attr( (string) $order_id ) . '">';
		foreach ( $items as $item_id => $item ) {
			$this->render_item_card( $order, (int) $item_id, $item );
		}
		echo '</div>';
	}

	/**
	 * Render one BreakTopup order item card.
	 *
	 * @param WC_Order|object $order   Order.
	 * @param int             $item_id Order item ID.
	 * @param object          $item    Order item.
	 */
	private function render_item_card( $order, $item_id, $item ) {
		$order_id = method_exists( $order, 'get_id' ) ? (int) $order->get_id() : 0;

		$product_id    = $this->meta_string( $item, '_bt_product_id' );
		$bt_name       = $this->meta_string( $item, '_bt_product_name' );
		$game_id       = $this->meta_string( $item, '_bt_game_id_snapshot' );
		$orderid       = $this->meta_string( $item, '_bt_orderid' );
		$remote_id     = $this->meta_string( $item, '_bt_remote_id' );
		$reference     = $this->meta_string( $item, '_bt_reference' );
		$status_raw    = $this->meta_string( $item, '_bt_status' );
		$status_key    = $this->normalize_status_key( $status_raw );
		$cost_usd      = $this->meta_string( $item, '_bt_cost_usd' );
		$expected      = $this->meta_string( $item, '_bt_expected_price' );
		$amount        = $this->meta_string( $item, '_bt_amount' );
		$refunded      = $this->meta_string( $item, '_bt_refunded_amount' );
		$old_cost      = $this->meta_string( $item, '_bt_old_cost_usd' );
		$new_cost      = $this->meta_string( $item, '_bt_new_cost_usd' );
		$review_reason = $this->meta_string( $item, '_bt_review_reason' );
		$error_code    = $this->meta_string( $item, '_bt_last_error_code' );
		$error_message = $this->meta_string( $item, '_bt_last_error_message' );
		$http_status   = $this->meta_string( $item, '_bt_last_http_status' );
		$submitted_at  = $this->meta_string( $item, '_bt_submitted_at' );
		$last_checked  = $this->meta_string( $item, '_bt_last_checked_at' );
		$remote_upd    = $this->meta_string( $item, '_bt_updated_at_remote' );
		$attempts      = $this->meta_string( $item, '_bt_attempt_count' );

		$item_name = method_exists( $item, 'get_name' ) ? trim( (string) $item->get_name() ) : '';
		if ( '' === $item_name ) {
			$item_name = ( '' !== $bt_name ) ? $bt_name : 'Item #' . $item_id;
		}
		$quantity = method_exists( $item, 'get_quantity' ) ? (int) $item->get_quantity() : 1;

		$card_class = 'breaktopup-item-card breaktopup-item-status-' . sanitize_html_class( $status_key );
		echo '<div class="' . esc_attr( $card_class ) . '" data-item-id="' . esc_attr( (string) $item_id ) . '" data-bt-status="' . esc_attr( $status_key ) . '">';

		// Header: item name + status badge.
		echo '<div class="breaktopup-item-header">';
		echo '<h3 class="breaktopup-item-title">' . esc_html( $item_name ) . ' <span class="breaktopup-item-id">#' . esc_html( (string) $item_id ) . '</span></h3>';
		echo '<div class="breaktopup-item-header-badges">' . $this->status_badge( $status_raw ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in status_badge().
		echo '</div>';

		// Prominent reference with copy button.
		if ( '' !== $reference ) {
			echo '<div class="breaktopup-reference-row">';
			echo '<span class="breaktopup-reference-label">Reference</span> ';
			echo '<code class="breaktopup-reference-value">' . esc_html( $reference ) . '</code> ';
			echo '<button type="button" class="button button-small breaktopup-copy" data-copy="' . esc_attr( $reference ) . '">Copy</button>';
			echo '</div>';
		}

		$rows = array();
		$rows[] = array( 'BreakTopup product ID', $this->code_or_dash( $product_id ) );
		if ( '' !== $game_id ) {
			$rows[] = array( 'Game ID', $this->code_or_dash( $game_id ) );
		}
		$rows[] = array( 'BreakTopup product', '' !== $bt_name ? esc_html( $bt_name ) : $this->dash() );
		$rows[] = array( 'Order ID (orderid)', $this->code_or_dash( $orderid ) );
		$rows[] = array( 'Remote ID', $this->code_or_dash( $remote_id ) );
		$rows[] = array( 'Status', $this->status_badge( $status_raw ) );
		$rows[] = array( 'Quantity', esc_html( (string) max( 0, $quantity ) ) );
		$rows[] = array( 'Cost USD (per unit)', $this->usd_or_dash( $cost_usd ) );
		$rows[] = array( 'Expected price USD (per unit)', $this->usd_or_dash( $expected ) );
		$rows[] = array( 'Amount USD', $this->usd_or_dash( $amount ) );
		$rows[] = array( 'Refunded USD', $this->usd_or_dash( $refunded ) );

		if ( '' !== $old_cost || '' !== $new_cost ) {
			$rows[] = array( 'Old cost USD', $this->usd_or_dash( $old_cost ) );
			$rows[] = array( 'New cost USD', $this->usd_or_dash( $new_cost ) );
		}
		if ( '' !== $review_reason ) {
			$rows[] = array( 'Review reason', '<code class="breaktopup-review-reason">' . esc_html( $review_reason ) . '</code>' );
		}

		// Player fields: only when non-empty.
		$player_fields = array(
			'_bt_userid'       => 'Player ID (userid)',
			'_bt_zoneid'       => 'Zone / Server (zoneid)',
			'_bt_charname'     => 'Character name',
			'_bt_player_email' => 'Player email',
			'_bt_username'     => 'Player name (lookup)',
		);
		foreach ( $player_fields as $meta_key => $label ) {
			$value = $this->meta_string( $item, $meta_key );
			if ( '' !== $value ) {
				$rows[] = array( $label, esc_html( $value ) );
			}
		}

		// Last error details: only when at least one is present.
		if ( '' !== $error_code || '' !== $error_message || '' !== $http_status ) {
			if ( '' !== $error_code ) {
				$rows[] = array( 'Last error code', '<code class="breaktopup-error-code">' . esc_html( $error_code ) . '</code>' );
			}
			if ( '' !== $error_message ) {
				$rows[] = array( 'Last error message', '<span class="breaktopup-error-message">' . esc_html( $error_message ) . '</span>' );
			}
			if ( '' !== $http_status ) {
				$rows[] = array( 'Last HTTP status', '<code class="breaktopup-http-status">' . esc_html( $http_status ) . '</code>' );
			}
		}

		$rows[] = array( 'Submitted at', $this->ts_or_dash( $submitted_at ) );
		$rows[] = array( 'Last checked', $this->ts_or_dash( $last_checked ) );
		$rows[] = array( 'Updated at (remote)', $this->ts_or_dash( $remote_upd ) );
		$rows[] = array( 'Attempts', '' !== $attempts ? esc_html( $attempts ) : $this->dash() );

		echo '<table class="widefat striped breaktopup-item-table" role="presentation"><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><th scope="row">' . esc_html( $row[0] ) . '</th><td>' . $row[1] . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Value HTML escaped when built.
		}
		echo '</tbody></table>';

		// Delivered codes: admin always sees each code whole, fully escaped. Never logged.
		$codes = $this->parse_codes( $this->meta_string( $item, '_bt_codes_json' ) );
		if ( ! empty( $codes ) ) {
			echo '<div class="breaktopup-item-codes">';
			echo '<h4 class="breaktopup-codes-title">Delivered codes (' . esc_html( (string) count( $codes ) ) . ')</h4>';
			foreach ( $codes as $code ) {
				echo '<div class="breaktopup-code-item"><code class="breaktopup-code-full">' . esc_html( $code ) . '</code></div>';
			}
			echo '</div>';
		}

		// Repriced notice.
		if ( 'repriced_needs_review' === $status_key ) {
			echo '<div class="notice notice-warning inline breaktopup-inline-notice breaktopup-reprice-notice"><p><strong>Price changed.</strong> Nothing has been charged for this attempt. Approve the new price to retry with the same order ID, or mark the item failed / refund.</p></div>';
		}

		// Action buttons.
		$action_buttons = array();
		if ( '' !== $orderid && ! in_array( $status_key, array( 'repriced_needs_review', 'awaiting_balance', 'queued', 'not_submitted' ), true ) ) {
			$action_buttons[] = array( 'check', 'Check status', 'breaktopup-order-action breaktopup-btn breaktopup-btn-check button button-small' );
		}
		if ( in_array( $status_key, array( 'failed', 'awaiting_balance' ), true ) ) {
			$action_buttons[] = array( 'retry', 'Retry', 'breaktopup-order-action breaktopup-btn breaktopup-btn-retry button button-small' );
		}
		if ( in_array( $status_key, array( 'not_submitted', 'queued', 'awaiting_balance' ), true ) ) {
			$action_buttons[] = array( 'submit', 'Submit now', 'breaktopup-order-action breaktopup-btn breaktopup-btn-submit button button-small button-primary' );
		}
		if ( 'repriced_needs_review' === $status_key ) {
			$action_buttons[] = array( 'approve', 'Approve & retry', 'breaktopup-order-action breaktopup-btn breaktopup-btn-approve button button-small button-primary' );
			$action_buttons[] = array( 'mark_failed', 'Mark failed / refund', 'breaktopup-order-action breaktopup-btn breaktopup-btn-mark-failed breaktopup-btn-danger button button-small' );
		}

		if ( ! empty( $action_buttons ) ) {
			echo '<div class="breaktopup-item-actions">';
			foreach ( $action_buttons as $button ) {
				echo '<button type="button" class="' . esc_attr( $button[2] ) . '"'
					. ' data-action="' . esc_attr( $button[0] ) . '"'
					. ' data-order-id="' . esc_attr( (string) $order_id ) . '"'
					. ' data-item-id="' . esc_attr( (string) $item_id ) . '">'
					. esc_html( $button[1] ) . '</button> ';
			}
			echo '<span class="breaktopup-order-action-status" role="status" aria-live="polite"></span>';
			echo '</div>';
		}

		echo '</div>';
	}

	// ==================================================================
	// Formatting helpers
	// ==================================================================

	/**
	 * Parse stored JSON codes defensively. Accepts JSON array of strings or objects with a "code" key.
	 *
	 * @param mixed $raw Raw meta value.
	 * @return string[] Whole code strings.
	 */
	private function parse_codes( $raw ) {
		if ( is_array( $raw ) ) {
			$decoded = $raw;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
			if ( strlen( $raw ) > 65536 ) {
				return array();
			}
			$decoded = json_decode( $raw, true, 4 );
			if ( is_string( $decoded ) ) {
				if ( strlen( $decoded ) > 65536 ) {
					return array();
				}
				// In case the JSON was double-encoded.
				$decoded = json_decode( $decoded, true, 4 );
			}
		} else {
			return array();
		}

		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$codes = array();
		foreach ( $decoded as $code ) {
			if ( count( $codes ) >= 500 ) {
				break;
			}
			if ( is_string( $code ) || is_int( $code ) || is_float( $code ) ) {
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

		return $codes;
	}

	/**
	 * Format a USD amount. Returns '' when missing or non-numeric.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function format_usd( $value ) {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return '';
		}
		$amount = (float) $value;
		if ( abs( $amount - round( $amount, 2 ) ) < 0.00001 ) {
			return '$' . number_format( $amount, 2, '.', '' );
		}
		return '$' . rtrim( rtrim( number_format( $amount, 4, '.', '' ), '0' ), '.' );
	}

	/**
	 * Format a stored timestamp (ISO 8601 or unix seconds) as UTC. Returns '' when missing.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function format_timestamp( $value ) {
		if ( null === $value || '' === $value ) {
			return '';
		}
		if ( is_numeric( $value ) ) {
			$ts = (int) $value;
			return ( $ts > 0 ) ? gmdate( 'Y-m-d H:i:s', $ts ) . ' UTC' : '';
		}
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		$ts = strtotime( $value );
		if ( false === $ts ) {
			return $value;
		}
		return gmdate( 'Y-m-d H:i:s', $ts ) . ' UTC';
	}

	/**
	 * Muted em dash placeholder.
	 *
	 * @return string
	 */
	private function dash() {
		return '<span class="breaktopup-muted">—</span>';
	}

	/**
	 * Escaped <code> value or dash.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private function code_or_dash( $value ) {
		$value = trim( (string) $value );
		return '' !== $value ? '<code>' . esc_html( $value ) . '</code>' : $this->dash();
	}

	/**
	 * Escaped USD value or dash.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private function usd_or_dash( $value ) {
		$formatted = $this->format_usd( $value );
		return '' !== $formatted ? '<span class="breaktopup-usd">' . esc_html( $formatted ) . '</span>' : $this->dash();
	}

	/**
	 * Escaped timestamp value or dash.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private function ts_or_dash( $value ) {
		$formatted = $this->format_timestamp( $value );
		return '' !== $formatted ? '<span class="breaktopup-ts">' . esc_html( $formatted ) . '</span>' : $this->dash();
	}

	// ==================================================================
	// AJAX handlers
	// ==================================================================

	/**
	 * AJAX: check the current remote status for one order item.
	 */
	public function ajax_check_item_status() {
		$this->handle_order_ajax( 'check' );
	}

	/**
	 * AJAX: retry a failed / awaiting-balance order item.
	 */
	public function ajax_retry_item() {
		$this->handle_order_ajax( 'retry' );
	}

	/**
	 * AJAX: submit an order item to BreakTopup immediately.
	 */
	public function ajax_submit_item_now() {
		$this->handle_order_ajax( 'submit' );
	}

	/**
	 * AJAX: approve a repriced item and retry with the same order ID.
	 */
	public function ajax_approve_repriced() {
		$this->handle_order_ajax( 'approve' );
	}

	/**
	 * AJAX: mark a repriced item failed without charging.
	 */
	public function ajax_mark_failed() {
		$this->handle_order_ajax( 'mark_failed' );
	}

	/**
	 * Shared AJAX dispatcher for per-item order actions.
	 *
	 * @param string $action Action key (see AJAX_METHODS).
	 */
	private function handle_order_ajax( $action ) {
		check_ajax_referer( 'breaktopup_order_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to manage BreakTopup orders.' ), 403 );
		}

		if ( ! isset( self::AJAX_METHODS[ $action ] ) ) {
			wp_send_json_error( array( 'message' => 'Unknown BreakTopup order action.' ), 400 );
		}

		$order_id = ( isset( $_POST['order_id'] ) && is_scalar( $_POST['order_id'] ) ) ? absint( wp_unslash( (string) $_POST['order_id'] ) ) : 0;
		$item_id  = ( isset( $_POST['item_id'] ) && is_scalar( $_POST['item_id'] ) ) ? absint( wp_unslash( (string) $_POST['item_id'] ) ) : 0;

		if ( $order_id <= 0 || $item_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'Missing or invalid order ID or item ID.' ), 400 );
		}

		if ( ! current_user_can( 'edit_shop_order', $order_id ) && ! current_user_can( 'edit_post', $order_id ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to manage this order.' ), 403 );
		}

		if ( ! function_exists( 'wc_get_order' ) ) {
			wp_send_json_error( array( 'message' => 'WooCommerce order functions are unavailable.' ), 500 );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			wp_send_json_error( array( 'message' => 'Order not found.' ), 404 );
		}

		$item = null;
		foreach ( $this->get_order_items_safe( $order ) as $candidate_id => $candidate ) {
			if ( (int) $candidate_id === $item_id && is_object( $candidate ) && method_exists( $candidate, 'get_meta' ) ) {
				$item = $candidate;
				break;
			}
		}

		if ( ! $item ) {
			wp_send_json_error( array( 'message' => 'Order item not found on this order.' ), 404 );
		}

		if ( ! $this->is_bt_item( $item ) ) {
			wp_send_json_error( array( 'message' => 'This order item is not a BreakTopup item.' ), 400 );
		}

		if ( ! class_exists( 'Breaktopup_Order' ) || ! method_exists( 'Breaktopup_Order', 'instance' ) ) {
			wp_send_json_error( array( 'message' => 'BreakTopup order engine is not available.' ), 500 );
		}

		$engine = Breaktopup_Order::instance();
		$method = self::AJAX_METHODS[ $action ];

		if ( ! is_object( $engine ) || ! method_exists( $engine, $method ) ) {
			wp_send_json_error( array( 'message' => 'This BreakTopup order action is not available right now.' ), 500 );
		}

		try {
			$result = $engine->$method( $order_id, $item_id );
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => 'Unexpected error while running the BreakTopup order action.' ), 500 );
		}

		if ( is_wp_error( $result ) ) {
			$message = $result->get_error_message();
			if ( ! is_string( $message ) || '' === trim( $message ) ) {
				$message = 'BreakTopup order action failed.';
			}
			wp_send_json_error( array( 'message' => sanitize_text_field( $message ) ) );
		}

		if ( is_array( $result ) ) {
			$message = ( isset( $result['message'] ) && is_scalar( $result['message'] ) ) ? sanitize_text_field( (string) $result['message'] ) : '';
			if ( empty( $result['ok'] ) ) {
				wp_send_json_error( array( 'message' => '' !== $message ? $message : 'BreakTopup order action failed.' ) );
			}
			wp_send_json_success( array( 'message' => '' !== $message ? $message : 'Done.' ) );
		}

		if ( true === $result ) {
			wp_send_json_success( array( 'message' => 'Done.' ) );
		}

		wp_send_json_error( array( 'message' => 'BreakTopup order action returned an unexpected response.' ) );
	}

	// ==================================================================
	// Assets
	// ==================================================================

	/**
	 * Enqueue the shared admin CSS/JS on BreakTopup settings and WooCommerce order screens.
	 *
	 * The order-action nonce object is localized only on order screens; the settings
	 * screen localizes its own BreaktopupSettings object.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_assets( $hook_suffix = '' ) {
		$context = $this->current_context();
		if ( '' === $context ) {
			return;
		}

		$version = defined( 'BREAKTOPUP_VERSION' ) ? BREAKTOPUP_VERSION : '1.0.0';
		$base    = defined( 'BREAKTOPUP_PLUGIN_URL' ) ? BREAKTOPUP_PLUGIN_URL : plugin_dir_url( dirname( __FILE__ ) );
		$base    = trailingslashit( $base );
		$css_ver = ( defined( 'BREAKTOPUP_PLUGIN_DIR' ) && file_exists( BREAKTOPUP_PLUGIN_DIR . 'assets/css/admin.css' ) ) ? $version . '.' . filemtime( BREAKTOPUP_PLUGIN_DIR . 'assets/css/admin.css' ) : $version;
		$js_ver  = ( defined( 'BREAKTOPUP_PLUGIN_DIR' ) && file_exists( BREAKTOPUP_PLUGIN_DIR . 'assets/js/admin.js' ) ) ? $version . '.' . filemtime( BREAKTOPUP_PLUGIN_DIR . 'assets/js/admin.js' ) : $version;

		wp_enqueue_style(
			'breaktopup-admin',
			$base . 'assets/css/admin.css',
			array(),
			$css_ver
		);

		wp_enqueue_script(
			'breaktopup-admin',
			$base . 'assets/js/admin.js',
			array(),
			$js_ver,
			true
		);

		if ( 'order' === $context ) {
			wp_localize_script(
				'breaktopup-admin',
				'BreaktopupOrderAdmin',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( 'breaktopup_order_nonce' ),
				)
			);
		}
	}

	// ==================================================================
	// Admin notices
	// ==================================================================

	/**
	 * Show configuration warnings only to shop managers on BreakTopup settings and order screens.
	 */
	public function admin_notices() {
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		if ( '' === $this->current_context() ) {
			return;
		}

		$api_key         = trim( (string) $this->get_setting( 'api_key', '' ) );
		$webhook_secret  = trim( (string) $this->get_setting( 'webhook_secret', '' ) );
		$last_webhook_at = trim( (string) $this->get_setting( 'last_webhook_at', '' ) );

		$settings_url = admin_url( 'admin.php?page=breaktopup-settings' );
		$notices      = array();

		if ( '' === $api_key ) {
			$notices[] = array(
				'message' => 'API key is missing. Add your BreakTopup API key so paid orders can be submitted for fulfillment.',
				'url'     => add_query_arg( 'tab', 'connection', $settings_url ),
				'link'    => 'Add API key',
			);
		}

		if ( '' !== $api_key && '' === $webhook_secret ) {
			$notices[] = array(
				'message' => 'Webhook signing secret is missing. Add the whole whsec_… secret from the BreakTopup dashboard so signed order.updated webhooks are accepted.',
				'url'     => add_query_arg( 'tab', 'orders', $settings_url ),
				'link'    => 'Add webhook secret',
			);
		}

		if ( ! $this->is_action_scheduler_available() ) {
			$message = 'Action Scheduler is unavailable. BreakTopup is falling back to WP-Cron for order submission, status polling, and price sync.';
			if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
				$message .= ' WP-Cron is disabled (DISABLE_WP_CRON); add a real server cron that calls wp-cron.php, or these background tasks will not run.';
			} else {
				$message .= ' Keep wp-cron.php reachable so background tasks run on time.';
			}
			$notices[] = array(
				'message' => $message,
				'url'     => add_query_arg( 'tab', 'diagnostics', $settings_url ),
				'link'    => 'View diagnostics',
			);
		}

		if ( '' !== $webhook_secret && '' === $last_webhook_at ) {
			$notices[] = array(
				'message' => 'Webhook signing secret is saved, but no BreakTopup webhook has been received yet. Send a test event from the BreakTopup dashboard to confirm the webhook URL and secret.',
				'url'     => add_query_arg( 'tab', 'orders', $settings_url ),
				'link'    => 'Webhook settings',
			);
		}

		foreach ( $notices as $notice ) {
			echo '<div class="notice notice-warning breaktopup-admin-notice"><p><strong>BreakTopup:</strong> ' . esc_html( $notice['message'] );
			if ( ! empty( $notice['url'] ) ) {
				echo ' <a href="' . esc_url( $notice['url'] ) . '">' . esc_html( $notice['link'] ) . '</a>';
			}
			echo '</p></div>';
		}
	}

	// ==================================================================
	// Context / settings helpers
	// ==================================================================

	/**
	 * Detect which BreakTopup-relevant admin screen is current.
	 *
	 * @return string 'settings' | 'order' | ''
	 */
	private function current_context() {
		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_id = ( is_object( $screen ) && isset( $screen->id ) ) ? (string) $screen->id : '';
		$base      = ( is_object( $screen ) && isset( $screen->base ) ) ? (string) $screen->base : '';

		$page = '';
		if ( isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
			$page = sanitize_key( wp_unslash( (string) $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		$post_type = '';
		if ( isset( $_GET['post_type'] ) && is_scalar( $_GET['post_type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
			$post_type = sanitize_key( wp_unslash( (string) $_GET['post_type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		// BreakTopup settings page (WooCommerce submenu).
		if ( 'breaktopup-settings' === $page || false !== strpos( $screen_id, 'breaktopup-settings' ) || 'woocommerce_page_breaktopup' === $screen_id ) {
			return 'settings';
		}

		// Legacy + HPOS order screens (edit and list).
		$order_screen_ids = array(
			'shop_order',
			'wc-orders',
			'woocommerce_page_wc-orders',
			'edit-shop_order',
		);
		if ( in_array( $screen_id, $order_screen_ids, true ) ) {
			return 'order';
		}
		if ( 'wc-orders' === $page ) {
			return 'order';
		}
		if ( 'shop_order' === $post_type && in_array( $base, array( 'edit', 'post' ), true ) ) {
			return 'order';
		}

		return '';
	}

	/**
	 * Read a BreakTopup setting through the Settings class, with a raw option fallback.
	 *
	 * @param string $key     Setting key without the breaktopup_ prefix.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	private function get_setting( $key, $default = '' ) {
		if ( class_exists( 'Breaktopup_Settings' ) && method_exists( 'Breaktopup_Settings', 'instance' ) ) {
			$settings = Breaktopup_Settings::instance();
			if ( is_object( $settings ) && method_exists( $settings, 'get' ) ) {
				$value = $settings->get( $key, $default );
				return ( null === $value ) ? $default : $value;
			}
		}
		return get_option( 'breaktopup_' . $key, $default );
	}

	/**
	 * Whether Action Scheduler entry points appear to be available.
	 *
	 * @return bool
	 */
	private function is_action_scheduler_available() {
		return function_exists( 'as_schedule_single_action' )
			|| function_exists( 'as_enqueue_async_action' )
			|| class_exists( 'ActionScheduler' )
			|| class_exists( 'ActionScheduler_Store' );
	}
}
