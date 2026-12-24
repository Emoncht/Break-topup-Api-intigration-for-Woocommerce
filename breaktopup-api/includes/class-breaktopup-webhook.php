<?php
/**
 * BreakTopup Webhook — signed webhook receiver + optional multi-site forwarder.
 *
 * Endpoints:
 *  - POST /wp-json/breaktopup/v1/webhook          (primary)
 *  - POST /wp-json/breaktopup/v1/webhook/receive  (router target, optional)
 *  - Fallback: POST ?breaktopup_webhook=1 (or =receive) handled on template_redirect.
 *
 * Verification:
 *  - X-BreakTopup-Signature: "sha256=" + hex HMAC-SHA256 of "{timestamp}.{raw body}"
 *    keyed with the whole webhook secret (including the whsec_ prefix).
 *  - X-BreakTopup-Timestamp: Unix seconds, must be within 300 seconds of server time.
 *  - X-BreakTopup-Event-Id: required, used for 72-hour idempotent dedupe.
 *  - Legacy X-ZepTopup-Signature / -Timestamp / -Event-Id headers are accepted as a fallback.
 *  - /webhook/receive also requires X-Breaktopup-Router-Secret when a router secret is configured.
 *
 * The raw body is verified BEFORE JSON parsing. Secrets, signatures, webhook bodies,
 * voucher codes and player details are never logged or stored in diagnostics.
 *
 * @package BreakTopup_API
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Breaktopup_Webhook {

	const REST_NAMESPACE      = 'breaktopup/v1';
	const TIMESTAMP_TOLERANCE = 300;
	const DEDUPE_TTL          = 259200; // 72 hours.
	const MAX_FORWARD_URLS    = 5;
	const FORWARD_TIMEOUT     = 3;
	const EVENT_LOG_LIMIT     = 50;
	const EVENT_OPTION_PREFIX = 'breaktopup_evt_';

	/** @var Breaktopup_Webhook|null */
	private static $instance = null;

	/**
	 * Singleton.
	 *
	 * @return Breaktopup_Webhook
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
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'template_redirect', array( $this, 'maybe_handle_fallback' ), 0 );
		add_action( 'breaktopup_forward_webhook', array( $this, 'handle_async_forward' ), 10, 5 );
	}

	// ==================================================================
	// Small helpers
	// ==================================================================

	/**
	 * Typed setting reader from Breaktopup_Settings (falls back to get_option).
	 *
	 * @param string $key     Setting key without the breaktopup_ prefix.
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
	 * Redacted plugin logger.
	 *
	 * @param string $level   Level.
	 * @param string $message Message.
	 * @param array  $context Context (never secrets, signatures, bodies, codes or PII).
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
		if ( is_numeric( $value ) ) {
			return ( (float) $value ) > 0;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( 'yes', '1', 'true', 'on' ), true );
	}

	/**
	 * Read a request header (REST request headers, $_SERVER, then getallheaders()).
	 *
	 * @param string               $name    Header name (e.g. X-BreakTopup-Signature).
	 * @param WP_REST_Request|null $request REST request when available.
	 * @return string Trimmed header value or ''.
	 */
	protected function header_value( $name, $request = null ) {
		$name = trim( (string) $name );
		if ( '' === $name ) {
			return '';
		}

		if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
			$value = $request->get_header( $name );
			if ( null !== $value && is_scalar( $value ) ) {
				$value = trim( (string) $value );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		$needle     = strtoupper( str_replace( '-', '_', $name ) );
		$server_key = 'HTTP_' . $needle;
		if ( isset( $_SERVER[ $server_key ] ) && is_scalar( $_SERVER[ $server_key ] ) ) {
			$value = trim( (string) $_SERVER[ $server_key ] );
			if ( '' !== $value ) {
				return $value;
			}
		}
		foreach ( $_SERVER as $key => $value ) {
			if ( strtoupper( (string) $key ) === $server_key && is_scalar( $value ) ) {
				$value = trim( (string) $value );
				if ( '' !== $value ) {
					return $value;
				}
			}
		}

		if ( function_exists( 'getallheaders' ) ) {
			$all = getallheaders();
			if ( is_array( $all ) ) {
				$dash_needle = strtolower( str_replace( '_', '-', $needle ) );
				foreach ( $all as $key => $value ) {
					if ( strtolower( (string) $key ) === $dash_needle && is_scalar( $value ) ) {
						$value = trim( (string) $value );
						if ( '' !== $value ) {
							return $value;
						}
					}
				}
			}
		}

		return '';
	}

	/**
	 * Read a canonical header, falling back to its legacy X-ZepTopup-* equivalent.
	 *
	 * @param string               $canonical Canonical header name.
	 * @param string               $legacy    Legacy header name.
	 * @param WP_REST_Request|null $request   REST request when available.
	 * @return string
	 */
	protected function header_with_legacy( $canonical, $legacy, $request = null ) {
		$value = $this->header_value( $canonical, $request );
		if ( '' === $value && '' !== (string) $legacy ) {
			$value = $this->header_value( $legacy, $request );
		}
		return $value;
	}

	/**
	 * Normalize the event id header value.
	 *
	 * @param string $raw Raw header value.
	 * @return string '' when invalid/empty.
	 */
	protected function normalize_event_id( $raw ) {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		if ( '' === $raw || strlen( $raw ) > 128 ) {
			return '';
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $raw ) ) {
			return '';
		}
		return $raw;
	}

	// ==================================================================
	// Routes and entry points
	// ==================================================================

	/**
	 * Register REST routes.
	 */
	public function register_routes() {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}

		register_rest_route(
			self::REST_NAMESPACE,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_rest_webhook' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/webhook/receive',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_rest_receive' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * REST callback: POST /breaktopup/v1/webhook.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|array
	 */
	public function handle_rest_webhook( $request ) {
		$raw = '';
		if ( is_object( $request ) && method_exists( $request, 'get_body' ) ) {
			$raw = (string) $request->get_body();
		} elseif ( is_object( $request ) && method_exists( $request, 'get_json_params' ) ) {
			$raw = '';
		}
		$result = $this->process_webhook( $raw, $request, false, 'rest' );
		return $this->rest_response( $result );
	}

	/**
	 * REST callback: POST /breaktopup/v1/webhook/receive.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|array
	 */
	public function handle_rest_receive( $request ) {
		$raw = '';
		if ( is_object( $request ) && method_exists( $request, 'get_body' ) ) {
			$raw = (string) $request->get_body();
		}
		$result = $this->process_webhook( $raw, $request, true, 'rest' );
		return $this->rest_response( $result );
	}

	/**
	 * Fallback endpoint for hosts where the REST API is blocked:
	 * POST /?breaktopup_webhook=1 (primary) or ?breaktopup_webhook=receive.
	 */
	public function maybe_handle_fallback() {
		if ( ! isset( $_GET['breaktopup_webhook'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$flag = $_GET['breaktopup_webhook']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$flag = is_scalar( $flag ) ? sanitize_key( (string) $flag ) : '';
		if ( ! in_array( $flag, array( '1', 'receive' ), true ) ) {
			return;
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_scalar( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( trim( (string) $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' !== $method ) {
			$this->send_fallback_response(
				array(
					'status' => 405,
					'body'   => array(
						'ok'    => false,
						'error' => 'method_not_allowed',
					),
				)
			);
		}

		$is_receive = ( 'receive' === $flag );
		$raw        = file_get_contents( 'php://input' );
		$raw        = is_string( $raw ) ? $raw : '';
		$result     = $this->process_webhook( $raw, null, $is_receive, 'fallback' );
		$this->send_fallback_response( $result );
	}

	/**
	 * Echo a JSON fallback response and exit.
	 *
	 * @param array $result {status:int, body:array}.
	 */
	protected function send_fallback_response( $result ) {
		$status = isset( $result['status'] ) ? (int) $result['status'] : 200;
		$body   = ( isset( $result['body'] ) && is_array( $result['body'] ) ) ? $result['body'] : array( 'ok' => false );

		if ( ! headers_sent() ) {
			if ( function_exists( 'status_header' ) ) {
				status_header( $status );
			} else {
				header( 'HTTP/1.1 ' . $status );
			}
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}

		$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $body ) : json_encode( $body );
		echo ( is_string( $encoded ) ? $encoded : '{"ok":false}' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/**
	 * Build a REST response from a process result.
	 *
	 * @param array $result {status:int, body:array}.
	 * @return WP_REST_Response|array
	 */
	protected function rest_response( $result ) {
		$status = isset( $result['status'] ) ? (int) $result['status'] : 200;
		$body   = ( isset( $result['body'] ) && is_array( $result['body'] ) ) ? $result['body'] : array( 'ok' => false );

		if ( class_exists( 'WP_REST_Response' ) ) {
			return new WP_REST_Response( $body, $status );
		}
		if ( function_exists( 'rest_ensure_response' ) ) {
			$response = rest_ensure_response( $body );
			if ( is_object( $response ) && method_exists( $response, 'set_status' ) ) {
				$response->set_status( $status );
			}
			return $response;
		}
		return $body;
	}

	// ==================================================================
	// Verification + dedupe
	// ==================================================================

	/**
	 * Verify timestamp freshness and the HMAC-SHA256 signature over the raw body.
	 *
	 * @param string $raw_body  Raw request body.
	 * @param string $timestamp X-BreakTopup-Timestamp header value.
	 * @param string $signature X-BreakTopup-Signature header value.
	 * @param string $secret    Full webhook signing secret.
	 * @return bool
	 */
	protected function verify_signature( $raw_body, $timestamp, $signature, $secret ) {
		if ( '' === $timestamp || '' === $signature || '' === $secret ) {
			return false;
		}
		if ( ! preg_match( '/^[0-9]{1,12}$/', $timestamp ) ) {
			return false;
		}
		if ( abs( time() - (int) $timestamp ) > self::TIMESTAMP_TOLERANCE ) {
			return false;
		}
		if ( 0 !== strpos( $signature, 'sha256=' ) ) {
			return false;
		}
		$provided = substr( $signature, 7 );
		if ( 64 !== strlen( $provided ) || ! ctype_xdigit( $provided ) ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
		return hash_equals( $expected, strtolower( $provided ) );
	}

	/**
	 * Atomically claim an event id for 72h. Returns true when the event is new.
	 *
	 * Uses add_option() on a unique option_name for the common path; an expired
	 * option is stolen with a conditional UPDATE so concurrent retries cannot both win.
	 *
	 * @param string $event_id Event id header value.
	 * @return bool True when this request owns the event (not a duplicate).
	 */
	protected function claim_event( $event_id ) {
		$key     = self::EVENT_OPTION_PREFIX . md5( (string) $event_id );
		$now     = time();
		$expires = (string) ( $now + self::DEDUPE_TTL );

		if ( add_option( $key, $expires, '', 'no' ) ) {
			$roll = function_exists( 'wp_rand' ) ? wp_rand( 1, 25 ) : mt_rand( 1, 25 );
			if ( 1 === $roll ) {
				$this->cleanup_expired_events();
			}
			return true;
		}

		global $wpdb;
		if ( ! $wpdb || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			if ( ! $wpdb || ! is_object( $wpdb ) ) {
				// Last-resort transient check (still atomic via add_option under the hood).
				$tkey = self::EVENT_OPTION_PREFIX . 't_' . md5( (string) $event_id );
				return (bool) add_option( $tkey, $expires, '', 'no' );
			}
			return false;
		}

		$prev = $wpdb->suppress_errors( true );
		$current = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$key
			)
		);

		if ( null === $current ) {
			$wpdb->suppress_errors( $prev );
			return (bool) add_option( $key, $expires, '', 'no' );
		}

		if ( (int) $current > $now ) {
			$wpdb->suppress_errors( $prev );
			return false;
		}

		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND option_value = %s",
				$expires,
				$key,
				(string) $current
			)
		);
		$wpdb->suppress_errors( $prev );

		if ( (int) $updated > 0 ) {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $key, 'options' );
			}
			return true;
		}

		return false;
	}

	/**
	 * Release a claimed dedupe key so a failed transient apply can be retried.
	 *
	 * @param string $event_id Normalized event id.
	 */
	protected function release_event( $event_id ) {
		$event_id = (string) $event_id;
		if ( '' === $event_id ) {
			return;
		}
		$key = self::EVENT_OPTION_PREFIX . md5( $event_id );
		delete_option( $key );
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( $key, 'options' );
		}
	}

	/**
	 * Best-effort cleanup of expired dedupe options (bounded batch).
	 */
	protected function cleanup_expired_events() {
		global $wpdb;
		if ( ! $wpdb || ! is_object( $wpdb ) || empty( $wpdb->options ) ) {
			return;
		}
		$like = method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( self::EVENT_OPTION_PREFIX ) . '%' : 'breaktopup\\_evt\\_%';
		$prev = $wpdb->suppress_errors( true );
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 20",
				$like,
				time()
			)
		);
		if ( is_array( $names ) && ! empty( $names ) ) {
			foreach ( $names as $name ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $name ), array( '%s' ) );
				if ( function_exists( 'wp_cache_delete' ) ) {
					wp_cache_delete( $name, 'options' );
				}
			}
		}
		$wpdb->suppress_errors( $prev );
	}

	// ==================================================================
	// Main receiver pipeline
	// ==================================================================

	/**
	 * Validate + dispatch one webhook request.
	 *
	 * Always returns a result array; callers convert it to REST/fallback output.
	 *
	 * @param string               $raw_body   Raw request body (verified before parsing).
	 * @param WP_REST_Request|null $request    REST request when available.
	 * @param bool                 $is_receive Whether this is the router receive endpoint.
	 * @param string               $surface    rest|fallback (logging only).
	 * @return array{status:int,body:array}
	 */
	protected function process_webhook( $raw_body, $request = null, $is_receive = false, $surface = 'rest' ) {
		$raw_body = is_string( $raw_body ) ? $raw_body : '';
		$route    = $is_receive ? 'receive' : 'primary';
		$secret   = trim( (string) $this->setting( 'webhook_secret', '' ) );

		if ( '' === $secret ) {
			$this->log(
				'warning',
				'BreakTopup webhook rejected: signing secret is not configured.',
				array(
					'surface' => $surface,
					'route'   => $route,
				)
			);
			return array(
				'status' => 503,
				'body'   => array(
					'ok'    => false,
					'error' => 'webhook_not_configured',
				),
			);
		}

		if ( $is_receive ) {
			$router_secret = trim( (string) $this->setting( 'router_secret', '' ) );
			if ( '' !== $router_secret ) {
				$provided = $this->header_value( 'X-Breaktopup-Router-Secret', $request );
				if ( '' === $provided || ! hash_equals( $router_secret, $provided ) ) {
					$this->log(
						'warning',
						'BreakTopup webhook rejected: router secret mismatch or missing.',
						array(
							'surface' => $surface,
							'route'   => $route,
						)
					);
					return $this->unauthorized();
				}
			}
		}

		$signature = $this->header_with_legacy( 'X-BreakTopup-Signature', 'X-ZepTopup-Signature', $request );
		$timestamp = $this->header_with_legacy( 'X-BreakTopup-Timestamp', 'X-ZepTopup-Timestamp', $request );
		$event_id_raw = $this->header_with_legacy( 'X-BreakTopup-Event-Id', 'X-ZepTopup-Event-Id', $request );

		if ( ! $this->verify_signature( $raw_body, $timestamp, $signature, $secret ) ) {
			$this->log(
				'warning',
				'BreakTopup webhook rejected: invalid or stale signature.',
				array(
					'surface'        => $surface,
					'route'          => $route,
					'has_signature'  => '' !== $signature ? 1 : 0,
					'has_timestamp'  => '' !== $timestamp ? 1 : 0,
					'body_bytes'     => strlen( $raw_body ),
				)
			);
			return $this->unauthorized();
		}

		$payload = json_decode( $raw_body, true );
		if ( ! is_array( $payload ) || JSON_ERROR_NONE !== json_last_error() ) {
			return $this->malformed( 'malformed_payload' );
		}

		$event_type = ( isset( $payload['event'] ) && is_scalar( $payload['event'] ) ) ? sanitize_text_field( trim( (string) $payload['event'] ) ) : '';
		if ( '' === $event_type || strlen( $event_type ) > 100 ) {
			return $this->malformed( 'malformed_event' );
		}

		$remote_order  = null;
		$partner       = '';
		$remote_status = '';
		if ( 'order.updated' === $event_type ) {
			if ( ! isset( $payload['order'] ) || ! is_array( $payload['order'] ) ) {
				return $this->malformed( 'malformed_order' );
			}
			$remote_order  = $payload['order'];
			$partner       = ( isset( $remote_order['partnerOrderId'] ) && is_scalar( $remote_order['partnerOrderId'] ) )
				? trim( (string) $remote_order['partnerOrderId'] )
				: '';
			$remote_status = ( isset( $remote_order['status'] ) && is_scalar( $remote_order['status'] ) )
				? strtolower( trim( (string) $remote_order['status'] ) )
				: '';
			if ( '' === $partner || '' === $remote_status ) {
				return $this->malformed( 'malformed_order' );
			}
		}

		if ( '' === $event_id_raw && is_array( $payload ) && isset( $payload['id'] ) && is_scalar( $payload['id'] ) ) {
			$event_id_raw = trim( (string) $payload['id'] );
		}
		$event_id = $this->normalize_event_id( $event_id_raw );
		if ( '' === $event_id ) {
			return $this->malformed( 'missing_event_id' );
		}

		if ( ! $this->claim_event( $event_id ) ) {
			$this->log(
				'info',
				'BreakTopup webhook duplicate ignored.',
				array(
					'surface'  => $surface,
					'route'    => $route,
					'event'    => $event_type,
					'event_id' => $event_id,
				)
			);
			return array(
				'status' => 200,
				'body'   => array(
					'ok'        => true,
					'duplicate' => true,
				),
			);
		}

		$entry = array(
			'time'             => gmdate( 'c' ),
			'event'            => $event_type,
			'event_id'         => $event_id,
			'route'            => $route,
			'surface'          => $surface,
			'action'           => 'ignored_event',
			'orderid'          => $partner,
			'remote_status'    => $remote_status,
			'local_order_id'   => 0,
			'local_item_id'    => 0,
			'forwarded_ok'     => 0,
			'forwarded_failed' => 0,
		);

		if ( 'webhook.test' === $event_type ) {
			$entry['action'] = 'test';
			update_option( 'breaktopup_last_webhook_test_at', gmdate( 'c' ), false );
		} elseif ( 'order.updated' === $event_type ) {
			$entry = $this->handle_order_updated(
				$entry,
				$remote_order,
				$partner,
				$remote_status,
				$raw_body,
				$signature,
				$timestamp,
				$event_id_raw,
				$is_receive,
				$route,
				$surface
			);
		}

		if ( 'apply_error' === $entry['action'] || 'engine_unavailable' === $entry['action'] ) {
			$this->release_event( $event_id );
			$this->add_event_log( $entry );
			return array(
				'status' => 500,
				'body'   => array(
					'ok'    => false,
					'error' => $entry['action'],
				),
			);
		}

		// Diagnostics: never include payload contents, codes, secrets or player data.
		update_option( 'breaktopup_last_webhook_at', gmdate( 'c' ), false );
		update_option( 'breaktopup_last_webhook_event', $event_type, false );
		$this->add_event_log( $entry );

		$this->log(
			'info',
			'BreakTopup webhook processed.',
			array(
				'event'            => $event_type,
				'event_id'         => $event_id,
				'route'            => $route,
				'surface'          => $surface,
				'action'           => $entry['action'],
				'order_id'         => (int) $entry['local_order_id'],
				'item_id'          => (int) $entry['local_item_id'],
				'remote_status'    => $remote_status,
				'forwarded_ok'     => (int) $entry['forwarded_ok'],
				'forwarded_failed' => (int) $entry['forwarded_failed'],
			)
		);

		return array(
			'status' => 200,
			'body'   => array( 'ok' => true ),
		);
	}

	/**
	 * Build a generic 401 response (reason is logged, not returned).
	 *
	 * @return array{status:int,body:array}
	 */
	protected function unauthorized() {
		return array(
			'status' => 401,
			'body'   => array(
				'ok'    => false,
				'error' => 'unauthorized',
			),
		);
	}

	/**
	 * Build a 400 response.
	 *
	 * @param string $error Error code.
	 * @return array{status:int,body:array}
	 */
	protected function malformed( $error ) {
		return array(
			'status' => 400,
			'body'   => array(
				'ok'    => false,
				'error' => (string) $error,
			),
		);
	}

	// ==================================================================
	// Event handling + routing
	// ==================================================================

	/**
	 * Handle an `order.updated` event: apply locally (async preferred) or forward.
	 *
	 * @param array  $entry         Log entry under construction.
	 * @param array  $remote_order  BreakTopup order object.
	 * @param string $partner       partnerOrderId.
	 * @param string $remote_status order.status.
	 * @param string $raw_body      Raw body (for forwarding).
	 * @param string $signature     Original signature header value.
	 * @param string $timestamp     Original timestamp header value.
	 * @param string $event_id_raw  Original event id header value.
	 * @param bool   $is_receive    Whether this came through /webhook/receive.
	 * @param string $route         primary|receive.
	 * @param string $surface       rest|fallback.
	 * @return array Updated log entry.
	 */
	protected function handle_order_updated( $entry, $remote_order, $partner, $remote_status, $raw_body, $signature, $timestamp, $event_id_raw, $is_receive, $route, $surface ) {
		$engine = null;
		if ( class_exists( 'Breaktopup_Order' ) && method_exists( 'Breaktopup_Order', 'instance' ) ) {
			try {
				$engine = Breaktopup_Order::instance();
			} catch ( \Throwable $e ) {
				$engine = null;
			}
		}

		$found = null;
		if ( $engine && method_exists( $engine, 'find_item_by_orderid' ) ) {
			try {
				$found = $engine->find_item_by_orderid( $partner );
			} catch ( \Throwable $e ) {
				$found = null;
			}
		}

		if ( is_array( $found ) && ! empty( $found['order_id'] ) && ! empty( $found['item_id'] ) ) {
			$order_id = (int) $found['order_id'];
			$item_id  = (int) $found['item_id'];
			$entry['local_order_id'] = $order_id;
			$entry['local_item_id']  = $item_id;

			$queued = false;
			if ( $engine && function_exists( 'as_enqueue_async_action' ) && method_exists( $engine, 'schedule_async' ) ) {
				try {
					$queued = (bool) $engine->schedule_async(
						'breaktopup_apply_order_update',
						array( $order_id, $item_id, $remote_order ),
						null,
						false
					);
				} catch ( \Throwable $e ) {
					$queued = false;
				}
			}

			if ( $queued ) {
				$entry['action'] = 'queued_async';
				return $entry;
			}

			// Action Scheduler unavailable or enqueue failed: apply directly under item lock (or WP-Cron fallback if busy).
			if ( $engine && method_exists( $engine, 'apply_remote_order' ) ) {
				$lock_name     = method_exists( $engine, 'item_lock_name' ) ? $engine->item_lock_name( $order_id, $item_id ) : '';
				$lock_acquired = false;
				if ( '' !== $lock_name && method_exists( $engine, 'acquire_lock' ) ) {
					$lock_acquired = (bool) $engine->acquire_lock( $lock_name );
					if ( ! $lock_acquired && method_exists( $engine, 'schedule_async' ) ) {
						$deferred = (bool) $engine->schedule_async(
							'breaktopup_apply_order_update',
							array( $order_id, $item_id, $remote_order ),
							time() + 10,
							false
						);
						$entry['action'] = $deferred ? 'queued_async' : 'apply_error';
						return $entry;
					}
				}
				try {
					$applied         = (bool) $engine->apply_remote_order( $order_id, $item_id, $remote_order, 'webhook' );
					$entry['action'] = $applied ? 'applied_direct' : 'ignored_stale_or_unsupported';
				} catch ( \Throwable $e ) {
					$entry['action'] = 'apply_error';
					$this->log(
						'error',
						'BreakTopup webhook direct apply failed.',
						array(
							'order_id' => $order_id,
							'item_id'  => $item_id,
							'error'    => $e->getMessage(),
						)
					);
				} finally {
					if ( $lock_acquired && '' !== $lock_name && method_exists( $engine, 'release_lock' ) ) {
						$engine->release_lock( $lock_name );
					}
				}
			} else {
				$entry['action'] = 'engine_unavailable';
				$this->log(
					'error',
					'BreakTopup order engine is unavailable for webhook apply.',
					array(
						'order_id' => $order_id,
						'item_id'  => $item_id,
					)
				);
			}
			return $entry;
		}

		// Not found locally: optionally forward the untouched signed body to other sites asynchronously.
		if ( ! $is_receive && $this->is_router_enabled() ) {
			$urls = $this->get_forwarding_urls();
			if ( ! empty( $urls ) ) {
				if ( function_exists( 'as_enqueue_async_action' ) ) {
					try {
						$job_id = as_enqueue_async_action(
							'breaktopup_forward_webhook',
							array( $urls, $raw_body, $signature, $timestamp, $event_id_raw ),
							'breaktopup'
						);
						if ( $job_id ) {
							$entry['action'] = 'forward_queued';
							return $entry;
						}
					} catch ( \Throwable $e ) {
						unset( $e );
					}
				}

				$forwarded = $this->forward_to_urls( $urls, $raw_body, $signature, $timestamp, $event_id_raw );
				$entry['forwarded_ok']     = (int) $forwarded['ok'];
				$entry['forwarded_failed'] = (int) $forwarded['failed'];
				$entry['action']           = $forwarded['ok'] > 0 ? 'forwarded' : 'forward_failed';
				return $entry;
			}
		}

		$entry['action'] = 'not_found_local';
		return $entry;
	}

	/**
	 * Whether callback forwarding is enabled.
	 *
	 * @return bool
	 */
	protected function is_router_enabled() {
		return $this->is_truthy( $this->setting( 'enable_callback_router', false ) );
	}

	/**
	 * Parse, validate and dedupe configured forwarding URLs (max 5).
	 *
	 * @return string[]
	 */
	protected function get_forwarding_urls() {
		$raw = $this->setting( 'forwarding_urls', '' );
		if ( is_array( $raw ) ) {
			$lines = $raw;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$lines = preg_split( '/\r\n|\r|\n/', $raw );
		} else {
			$lines = array();
		}
		if ( ! is_array( $lines ) ) {
			return array();
		}

		$allow_insecure = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'breaktopup_allow_insecure_forward_http', false ) : false;
		$self_host      = function_exists( 'home_url' ) ? strtolower( (string) parse_url( home_url(), PHP_URL_HOST ) ) : '';
		$self_path      = function_exists( 'home_url' ) ? rtrim( (string) parse_url( home_url(), PHP_URL_PATH ), '/' ) : '';

		$urls = array();
		foreach ( $lines as $line ) {
			if ( ! is_string( $line ) ) {
				continue;
			}
			$url = trim( $line );
			if ( '' === $url ) {
				continue;
			}
			$clean = function_exists( 'esc_url_raw' ) ? esc_url_raw( $url, $allow_insecure ? array( 'http', 'https' ) : array( 'https' ) ) : $url;
			if ( ! is_string( $clean ) || '' === $clean ) {
				continue;
			}
			$scheme = strtolower( (string) parse_url( $clean, PHP_URL_SCHEME ) );
			$host   = strtolower( (string) parse_url( $clean, PHP_URL_HOST ) );
			$path   = rtrim( (string) parse_url( $clean, PHP_URL_PATH ), '/' );
			$allowed_schemes = $allow_insecure ? array( 'http', 'https' ) : array( 'https' );
			if ( ! in_array( $scheme, $allowed_schemes, true ) || '' === $host ) {
				continue;
			}
			// Skip self-targeting forwarding URLs to prevent loops.
			if ( '' !== $self_host && $host === $self_host && false !== stripos( $path, $self_path . '/wp-json/' . self::REST_NAMESPACE . '/webhook' ) ) {
				continue;
			}
			if ( ! in_array( $clean, $urls, true ) ) {
				$urls[] = $clean;
			}
			if ( count( $urls ) >= self::MAX_FORWARD_URLS ) {
				break;
			}
		}
		return $urls;
	}

	/**
	 * Action Scheduler handler for asynchronous webhook forwarding.
	 *
	 * @param string[] $urls      Forwarding URLs.
	 * @param string   $raw_body  Original raw request body.
	 * @param string   $signature Original X-BreakTopup-Signature value.
	 * @param string   $timestamp Original X-BreakTopup-Timestamp value.
	 * @param string   $event_id  Original X-BreakTopup-Event-Id value.
	 */
	public function handle_async_forward( $urls, $raw_body, $signature, $timestamp, $event_id ) {
		if ( ! is_array( $urls ) || empty( $urls ) ) {
			return;
		}
		$this->forward_to_urls( $urls, (string) $raw_body, (string) $signature, (string) $timestamp, (string) $event_id );
	}

	/**
	 * Forward the original signed body to other sites' /webhook/receive endpoints.
	 *
	 * Blocking with a short timeout per URL (max 5 URLs) so failures are visible in
	 * diagnostics; the receiver answers 2xx quickly in normal operation.
	 *
	 * @param string[] $urls        Forwarding URLs.
	 * @param string   $raw_body    Original raw request body.
	 * @param string   $signature   Original X-BreakTopup-Signature value.
	 * @param string   $timestamp   Original X-BreakTopup-Timestamp value.
	 * @param string   $event_id    Original X-BreakTopup-Event-Id value.
	 * @return array{ok:int,failed:int}
	 */
	protected function forward_to_urls( $urls, $raw_body, $signature, $timestamp, $event_id ) {
		$router_secret = trim( (string) $this->setting( 'router_secret', '' ) );
		$headers       = array(
			'Content-Type'            => 'application/json',
			'X-BreakTopup-Signature'  => (string) $signature,
			'X-BreakTopup-Timestamp'  => (string) $timestamp,
			'X-BreakTopup-Event-Id'   => (string) $event_id,
		);
		if ( '' !== $router_secret ) {
			$headers['X-Breaktopup-Router-Secret'] = $router_secret;
		}

		$ok     = 0;
		$failed = 0;

		foreach ( array_slice( $urls, 0, self::MAX_FORWARD_URLS ) as $url ) {
			$post_fn = function_exists( 'wp_safe_remote_post' ) ? 'wp_safe_remote_post' : ( function_exists( 'wp_remote_post' ) ? 'wp_remote_post' : '' );
			if ( '' === $post_fn ) {
				$failed++;
				continue;
			}

			$host     = (string) parse_url( $url, PHP_URL_HOST );
			$response = $post_fn(
				$url,
				array(
					'timeout'     => self::FORWARD_TIMEOUT,
					'blocking'    => true,
					'redirection' => 0,
					'sslverify'   => true,
					'headers'     => $headers,
					'body'        => $raw_body,
					'data_format' => 'body',
				)
			);

			if ( is_wp_error( $response ) ) {
				$failed++;
				$this->log(
					'warning',
					'BreakTopup webhook forwarding failed.',
					array(
						'target_host' => $host,
						'error'       => $response->get_error_message(),
					)
				);
				continue;
			}

			$code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
			if ( $code >= 200 && $code < 300 ) {
				$ok++;
				$this->log(
					'info',
					'BreakTopup webhook forwarded.',
					array(
						'target_host' => $host,
						'http_status' => $code,
					)
				);
			} else {
				$failed++;
				$this->log(
					'warning',
					'BreakTopup webhook forwarding rejected by target.',
					array(
						'target_host' => $host,
						'http_status' => $code,
					)
				);
			}
		}

		return array(
			'ok'     => $ok,
			'failed' => $failed,
		);
	}

	// ==================================================================
	// Diagnostics (bounded, sanitized event log)
	// ==================================================================

	/**
	 * Append one sanitized entry to the bounded webhook event log option.
	 *
	 * Entries never contain codes, secrets, signatures, raw bodies or player PII.
	 *
	 * @param array $entry Log entry.
	 */
	protected function add_event_log( $entry ) {
		$entry = is_array( $entry ) ? $entry : array();
		$allowed_keys = array(
			'time',
			'event',
			'event_id',
			'route',
			'surface',
			'action',
			'orderid',
			'remote_status',
			'local_order_id',
			'local_item_id',
			'forwarded_ok',
			'forwarded_failed',
		);
		$clean = array();
		foreach ( $allowed_keys as $key ) {
			if ( ! array_key_exists( $key, $entry ) ) {
				continue;
			}
			$value = $entry[ $key ];
			if ( is_int( $value ) ) {
				$clean[ $key ] = $value;
			} elseif ( is_scalar( $value ) ) {
				$text          = sanitize_text_field( (string) $value );
				$clean[ $key ] = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 120, 'UTF-8' ) : substr( $text, 0, 120 );
			}
		}

		$log = get_option( 'breaktopup_webhook_events', array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log[] = $clean;
		if ( count( $log ) > self::EVENT_LOG_LIMIT ) {
			$log = array_slice( $log, -self::EVENT_LOG_LIMIT );
		}
		update_option( 'breaktopup_webhook_events', array_values( $log ), false );
	}
}
