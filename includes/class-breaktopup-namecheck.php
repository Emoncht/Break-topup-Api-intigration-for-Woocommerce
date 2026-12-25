<?php
/**
 * BreakTopup Name Check — public player-check AJAX for the product page and
 * admin helper methods for the /name-check* endpoints.
 *
 * @package BreakTopup_API
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Breaktopup_Namecheck {

	const RL_MAX_CHECKS        = 10;
	const RL_GLOBAL_MAX_CHECKS = 15;
	const RL_WINDOW_SECS       = 60;
	const CACHE_TTL_SECS       = 300;

	/** @var Breaktopup_Namecheck|null */
	private static $instance = null;

	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_breaktopup_check_player', array( $this, 'ajax_check_player' ) );
		add_action( 'wp_ajax_nopriv_breaktopup_check_player', array( $this, 'ajax_check_player' ) );
	}

	// ==================================================================
	// Helpers
	// ==================================================================

	private function api() {
		return class_exists( 'Breaktopup_API' ) ? Breaktopup_API::instance() : null;
	}

	private function log( $level, $message, $context = array() ) {
		if ( class_exists( 'Breaktopup_Logger' ) && method_exists( 'Breaktopup_Logger', 'log' ) ) {
			Breaktopup_Logger::log( $level, $message, $context );
		}
	}

	private function normalized_error( $code, $message, $status = 0 ) {
		return array(
			'ok'          => false,
			'status'      => (int) $status,
			'data'        => null,
			'code'        => (string) $code,
			'message'     => (string) $message,
			'retry_after' => null,
			'headers'     => array(),
			'raw'         => '',
		);
	}

	private function normalize_response( $result ) {
		$defaults = array(
			'ok'          => false,
			'status'      => 0,
			'data'        => null,
			'code'        => null,
			'message'     => '',
			'retry_after' => null,
			'headers'     => array(),
			'raw'         => '',
		);
		if ( ! is_array( $result ) ) {
			$defaults['message'] = 'Unexpected API response.';
			return $defaults;
		}
		$out = array_merge( $defaults, array_intersect_key( $result, $defaults ) );

		$out['ok']          = (bool) $out['ok'];
		$out['status']      = (int) $out['status'];
		$out['data']        = is_array( $out['data'] ) ? $out['data'] : null;
		$out['code']        = ( null === $out['code'] || '' === $out['code'] ) ? null : (string) $out['code'];
		$out['message']     = is_scalar( $out['message'] ) ? (string) $out['message'] : '';
		$out['retry_after'] = ( null === $out['retry_after'] || '' === $out['retry_after'] ) ? null : (int) $out['retry_after'];
		$out['headers']     = is_array( $out['headers'] ) ? $out['headers'] : array();
		$out['raw']         = is_scalar( $out['raw'] ) ? (string) $out['raw'] : '';

		return $out;
	}

	private function request( $method, $path, $body = null ) {
		$api = $this->api();
		if ( ! $api ) {
			return $this->normalized_error( 'api_unavailable', 'API client is not available.', 0 );
		}
		return $this->normalize_response( $api->request( $method, $path, $body ) );
	}

	private function clean_text( $raw, $max = 60 ) {
		$value = is_scalar( $raw ) ? (string) $raw : '';
		$value = preg_replace( '/[\x00-\x1F\x7F]|[\x{200B}-\x{200D}\x{FEFF}]/u', '', $value );
		$value = trim( sanitize_text_field( $value ) );
		$len   = function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
		if ( $len > $max ) {
			$value = function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
		}
		return $value;
	}

	private function sanitize_product_id( $raw ) {
		return strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', (string) $raw ) );
	}

	private function has_invisible_chars( $value ) {
		$matched = preg_match( '/[\x00-\x1F\x7F]|[\x{0080}-\x{009F}]|[\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', (string) $value );
		return false === $matched || 1 === $matched;
	}

	private function is_mapped_published_product( $product_id ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				LEFT JOIN {$wpdb->posts} parent ON parent.ID = p.post_parent
				WHERE pm.meta_key = '_bt_product_id'
					AND pm.meta_value = %s
					AND p.post_status = 'publish'
					AND (
						p.post_type = 'product'
						OR ( p.post_type = 'product_variation' AND parent.ID IS NOT NULL AND parent.post_status = 'publish' )
					)
				LIMIT 1",
				(string) $product_id
			)
		);
		return ! empty( $found );
	}

	private function increment_rate_counter( $key, $window_id, $limit ) {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_incr' ) ) {
			$cache_key = $key . '_' . $window_id;
			wp_cache_add( $cache_key, 0, 'breaktopup_rl', self::RL_WINDOW_SECS + 5 );
			$new_val = wp_cache_incr( $cache_key, 1, 'breaktopup_rl' );
			return false === $new_val || (int) $new_val <= (int) $limit;
		}

		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return true;
		}

		$option_name = 'breaktopup_rl_' . $key;
		$row_val     = $window_id . ':1';
		$inserted    = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$option_name,
				$row_val
			)
		);
		if ( 1 === (int) $inserted ) {
			return true;
		}

		// Reset if the stored window is older than the current window.
		$prefix_like = $wpdb->esc_like( $window_id . ':' ) . '%';
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options}
				SET option_value = %s
				WHERE option_name = %s
					AND option_value NOT LIKE %s",
				$window_id . ':0',
				$option_name,
				$prefix_like
			)
		);

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options}
				SET option_value = CONCAT(%s, ':', CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) + 1)
				WHERE option_name = %s
					AND option_value LIKE %s
					AND CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) < %d",
				(string) $window_id,
				$option_name,
				$prefix_like,
				(int) $limit
			)
		);

		return 1 === (int) $updated;
	}

	private function check_rate_limit( $ip ) {
		$window_id = (int) floor( time() / self::RL_WINDOW_SECS );
		if ( ! $this->increment_rate_counter( 'global', $window_id, self::RL_GLOBAL_MAX_CHECKS ) ) {
			return false;
		}
		$ip_hash = substr( hash( 'sha256', (string) $ip ), 0, 24 );
		if ( ! $this->increment_rate_counter( 'ip_' . $ip_hash, $window_id, self::RL_MAX_CHECKS ) ) {
			return false;
		}
		return true;
	}

	private function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return '' !== $ip ? $ip : '0.0.0.0';
	}

	// ==================================================================
	// Frontend AJAX: breaktopup_check_player
	// ==================================================================

	public function ajax_check_player() {
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' !== strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) ) {
			wp_send_json_error( array( 'message' => 'Method not allowed.' ), 405 );
		}

		if ( ! check_ajax_referer( 'breaktopup_check_player', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => 'Security check failed. Please reload the page and try again.' ), 403 );
		}

		if ( class_exists( 'Breaktopup_Settings' ) && method_exists( 'Breaktopup_Settings', 'instance' ) ) {
			if ( ! Breaktopup_Settings::instance()->get( 'enable_player_check', true ) ) {
				wp_send_json_error( array( 'message' => 'Player name check is currently disabled.' ), 403 );
			}
		}

		$raw_product_id = isset( $_POST['productId'] ) && is_scalar( $_POST['productId'] ) ? trim( (string) wp_unslash( $_POST['productId'] ) ) : '';
		if ( ! preg_match( '/^[A-Za-z0-9]{5}$/', $raw_product_id ) ) {
			wp_send_json_error( array( 'message' => 'A valid product is required for player check.' ), 400 );
		}
		$product_id = $this->sanitize_product_id( $raw_product_id );
		if ( ! $this->is_mapped_published_product( $product_id ) ) {
			wp_send_json_error( array( 'message' => 'A valid product is required for player check.' ), 400 );
		}

		$userid_raw = isset( $_POST['userid'] ) && is_scalar( $_POST['userid'] ) ? trim( (string) wp_unslash( $_POST['userid'] ) ) : '';
		if ( '' === $userid_raw ) {
			wp_send_json_error( array( 'message' => 'Please enter your player ID first.' ), 400 );
		}
		$userid_len = function_exists( 'mb_strlen' ) ? mb_strlen( $userid_raw ) : strlen( $userid_raw );
		if ( $userid_len > 60 || false !== strpos( $userid_raw, '|' ) || $this->has_invisible_chars( $userid_raw ) ) {
			wp_send_json_error( array( 'message' => 'Please check the player ID and try again.' ), 400 );
		}
		$userid = $this->clean_text( $userid_raw, 60 );
		if ( '' === $userid ) {
			wp_send_json_error( array( 'message' => 'Please enter your player ID first.' ), 400 );
		}

		$zoneid_raw   = isset( $_POST['zoneid'] ) && is_scalar( $_POST['zoneid'] ) ? trim( (string) wp_unslash( $_POST['zoneid'] ) ) : '';
		$zoneid_len   = function_exists( 'mb_strlen' ) ? mb_strlen( $zoneid_raw ) : strlen( $zoneid_raw );
		if ( '' !== $zoneid_raw && ( $zoneid_len > 60 || false !== strpos( $zoneid_raw, '|' ) || $this->has_invisible_chars( $zoneid_raw ) ) ) {
			wp_send_json_error( array( 'message' => 'Please check the zone / server ID and try again.' ), 400 );
		}
		$zoneid = $this->clean_text( $zoneid_raw, 60 );

		$charname_raw = isset( $_POST['charname'] ) && is_scalar( $_POST['charname'] ) ? trim( (string) wp_unslash( $_POST['charname'] ) ) : '';
		$charname_len = function_exists( 'mb_strlen' ) ? mb_strlen( $charname_raw ) : strlen( $charname_raw );
		if ( '' !== $charname_raw && ( $charname_len > 60 || false !== strpos( $charname_raw, '|' ) || $this->has_invisible_chars( $charname_raw ) ) ) {
			wp_send_json_error( array( 'message' => 'Please check the character name and try again.' ), 400 );
		}
		$charname = $this->clean_text( $charname_raw, 60 );

		$payload = array(
			'productId' => $product_id,
			'userid'    => $userid,
		);
		if ( '' !== $zoneid ) {
			$payload['zoneid'] = $zoneid;
		}
		if ( '' !== $charname ) {
			$payload['charname'] = $charname;
		}

		$cache_key = 'breaktopup_nc_cache_' . hash( 'sha256', wp_json_encode( $payload ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			wp_send_json_success( $cached );
		}

		// Atomic fixed-window rate limit (global + per-IP).
		if ( ! $this->check_rate_limit( $this->client_ip() ) ) {
			wp_send_json_error( array( 'message' => 'Too many checks, try again shortly.' ), 429 );
		}

		$api = $this->api();
		if ( ! $api || ! method_exists( $api, 'check_player' ) ) {
			$this->log( 'warning', 'Name check unavailable: API client missing.', array( 'status' => 0 ) );
			wp_send_json_error(
				array(
					'message' => 'Player check is temporarily unavailable. You can still add the item to your cart and continue.',
				),
				200
			);
		}

		$result = $this->normalize_response( $api->check_player( $payload ) );
		$status = (int) $result['status'];
		$code   = null !== $result['code'] ? (string) $result['code'] : '';

		if ( empty( $result['ok'] ) ) {
			$this->log(
				'warning',
				'Name check request failed.',
				array(
					'status' => $status,
					'code'   => $code,
				)
			);

			if ( 429 === $status ) {
				wp_send_json_error(
					array(
						'message' => 'Too many checks, try again shortly.',
					),
					429
				);
			}

			wp_send_json_error(
				array(
					'message' => 'Player check is temporarily unavailable. You can still add the item to your cart and continue.',
				),
				200
			);
		}

		$data = is_array( $result['data'] ) ? $result['data'] : array();

		// Lookup not possible for this game — customer may still order.
		if ( ! empty( $data['unavailable'] ) ) {
			$response_data = array(
				'found'     => false,
				'available' => false,
				'username'  => '',
				'message'   => 'Player lookup is not available for this game. Double-check the ID before ordering.',
			);
			set_transient( $cache_key, $response_data, self::CACHE_TTL_SECS );
			wp_send_json_success( $response_data );
		}

		if ( ! empty( $data['success'] ) ) {
			$username      = isset( $data['username'] ) && is_scalar( $data['username'] ) ? sanitize_text_field( (string) $data['username'] ) : '';
			$response_data = array(
				'found'     => true,
				'available' => true,
				'username'  => $username,
				'message'   => 'Player found',
			);
			set_transient( $cache_key, $response_data, self::CACHE_TTL_SECS );
			wp_send_json_success( $response_data );
		}

		$response_data = array(
			'found'     => false,
			'available' => true,
			'username'  => '',
			'message'   => 'Player not found — please check the ID and try again.',
		);
		set_transient( $cache_key, $response_data, self::CACHE_TTL_SECS );
		wp_send_json_success( $response_data );
	}

	// ==================================================================
	// Admin helper methods — each returns the normalized API array.
	// ==================================================================

	public function get_status() {
		return $this->request( 'GET', '/name-check' );
	}

	public function get_games() {
		return $this->request( 'GET', '/name-check/games' );
	}

	public function get_fields( $game ) {
		$game = $this->clean_text( $game, 100 );
		return $this->request( 'GET', '/name-check/fields?game=' . rawurlencode( $game ) );
	}

	public function get_servers( $game ) {
		$game = $this->clean_text( $game, 100 );
		return $this->request( 'GET', '/name-check/servers?game=' . rawurlencode( $game ) );
	}

	public function validate( $game, $userid, $zoneid = '', $charname = '' ) {
		$payload = array(
			'game'   => $this->clean_text( $game, 100 ),
			'userid' => $this->clean_text( $userid, 60 ),
		);
		$zoneid   = $this->clean_text( $zoneid, 60 );
		$charname = $this->clean_text( $charname, 60 );
		if ( '' !== $zoneid ) {
			$payload['zoneid'] = $zoneid;
		}
		if ( '' !== $charname ) {
			$payload['charname'] = $charname;
		}
		return $this->request( 'POST', '/name-check/validate', $payload );
	}

	public function mlbb_region( $userid, $zoneid ) {
		$payload = array(
			'userid' => $this->clean_text( $userid, 60 ),
			'zoneid' => $this->clean_text( $zoneid, 60 ),
		);
		return $this->request( 'POST', '/name-check/mlbb-region', $payload );
	}

	public function mlbb_double_diamonds( $userid, $zoneid ) {
		$payload = array(
			'userid' => $this->clean_text( $userid, 60 ),
			'zoneid' => $this->clean_text( $zoneid, 60 ),
		);
		return $this->request( 'POST', '/name-check/mlbb-double-diamonds', $payload );
	}

	public function roblox( $username ) {
		$payload = array(
			'username' => $this->clean_text( $username, 60 ),
		);
		return $this->request( 'POST', '/name-check/roblox', $payload );
	}

	/**
	 * Buy name-check level 2–4. Spends wallet balance — requires explicit confirmation.
	 *
	 * @param int|string $level     Level to buy (2, 3 or 4).
	 * @param bool       $confirmed Explicit confirmation flag.
	 * @return array Normalized API result.
	 */
	public function buy_level( $level, $confirmed = false ) {
		if ( ( ! defined( 'WP_CLI' ) || ! WP_CLI ) && function_exists( 'current_user_can' ) && ! current_user_can( 'manage_woocommerce' ) ) {
			return $this->normalized_error( 'forbidden', 'Insufficient permissions to purchase name-check level.', 403 );
		}

		if ( ! is_int( $level ) || ! in_array( $level, array( 2, 3, 4 ), true ) ) {
			return $this->normalized_error( 'invalid_level', 'Level must be an integer: 2, 3 or 4.', 400 );
		}

		if ( true !== $confirmed ) {
			return array_merge(
				$this->normalized_error( 'confirmation_required', 'Explicit confirmation required before spending wallet balance.', 0 ),
				array(
					'code'    => 'confirmation_required',
					'message' => 'Explicit confirmation required before spending wallet balance.',
				)
			);
		}

		$lock_name  = 'breaktopup_nc_buy_lock';
		$now        = time();
		$lock_until = $now + 30;
		$acquired   = add_option( $lock_name, $lock_until, '', 'no' );
		if ( ! $acquired ) {
			$existing = (int) get_option( $lock_name, 0 );
			if ( $existing > 0 && $existing < $now ) {
				delete_option( $lock_name );
				$acquired = add_option( $lock_name, $lock_until, '', 'no' );
			}
		}
		if ( ! $acquired ) {
			return $this->normalized_error( 'purchase_in_progress', 'Another name-check level purchase is already in progress.', 409 );
		}

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		try {
			$this->log(
				'info',
				'Name check level purchase requested.',
				array(
					'level'   => $level,
					'user_id' => $user_id,
				)
			);
			$result = $this->request( 'POST', '/name-check/buy', array( 'level' => $level ) );
			if ( empty( $result['ok'] ) ) {
				$this->log(
					'warning',
					'Name check level purchase failed.',
					array(
						'level'   => $level,
						'user_id' => $user_id,
						'status'  => $result['status'],
						'code'    => $result['code'],
					)
				);
			}
			return $result;
		} finally {
			delete_option( $lock_name );
		}
	}
}
