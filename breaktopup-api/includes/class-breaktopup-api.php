<?php
/**
 * BreakTopup Reseller API client.
 *
 * Used by the plugin on the server side only. The API key is never exposed to
 * the browser and request/response bodies are never written to logs.
 *
 * @package BreakTopup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Breaktopup_API
 */
class Breaktopup_API {

	const DEFAULT_BASE           = 'https://breaktopup.com/api/v1';
	const DEFAULT_TIMEOUT        = 30;
	const MIN_ORDER_TIMEOUT      = 190;
	const DEFAULT_ORDER_TIMEOUT  = 200;
	const MAX_ORDER_TIMEOUT      = 300;
	const MAX_NON_ORDER_TIMEOUT  = 60;
	const MAX_RESPONSE_BYTES     = 5242880;
	const MAX_RETRY_AFTER        = 86400;

	/**
	 * Singleton instance.
	 *
	 * @var Breaktopup_API|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return Breaktopup_API
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Resolve the API key. The BREAKTOPUP_API_KEY constant overrides the option.
	 *
	 * @return string
	 */
	public function get_api_key() {
		if ( defined( 'BREAKTOPUP_API_KEY' ) && BREAKTOPUP_API_KEY ) {
			return trim( (string) BREAKTOPUP_API_KEY );
		}

		$key = get_option( 'breaktopup_api_key', '' );
		return is_string( $key ) ? trim( $key ) : '';
	}

	/**
	 * Whether an API key is configured.
	 *
	 * @return bool
	 */
	public function has_api_key() {
		return '' !== $this->get_api_key();
	}

	/**
	 * Resolve the API base URL (no trailing slash).
	 *
	 * BREAKTOPUP_API_BASE is the default; the breaktopup_api_base option can
	 * override it (for example for a proxy endpoint).
	 *
	 * @return string
	 */
	public function get_api_base() {
		$default = ( defined( 'BREAKTOPUP_API_BASE' ) && BREAKTOPUP_API_BASE ) ? (string) BREAKTOPUP_API_BASE : self::DEFAULT_BASE;
		$base    = $default;

		$allow_override = ( defined( 'BREAKTOPUP_ALLOW_API_BASE_OVERRIDE' ) && BREAKTOPUP_ALLOW_API_BASE_OVERRIDE );
		if ( $allow_override ) {
			$option = get_option( 'breaktopup_api_base', '' );
			if ( is_string( $option ) && '' !== trim( $option ) ) {
				$base = trim( $option );
			}
		}

		$base = rtrim( trim( $base ), '/' );
		if ( '' === $base || preg_match( '/[\x00-\x1F\x7F]/', $base ) ) {
			return rtrim( self::DEFAULT_BASE, '/' );
		}

		$parts = parse_url( $base );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return rtrim( self::DEFAULT_BASE, '/' );
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return rtrim( self::DEFAULT_BASE, '/' );
		}

