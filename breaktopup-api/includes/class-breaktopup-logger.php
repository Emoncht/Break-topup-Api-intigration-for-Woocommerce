<?php
/**
 * Redacted file logger for BreakTopup.
 *
 * Writes daily log files to uploads/breaktopup-logs/ only when logging is
 * enabled in the settings. Secrets, API keys and voucher/name-check codes are
 * never written to disk.
 *
 * @package BreakTopup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Breaktopup_Logger
 */
class Breaktopup_Logger {

	const LOG_DIRNAME     = 'breaktopup-logs';
	const MAX_MESSAGE_LEN = 2000;
	const MAX_CONTEXT_LEN = 8000;
	const MIN_SECRET_LEN  = 6;

	/**
	 * Singleton instance.
	 *
	 * @var Breaktopup_Logger|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance.
	 *
	 * @return Breaktopup_Logger
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Return the protected log directory path, creating it when needed.
	 *
	 * @return string Directory path or empty string when unavailable.
	 */
	public static function get_log_dir() {
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return '';
		}

		$uploads = wp_upload_dir();
		if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}

		$dir = trailingslashit( $uploads['basedir'] ) . self::LOG_DIRNAME;

		if ( ! is_dir( $dir ) ) {
			if ( function_exists( 'wp_mkdir_p' ) ) {
				wp_mkdir_p( $dir );
			}
			if ( ! is_dir( $dir ) ) {
				return '';
			}
		}

		self::protect_dir( $dir );

		return $dir;
	}

	/**
	 * Ensure the log directory cannot be listed or served.
	 *
	 * @param string $dir Log directory.
	 * @return void
	 */
	protected static function protect_dir( $dir ) {
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			@file_put_contents( $htaccess, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}

		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Write a single log line when logging is enabled.
	 *
	 * @param string $level   Log level (debug, info, warning, error...).
	 * @param string $message Short human-readable message.
	 * @param array  $context Optional structured context (recursively redacted).
	 * @return bool True when a line was written.
	 */
	public static function log( $level, $message, $context = array() ) {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}

		$enabled = get_option( 'breaktopup_enable_logging', false );
		if ( is_string( $enabled ) ) {
			$enabled = filter_var( $enabled, FILTER_VALIDATE_BOOLEAN );
		} else {
			$enabled = (bool) $enabled;
		}
		if ( ! $enabled ) {
			return false;
		}

		$level        = self::normalize_level( $level );
		$message_text = self::trim_text( self::redact_string( (string) $message ), self::MAX_MESSAGE_LEN );

		$context_redacted = self::redact( is_array( $context ) ? $context : array( $context ) );
		$context_json     = '';
		if ( ! empty( $context_redacted ) ) {
			$flags   = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
			$encoded = function_exists( 'wp_json_encode' ) ? wp_json_encode( $context_redacted, $flags ) : json_encode( $context_redacted, $flags );
			if ( is_string( $encoded ) && '' !== $encoded ) {
				$context_json = self::trim_text( $encoded, self::MAX_CONTEXT_LEN );
			}
		}

		$dir = self::get_log_dir();
		if ( '' === $dir ) {
			return false;
		}

		$file = $dir . '/breaktopup-' . gmdate( 'Y-m-d' ) . '.log';
		$line = '[' . gmdate( 'Y-m-d H:i:s' ) . ' UTC] [' . $level . '] ' . $message_text;
		if ( '' !== $context_json ) {
			$line .= ' ' . $context_json;
		}
		$line = str_replace( array( "\r", "\n" ), ' ', $line ) . PHP_EOL;

		$written = @file_put_contents( $file, $line, FILE_APPEND | LOCK_EX );

		return false !== $written;
	}

	/**
	 * Normalize a log level to a short uppercase token.
	 *
	 * @param string $level Raw level.
	 * @return string
	 */
	protected static function normalize_level( $level ) {
		$level = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $level ) );

		if ( 'WARN' === $level ) {
			return 'WARNING';
		}

		$allowed = array( 'DEBUG', 'INFO', 'NOTICE', 'WARNING', 'ERROR', 'CRITICAL' );
		if ( ! in_array( $level, $allowed, true ) ) {
			return 'INFO';
		}

		return $level;
	}

	/**
	 * Collapse whitespace and cap length so a single log line stays readable.
	 *
	 * @param string $text      Text to trim.
	 * @param int    $max_length Maximum characters.
	 * @return string
	 */
	protected static function trim_text( $text, $max_length ) {
		$text = (string) $text;
		$text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
		$text = trim( (string) $text );

		if ( strlen( $text ) <= $max_length ) {
			return $text;
		}

		$slice = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max_length, 'UTF-8' ) : substr( $text, 0, $max_length );

		return $slice . '...';
	}

	/**
	 * Recursively redact sensitive keys and values.
	 *
	 * Keys containing api_key/key/secret/signature/token/authorization/code(s)/
	 * playeremail/email/userid/zoneid/charname are replaced. Code arrays are
	 * replaced by a count marker only.
	 *
	 * @param mixed  $value Value to redact.
	 * @param string $key   Owning key name, when known.
	 * @return mixed
	 */
	public static function redact( $value, $key = '' ) {
		$key_norm = strtolower( preg_replace( '/[^A-Za-z0-9]/', '', (string) $key ) );

		if ( '' !== $key_norm && self::is_sensitive_key( $key_norm ) ) {
			if ( false !== strpos( $key_norm, 'code' ) && is_array( $value ) ) {
				return '[redacted codes: ' . count( $value ) . ']';
			}
			return '[redacted]';
		}

		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$child_key   = is_int( $k ) ? '' : (string) $k;
				$out[ $k ]   = self::redact( $v, $child_key );
			}
			return $out;
		}

		if ( is_object( $value ) ) {
			return self::redact( (array) $value, '' );
		}

		if ( is_string( $value ) ) {
			return self::redact_string( $value );
		}

		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}

		return '[redacted]';
	}

	/**
	 * Whether a normalized key name is sensitive.
	 *
	 * @param string $key_norm Lowercase alphanumeric-only key name.
	 * @return bool
	 */
	protected static function is_sensitive_key( $key_norm ) {
		// Allow non-secret API/error code metadata keys to remain readable in logs.
		$allowlist = array( 'apierror', 'errorcode', 'apicode', 'httpcode', 'statuscode' );
		if ( in_array( $key_norm, $allowlist, true ) ) {
			return false;
		}

		$needles = array(
			'apikey',
			'key',
			'secret',
			'signature',
			'token',
			'authorization',
			'codes',
			'code',
			'playeremail',
			'email',
			'userid',
			'zoneid',
			'charname',
		);

		foreach ( $needles as $needle ) {
			if ( false !== strpos( $key_norm, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Scrub secrets from a plain string.
	 *
	 * Removes whsec_* tokens, x-api-key values, bearer tokens, and exact
	 * occurrences of configured API/webhook/router secrets.
	 *
	 * @param string $text Input string.
	 * @return string
	 */
	public static function redact_string( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return $text;
		}

		foreach ( self::get_secret_values() as $secret ) {
			if ( false !== strpos( $text, $secret ) ) {
				$text = str_replace( $secret, '[redacted]', $text );
			}
		}

		$text = preg_replace( '/whsec_[A-Za-z0-9_\-]+/i', '[redacted]', $text );
		$text = preg_replace( '/x-api-key["\']?\s*[:=]\s*["\']?[^\s"\',;}\]]+/i', 'x-api-key: [redacted]', (string) $text );
		$text = preg_replace( '/Bearer\s+[A-Za-z0-9._\-]+/i', 'Bearer [redacted]', (string) $text );

		return (string) $text;
	}

	/**
	 * Collect configured secret values that must never appear in logs.
	 *
	 * @return array
	 */
	protected static function get_secret_values() {
		$secrets = array();

		if ( function_exists( 'get_option' ) ) {
			$options = array(
				'breaktopup_api_key',
				'breaktopup_webhook_secret',
				'breaktopup_router_secret',
				'breaktopup_callback_router_secret',
			);
			foreach ( $options as $option ) {
				$value = get_option( $option, '' );
				if ( is_string( $value ) && '' !== trim( $value ) ) {
					$secrets[] = trim( $value );
				}
			}
		}

		if ( defined( 'BREAKTOPUP_API_KEY' ) && is_string( BREAKTOPUP_API_KEY ) && '' !== trim( BREAKTOPUP_API_KEY ) ) {
			$secrets[] = trim( BREAKTOPUP_API_KEY );
		}

		$unique = array();
		foreach ( $secrets as $secret ) {
			if ( strlen( $secret ) >= self::MIN_SECRET_LEN ) {
				$unique[ $secret ] = strlen( $secret );
			}
		}

		arsort( $unique );

		return array_keys( $unique );
	}
}