		// Enforce HTTPS so x-api-key is never transmitted in plaintext (opt-in constant/filter for local dev).
		$scheme         = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : '';
		$allow_insecure = ( defined( 'BREAKTOPUP_ALLOW_INSECURE_HTTP' ) && BREAKTOPUP_ALLOW_INSECURE_HTTP )
			|| ( function_exists( 'apply_filters' ) && (bool) apply_filters( 'breaktopup_allow_insecure_http', false, $base ) );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $allow_insecure ) ) {
			return rtrim( self::DEFAULT_BASE, '/' );
		}

		$host          = strtolower( (string) $parts['host'] );
		$allowed_hosts = array( 'breaktopup.com' );
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'breaktopup_allowed_api_hosts', $allowed_hosts, $base );
			if ( is_array( $filtered ) ) {
				$allowed_hosts = array_filter(
					array_map(
						static function ( $item ) {
							return is_string( $item ) ? strtolower( trim( $item ) ) : '';
						},
						$filtered
					)
				);
			}
		}
		if ( ! in_array( $host, $allowed_hosts, true ) ) {
			return rtrim( self::DEFAULT_BASE, '/' );
		}

		return $base;
	}

	/**
	 * Normalize a rate-limit cooldown scope.
	 *
	 * @param string $scope Endpoint scope (orders, catalog, check_player).
	 * @return string
	 */
	protected static function normalize_cooldown_scope( $scope ) {
		$scope = is_string( $scope ) ? strtolower( trim( $scope ) ) : 'orders';
		if ( ! in_array( $scope, array( 'orders', 'catalog', 'check_player' ), true ) ) {
			return 'orders';
		}
		return $scope;
	}

	/**
	 * Remaining seconds of HTTP 429 cooldown for an endpoint class, or 0 if clear.
	 *
	 * @param string $scope Endpoint scope (orders, catalog, check_player).
	 * @return int
	 */
	public static function get_rate_limit_cooldown_remaining( $scope = 'orders' ) {
		if ( ! function_exists( 'get_transient' ) ) {
			return 0;
		}
		$scope = self::normalize_cooldown_scope( $scope );
		$until = (int) get_transient( 'breaktopup_rate_limit_until_' . $scope );
		$rem   = $until - time();
		return $rem > 0 ? $rem : 0;
	}

	/**
	 * Record a short HTTP 429 cooldown shared across workers, scoped by endpoint class.
	 *
	 * @param int|null $retry_after Seconds from Retry-After header (nullable).
	 * @param string   $scope       Endpoint scope (orders, catalog, check_player).
	 * @return void
	 */
	public static function set_rate_limit_cooldown( $retry_after = null, $scope = 'orders' ) {
		if ( ! function_exists( 'set_transient' ) ) {
			return;
		}
		$scope   = self::normalize_cooldown_scope( $scope );
		$key     = 'breaktopup_rate_limit_until_' . $scope;
		$seconds = ( null !== $retry_after && (int) $retry_after > 0 ) ? (int) $retry_after : 10;
		$seconds = max( 5, min( 300, $seconds ) );
		$until   = time() + $seconds;
		$current = function_exists( 'get_transient' ) ? (int) get_transient( $key ) : 0;
		if ( $until > $current ) {
			set_transient( $key, $until, $seconds );
		}
	}

	/**
	 * Order creation timeout in seconds (default 200, bounded 190..300).
	 *
	 * @return int
	 */
	public function get_order_timeout() {
		$timeout = (int) get_option( 'breaktopup_order_timeout', self::DEFAULT_ORDER_TIMEOUT );
		if ( $timeout <= 0 ) {
			$timeout = self::DEFAULT_ORDER_TIMEOUT;
		}
		return min( self::MAX_ORDER_TIMEOUT, max( self::MIN_ORDER_TIMEOUT, $timeout ) );
	}

	/**
	 * Perform an API request and return a normalized result array.
	 *
	 * Normalized keys: ok, status, data, code, message, retry_after, headers, raw.
	 * Never throws.
	 *
	 * @param string     $method HTTP method (GET, POST...).
	 * @param string     $path   Path relative to the API base (may include a query string).
	 * @param mixed|null $body   Request body; JSON-encoded when not null.
	 * @param array      $args   Optional: timeout (int), redact (bool), log (bool).
	 * @return array
	 */
	public function request( $method, $path, $body = null, $args = array() ) {
		$args   = is_array( $args ) ? $args : array();
		$method = strtoupper( trim( (string) $method ) );
		if ( '' === $method ) {
			$method = 'GET';
		}

		if ( ! in_array( $method, array( 'GET', 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
			return $this->error_result( 0, 'Unsupported HTTP method.' );
		}

		$raw_path = '/' . ltrim( (string) $path, '/' );
		if (
			preg_match( '/[\x00-\x1F\x7F]/', $raw_path )
			|| false !== strpos( $raw_path, '#' )
			|| false !== strpos( $raw_path, '\\' )
		) {
			return $this->error_result( 0, 'Invalid API request path.' );
		}

		$log_path = strtok( $raw_path, '?' );
		if ( ! is_string( $log_path ) || '' === $log_path ) {
			$log_path = $raw_path;
		}
		if ( preg_match( '#(^|/)\.\.(/|$)#', $log_path ) ) {
			return $this->error_result( 0, 'Invalid API request path.' );
		}

		$is_order_create = ( 'POST' === $method && preg_match( '#^/order/?$#', $log_path ) );
		$timeout         = $this->resolve_timeout( $is_order_create, $args );
		$redact          = ! empty( $args['redact'] );
		$force_log       = ! empty( $args['log'] );

		try {
			$request_fn = function_exists( 'wp_safe_remote_request' )
				? 'wp_safe_remote_request'
				: ( function_exists( 'wp_remote_request' ) ? 'wp_remote_request' : '' );
			if ( '' === $request_fn ) {
				return $this->error_result( 0, 'WordPress HTTP API is unavailable.' );
			}

			$url     = $this->get_api_base() . $raw_path;
			$headers = array(
				'Accept'    => 'application/json',
				'x-api-key' => $this->get_api_key(),
			);
			if ( defined( 'BREAKTOPUP_VERSION' ) ) {
				$headers['User-Agent'] = 'BreakTopup-WooCommerce/' . BREAKTOPUP_VERSION;
			}

			$request_args = array(
				'method'              => $method,
				'headers'             => $headers,
				'timeout'             => $timeout,
				'redirection'         => 0,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => self::MAX_RESPONSE_BYTES,
				'sslverify'           => true,
			);

			if ( null !== $body ) {
				$request_args['headers']['Content-Type'] = 'application/json';

				$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $body ) : json_encode( $body );
				if ( false === $encoded || null === $encoded ) {
					return $this->error_result( 0, 'Unable to encode request body as JSON.' );
				}
				$request_args['body'] = $encoded;
			}

			$response = $request_fn( $url, $request_args );

			if ( is_wp_error( $response ) ) {
				$message = (string) $response->get_error_message();
				if ( '' === $message ) {
					$message = 'HTTP transport error.';
				}
				return $this->finalize( $this->error_result( 0, $message ), $method, $log_path, $timeout, $redact, $force_log );
			}

			$status      = (int) wp_remote_retrieve_response_code( $response );
			$raw         = (string) wp_remote_retrieve_body( $response );
			$headers_in  = wp_remote_retrieve_headers( $response );
			$headers_out = $this->normalize_headers( $headers_in );
			$retry_after = $this->parse_retry_after( $headers_out );

			$data      = null;
			$parsed_ok = false;
			if ( '' !== trim( $raw ) ) {
				$decoded = json_decode( $raw, true );
				if ( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ) ) {
					$data      = $decoded;
					$parsed_ok = true;
				}
			}

			$code = null;
			if ( is_array( $data ) && isset( $data['code'] ) && is_scalar( $data['code'] ) ) {
				$candidate = preg_replace( '/[^A-Za-z0-9_.:-]/', '', trim( (string) $data['code'] ) );
				$candidate = is_string( $candidate ) ? substr( $candidate, 0, 64 ) : '';
				if ( '' !== $candidate ) {
					$code = $candidate;
				}
			}

			$message = '';
			if ( is_array( $data ) && isset( $data['message'] ) && is_scalar( $data['message'] ) ) {
				$message = trim( (string) $data['message'] );
			}
			if ( '' === $message ) {
				$message = $this->default_message( $status, $raw, $parsed_ok );
			}

			$ok = ( $status >= 200 && $status < 300 && $parsed_ok );

			$result = array(
				'ok'          => $ok,
				'status'      => $status,
				'data'        => $data,
				'code'        => $code,
				'message'     => $message,
				'retry_after' => $retry_after,
				'headers'     => $headers_out,
				'raw'         => $raw,
			);

			return $this->finalize( $result, $method, $log_path, $timeout, $redact, $force_log );
		} catch ( \Throwable $e ) {
			return $this->error_result( 0, 'BreakTopup API request failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Wallet balance. GET /balance
	 *
	 * @return array Normalized result.
	 */
	public function get_balance() {
		return $this->request( 'GET', '/balance' );
	}

	/**
	 * Every pack on sale. GET /products
	 *
	 * @return array Normalized result.
	 */
	public function get_products() {
		return $this->request( 'GET', '/products' );
	}

	/**
	 * Every game on sale. GET /games
	 *
	 * @return array Normalized result.
	 */
	public function get_games() {
		return $this->request( 'GET', '/games' );
	}

	/**
	 * One game with packs and prices. GET /games/:id
	 *
	 * @param string $game_id Game ID.
	 * @return array Normalized result.
	 */
	public function get_game( $game_id ) {
		$id = trim( (string) $game_id );
		if (
			'' === $id
			|| '.' === $id
			|| '..' === $id
			|| false !== strpos( $id, '/' )
			|| false !== strpos( $id, '\\' )
			|| preg_match( '/[\x00-\x1F\x7F]/', $id )
		) {
			return $this->error_result( 0, 'Invalid game ID.' );
		}
		return $this->request( 'GET', '/games/' . rawurlencode( $id ) );
	}

	/**
	 * Free player name lookup. POST /check-player
	 *
	 * @param array $payload Check-player payload.
	 * @return array Normalized result.
	 */
	public function check_player( $payload ) {
		return $this->request( 'POST', '/check-player', $payload, array( 'redact' => true ) );
	}

	/**
	 * Place an order (spends wallet). POST /order with the long order timeout.
	 *
	 * @param array $payload Order payload.
	 * @return array Normalized result.
	 */
	public function create_order( $payload ) {
		return $this->request(
			'POST',
			'/order',
			$payload,
			array(
				'timeout' => $this->get_order_timeout(),
				'redact'  => true,
			)
		);
	}

	/**
	 * Current state of one order. GET /order/:orderid
	 *
	 * @param string $orderid Partner order ID.
	 * @return array Normalized result.
	 */
	public function get_order( $orderid ) {
		$id = trim( (string) $orderid );
		if (
			'' === $id
			|| '.' === $id
			|| '..' === $id
			|| false !== strpos( $id, '/' )
			|| false !== strpos( $id, '\\' )
			|| preg_match( '/[\x00-\x1F\x7F]/', $id )
		) {
			return $this->error_result( 0, 'Invalid order ID.' );
		}
		return $this->request( 'GET', '/order/' . rawurlencode( $id ), null, array( 'redact' => true ) );
	}

	/**
	 * Whether the outcome is unknown and the order must be looked up before any retry.
	 *
	 * True for transport errors (status 0), HTTP 500/502/504, invalid/non-JSON
	 * responses, and HTTP 503 without an API error code.
	 *
	 * @param array $result Normalized result.
	 * @return bool
	 */
	public static function is_unknown_outcome( $result ) {
		if ( ! is_array( $result ) ) {
			return false;
		}

		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;
		$data   = array_key_exists( 'data', $result ) ? $result['data'] : null;
		$code   = ( isset( $result['code'] ) && is_scalar( $result['code'] ) ) ? trim( (string) $result['code'] ) : '';

		if ( 0 === $status ) {
			return true;
		}
		if ( in_array( $status, array( 500, 502, 504 ), true ) ) {
			return true;
		}
		if ( null === $data || ! is_array( $data ) ) {
			if ( 0 === $status || $status >= 500 || ( $status >= 200 && $status < 300 ) ) {
				return true;
			}
		}
		if ( 503 === $status && '' === $code ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether a request is safe to retry after the Retry-After delay.
	 *
	 * True for HTTP 429 and HTTP 503 with an API code. Transport errors (status 0)
	 * are unknown outcomes on mutating calls and are intentionally excluded here.
	 *
	 * @param array $result Normalized result.
	 * @return bool
	 */
	public static function is_retryable( $result ) {
		if ( ! is_array( $result ) ) {
			return false;
		}

		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;
		$code   = ( isset( $result['code'] ) && is_scalar( $result['code'] ) ) ? trim( (string) $result['code'] ) : '';

		if ( 429 === $status ) {
			return true;
		}
		if ( 503 === $status && '' !== $code ) {
			return true;
		}

		return false;
	}

	/**
	 * Whether the orderid was consumed by a 402 insufficient balance response.
	 *
	 * @param array $result Normalized result.
	 * @return bool
	 */
	public static function is_orderid_consumed_402( $result ) {
		if ( ! is_array( $result ) ) {
			return false;
		}

		$status = isset( $result['status'] ) ? (int) $result['status'] : 0;
		$code   = ( isset( $result['code'] ) && is_scalar( $result['code'] ) ) ? trim( (string) $result['code'] ) : '';

		return ( 402 === $status || 'insufficient_balance' === $code );
	}

	/**
	 * Resolve the request timeout for the endpoint.
	 *
	 * @param bool  $is_order_create Whether this is POST /order.
	 * @param array $args            Request args.
	 * @return int
	 */
	protected function resolve_timeout( $is_order_create, $args ) {
		if ( $is_order_create ) {
			$timeout = isset( $args['timeout'] ) ? (int) $args['timeout'] : $this->get_order_timeout();
			if ( $timeout <= 0 ) {
				$timeout = $this->get_order_timeout();
			}
			return min( self::MAX_ORDER_TIMEOUT, max( self::MIN_ORDER_TIMEOUT, $timeout ) );
		}

		$timeout = isset( $args['timeout'] ) ? (int) $args['timeout'] : self::DEFAULT_TIMEOUT;
		$timeout = $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT;
		return min( self::MAX_NON_ORDER_TIMEOUT, $timeout );
	}

	/**
	 * Build a normalized failure result.
	 *
	 * @param int    $status  HTTP status (0 for transport errors).
	 * @param string $message Error message.
	 * @return array
	 */
	protected function error_result( $status, $message ) {
		return array(
			'ok'          => false,
			'status'      => (int) $status,
			'data'        => null,
			'code'        => null,
			'message'     => (string) $message,
			'retry_after' => null,
			'headers'     => array(),
			'raw'         => '',
		);
	}

	/**
	 * Normalize response headers (Requests case-insensitive dictionary or array) to an array.
	 *
	 * @param mixed $headers Raw headers from wp_remote_retrieve_headers().
	 * @return array
	 */
	protected function normalize_headers( $headers ) {
		if ( is_object( $headers ) && method_exists( $headers, 'getAll' ) ) {
			$all     = $headers->getAll();
			$headers = is_array( $all ) ? $all : array();
		} elseif ( $headers instanceof \Traversable ) {
			$headers = iterator_to_array( $headers );
		}

		$out = array();
		if ( ! is_array( $headers ) ) {
			return $out;
		}

		foreach ( $headers as $name => $value ) {
			if ( ! is_string( $name ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$parts = array();
				foreach ( $value as $part ) {
					if ( is_scalar( $part ) ) {
						$parts[] = (string) $part;
					}
				}
				$out[ $name ] = implode( ', ', $parts );
			} elseif ( is_scalar( $value ) ) {
				$out[ $name ] = (string) $value;
			} else {
				$out[ $name ] = '';
			}
		}

		return $out;
	}

	/**
	 * Parse the Retry-After header (delta seconds or HTTP date) into seconds.
	 *
	 * @param array $headers Normalized headers.
	 * @return int|null
	 */
	protected function parse_retry_after( $headers ) {
		$value = null;
		foreach ( $headers as $name => $header_value ) {
			if ( 0 === strcasecmp( (string) $name, 'retry-after' ) ) {
				$value = $header_value;
				break;
			}
		}

		if ( null === $value ) {
			return null;
		}

		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}

		if ( is_numeric( $value ) ) {
			$float_val = (float) $value;
			if ( ! is_finite( $float_val ) ) {
				return null;
			}
			$seconds = (int) ceil( $float_val );
		} else {
			$timestamp = strtotime( $value );
			if ( false === $timestamp ) {
				return null;
			}
			$seconds = (int) $timestamp - time();
		}

		if ( $seconds < 0 ) {
			$seconds = 0;
		}
		if ( $seconds > self::MAX_RETRY_AFTER ) {
			$seconds = self::MAX_RETRY_AFTER;
		}

		return (int) $seconds;
	}

	/**
	 * Fallback message when the response carries no message field.
	 *
	 * @param int    $status    HTTP status.
	 * @param string $raw       Raw response body.
	 * @param bool   $parsed_ok Whether the body decoded to a JSON array.
	 * @return string
	 */
	protected function default_message( $status, $raw, $parsed_ok ) {
		if ( $status <= 0 ) {
			return 'HTTP transport error.';
		}

		if ( ! $parsed_ok && '' !== trim( (string) $raw ) ) {
			return sprintf( 'Invalid or non-JSON response from BreakTopup API (HTTP %d).', (int) $status );
		}

		if ( $status >= 200 && $status < 300 ) {
			return $parsed_ok ? 'OK' : sprintf( 'Empty or non-JSON response from BreakTopup API (HTTP %d).', (int) $status );
		}

		$description = function_exists( 'get_status_header_desc' ) ? get_status_header_desc( $status ) : '';
		if ( $description ) {
			return sprintf( 'HTTP %d %s.', (int) $status, $description );
		}

		return sprintf( 'HTTP %d.', (int) $status );
	}

	/**
	 * Log a compact, redacted summary (never request/response bodies) and return the result.
	 *
	 * @param array  $result   Normalized result.
	 * @param string $method   HTTP method.
	 * @param string $log_path Request path without query string.
	 * @param int    $timeout  Timeout used.
	 * @param bool   $redact   Omit API message and code from the log line.
	 * @param bool   $force_log Log successful requests too.
	 * @return array
	 */
	protected function finalize( $result, $method, $log_path, $timeout, $redact, $force_log ) {
		if ( isset( $result['status'] ) && 429 === (int) $result['status'] ) {
			if ( preg_match( '#^/check-player(/|$)#', $log_path ) ) {
				$scope = 'check_player';
			} elseif ( preg_match( '#^/order(/|$)#', $log_path ) ) {
				$scope = 'orders';
			} else {
				$scope = 'catalog';
			}
			self::set_rate_limit_cooldown( isset( $result['retry_after'] ) ? $result['retry_after'] : null, $scope );
		}

		if ( ( ! $result['ok'] || $force_log ) && class_exists( 'Breaktopup_Logger' ) && method_exists( 'Breaktopup_Logger', 'log' ) ) {
			$context = array(
				'method'      => $method,
				'path'        => $log_path,
				'http_status' => $result['status'],
				'ok'          => $result['ok'],
				'timeout'     => $timeout,
				'retry_after' => $result['retry_after'],
			);

			if ( ! $redact ) {
				$context['api_message'] = $result['message'];
				if ( null !== $result['code'] ) {
					$context['api_error'] = $result['code'];
				}
			}

			try {
				Breaktopup_Logger::log(
					$result['ok'] ? 'info' : 'warning',
					$result['ok'] ? 'BreakTopup API request succeeded' : 'BreakTopup API request failed',
					$context
				);
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		return $result;
	}
}
