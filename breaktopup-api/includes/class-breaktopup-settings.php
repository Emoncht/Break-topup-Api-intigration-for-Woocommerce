<?php
/**
 * BreakTopup Settings — admin settings page, save handler, diagnostics and tool AJAX.
 *
 * @package BreakTopup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Breaktopup_Settings
 */
class Breaktopup_Settings {

	/** @var Breaktopup_Settings|null */
	private static $instance = null;

	/** @var string Hook suffix returned by add_submenu_page(). */
	private $settings_hook = '';

	/** @var array Option keys, defaults and types. */
	private const DEFAULTS = array(
		'api_key'                        => '',
		'api_base'                       => '',
		'usdt_bdt_rate'                  => 0.0,
		'markup_percent'                 => 0.0,
		'price_rounding'                 => 'whole',
		'auto_update_prices'             => true,
		'clear_sale_price_on_sync'       => true,
		'auto_sync_new_variations'       => false,
		'default_import_status'          => 'publish',
		'sync_interval'                  => '30m',
		'enable_logging'                 => false,
		'webhook_secret'                 => '',
		'order_timeout'                  => 200,
		'auto_complete_paid_orders'      => true,
		'auto_approve_price_changes'     => false,
		'auto_approve_max_increase_pct'  => 15.0,
		'auto_retry_awaiting_balance'    => true,
		'show_codes_to_customer'         => true,
		'show_codes_in_email'            => true,
		'enable_balance_guard'           => true,
		'balance_cache_ttl'              => 60,
		'enable_player_check'            => true,
		'enable_namecheck_tools'         => false,
		'enable_callback_router'         => false,
		'forwarding_urls'                => '',
		'router_secret'                  => '',
		'last_webhook_at'                => '',
		'last_webhook_event'             => '',
		'last_sync_at'                   => '',
		'last_sync_status'               => '',
		'last_sync_stale'                => 'no',
		'last_sync_prices_at'            => '',
		'delete_order_meta_on_uninstall' => false,
	);

	private const BOOL_KEYS = array(
		'auto_update_prices',
		'clear_sale_price_on_sync',
		'auto_sync_new_variations',
		'enable_logging',
		'auto_complete_paid_orders',
		'auto_approve_price_changes',
		'auto_retry_awaiting_balance',
		'show_codes_to_customer',
		'show_codes_in_email',
		'enable_balance_guard',
		'enable_player_check',
		'enable_namecheck_tools',
		'enable_callback_router',
		'delete_order_meta_on_uninstall',
	);

	private const FLOAT_KEYS = array( 'usdt_bdt_rate', 'markup_percent', 'auto_approve_max_increase_pct' );

	private const INT_KEYS = array( 'order_timeout', 'balance_cache_ttl' );

	/** @var array */
	private const TABS = array( 'connection', 'orders', 'pricing', 'import', 'namecheck', 'diagnostics' );

	/** @var array */
	private const SYNC_INTERVALS = array( '15m', '30m', 'hourly', '6h', 'daily' );

	/** @var array */
	private const ROUNDING_MODES = array( 'none', 'whole', 'ending_9' );

	/**
	 * Singleton.
	 *
	 * @return Breaktopup_Settings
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
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_breaktopup_save_settings', array( $this, 'handle_save_settings' ) );

		$ajax_actions = array(
			'test_connection'           => 'ajax_test_connection',
			'list_games'                => 'ajax_list_games',
			'list_products'             => 'ajax_list_products',
			'game_detail'               => 'ajax_game_detail',
			'import_game'               => 'ajax_import_game',
			'import_product'            => 'ajax_import_product',
			'bulk_import_games'         => 'ajax_bulk_import_games',
			'search_wc_products'        => 'ajax_search_wc_products',
			'get_wc_variations'         => 'ajax_get_wc_variations',
			'attach_product'            => 'ajax_attach_product',
			'preview_game_match'        => 'ajax_preview_game_match',
			'import_or_attach_game'     => 'ajax_import_or_attach_game',
			'sync_prices'               => 'ajax_sync_prices',
			'recalculate_prices'        => 'ajax_recalculate_prices',
			'namecheck_status'          => 'ajax_namecheck_status',
			'namecheck_games'           => 'ajax_namecheck_games',
			'namecheck_fields'          => 'ajax_namecheck_fields',
			'namecheck_servers'         => 'ajax_namecheck_servers',
			'namecheck_validate'        => 'ajax_namecheck_validate',
			'namecheck_mlbb_region'     => 'ajax_namecheck_mlbb_region',
			'namecheck_mlbb_double_diamonds' => 'ajax_namecheck_mlbb_double_diamonds',
			'namecheck_roblox'          => 'ajax_namecheck_roblox',
			'namecheck_buy'             => 'ajax_namecheck_buy',
		);

		foreach ( $ajax_actions as $action => $method ) {
			add_action( 'wp_ajax_breaktopup_' . $action, array( $this, $method ) );
		}
	}

	/**
	 * Get a typed BreakTopup setting.
	 *
	 * @param string $key     Setting key without the breaktopup_ prefix.
	 * @param mixed  $default Optional fallback when the option has never been saved.
	 * @return mixed
	 */
	public function get( $key, $default = null ) {
		$option   = 'breaktopup_' . $key;
		$sentinel = '__breaktopup_option_missing__';
		$raw      = get_option( $option, $sentinel );
		$has_map  = array_key_exists( $key, self::DEFAULTS );

		if ( $raw === $sentinel ) {
			$value = ( null !== $default ) ? $default : ( $has_map ? self::DEFAULTS[ $key ] : null );
		} else {
			$value = $raw;
		}

		if ( in_array( $key, self::BOOL_KEYS, true ) ) {
			if ( is_bool( $value ) ) {
				return $value;
			}
			return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
		}
		if ( in_array( $key, self::FLOAT_KEYS, true ) ) {
			return (float) $value;
		}
		if ( in_array( $key, self::INT_KEYS, true ) ) {
			return (int) $value;
		}
		if ( $has_map && is_string( self::DEFAULTS[ $key ] ) ) {
			return (string) $value;
		}
		return $value;
	}

	/**
	 * Calculate a BDT selling price from a BreakTopup USD cost.
	 *
	 * @param float      $cost_usd Cost for one unit in USD.
	 * @param float|null $rate     Optional BDT per USD override.
	 * @param float|null $markup   Optional markup percent override.
	 * @param string|null $rounding Optional rounding mode override.
	 * @return float
	 */
	public function calculate_sell_price_bdt( $cost_usd, $rate = null, $markup = null, $rounding = null ) {
		$cost_usd = (float) $cost_usd;
		if ( ! is_finite( $cost_usd ) || $cost_usd <= 0 ) {
			return 0.0;
		}

		$rate = ( null === $rate ) ? (float) $this->get( 'usdt_bdt_rate' ) : (float) $rate;
		if ( ! is_finite( $rate ) || $rate <= 0 ) {
			return 0.0;
		}

		$markup   = ( null === $markup ) ? (float) $this->get( 'markup_percent' ) : (float) $markup;
		if ( ! is_finite( $markup ) ) {
			return 0.0;
		}
		$rounding = ( null === $rounding ) ? (string) $this->get( 'price_rounding' ) : (string) $rounding;

		$raw = $cost_usd * $rate * ( 1 + ( $markup / 100 ) );
		if ( ! is_finite( $raw ) || $raw <= 0 ) {
			return 0.0;
		}

		switch ( $rounding ) {
			case 'none':
				$price = round( $raw, 2 );
				break;
			case 'ending_9':
				$price = ceil( ( $raw + 1 ) / 10 ) * 10 - 1;
				break;
			case 'whole':
			default:
				$price = ceil( $raw );
				break;
		}

		if ( ! is_finite( $price ) ) {
			return 0.0;
		}

		return max( 0.0, round( (float) $price, 2 ) );
	}

	/**
	 * Add the BreakTopup submenu under WooCommerce.
	 */
	public function add_menu_page() {
		$this->settings_hook = add_submenu_page(
			'woocommerce',
			'BreakTopup Settings',
			'BreakTopup',
			'manage_woocommerce',
			'breaktopup-settings',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue shared admin assets only on the BreakTopup settings screen.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( '' === $this->settings_hook || $hook_suffix !== $this->settings_hook ) {
			return;
		}

		$version = defined( 'BREAKTOPUP_VERSION' ) ? BREAKTOPUP_VERSION : '1.0.0';
		$base    = defined( 'BREAKTOPUP_PLUGIN_URL' ) ? BREAKTOPUP_PLUGIN_URL : plugin_dir_url( dirname( __FILE__ ) );
		$css_ver = ( defined( 'BREAKTOPUP_PLUGIN_DIR' ) && file_exists( BREAKTOPUP_PLUGIN_DIR . 'assets/css/admin.css' ) ) ? $version . '.' . filemtime( BREAKTOPUP_PLUGIN_DIR . 'assets/css/admin.css' ) : $version;
		$js_ver  = ( defined( 'BREAKTOPUP_PLUGIN_DIR' ) && file_exists( BREAKTOPUP_PLUGIN_DIR . 'assets/js/admin.js' ) ) ? $version . '.' . filemtime( BREAKTOPUP_PLUGIN_DIR . 'assets/js/admin.js' ) : $version;

		wp_enqueue_style(
			'breaktopup-admin',
			trailingslashit( $base ) . 'assets/css/admin.css',
			array(),
			$css_ver
		);

		wp_enqueue_script(
			'breaktopup-admin',
			trailingslashit( $base ) . 'assets/js/admin.js',
			array(),
			$js_ver,
			true
		);

		wp_localize_script(
			'breaktopup-admin',
			'BreaktopupSettings',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'breaktopup_admin_nonce' ),
				'buyNonce'   => current_user_can( 'manage_options' ) ? wp_create_nonce( 'breaktopup_namecheck_buy_nonce' ) : '',
				'adminUrl'   => admin_url(),
				'webhookUrl' => rest_url( 'breaktopup/v1/webhook' ),
			)
		);
	}

	/**
	 * Per-user transient key for settings notices.
	 *
	 * @return string
	 */
	private function notice_key() {
		return 'breaktopup_settings_notice_' . get_current_user_id();
	}

	/**
	 * Save settings from the single settings form.
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die(
				esc_html__( 'You do not have permission to change BreakTopup settings.', 'breaktopup-api' ),
				esc_html__( 'Forbidden', 'breaktopup-api' ),
				array( 'response' => 403 )
			);
		}

		check_admin_referer( 'breaktopup_save_settings', 'breaktopup_settings_nonce' );

		// Capture old values needed for change detection before writing.
		$old_rate     = (float) $this->get( 'usdt_bdt_rate' );
		$old_markup   = (float) $this->get( 'markup_percent' );
		$old_rounding = (string) $this->get( 'price_rounding' );
		$old_auto     = (bool) $this->get( 'auto_update_prices' );
		$old_interval = (string) $this->get( 'sync_interval' );
		$old_max_inc  = (float) $this->get( 'auto_approve_max_increase_pct' );
		$is_admin     = current_user_can( 'manage_options' );
		$errors       = array();

		// Secrets: blank input keeps the stored value; explicit clear removes it.
		// Strip control characters only so secrets containing %, <, etc. are preserved.
		$api_key = (string) $this->get( 'api_key' );
		$new_key = $this->sanitize_secret( $this->post_raw( 'api_key' ) );
		if ( ! empty( $_POST['clear_api_key'] ) ) {
			$api_key = '';
		} elseif ( '' !== $new_key ) {
			$api_key = $new_key;
		}

		$webhook_secret = (string) $this->get( 'webhook_secret' );
		$new_webhook    = $this->sanitize_secret( $this->post_raw( 'webhook_secret' ) );
		if ( ! empty( $_POST['clear_webhook_secret'] ) ) {
			$webhook_secret = '';
		} elseif ( '' !== $new_webhook ) {
			$webhook_secret = $new_webhook;
		}

		// Pricing fields (strict numeric/finite/range validation).
		$rate     = $old_rate;
		$rate_raw = trim( $this->post_raw( 'usdt_bdt_rate' ) );
		if ( '' !== $rate_raw ) {
			if ( ! is_numeric( $rate_raw ) ) {
				$errors[] = 'USDT → BDT Rate must be a valid number.';
			} else {
				$rate_val = (float) $rate_raw;
				if ( ! is_finite( $rate_val ) || ( 0.0 !== $rate_val && ( $rate_val < 1.0 || $rate_val > 10000.0 ) ) ) {
					$errors[] = 'USDT → BDT Rate must be 0 (disabled) or between 1 and 10000.';
				} else {
					$rate = $rate_val;
				}
			}
		}

		$markup     = $old_markup;
		$markup_raw = trim( $this->post_raw( 'markup_percent' ) );
		if ( '' !== $markup_raw ) {
			if ( ! is_numeric( $markup_raw ) ) {
				$errors[] = 'Markup Percent must be a valid number.';
			} else {
				$markup_val = (float) $markup_raw;
				if ( ! is_finite( $markup_val ) || $markup_val < 0.0 || $markup_val > 1000.0 ) {
					$errors[] = 'Markup Percent must be between 0 and 1000.';
				} else {
					$markup = $markup_val;
				}
			}
		}

		$rounding_post = sanitize_key( $this->post_raw( 'price_rounding' ) );
		$rounding      = in_array( $rounding_post, self::ROUNDING_MODES, true ) ? $rounding_post : $old_rounding;
		if ( ! in_array( $rounding, self::ROUNDING_MODES, true ) ) {
			$rounding = 'whole';
		}

		$interval_post = sanitize_key( $this->post_raw( 'sync_interval' ) );
		$interval      = in_array( $interval_post, self::SYNC_INTERVALS, true ) ? $interval_post : $old_interval;
		if ( ! in_array( $interval, self::SYNC_INTERVALS, true ) ) {
			$interval = '30m';
		}

		// Numeric order/guard fields.
		$timeout_raw = trim( $this->post_raw( 'order_timeout' ) );
		$timeout     = ( '' === $timeout_raw ) ? 200 : min( 300, max( 190, absint( $timeout_raw ) ) );
		$cache_raw   = trim( $this->post_raw( 'balance_cache_ttl' ) );
		$cache_ttl   = ( '' === $cache_raw ) ? 0 : min( 3600, max( 0, absint( $cache_raw ) ) );

		$max_inc_pct = $old_max_inc > 0 ? $old_max_inc : 15.0;
		$max_inc_raw = trim( $this->post_raw( 'auto_approve_max_increase_pct' ) );
		if ( '' !== $max_inc_raw ) {
			if ( ! is_numeric( $max_inc_raw ) ) {
				$errors[] = 'Max auto-approve cost spike (%) must be a valid number.';
			} else {
				$max_inc_val = (float) $max_inc_raw;
				if ( ! is_finite( $max_inc_val ) || $max_inc_val < 1.0 || $max_inc_val > 500.0 ) {
					$errors[] = 'Max auto-approve cost spike (%) must be between 1 and 500.';
				} else {
					$max_inc_pct = $max_inc_val;
				}
			}
		}

		$import_stat = sanitize_key( $this->post_raw( 'default_import_status' ) );
		if ( ! in_array( $import_stat, array( 'publish', 'draft' ), true ) ) {
			$import_stat = 'publish';
		}

		$values = array(
			'api_key'                       => $api_key,
			'webhook_secret'                => $webhook_secret,
			'usdt_bdt_rate'                 => $rate,
			'markup_percent'                => $markup,
			'price_rounding'                => $rounding,
			'sync_interval'                 => $interval,
			'order_timeout'                 => $timeout,
			'balance_cache_ttl'             => $cache_ttl,
			'auto_approve_max_increase_pct' => $max_inc_pct,
			'default_import_status'         => $import_stat,
		);

		// Admin-only settings: api_base, router_secret, forwarding_urls, enable_callback_router.
		if ( $is_admin ) {
			$router_secret = (string) $this->get( 'router_secret' );
			$new_router    = $this->sanitize_secret( $this->post_raw( 'router_secret' ) );
			if ( ! empty( $_POST['clear_router_secret'] ) ) {
				$router_secret = '';
			} elseif ( '' !== $new_router ) {
				$router_secret = $new_router;
			}
			$values['router_secret'] = $router_secret;

			$api_base_raw = trim( $this->post_raw( 'api_base' ) );
			if ( '' === $api_base_raw ) {
				$values['api_base'] = '';
			} else {
				$validated_base = $this->validate_api_base( $api_base_raw );
				if ( false === $validated_base ) {
					$errors[] = 'API Base URL must be an HTTPS URL on an allowed host without embedded credentials.';
				} else {
					$values['api_base'] = $validated_base;
				}
			}

			$forwarding_raw  = $this->post_raw( 'forwarding_urls' );
			$forwarding_urls = array();
			$dropped_fwd     = 0;
			foreach ( preg_split( '/\r\n|\r|\n/', $forwarding_raw ) as $line ) {
				$line = trim( $line );
				if ( '' === $line ) {
					continue;
				}
				if ( strlen( $line ) > 512 ) {
					$dropped_fwd++;
					continue;
				}
				$clean  = esc_url_raw( $line, array( 'https' ) );
				$parsed = ( '' !== $clean ) ? wp_parse_url( $clean ) : false;
				if ( '' === $clean || ! is_array( $parsed ) || empty( $parsed['scheme'] ) || 'https' !== strtolower( $parsed['scheme'] ) || empty( $parsed['host'] ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
					$dropped_fwd++;
					continue;
				}
				if ( count( $forwarding_urls ) >= 5 ) {
					$dropped_fwd++;
					continue;
				}
				$forwarding_urls[] = $clean;
			}
			if ( $dropped_fwd > 0 ) {
				$errors[] = 'Some forwarding URLs were ignored (HTTPS only, max 5 URLs, max 512 chars each).';
			}
			$values['forwarding_urls'] = implode( "\n", array_values( array_unique( $forwarding_urls ) ) );
		}

		$no_autoload_keys = array( 'api_key', 'webhook_secret', 'router_secret', 'forwarding_urls' );
		foreach ( $values as $key => $value ) {
			if ( in_array( $key, $no_autoload_keys, true ) ) {
				update_option( 'breaktopup_' . $key, $value, false );
			} else {
				update_option( 'breaktopup_' . $key, $value );
			}
		}

		$bool_keys = array(
			'auto_update_prices',
			'clear_sale_price_on_sync',
			'auto_sync_new_variations',
			'auto_complete_paid_orders',
			'auto_approve_price_changes',
			'auto_retry_awaiting_balance',
			'show_codes_to_customer',
			'show_codes_in_email',
			'enable_balance_guard',
			'enable_player_check',
			'enable_namecheck_tools',
			'enable_logging',
			'delete_order_meta_on_uninstall',
		);
		if ( $is_admin ) {
			$bool_keys[] = 'enable_callback_router';
		}
		foreach ( $bool_keys as $bool_key ) {
			update_option( 'breaktopup_' . $bool_key, ! empty( $_POST[ $bool_key ] ) ? '1' : '0' );
		}

		update_option( 'breaktopup_last_saved_at', gmdate( 'Y-m-d H:i:s' ) . ' UTC' );

		$new_auto = ! empty( $_POST['auto_update_prices'] );
		$pricing_changed = ( abs( $rate - $old_rate ) > 0.0000001 )
			|| ( abs( $markup - $old_markup ) > 0.0000001 )
			|| ( $rounding !== $old_rounding );
		$schedule_changed = ( $new_auto !== $old_auto ) || ( $interval !== $old_interval );

		$notice = array(
			'type'    => empty( $errors ) ? 'success' : 'error',
			'message' => empty( $errors ) ? 'Settings saved.' : ( 'Settings saved with validation errors: ' . implode( ' ', $errors ) ),
		);

		if ( $pricing_changed ) {
			if ( $rate > 0 ) {
				if ( class_exists( 'Breaktopup_Importer' ) && method_exists( 'Breaktopup_Importer', 'recalculate_all_prices' ) ) {
					try {
						$recalc = Breaktopup_Importer::instance()->recalculate_all_prices();
						if ( is_array( $recalc ) ) {
							$parts = array();
							if ( array_key_exists( 'updated', $recalc ) ) {
								$parts[] = (int) $recalc['updated'] . ' updated';
							}
							if ( array_key_exists( 'manual_skipped', $recalc ) ) {
								$parts[] = (int) $recalc['manual_skipped'] . ' manual-locked skipped';
							}
							if ( array_key_exists( 'skipped', $recalc ) ) {
								$parts[] = (int) $recalc['skipped'] . ' skipped';
							}
							$summary = empty( $parts ) ? '' : ' ' . implode( ', ', $parts ) . '.';
							$notice['message'] .= ' Prices recalculated.' . $summary;
							if ( isset( $recalc['ok'] ) && ! $recalc['ok'] ) {
								$notice['type'] = 'warning';
								if ( ! empty( $recalc['message'] ) ) {
									$notice['message'] .= ' ' . sanitize_text_field( (string) $recalc['message'] );
								}
							}
						}
					} catch ( \Throwable $e ) {
						$notice['type']     = 'warning';
						$notice['message'] .= ' Price recalculation could not be completed.';
					}
				}
			} else {
				$notice['type']     = 'warning';
				$notice['message'] .= ' Prices were not recalculated because the USDT → BDT rate is 0.';
			}
		}

		if ( $schedule_changed ) {
			if ( class_exists( 'Breaktopup_Importer' ) && method_exists( 'Breaktopup_Importer', 'reschedule_sync' ) ) {
				try {
					Breaktopup_Importer::instance()->reschedule_sync( true );
					$notice['message'] .= ' Sync schedule updated.';
				} catch ( \Throwable $e ) {
					$notice['type']     = 'warning';
					$notice['message'] .= ' Sync schedule could not be updated.';
				}
			}
		}

		set_transient( $this->notice_key(), $notice, 120 );

		$tab_post = sanitize_key( $this->post_raw( 'tab' ) );
		$tab      = in_array( $tab_post, self::TABS, true ) ? $tab_post : 'connection';

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'breaktopup-settings',
					'tab'  => $tab,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Current settings page URL for a given tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	private function page_url( $tab = 'connection' ) {
		return add_query_arg(
			array(
				'page' => 'breaktopup-settings',
				'tab'  => $tab,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Format a float for a number input without locale separators.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private function number_value( $value ) {
		$value = (float) $value;
		$out   = rtrim( rtrim( number_format( $value, 4, '.', '' ), '0' ), '.' );
		return ( '' === $out ) ? '0' : $out;
	}

	/**
	 * Build a status badge.
	 *
	 * @param string $label  Badge label.
	 * @param string $status success|partial|failed|pending|review|repriced_needs_review|repriced|unknown|awaiting_balance|awaiting.
	 * @return string
	 */
	private function badge( $label, $status ) {
		$allowed = array( 'success', 'partial', 'failed', 'pending', 'review', 'repriced_needs_review', 'repriced', 'unknown', 'awaiting_balance', 'awaiting' );
		$status  = in_array( $status, $allowed, true ) ? $status : 'unknown';
		return '<span class="breaktopup-badge breaktopup-badge-' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Copy-to-clipboard button markup.
	 *
	 * @param string $value Value to copy.
	 * @param string $label Button label.
	 * @return string
	 */
	private function copy_button( $value, $label = 'Copy' ) {
		return '<button type="button" class="button button-small breaktopup-copy" data-copy="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Render the settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'breaktopup-api' ), '', array( 'response' => 403 ) );
		}

		$active_tab = 'connection';
		if ( isset( $_GET['tab'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$requested = sanitize_key( wp_unslash( $_GET['tab'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( in_array( $requested, self::TABS, true ) ) {
				$active_tab = $requested;
			}
		}

		$notice = get_transient( $this->notice_key() );
		if ( is_array( $notice ) ) {
			delete_transient( $this->notice_key() );
		} else {
			$notice = null;
		}

		$tabs = array(
			'connection'  => 'Connection',
			'orders'      => 'Orders & Webhook',
			'pricing'     => 'Pricing',
			'import'      => 'Import & Sync',
			'namecheck'   => 'Name Check',
			'diagnostics' => 'Diagnostics & Logs',
		);

		?>
		<div class="wrap breaktopup-settings-wrap">
			<h1 class="wp-heading-inline">BreakTopup Settings</h1>
			<p class="breaktopup-page-subtitle">Configure the BreakTopup Reseller API integration, BDT pricing, scheduled sync, and admin tools.</p>

			<?php if ( $notice ) : ?>
				<?php
				$notice_type = isset( $notice['type'] ) ? sanitize_key( $notice['type'] ) : 'success';
				if ( ! in_array( $notice_type, array( 'success', 'error', 'warning', 'info' ), true ) ) {
					$notice_type = 'success';
				}
				?>
				<div class="notice notice-<?php echo esc_attr( $notice_type ); ?> is-dismissible breaktopup-notice">
					<p><?php echo esc_html( isset( $notice['message'] ) ? $notice['message'] : '' ); ?></p>
				</div>
			<?php endif; ?>

			<nav class="breaktopup-tabs" role="tablist" aria-label="BreakTopup settings sections">
				<?php foreach ( $tabs as $tab_slug => $tab_label ) : ?>
					<button type="button"
						id="breaktopup-tab-<?php echo esc_attr( $tab_slug ); ?>"
						class="breaktopup-tab<?php echo ( $active_tab === $tab_slug ) ? ' is-active' : ''; ?>"
						data-tab="<?php echo esc_attr( $tab_slug ); ?>"
						role="tab"
						aria-selected="<?php echo ( $active_tab === $tab_slug ) ? 'true' : 'false'; ?>"
						aria-controls="breaktopup-panel-<?php echo esc_attr( $tab_slug ); ?>">
						<?php echo esc_html( $tab_label ); ?>
					</button>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="breaktopup-settings-form" class="breaktopup-settings-form">
				<input type="hidden" name="action" value="breaktopup_save_settings" />
				<input type="hidden" name="tab" id="breaktopup-active-tab" value="<?php echo esc_attr( $active_tab ); ?>" />
				<?php wp_nonce_field( 'breaktopup_save_settings', 'breaktopup_settings_nonce' ); ?>

				<div class="breaktopup-save-bar">
					<p class="breaktopup-save-hint">Save applies all sections. Pricing changes recalculate mapped BDT prices automatically when the rate is set above 0.</p>
					<button type="submit" class="button button-primary button-hero breaktopup-save-settings">Save Settings</button>
				</div>

				<?php
				$this->render_connection_panel( $active_tab );
				$this->render_orders_panel( $active_tab );
				$this->render_pricing_panel( $active_tab );
				$this->render_import_panel( $active_tab );
				$this->render_namecheck_panel( $active_tab );
				$this->render_diagnostics_panel( $active_tab );
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Determine whether a panel should start visible.
	 *
	 * @param string $tab_slug   Panel tab slug.
	 * @param string $active_tab Active tab slug.
	 * @return string
	 */
	private function panel_open( $tab_slug, $active_tab ) {
		$active = ( $tab_slug === $active_tab );
		return '<section id="breaktopup-panel-' . esc_attr( $tab_slug ) . '" class="breaktopup-panel' . ( $active ? ' is-active' : '' ) . '" data-panel="' . esc_attr( $tab_slug ) . '" role="tabpanel" aria-labelledby="breaktopup-tab-' . esc_attr( $tab_slug ) . '"' . ( $active ? '' : ' hidden' ) . '>';
	}

	/**
	 * Render the Connection panel.
	 *
	 * @param string $active_tab Active tab.
	 */
	private function render_connection_panel( $active_tab ) {
		$api_key_set = '' !== (string) $this->get( 'api_key' );
		$api_base    = (string) $this->get( 'api_base' );
		$webhook_url = rest_url( 'breaktopup/v1/webhook' );
		echo $this->panel_open( 'connection', $active_tab ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in panel_open().
		?>
		<div class="breaktopup-card">
			<h2>API Connection</h2>
			<p class="description">Requests are made server-side with the <code>x-api-key</code> header against the BreakTopup Reseller API. Stored secrets are never rendered back into this page.</p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="breaktopup-api-key">API Key</label></th>
					<td>
						<input type="password" id="breaktopup-api-key" name="api_key" class="regular-text" value="" autocomplete="new-password" spellcheck="false"
							placeholder="<?php echo esc_attr( $api_key_set ? 'Saved — leave blank to keep existing key' : 'Enter your BreakTopup API key' ); ?>" />
						<?php echo $this->badge( $api_key_set ? 'Saved' : 'Not set', $api_key_set ? 'success' : 'failed' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<p class="description">Generate the key on the BreakTopup developer page and whitelist this server's public IP. Leave blank to keep the saved key.</p>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-clear-api-key" name="clear_api_key" value="1" />
							Clear saved API key
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="breaktopup-api-base">API Base URL</label></th>
					<td>
						<?php $can_manage_options = current_user_can( 'manage_options' ); ?>
						<input type="url" id="breaktopup-api-base" name="api_base" class="regular-text code" value="<?php echo esc_attr( $api_base ); ?>" placeholder="https://breaktopup.com/api/v1" <?php disabled( ! $can_manage_options ); ?> />
						<p class="description">Optional. Leave blank to use the official base <code>https://breaktopup.com/api/v1</code>.<?php echo $can_manage_options ? '' : ' <em>Restricted to site administrators (<code>manage_options</code>).</em>'; ?></p>
					</td>
				</tr>
			</table>
		</div>

		<div class="breaktopup-card">
			<h2>Test Connection</h2>
			<p>Verifies the saved API key with <code>GET /balance</code> (wallet balance in USD) and checks the server's public IP for API whitelisting.</p>
			<button type="button" class="button button-secondary breaktopup-test-connection">Test Connection</button>
			<div id="breaktopup-connection-result" class="breaktopup-result breaktopup-connection-result" aria-live="polite"></div>
		</div>

		<div class="breaktopup-card">
			<h2>Webhook URL</h2>
			<p>Paste this URL into the BreakTopup dashboard under <strong>Order webhook</strong> to receive <code>order.updated</code> events.</p>
			<div class="breaktopup-copy-row">
				<code class="breaktopup-code breaktopup-webhook-url"><?php echo esc_html( $webhook_url ); ?></code>
				<?php echo $this->copy_button( $webhook_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
			<p class="description">The endpoint answers 2xx before doing slow work. BreakTopup retries failed deliveries for about 21 hours with the same event ID.</p>
		</div>
		</section>
		<?php
	}

	/**
	 * Render the Orders & Webhook panel.
	 *
	 * @param string $active_tab Active tab.
	 */
	private function render_orders_panel( $active_tab ) {
		$webhook_url       = rest_url( 'breaktopup/v1/webhook' );
		$webhook_secret    = '' !== (string) $this->get( 'webhook_secret' );
		$router_secret_set = '' !== (string) $this->get( 'router_secret' );
		$timeout           = min( 300, max( 190, (int) $this->get( 'order_timeout' ) ) );
		$forwarding_urls   = (string) $this->get( 'forwarding_urls' );
		$can_manage_options = current_user_can( 'manage_options' );
		echo $this->panel_open( 'orders', $active_tab ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<div class="breaktopup-card">
			<h2>Order Behaviour &amp; Webhook</h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Webhook URL</th>
					<td>
						<div class="breaktopup-copy-row">
							<code class="breaktopup-code breaktopup-webhook-url"><?php echo esc_html( $webhook_url ); ?></code>
							<?php echo $this->copy_button( $webhook_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</div>
						<p class="description">Must be HTTPS on port 443 with a valid certificate and public IPv4 address. Send <code>webhook.test</code> from the BreakTopup dashboard to verify delivery.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="breaktopup-webhook-secret">Webhook Signing Secret</label></th>
					<td>
						<input type="password" id="breaktopup-webhook-secret" name="webhook_secret" class="regular-text" value="" autocomplete="new-password" spellcheck="false"
							placeholder="<?php echo esc_attr( $webhook_secret ? 'Saved — leave blank to keep existing secret' : 'Paste the whsec_… signing secret' ); ?>" />
						<?php echo $this->badge( $webhook_secret ? 'Saved' : 'Not set', $webhook_secret ? 'success' : 'failed' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<p class="description">Use the <strong>whole secret including <code>whsec_</code></strong>. Signature verification computes <code>sha256=</code> + HMAC-SHA256 of <code>timestamp + "." + raw_body</code> with this secret, compares with <code>hash_equals</code>, and rejects timestamps older than 5 minutes.</p>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-clear-webhook-secret" name="clear_webhook_secret" value="1" />
							Clear saved webhook secret
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="breaktopup-order-timeout">Order Timeout (seconds)</label></th>
					<td>
						<input type="number" id="breaktopup-order-timeout" name="order_timeout" class="small-text" min="190" max="300" step="1" value="<?php echo esc_attr( (string) $timeout ); ?>" />
						<p class="description">Timeout for <code>POST /order</code> (<code>190</code>–<code>300</code> seconds; default <code>200</code>). The API can take up to 3 minutes to answer.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Fulfilment</th>
					<td>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-auto-complete-paid-orders" name="auto_complete_paid_orders" value="1" <?php checked( (bool) $this->get( 'auto_complete_paid_orders' ) ); ?> />
							Auto-complete paid WooCommerce orders when all BreakTopup items are delivered
						</label>
						<p class="description">Only final <code>order.status = success</code> counts as delivered. <code>pending</code>, <code>processing</code>, and <code>review</code> are not final.</p>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-auto-approve-price-changes" name="auto_approve_price_changes" value="1" <?php checked( (bool) $this->get( 'auto_approve_price_changes' ) ); ?> />
							Zero-review mode: automatically adjust variation/product price &amp; retry on BreakTopup <code>409 price_changed</code> (no manual review)
						</label>
						<p class="description">Updates <code>_bt_cost_usd</code>, recomputes the WooCommerce BDT price, and immediately retries with the same <code>orderid</code> (capped at 2 auto-reprice attempts per item).</p>
						<div class="breaktopup-inline-field" style="margin:6px 0 8px;">
							<label for="breaktopup-auto-approve-max-increase">Max auto-approve cost spike (%)</label>
							<input type="number" id="breaktopup-auto-approve-max-increase" name="auto_approve_max_increase_pct" class="small-text" min="1" max="500" step="0.1" value="<?php echo esc_attr( $this->number_value( (float) $this->get( 'auto_approve_max_increase_pct' ) ) ); ?>" />
							<span class="description">Allowed cost spike percentage (<code>1</code>–<code>500</code>; default <code>15</code>) when zero-review mode is enabled.</span>
						</div>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-auto-retry-awaiting-balance" name="auto_retry_awaiting_balance" value="1" <?php checked( (bool) $this->get( 'auto_retry_awaiting_balance' ) ); ?> />
							Automatically re-queue <code>awaiting_balance</code> orders when wallet balance recovers during sync
						</label>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-show-codes-to-customer" name="show_codes_to_customer" value="1" <?php checked( (bool) $this->get( 'show_codes_to_customer' ) ); ?> />
							Show voucher codes to the customer in My Account / order view
						</label>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-show-codes-in-email" name="show_codes_in_email" value="1" <?php checked( (bool) $this->get( 'show_codes_in_email' ) ); ?> />
							Include voucher codes in customer emails
						</label>
						<p class="description">Each code is shown whole because some vouchers include a PIN or serial number. Admin order screens always show delivered codes.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Balance Guard</th>
					<td>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-enable-balance-guard" name="enable_balance_guard" value="1" <?php checked( (bool) $this->get( 'enable_balance_guard' ) ); ?> />
							Enable soft pre-submit balance guard (<code>GET /balance</code>)
						</label>
						<p class="description">A guard failure sets the item to <code>awaiting_balance</code> without calling <code>POST /order</code>. This is only a soft pre-check: <strong>HTTP 402 <code>insufficient_balance</code> from <code>POST /order</code> is the source of truth</strong> and consumes that <code>orderid</code>. Top up the wallet, then retry with a new order ID.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="breaktopup-balance-cache-ttl">Balance Cache TTL</label></th>
					<td>
						<input type="number" id="breaktopup-balance-cache-ttl" name="balance_cache_ttl" class="small-text" min="0" max="3600" step="1" value="<?php echo esc_attr( (string) min( 3600, max( 0, (int) $this->get( 'balance_cache_ttl' ) ) ) ); ?>" />
						<p class="description">Seconds to cache the wallet balance (<code>0</code>–<code>3600</code>). Set to <code>0</code> to disable caching. Retries always fetch a fresh balance when the guard runs.</p>
					</td>
				</tr>
			</table>
		</div>

		<div class="breaktopup-card">
			<h2>Callback Router (Optional)</h2>
			<p class="description">If several sites share one BreakTopup account, the site whose webhook URL is configured in BreakTopup can forward unrecognized callbacks to other sites. Router secret is shared between forwarding and receiving sites.<?php echo $can_manage_options ? '' : ' <em>Restricted to site administrators (<code>manage_options</code>).</em>'; ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Routing</th>
					<td>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-enable-callback-router" name="enable_callback_router" value="1" <?php checked( (bool) $this->get( 'enable_callback_router' ) ); ?> <?php disabled( ! $can_manage_options ); ?> />
							Enable callback forwarding for orders not found locally
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="breaktopup-forwarding-urls">Forwarding URLs</label></th>
					<td>
						<textarea id="breaktopup-forwarding-urls" name="forwarding_urls" rows="4" cols="60" class="large-text code" placeholder="https://other-site.example/wp-json/breaktopup/v1/webhook/receive" <?php disabled( ! $can_manage_options ); ?>><?php echo $can_manage_options ? esc_textarea( $forwarding_urls ) : ''; ?></textarea>
						<p class="description">One HTTPS URL per line (max 5 URLs, max 512 chars each).<?php echo $can_manage_options ? ' These should be the webhook/receive endpoints of your other sites. Invalid lines are discarded on save.' : ' Hidden for non-administrators.'; ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="breaktopup-router-secret">Router Secret</label></th>
					<td>
						<input type="password" id="breaktopup-router-secret" name="router_secret" class="regular-text" value="" autocomplete="new-password" spellcheck="false"
							placeholder="<?php echo esc_attr( $router_secret_set ? 'Saved — leave blank to keep existing secret' : 'Shared router secret (optional)' ); ?>" <?php disabled( ! $can_manage_options ); ?> />
						<?php echo $this->badge( $router_secret_set ? 'Saved' : 'Not set', $router_secret_set ? 'success' : 'unknown' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<p class="description">Must be identical on the router site and all receiving sites. Leave blank to keep the saved secret.</p>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-clear-router-secret" name="clear_router_secret" value="1" <?php disabled( ! $can_manage_options ); ?> />
							Clear saved router secret
						</label>
					</td>
				</tr>
			</table>
		</div>

		<div class="breaktopup-callout">
			<strong>Result authority:</strong> decide delivery only from <code>order.status</code> (<code>success</code>, <code>partial</code>, <code>failed</code> are final; <code>pending</code>, <code>processing</code>, <code>review</code> are not). The API's top-level <code>success</code> flag is not a delivery result. Webhook signatures are verified over the raw body with HMAC-SHA256 and timestamp skew protection before any JSON is processed.
		</div>
		</section>
		<?php
	}

	/**
	 * Render the Pricing panel.
	 *
	 * @param string $active_tab Active tab.
	 */
	private function render_pricing_panel( $active_tab ) {
		$rate         = (float) $this->get( 'usdt_bdt_rate' );
		$markup       = (float) $this->get( 'markup_percent' );
		$rounding     = (string) $this->get( 'price_rounding' );
		$sync_interval = (string) $this->get( 'sync_interval' );

		$rounding_labels = array(
			'none'     => 'Round to 2 decimals',
			'whole'    => 'Round up to nearest whole BDT',
			'ending_9' => 'Round up to price ending in 9',
		);
		$interval_labels = array(
			'15m'    => 'Every 15 minutes',
			'30m'    => 'Every 30 minutes',
			'hourly' => 'Every hour',
			'6h'     => 'Every 6 hours',
			'daily'  => 'Daily',
		);

		echo $this->panel_open( 'pricing', $active_tab ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<div class="breaktopup-card">
			<h2>BDT Pricing Formula</h2>
			<p>BreakTopup prices and wallet balance are in USD. Store prices are derived in BDT:</p>
			<p class="breaktopup-formula"><code>cost_usd × usdt_bdt_rate × (1 + markup_percent / 100)</code>, then rounded by <code>price_rounding</code>.</p>
			<ul class="breaktopup-list">
				<li><strong>Cost USD</strong> is the BreakTopup price for one unit and is stored in <code>_bt_cost_usd</code>. <code>expectedPrice</code> sent to the API is always this USD cost, never the BDT selling price.</li>
				<li><strong>Sale prices are untouched.</strong> Auto-updates write the regular price; active sale prices remain as configured.</li>
				<li><strong>Manual price lock:</strong> products/variations with <code>_bt_manual_price = yes</code> are skipped by recalculation and sync.</li>
				<li>Changing the rate, markup, or rounding and saving triggers recalculation from stored USD cost with <strong>no API call</strong> when the rate is above 0.</li>
			</ul>
		</div>

		<div class="breaktopup-card">
			<h2>Exchange Rate, Markup &amp; Schedule</h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="breaktopup-usdt-bdt-rate">USDT → BDT Rate</label></th>
					<td>
						<input type="number" id="breaktopup-usdt-bdt-rate" name="usdt_bdt_rate" class="small-text" min="0" max="10000" step="0.0001" value="<?php echo esc_attr( $this->number_value( $rate ) ); ?>" />
						<span class="breaktopup-unit">BDT per 1 USDT/USD</span>
						<?php if ( $rate <= 0 ) : ?>
							<?php echo $this->badge( 'Rate required for pricing', 'awaiting' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<?php else : ?>
							<?php echo $this->badge( 'Rate set', 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<?php endif; ?>
						<p class="description"><strong>Required for automatic BDT pricing.</strong> Example: <code>125.00</code> means 1 USDT/USD = 125 BDT. When this is <code>0</code>, calculated selling prices are <code>0</code> and pricing stays disabled.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="breaktopup-markup-percent">Markup Percent</label></th>
					<td>
						<input type="number" id="breaktopup-markup-percent" name="markup_percent" class="small-text" min="0" max="1000" step="0.01" value="<?php echo esc_attr( $this->number_value( $markup ) ); ?>" />
						<span class="breaktopup-unit">%</span>
						<p class="description">Optional profit margin added on top of the exchange-rate conversion. Default <code>0</code>. For example, markup <code>10</code> multiplies by <code>1.10</code>.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="breaktopup-price-rounding">Price Rounding</label></th>
					<td>
						<select id="breaktopup-price-rounding" name="price_rounding">
							<?php foreach ( $rounding_labels as $mode => $label ) : ?>
								<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $rounding, $mode ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><code>none</code> = round to 2 decimals; <code>whole</code> = <code>ceil(raw)</code>; <code>ending_9</code> = <code>ceil(raw / 10) * 10 - 1</code>. Default <code>whole</code>.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Automatic Price Updates</th>
					<td>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-auto-update-prices" name="auto_update_prices" value="1" <?php checked( (bool) $this->get( 'auto_update_prices' ) ); ?> />
							Automatically recalculate WooCommerce BDT prices from BreakTopup USD prices
						</label>
						<p class="description">When enabled, price sync refreshes <code>_bt_cost_usd</code> and writes the derived regular price for mapped products/variations (plus refreshes variable parent min/max prices). Manual-locked items are skipped.</p>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-clear-sale-price-on-sync" name="clear_sale_price_on_sync" value="1" <?php checked( (bool) $this->get( 'clear_sale_price_on_sync' ) ); ?> />
							Clear conflicting WooCommerce sale price when auto-adjusting regular price
						</label>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-auto-sync-new-variations" name="auto_sync_new_variations" value="1" <?php checked( (bool) $this->get( 'auto_sync_new_variations' ) ); ?> />
							Automatically add newly released BreakTopup packs as variations on linked games during sync
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="breaktopup-default-import-status">One-Click Import Status</label></th>
					<td>
						<select id="breaktopup-default-import-status" name="default_import_status">
							<option value="publish" <?php selected( (string) $this->get( 'default_import_status', 'publish' ), 'publish' ); ?>>Published (live immediately)</option>
							<option value="draft" <?php selected( (string) $this->get( 'default_import_status', 'publish' ), 'draft' ); ?>>Draft (review before publishing)</option>
						</select>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="breaktopup-sync-interval">Sync Interval</label></th>
					<td>
						<select id="breaktopup-sync-interval" name="sync_interval">
							<?php foreach ( $interval_labels as $slug => $label ) : ?>
								<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $sync_interval, $slug ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description">Recurring Action Scheduler schedule for background price and availability sync. Default <code>30m</code>. Saving a change reschedules the recurring action.</p>
						<p class="description">Action Scheduler runs via WP-Cron or a real server cron. If WP-Cron is disabled, keep a real cron hitting <code>wp-cron.php</code> so scheduled sync runs.</p>
					</td>
				</tr>
			</table>

			<div class="breaktopup-button-row">
				<button type="button" class="button button-secondary breaktopup-recalculate-prices">Recalculate Prices Now</button>
				<button type="button" class="button breaktopup-sync-prices">Sync Prices Now</button>
			</div>
			<p class="description">Recalculate uses stored <code>_bt_cost_usd</code> and makes no API call. Sync calls BreakTopup for fresh USD prices and availability.</p>
			<div id="breaktopup-pricing-result" class="breaktopup-result breaktopup-pricing-result" aria-live="polite"></div>
		</div>
		</section>
		<?php
	}

	/**
	 * Render the Import & Sync panel.
	 *
	 * @param string $active_tab Active tab.
	 */
	private function render_import_panel( $active_tab ) {
		echo $this->panel_open( 'import', $active_tab ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<div class="breaktopup-card">
			<h2>Manual Product Mapping</h2>
			<p>You can map any existing WooCommerce product or variation manually on the product edit screen using the BreakTopup fields: set the game ID and a pack's <code>productId</code> (plus <code>_bt_cost_usd</code>), and enable <code>_bt_manual_price</code> if you want to exclude it from automatic price updates. The importer below is an optional convenience.</p>
		</div>

		<div class="breaktopup-card">
			<h2>Games &amp; Bulk Import</h2>
			<p>Load games from <code>GET /games</code>, review their ID, region, starting price, and delivery type, then select games to import as variable products with a variation per pack. No API call is made when this page loads.</p>
			<div class="breaktopup-button-row">
				<button type="button" class="button button-primary breaktopup-load-games">Load Games</button>
				<button type="button" class="button breaktopup-bulk-import">Import Selected Games</button>
			</div>
			<p class="description">Bulk import skips games that are already mapped and reports imported, skipped, and failed results with edit links.</p>
			<div id="breaktopup-games-result" class="breaktopup-result" aria-live="polite"></div>
			<div id="breaktopup-import-result" class="breaktopup-result" aria-live="polite"></div>
		</div>

		<div class="breaktopup-card">
			<h2>Game Detail</h2>
			<div class="breaktopup-inline-field">
				<label for="breaktopup-game-id-input">Game ID</label>
				<input type="text" id="breaktopup-game-id-input" class="regular-text code" placeholder="e.g. mobilelegends-br" autocomplete="off" spellcheck="false" />
				<button type="button" class="button breaktopup-game-detail">View Game Detail</button>
			</div>
			<p class="description">Shows packs, prices, servers, <code>pricesAt</code>, <code>stale</code>, and required player fields. You can also open detail directly from the games table.</p>
			<div id="breaktopup-game-detail-result" class="breaktopup-result" aria-live="polite"></div>
		</div>

		<div class="breaktopup-card">
			<h2>Products / Packs</h2>
			<p>Load every pack from <code>GET /products</code> with its <code>productId</code>, game, name, USD price, delivery type, and individual import action.</p>
			<button type="button" class="button breaktopup-load-products">Load Products</button>
			<div id="breaktopup-products-result" class="breaktopup-result" aria-live="polite"></div>
		</div>

		<div class="breaktopup-card">
			<h2>Price &amp; Availability Sync</h2>
			<p>The scheduled sync refreshes USD costs and derived BDT prices from <code>GET /products</code>, marks missing packs out of stock, restores them when they return, and records stale/price timestamps. Run it manually here or recalculate BDT prices from stored USD costs without calling the API.</p>
			<div class="breaktopup-button-row">
				<button type="button" class="button breaktopup-sync-prices">Sync Prices Now</button>
				<button type="button" class="button breaktopup-recalculate-prices">Recalculate All Prices</button>
			</div>
			<div id="breaktopup-sync-result" class="breaktopup-result" aria-live="polite"></div>
		</div>
		</section>
		<?php
	}

	/**
	 * Render the Name Check panel.
	 *
	 * @param string $active_tab Active tab.
	 */
	private function render_namecheck_panel( $active_tab ) {
		$nc_enabled = (bool) $this->get( 'enable_namecheck_tools' );
		echo $this->panel_open( 'namecheck', $active_tab ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<div class="breaktopup-card">
			<h2>Name Check Tools</h2>
			<p>Admin tools for the BreakTopup name-check endpoints. Status, games, fields, and servers are free. Validate, MLBB region, MLBB double diamonds, and Roblox each use one daily check (when the lookup can be made). Daily checks reset at <code>00:00</code> India time (<code>Asia/Kolkata</code>).</p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Name Check Admin Tools</th>
					<td>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-enable-namecheck-tools" name="enable_namecheck_tools" value="1" <?php checked( $nc_enabled ); ?> />
							Enable name-check admin tools
						</label>
						<p class="description">Optional. When off, the lookup controls below are disabled. Save settings after changing this toggle.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Product Page Player Check</th>
					<td>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-enable-player-check" name="enable_player_check" value="1" <?php checked( (bool) $this->get( 'enable_player_check' ) ); ?> />
							Enable optional “Check Player” button on product pages (free <code>POST /check-player</code>)
						</label>
						<p class="description">Uses the same API key and rate-limit budget. Player lookup is optional and never blocks checkout.</p>
					</td>
				</tr>
			</table>
			<div id="breaktopup-nc-disabled-note" class="notice notice-warning inline breaktopup-inline-notice"<?php echo $nc_enabled ? ' hidden' : ''; ?>>
				<p>Name-check tools are currently disabled. Enable and save settings to use the lookup tools below.</p>
			</div>
		</div>

		<div class="breaktopup-card">
			<h2>Lookup Tools</h2>
			<p class="description">Buying a level spends wallet balance; the UI asks for confirmation before calling <code>POST /name-check/buy</code>.</p>
			<fieldset id="breaktopup-namecheck-tools" class="breaktopup-fieldset"<?php echo $nc_enabled ? '' : ' disabled'; ?>>
				<legend class="screen-reader-text">Name-check lookup tools</legend>
				<div class="breaktopup-nc-grid">
					<div class="breaktopup-tool-card">
						<h3>Level &amp; Quota Status</h3>
						<p>Your current level, subscribed-until date, daily limit, used and remaining checks, and buyable levels.</p>
						<button type="button" class="button breaktopup-nc-tool breaktopup-nc-status">Check Status</button>
					</div>

					<div class="breaktopup-tool-card">
						<h3>Games List</h3>
						<p>Games that support name checks, with their IDs and names.</p>
						<button type="button" class="button breaktopup-nc-tool breaktopup-nc-games">List Games</button>
					</div>

					<div class="breaktopup-tool-card">
						<h3>Required Fields</h3>
						<label for="breaktopup-nc-fields-game">Game ID</label>
						<input type="text" id="breaktopup-nc-fields-game" class="regular-text code" placeholder="e.g. mlbb" autocomplete="off" spellcheck="false" />
						<button type="button" class="button breaktopup-nc-tool breaktopup-nc-fields">Get Fields</button>
					</div>

					<div class="breaktopup-tool-card">
						<h3>Server List</h3>
						<label for="breaktopup-nc-servers-game">Game ID</label>
						<input type="text" id="breaktopup-nc-servers-game" class="regular-text code" placeholder="e.g. honkai_star_rail" autocomplete="off" spellcheck="false" />
						<button type="button" class="button breaktopup-nc-tool breaktopup-nc-servers">Get Servers</button>
					</div>

					<div class="breaktopup-tool-card breaktopup-tool-card--wide">
						<h3>Validate Player (1 check)</h3>
						<p>Look up a player name for any game in <code>/name-check/games</code>.</p>
						<div class="breaktopup-nc-fields-grid">
							<label for="breaktopup-nc-game">Game
								<input type="text" id="breaktopup-nc-game" class="regular-text code" placeholder="e.g. mlbb" autocomplete="off" spellcheck="false" />
							</label>
							<label for="breaktopup-nc-validate-userid">User ID
								<input type="text" id="breaktopup-nc-validate-userid" class="regular-text" autocomplete="off" />
							</label>
							<label for="breaktopup-nc-validate-zoneid">Zone ID / Server (optional)
								<input type="text" id="breaktopup-nc-validate-zoneid" class="regular-text" autocomplete="off" />
							</label>
							<label for="breaktopup-nc-validate-charname">Character Name (optional)
								<input type="text" id="breaktopup-nc-validate-charname" class="regular-text" autocomplete="off" />
							</label>
						</div>
						<button type="button" class="button button-primary breaktopup-nc-tool breaktopup-nc-validate">Validate Player</button>
					</div>

					<div class="breaktopup-tool-card breaktopup-tool-card--wide">
						<h3>MLBB Region (1 check)</h3>
						<p>Mobile Legends name and account region.</p>
						<div class="breaktopup-nc-fields-grid">
							<label for="breaktopup-nc-mlbb-region-userid">User ID
								<input type="text" id="breaktopup-nc-mlbb-region-userid" class="regular-text" autocomplete="off" />
							</label>
							<label for="breaktopup-nc-mlbb-region-zoneid">Zone ID
								<input type="text" id="breaktopup-nc-mlbb-region-zoneid" class="regular-text" autocomplete="off" />
							</label>
						</div>
						<button type="button" class="button breaktopup-nc-tool breaktopup-nc-mlbb-region">Check MLBB Region</button>
					</div>

					<div class="breaktopup-tool-card breaktopup-tool-card--wide">
						<h3>MLBB Double Diamonds (1 check)</h3>
						<p>Mobile Legends name and which first-top-up bonus packs are still available.</p>
						<div class="breaktopup-nc-fields-grid">
							<label for="breaktopup-nc-mlbb-double-userid">User ID
								<input type="text" id="breaktopup-nc-mlbb-double-userid" class="regular-text" autocomplete="off" />
							</label>
							<label for="breaktopup-nc-mlbb-double-zoneid">Zone ID
								<input type="text" id="breaktopup-nc-mlbb-double-zoneid" class="regular-text" autocomplete="off" />
							</label>
						</div>
						<button type="button" class="button breaktopup-nc-tool breaktopup-nc-mlbb-double">Check Double Diamonds</button>
					</div>

					<div class="breaktopup-tool-card">
						<h3>Roblox Lookup (1 check)</h3>
						<label for="breaktopup-nc-roblox-username">Roblox Username</label>
						<input type="text" id="breaktopup-nc-roblox-username" class="regular-text" placeholder="e.g. builderman" autocomplete="off" spellcheck="false" />
						<button type="button" class="button breaktopup-nc-tool breaktopup-nc-roblox">Check Roblox User</button>
					</div>

					<div class="breaktopup-tool-card">
						<h3>Buy Level (spends wallet)</h3>
						<label for="breaktopup-nc-buy-level">Level</label>
						<select id="breaktopup-nc-buy-level">
							<option value="2">Level 2</option>
							<option value="3">Level 3</option>
							<option value="4">Level 4</option>
						</select>
						<button type="button" class="button button-secondary breaktopup-nc-tool breaktopup-nc-buy">Buy Level</button>
						<p class="description">Confirmation is required. The same level again extends days; another level starts now.</p>
					</div>
				</div>
			</fieldset>
			<div id="breaktopup-namecheck-result" class="breaktopup-result" aria-live="polite"></div>
		</div>
		</section>
		<?php
	}

	/**
	 * Render the Diagnostics & Logs panel.
	 *
	 * @param string $active_tab Active tab.
	 */
	private function render_diagnostics_panel( $active_tab ) {
		$api_key_set       = '' !== (string) $this->get( 'api_key' );
		$webhook_secret_set = '' !== (string) $this->get( 'webhook_secret' );
		$webhook_url       = rest_url( 'breaktopup/v1/webhook' );
		$last_webhook_at   = (string) $this->get( 'last_webhook_at' );
		$last_webhook_event = (string) $this->get( 'last_webhook_event' );
		$last_sync_at      = (string) $this->get( 'last_sync_at' );
		$last_sync_status  = (string) $this->get( 'last_sync_status' );
		$last_sync_stale   = (string) $this->get( 'last_sync_stale' );
		$last_prices_at    = (string) $this->get( 'last_sync_prices_at' );
		$as_available      = $this->is_action_scheduler_available();
		$cron_disabled     = $this->is_wp_cron_disabled();
		$logging_enabled   = (bool) $this->get( 'enable_logging' );
		$log_dir           = $this->get_log_dir();
		$log_dir_exists    = ( '' !== $log_dir && is_dir( $log_dir ) );
		$rate              = (float) $this->get( 'usdt_bdt_rate' );
		$markup            = (float) $this->get( 'markup_percent' );
		$rounding          = (string) $this->get( 'price_rounding' );
		$last_saved        = (string) get_option( 'breaktopup_last_saved_at', '' );
		$any_saved         = ( false !== get_option( 'breaktopup_usdt_bdt_rate', false ) )
			|| ( false !== get_option( 'breaktopup_api_key', false ) )
			|| ( false !== get_option( 'breaktopup_price_rounding', false ) )
			|| ( '' !== $last_saved );

		$sync_status_key = strtolower( trim( $last_sync_status ) );
		$status_aliases  = array(
			'success' => 'success',
			'ok'      => 'success',
			'partial' => 'partial',
			'failed'  => 'failed',
			'error'   => 'failed',
			'pending' => 'pending',
			'review'  => 'review',
			'repriced' => 'repriced',
			'awaiting' => 'awaiting',
			'unknown' => 'unknown',
		);
		$sync_badge_status = isset( $status_aliases[ $sync_status_key ] ) ? $status_aliases[ $sync_status_key ] : 'unknown';
		$stale_yes       = in_array( strtolower( trim( $last_sync_stale ) ), array( 'yes', '1', 'true' ), true );

		echo $this->panel_open( 'diagnostics', $active_tab ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
		<div class="breaktopup-card">
			<h2>Current Status</h2>
			<p class="description">Read-only snapshot of saved options and runtime prerequisites. Secret values are never displayed.</p>
			<table class="widefat striped breaktopup-status-table">
				<tbody>
					<tr>
						<th scope="row">API key</th>
						<td><?php echo $this->badge( $api_key_set ? 'Set' : 'Not set', $api_key_set ? 'success' : 'failed' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					</tr>
					<tr>
						<th scope="row">Webhook signing secret</th>
						<td><?php echo $this->badge( $webhook_secret_set ? 'Set' : 'Not set', $webhook_secret_set ? 'success' : 'failed' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					</tr>
					<tr>
						<th scope="row">Webhook URL</th>
						<td>
							<div class="breaktopup-copy-row">
								<code class="breaktopup-code breaktopup-webhook-url"><?php echo esc_html( $webhook_url ); ?></code>
								<?php echo $this->copy_button( $webhook_url ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">Last webhook at</th>
						<td><?php echo '' !== $last_webhook_at ? '<code>' . esc_html( $last_webhook_at ) . '</code>' : '<span class="breaktopup-muted">Never received</span>'; ?></td>
					</tr>
					<tr>
						<th scope="row">Last webhook event</th>
						<td><?php echo '' !== $last_webhook_event ? '<code>' . esc_html( $last_webhook_event ) . '</code>' : '<span class="breaktopup-muted">—</span>'; ?></td>
					</tr>
					<tr>
						<th scope="row">Last sync at</th>
						<td><?php echo '' !== $last_sync_at ? '<code>' . esc_html( $last_sync_at ) . '</code>' : '<span class="breaktopup-muted">Never synced</span>'; ?></td>
					</tr>
					<tr>
						<th scope="row">Last sync status</th>
						<td>
							<?php if ( '' !== $last_sync_status ) : ?>
								<?php echo $this->badge( $last_sync_status, $sync_badge_status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php else : ?>
								<span class="breaktopup-muted">—</span>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">Last sync stale</th>
						<td><?php echo $this->badge( $stale_yes ? 'Yes — prices stale' : 'No', $stale_yes ? 'awaiting' : 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					</tr>
					<tr>
						<th scope="row">Last pricesAt</th>
						<td><?php echo '' !== $last_prices_at ? '<code>' . esc_html( $last_prices_at ) . '</code>' : '<span class="breaktopup-muted">—</span>'; ?></td>
					</tr>
					<tr>
						<th scope="row">Action Scheduler available</th>
						<td><?php echo $this->badge( $as_available ? 'Available' : 'Not detected', $as_available ? 'success' : 'failed' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					</tr>
					<tr>
						<th scope="row">WP-Cron disabled?</th>
						<td><?php echo $this->badge( $cron_disabled ? 'Yes — DISABLE_WP_CRON' : 'No', $cron_disabled ? 'awaiting' : 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					</tr>
					<tr>
						<th scope="row">Logging</th>
						<td><?php echo $this->badge( $logging_enabled ? 'Enabled' : 'Disabled', $logging_enabled ? 'success' : 'unknown' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
					</tr>
					<tr>
						<th scope="row">Log directory</th>
						<td>
							<?php
							$log_dir_display = '' !== $log_dir
								? ( current_user_can( 'manage_options' ) ? $log_dir : 'uploads/breaktopup-logs' )
								: 'Unavailable';
							?>
							<code class="breaktopup-code breaktopup-log-path"><?php echo esc_html( $log_dir_display ); ?></code>
							<?php echo $this->badge( $log_dir_exists ? 'Exists' : 'Missing', $log_dir_exists ? 'success' : 'failed' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</td>
					</tr>
					<tr>
						<th scope="row">Current USDT → BDT rate</th>
						<td>
							<?php if ( $rate > 0 ) : ?>
								<code><?php echo esc_html( $this->number_value( $rate ) ); ?> BDT per 1 USD</code>
								<span class="breaktopup-muted">· Markup <?php echo esc_html( $this->number_value( $markup ) ); ?>% · Rounding <?php echo esc_html( $rounding ); ?></span>
							<?php else : ?>
								<?php echo $this->badge( 'Not set — auto pricing disabled', 'awaiting' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row">Settings save</th>
						<td>
							<?php if ( '' !== $last_saved ) : ?>
								Last saved <code><?php echo esc_html( $last_saved ); ?></code>
							<?php elseif ( $any_saved ) : ?>
								<?php echo $this->badge( 'Saved (timestamp not recorded)', 'success' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php else : ?>
								<?php echo $this->badge( 'Not saved yet — defaults active', 'unknown' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php endif; ?>
						</td>
					</tr>
				</tbody>
			</table>
		</div>

		<div class="breaktopup-card">
			<h2>Logging &amp; Uninstall</h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Debug Logging</th>
					<td>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-enable-logging" name="enable_logging" value="1" <?php checked( $logging_enabled ); ?> />
							Enable redacted debug logging
						</label>
						<p class="description">Logs are written to <code>uploads/breaktopup-logs/</code> in daily files. API keys, webhook secrets, and full voucher codes are redacted. Nothing is logged to the plugin directory.</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Uninstall Cleanup</th>
					<td>
						<label class="breaktopup-inline-check">
							<input type="checkbox" id="breaktopup-delete-order-meta-on-uninstall" name="delete_order_meta_on_uninstall" value="1" <?php checked( (bool) $this->get( 'delete_order_meta_on_uninstall' ) ); ?> />
							Delete BreakTopup order meta on plugin uninstall
						</label>
						<p class="description">By default, uninstall removes plugin options, transients, scheduled actions, and log files, but <strong>keeps WooCommerce order/item meta</strong> (<code>_bt_*</code>) as a historical record. Check this option (or define <code>BREAKTOPUP_DELETE_ORDER_META</code>) to also remove <code>_bt_*</code> post meta and order item meta.</p>
					</td>
				</tr>
			</table>
			<div class="breaktopup-callout">
				<strong>Diagnostics checklist:</strong> if Action Scheduler is unavailable, sync falls back to WP-Cron. If <code>DISABLE_WP_CRON</code> is true, make sure a real server cron calls <code>wp-cron.php</code> so scheduled sync and order polling run. Test the saved credentials with the button below.
			</div>
		</div>

		<div class="breaktopup-card">
			<h2>Test Connection</h2>
			<button type="button" class="button button-secondary breaktopup-test-connection">Test Connection</button>
			<div id="breaktopup-diagnostics-connection-result" class="breaktopup-result breaktopup-connection-result" aria-live="polite"></div>
		</div>
		</section>
		<?php
	}

	/**
	 * Whether Action Scheduler appears to be available.
	 *
	 * @return bool
	 */
	private function is_action_scheduler_available() {
		return function_exists( 'as_schedule_single_action' )
			|| function_exists( 'as_enqueue_async_action' )
			|| class_exists( 'ActionScheduler' )
			|| class_exists( 'ActionScheduler_Store' );
	}

	/**
	 * Whether WP-Cron is explicitly disabled in wp-config.php.
	 *
	 * @return bool
	 */
	private function is_wp_cron_disabled() {
		return defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
	}

	/**
	 * Resolve the protected log directory path in uploads.
	 *
	 * @return string
	 */
	private function get_log_dir() {
		$uploads = wp_upload_dir();
		if ( ! is_array( $uploads ) || empty( $uploads['basedir'] ) ) {
			return '';
		}
		return trailingslashit( $uploads['basedir'] ) . 'breaktopup-logs';
	}

	/**
	 * Verify AJAX nonce and capability, returning JSON 403 on failure.
	 */
	private function ajax_verify() {
		$nonce_ok = ( false !== check_ajax_referer( 'breaktopup_admin_nonce', 'nonce', false ) );
		if ( ! $nonce_ok || ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error(
				array( 'message' => 'Unauthorized. Reload the page and try again.' ),
				403
			);
		}
	}

	/**
	 * Read a raw scalar string from POST (returns '' when missing or non-scalar).
	 *
	 * @param string $key POST key.
	 * @return string
	 */
	private function post_raw( $key ) {
		if ( ! isset( $_POST[ $key ] ) || ! is_scalar( $_POST[ $key ] ) ) {
			return '';
		}
		return (string) wp_unslash( $_POST[ $key ] );
	}

	/**
	 * Strip ASCII control characters from a secret without altering %, <, or symbols.
	 *
	 * @param string $raw Raw secret input.
	 * @return string
	 */
	private function sanitize_secret( $raw ) {
		$clean = preg_replace( '/[\x00-\x1F\x7F]/', '', trim( (string) $raw ) );
		return is_string( $clean ) ? $clean : '';
	}

	/**
	 * Validate an API base URL (HTTPS only, no userinfo, allowed host).
	 *
	 * @param string $raw Raw URL.
	 * @return string|false Normalized URL or false when invalid.
	 */
	private function validate_api_base( $raw ) {
		$clean  = esc_url_raw( trim( (string) $raw ), array( 'https' ) );
		$parsed = ( '' !== $clean ) ? wp_parse_url( $clean ) : false;
		if ( '' === $clean || ! is_array( $parsed ) || empty( $parsed['scheme'] ) || 'https' !== strtolower( $parsed['scheme'] ) ) {
			return false;
		}
		if ( empty( $parsed['host'] ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}
		$host          = strtolower( (string) $parsed['host'] );
		$allowed_hosts = apply_filters( 'breaktopup_allowed_api_hosts', array( 'breaktopup.com' ) );
		$allowed_hosts = is_array( $allowed_hosts ) ? $allowed_hosts : array( 'breaktopup.com' );
		$host_ok       = false;
		foreach ( $allowed_hosts as $allowed ) {
			$allowed = strtolower( trim( (string) $allowed ) );
			if ( '' === $allowed ) {
				continue;
			}
			if ( $host === $allowed || substr( $host, -strlen( '.' . $allowed ) ) === '.' . $allowed ) {
				$host_ok = true;
				break;
			}
		}
		if ( ! $host_ok ) {
			return false;
		}
		return untrailingslashit( $clean );
	}

	/**
	 * Sanitize an array of pack IDs with scalar check and entry cap.
	 *
	 * @param mixed $raw Raw POST value.
	 * @param int   $max Maximum entries.
	 * @return string[]
	 */
	private function sanitize_pack_ids( $raw, $max = 250 ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $item ) {
			if ( ! is_scalar( $item ) ) {
				continue;
			}
			$id = sanitize_text_field( trim( (string) wp_unslash( $item ) ) );
			if ( '' !== $id ) {
				$out[] = $id;
			}
			if ( count( $out ) >= $max ) {
				break;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Read a sanitized text field from POST.
	 *
	 * @param string $key POST key.
	 * @return string
	 */
	private function post_text( $key ) {
		$raw = $this->post_raw( $key );
		if ( '' === $raw ) {
			return '';
		}
		return sanitize_text_field( trim( $raw ) );
	}

	/**
	 * Build a safe API error payload for AJAX responses.
	 *
	 * @param mixed $result Normalized API result.
	 * @return array
	 */
	private function api_error_payload( $result ) {
		$result  = is_array( $result ) ? $result : array();
		$status  = isset( $result['status'] ) ? (int) $result['status'] : 0;
		$code    = ( isset( $result['code'] ) && is_scalar( $result['code'] ) ) ? sanitize_text_field( (string) $result['code'] ) : null;
		$raw_msg = ( isset( $result['message'] ) && is_scalar( $result['message'] ) ) ? (string) $result['message'] : '';
		$clean   = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', wp_strip_all_tags( $raw_msg ) ) );

		if ( '' === $clean || ( 0 === $status && ( false !== stripos( $clean, 'cURL error' ) || false !== stripos( $clean, 'http_request_failed' ) || preg_match( '/(?:\/[A-Za-z0-9._-]+){2,}|[A-Za-z]:\\\\/', $clean ) ) ) ) {
			$message = 'BreakTopup API request failed.';
		} else {
			$message = substr( $clean, 0, 250 );
		}

		return array(
			'message'     => $message,
			'code'        => $code,
			'status'      => $status,
			'retry_after' => isset( $result['retry_after'] ) ? $result['retry_after'] : null,
		);
	}

	/**
	 * Return the API client or null when unavailable.
	 *
	 * @return Breaktopup_API|null
	 */
	private function api_client() {
		return class_exists( 'Breaktopup_API' ) ? Breaktopup_API::instance() : null;
	}

	/**
	 * Return the importer or null when unavailable.
	 *
	 * @return Breaktopup_Importer|null
	 */
	private function importer() {
		return class_exists( 'Breaktopup_Importer' ) ? Breaktopup_Importer::instance() : null;
	}

	/**
	 * Return the namecheck client or null when unavailable.
	 *
	 * @return Breaktopup_Namecheck|null
	 */
	private function namecheck_client() {
		return class_exists( 'Breaktopup_Namecheck' ) ? Breaktopup_Namecheck::instance() : null;
	}

	/**
	 * Send an importer result as success or error.
	 *
	 * @param mixed  $result  Result array.
	 * @param string $fallback Fallback error message.
	 */
	private function respond_importer_result( $result, $fallback = 'Operation failed.' ) {
		if ( is_array( $result ) && ! empty( $result['ok'] ) ) {
			wp_send_json_success( $result );
		}
		if ( ! is_array( $result ) ) {
			wp_send_json_error( array( 'message' => $fallback ) );
		}
		if ( ! isset( $result['message'] ) || '' === (string) $result['message'] ) {
			$result['message'] = $fallback;
		}
		wp_send_json_error( $result );
	}

	/**
	 * Send a namecheck normalized API result as JSON.
	 *
	 * @param mixed $result Normalized API result.
	 */
	private function respond_namecheck_result( $result ) {
		if ( ! is_array( $result ) ) {
			wp_send_json_error( array( 'message' => 'Unexpected response from the name-check service.' ) );
		}
		if ( ! empty( $result['ok'] ) ) {
			$data = ( isset( $result['data'] ) && is_array( $result['data'] ) && ! empty( $result['data'] ) )
				? $result['data']
				: array( 'message' => isset( $result['message'] ) ? $result['message'] : 'OK' );
			wp_send_json_success( $data );
		}
		wp_send_json_error( $this->api_error_payload( $result ) );
	}

	/**
	 * AJAX: Test API connection and return balance/public IP/diagnostics.
	 */
	public function ajax_test_connection() {
		$this->ajax_verify();

		$api = $this->api_client();
		if ( ! $api ) {
			wp_send_json_error( array( 'message' => 'API client is not available.' ), 500 );
		}

		$result = $api->get_balance();
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( $this->api_error_payload( $result ) );
		}

		$data     = ( isset( $result['data'] ) && is_array( $result['data'] ) ) ? $result['data'] : array();
		$balance  = isset( $data['balance'] ) ? (float) $data['balance'] : 0.0;
		$currency = ( isset( $data['currency'] ) && '' !== (string) $data['currency'] )
			? sanitize_text_field( (string) $data['currency'] )
			: 'USD';

		$public_ip = 'unknown';
		$ip_response = wp_remote_get(
			'https://api.ipify.org?format=json',
			array(
				'timeout'             => 5,
				'sslverify'           => true,
				'redirection'         => 0,
				'limit_response_size' => 1024,
			)
		);
		if ( ! is_wp_error( $ip_response ) ) {
			$ip_body = json_decode( wp_remote_retrieve_body( $ip_response ), true );
			if ( is_array( $ip_body ) && ! empty( $ip_body['ip'] ) && is_string( $ip_body['ip'] ) ) {
				$candidate_ip = trim( $ip_body['ip'] );
				if ( filter_var( $candidate_ip, FILTER_VALIDATE_IP ) ) {
					$public_ip = $candidate_ip;
				}
			}
		}

		$balance_display = rtrim( rtrim( number_format( $balance, 4, '.', '' ), '0' ), '.' );
		if ( '' === $balance_display ) {
			$balance_display = '0';
		}

		wp_send_json_success(
			array(
				'message'     => 'Connected. Wallet balance: $' . $balance_display . ' ' . $currency,
				'balance'     => $balance,
				'currency'    => $currency,
				'public_ip'   => $public_ip,
				'diagnostics' => array(
					'api_key_set'        => '' !== (string) $this->get( 'api_key' ),
					'webhook_secret_set' => '' !== (string) $this->get( 'webhook_secret' ),
					'action_scheduler'   => $this->is_action_scheduler_available(),
					'cron_disabled'      => $this->is_wp_cron_disabled(),
				),
			)
		);
	}

	/**
	 * AJAX: List games.
	 */
	public function ajax_list_games() {
		$this->ajax_verify();
		$api = $this->api_client();
		if ( ! $api ) {
			wp_send_json_error( array( 'message' => 'API client is not available.' ), 500 );
		}

		$result = $api->get_games();
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( $this->api_error_payload( $result ) );
		}

		$games     = ( isset( $result['data']['games'] ) && is_array( $result['data']['games'] ) ) ? $result['data']['games'] : array();
		$importer  = $this->importer();
		$local_map = ( $importer && method_exists( $importer, 'get_local_mapping_index' ) ) ? $importer->get_local_mapping_index() : array( 'by_game_id' => array() );
		wp_send_json_success(
			array(
				'games'     => $games,
				'local_map' => isset( $local_map['by_game_id'] ) ? $local_map['by_game_id'] : array(),
				'message'   => ( isset( $result['message'] ) && '' !== (string) $result['message'] ) ? $result['message'] : 'Games loaded.',
			)
		);
	}

	/**
	 * AJAX: List products.
	 */
	public function ajax_list_products() {
		$this->ajax_verify();
		$api = $this->api_client();
		if ( ! $api ) {
			wp_send_json_error( array( 'message' => 'API client is not available.' ), 500 );
		}

		$result = $api->get_products();
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( $this->api_error_payload( $result ) );
		}

		$products  = ( isset( $result['data']['products'] ) && is_array( $result['data']['products'] ) ) ? $result['data']['products'] : array();
		$importer  = $this->importer();
		$local_map = ( $importer && method_exists( $importer, 'get_local_mapping_index' ) ) ? $importer->get_local_mapping_index() : array( 'by_product_id' => array() );
		$rate      = (float) $this->get( 'usdt_bdt_rate', 0 );

		wp_send_json_success(
			array(
				'products'  => $products,
				'local_map' => isset( $local_map['by_product_id'] ) ? $local_map['by_product_id'] : array(),
				'rate'      => $rate,
				'message'   => ( isset( $result['message'] ) && '' !== (string) $result['message'] ) ? $result['message'] : 'Products loaded.',
			)
		);
	}

	/**
	 * AJAX: Get one game detail.
	 */
	public function ajax_game_detail() {
		$this->ajax_verify();

		$game_id = $this->post_text( 'game_id' );
		if ( '' === $game_id ) {
			$game_id = $this->post_text( 'game' );
		}
		if ( '' === $game_id ) {
			wp_send_json_error( array( 'message' => 'Game ID is required.' ), 400 );
		}

		$api = $this->api_client();
		if ( ! $api ) {
			wp_send_json_error( array( 'message' => 'API client is not available.' ), 500 );
		}

		$result = $api->get_game( $game_id );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( $this->api_error_payload( $result ) );
		}

		$game = null;
		if ( isset( $result['data']['game'] ) && is_array( $result['data']['game'] ) ) {
			$game = $result['data']['game'];
		} elseif ( isset( $result['data'] ) && is_array( $result['data'] ) ) {
			$game = $result['data'];
		}

		wp_send_json_success(
			array(
				'game'    => $game,
				'message' => ( isset( $result['message'] ) && '' !== (string) $result['message'] ) ? $result['message'] : 'Game loaded.',
			)
		);
	}

	/**
	 * AJAX: Import one game (supports selective pack_ids, status, title, category_id, sideload_image).
	 */
	public function ajax_import_game() {
		$this->ajax_verify();

		$game_id = $this->post_text( 'game_id' );
		if ( '' === $game_id ) {
			wp_send_json_error( array( 'message' => 'Game ID is required.' ), 400 );
		}

		$importer = $this->importer();
		if ( ! $importer ) {
			wp_send_json_error( array( 'message' => 'Importer is not available.' ), 500 );
		}

		$options = array();
		if ( isset( $_POST['pack_ids'] ) && is_array( $_POST['pack_ids'] ) ) {
			$options['pack_ids'] = $this->sanitize_pack_ids( $_POST['pack_ids'], 250 );
		}
		if ( '' !== $this->post_raw( 'status' ) ) {
			$options['status'] = sanitize_key( $this->post_raw( 'status' ) );
		}
		if ( '' !== $this->post_raw( 'title' ) ) {
			$options['title'] = $this->post_text( 'title' );
		}
		if ( '' !== $this->post_raw( 'attribute_name' ) ) {
			$options['attribute_name'] = $this->post_text( 'attribute_name' );
		}
		if ( '' !== $this->post_raw( 'category_id' ) ) {
			$options['category_id'] = absint( $this->post_raw( 'category_id' ) );
		}
		if ( ! empty( $_POST['sideload_image'] ) ) {
			$options['sideload_image'] = true;
		}

		$this->respond_importer_result( $importer->import_game( $game_id, $options ), 'Game import failed.' );
	}

	/**
	 * AJAX: Import one product/pack.
	 */
	public function ajax_import_product() {
		$this->ajax_verify();

		$product_id = $this->post_text( 'product_id' );
		if ( '' === $product_id ) {
			wp_send_json_error( array( 'message' => 'Product ID is required.' ), 400 );
		}

		$importer = $this->importer();
		if ( ! $importer ) {
			wp_send_json_error( array( 'message' => 'Importer is not available.' ), 500 );
		}

		$options = array();
		if ( '' !== $this->post_raw( 'status' ) ) {
			$options['status'] = sanitize_key( $this->post_raw( 'status' ) );
		}
		if ( '' !== $this->post_raw( 'title' ) ) {
			$options['title'] = $this->post_text( 'title' );
		}
		if ( '' !== $this->post_raw( 'category_id' ) ) {
			$options['category_id'] = absint( $this->post_raw( 'category_id' ) );
		}
		if ( ! empty( $_POST['sideload_image'] ) ) {
			$options['sideload_image'] = true;
		}

		$this->respond_importer_result( $importer->import_product( $product_id, $options ), 'Product import failed.' );
	}

	/**
	 * AJAX: Search existing WooCommerce products (simple + variable) for one-click attach.
	 */
	public function ajax_search_wc_products() {
		$this->ajax_verify();
		if ( ! function_exists( 'wc_get_products' ) ) {
			wp_send_json_error( array( 'message' => 'WooCommerce is not active.' ), 500 );
		}

		$term        = $this->post_text( 'term' );
		$type_filter = sanitize_key( $this->post_raw( 'type' ) );
		$types       = in_array( $type_filter, array( 'simple', 'variable' ), true ) ? array( $type_filter ) : array( 'simple', 'variable' );

		$args = array(
			'type'    => $types,
			'status'  => array( 'publish', 'draft', 'private', 'pending' ),
			'limit'   => 25,
			'orderby' => 'title',
			'order'   => 'ASC',
		);
		if ( '' !== $term ) {
			if ( ctype_digit( $term ) ) {
				$args['include'] = array( (int) $term );
			} else {
				$args['s'] = $term;
			}
		}

		$products = wc_get_products( $args );
		$out      = array();
		foreach ( (array) $products as $p ) {
			if ( ! is_object( $p ) ) {
				continue;
			}
			$pid   = (int) $p->get_id();
			$ptype = method_exists( $p, 'is_type' ) && $p->is_type( 'variable' ) ? 'variable' : 'simple';
			$out[] = array(
				'id'            => $pid,
				'name'          => (string) $p->get_name(),
				'type'          => $ptype,
				'status'        => (string) $p->get_status(),
				'sku'           => (string) $p->get_sku(),
				'price'         => (string) $p->get_price(),
				'bt_game_id'    => (string) get_post_meta( $pid, '_bt_game_id', true ),
				'bt_product_id' => (string) get_post_meta( $pid, '_bt_product_id', true ),
			);
		}

		// Also fetch WooCommerce product categories for optional selection when creating new products.
		$cats = array();
		if ( function_exists( 'get_terms' ) ) {
			$terms = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 100 ) );
			if ( is_array( $terms ) ) {
				foreach ( $terms as $t ) {
					if ( is_object( $t ) && isset( $t->term_id, $t->name ) ) {
						$cats[] = array( 'id' => (int) $t->term_id, 'name' => (string) $t->name );
					}
				}
			}
		}

		wp_send_json_success(
			array(
				'products'   => $out,
				'categories' => $cats,
				'default_status' => (string) $this->get( 'default_import_status', 'publish' ),
			)
		);
	}

	/**
	 * AJAX: Return variations of a WooCommerce variable product.
	 */
	public function ajax_get_wc_variations() {
		$this->ajax_verify();
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to inspect WooCommerce products.' ), 403 );
		}
		if ( ! function_exists( 'wc_get_product' ) ) {
			wp_send_json_error( array( 'message' => 'WooCommerce is not active.' ), 500 );
		}

		$wc_product_id = absint( $this->post_raw( 'wc_product_id' ) );
		if ( $wc_product_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'WooCommerce product ID is required.' ), 400 );
		}
		if ( ! current_user_can( 'edit_post', $wc_product_id ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to edit this product.' ), 403 );
		}

		$parent = wc_get_product( $wc_product_id );
		if ( ! $parent || ! method_exists( $parent, 'is_type' ) || ! $parent->is_type( 'variable' ) ) {
			wp_send_json_error( array( 'message' => 'Selected product is not a variable product.' ), 400 );
		}

		$variations = array();
		foreach ( (array) $parent->get_children() as $vid ) {
			$vid = (int) $vid;
			$var = wc_get_product( $vid );
			if ( ! $var ) {
				continue;
			}
			$attrs = method_exists( $var, 'get_attributes' ) ? $var->get_attributes() : array();
			$parts = array();
			foreach ( (array) $attrs as $val ) {
				if ( is_scalar( $val ) && '' !== trim( (string) $val ) ) {
					$parts[] = trim( (string) $val );
				}
			}
			$variations[] = array(
				'id'            => $vid,
				'label'         => ! empty( $parts ) ? implode( ' / ', $parts ) : (string) $var->get_name(),
				'sku'           => (string) $var->get_sku(),
				'price'         => (string) $var->get_regular_price(),
				'sale_price'    => (string) $var->get_sale_price(),
				'bt_product_id' => (string) get_post_meta( $vid, '_bt_product_id', true ),
				'bt_pack_id'    => (string) get_post_meta( $vid, '_bt_pack_id', true ),
			);
		}

		wp_send_json_success( array( 'variations' => $variations ) );
	}

	/**
	 * AJAX: Attach one BreakTopup pack to an existing WooCommerce product or variation.
	 */
	public function ajax_attach_product() {
		$this->ajax_verify();
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to edit WooCommerce products.' ), 403 );
		}
		$bt_product_id = $this->post_text( 'bt_product_id' );
		$wc_target_id  = absint( $this->post_raw( 'wc_target_id' ) );

		if ( '' === $bt_product_id || $wc_target_id <= 0 ) {
			wp_send_json_error( array( 'message' => 'BreakTopup product ID and WooCommerce product/variation ID are required.' ), 400 );
		}
		if ( ! current_user_can( 'edit_post', $wc_target_id ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to edit this product.' ), 403 );
		}

		$importer = $this->importer();
		if ( ! $importer || ! method_exists( $importer, 'attach_pack_to_wc' ) ) {
			wp_send_json_error( array( 'message' => 'Importer attach service is unavailable.' ), 500 );
		}

		$options = array(
			'keep_price'     => ! empty( $_POST['keep_price'] ),
			'sync_game_meta' => ! isset( $_POST['sync_game_meta'] ) || ! empty( $_POST['sync_game_meta'] ),
		);

		$this->respond_importer_result( $importer->attach_pack_to_wc( $bt_product_id, $wc_target_id, $options ), 'Attach failed.' );
	}

	/**
	 * AJAX: Load BreakTopup game packs and auto-match against an optional existing variable product.
	 */
	public function ajax_preview_game_match() {
		$this->ajax_verify();
		$game_id      = $this->post_text( 'game_id' );
		$wc_parent_id = absint( $this->post_raw( 'wc_parent_id' ) );

		if ( '' === $game_id ) {
			wp_send_json_error( array( 'message' => 'Game ID is required.' ), 400 );
		}

		$importer = $this->importer();
		if ( ! $importer || ! method_exists( $importer, 'auto_match_game_variations' ) ) {
			wp_send_json_error( array( 'message' => 'Importer preview service is unavailable.' ), 500 );
		}

		$result = $importer->auto_match_game_variations( $game_id, $wc_parent_id );
		if ( empty( $result['ok'] ) ) {
			wp_send_json_error( array( 'message' => isset( $result['message'] ) ? $result['message'] : 'Failed to load game preview.' ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: One-click selective game import or attach + auto-adjust all variations on existing variable product.
	 */
	public function ajax_import_or_attach_game() {
		$this->ajax_verify();
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( array( 'message' => 'You do not have permission to edit WooCommerce products.' ), 403 );
		}
		$game_id = $this->post_text( 'game_id' );
		$mode_raw = $this->post_raw( 'mode' );
		$mode     = ( '' !== $mode_raw ) ? sanitize_key( $mode_raw ) : 'new';

		if ( '' === $game_id ) {
			wp_send_json_error( array( 'message' => 'Game ID is required.' ), 400 );
		}

		$importer = $this->importer();
		if ( ! $importer ) {
			wp_send_json_error( array( 'message' => 'Importer is not available.' ), 500 );
		}

		if ( 'attach' === $mode ) {
			$wc_parent_id = absint( $this->post_raw( 'wc_parent_id' ) );
			if ( $wc_parent_id <= 0 ) {
				wp_send_json_error( array( 'message' => 'WooCommerce parent product ID is required.' ), 400 );
			}
			if ( ! current_user_can( 'edit_post', $wc_parent_id ) ) {
				wp_send_json_error( array( 'message' => 'You do not have permission to edit this product.' ), 403 );
			}
			$mappings_raw = $this->post_raw( 'mappings_json' );
			if ( '' === $mappings_raw ) {
				$mappings_raw = '[]';
			}
			if ( strlen( $mappings_raw ) > 65536 ) {
				wp_send_json_error( array( 'message' => 'Mappings payload exceeds maximum allowed size.' ), 400 );
			}
			$mappings = json_decode( $mappings_raw, true, 4 );
			if ( ! is_array( $mappings ) ) {
				$mappings = array();
			}
			if ( count( $mappings ) > 500 ) {
				wp_send_json_error( array( 'message' => 'Too many variation mappings (max 500).' ), 400 );
			}
			$pack_ids = array();
			if ( isset( $_POST['pack_ids'] ) && is_array( $_POST['pack_ids'] ) ) {
				$pack_ids = $this->sanitize_pack_ids( $_POST['pack_ids'], 250 );
			}
			$options = array(
				'keep_prices'    => ! empty( $_POST['keep_prices'] ),
				'create_missing' => ! empty( $_POST['create_missing'] ),
				'pack_ids'       => $pack_ids,
			);
			$this->respond_importer_result( $importer->attach_game_to_wc( $game_id, $wc_parent_id, $mappings, $options ), 'Game attach failed.' );
		}

		$options = array();
		if ( isset( $_POST['pack_ids'] ) && is_array( $_POST['pack_ids'] ) ) {
			$options['pack_ids'] = $this->sanitize_pack_ids( $_POST['pack_ids'], 250 );
		}
		if ( '' !== $this->post_raw( 'status' ) ) {
			$options['status'] = sanitize_key( $this->post_raw( 'status' ) );
		}
		if ( '' !== $this->post_raw( 'title' ) ) {
			$options['title'] = $this->post_text( 'title' );
		}
		if ( '' !== $this->post_raw( 'attribute_name' ) ) {
			$options['attribute_name'] = $this->post_text( 'attribute_name' );
		}
		if ( '' !== $this->post_raw( 'category_id' ) ) {
			$options['category_id'] = absint( $this->post_raw( 'category_id' ) );
		}
		if ( ! empty( $_POST['sideload_image'] ) ) {
			$options['sideload_image'] = true;
		}
		$this->respond_importer_result( $importer->import_game( $game_id, $options ), 'Game import failed.' );
	}

	/**
	 * AJAX: Bulk import selected games.
	 */
	public function ajax_bulk_import_games() {
		$this->ajax_verify();

		$raw_games = isset( $_POST['games'] ) ? wp_unslash( $_POST['games'] ) : array();
		if ( ! is_array( $raw_games ) ) {
			$raw_games = is_scalar( $raw_games ) ? array( $raw_games ) : array();
		}

		$game_ids = array();
		foreach ( $raw_games as $raw ) {
			if ( ! is_scalar( $raw ) ) {
				continue;
			}
			$game_id = sanitize_text_field( trim( (string) $raw ) );
			if ( '' !== $game_id ) {
				$game_ids[] = $game_id;
			}
		}
		$game_ids = array_values( array_unique( $game_ids ) );

		if ( empty( $game_ids ) ) {
			wp_send_json_error( array( 'message' => 'Select at least one game to import.' ), 400 );
		}
		if ( count( $game_ids ) > 25 ) {
			wp_send_json_error( array( 'message' => 'Select at most 25 games per bulk import.' ), 400 );
		}

		$importer = $this->importer();
		if ( ! $importer ) {
			wp_send_json_error( array( 'message' => 'Importer is not available.' ), 500 );
		}

		$this->respond_importer_result( $importer->bulk_import_games( $game_ids ), 'Bulk import failed.' );
	}

	/**
	 * AJAX: Sync prices and availability now.
	 */
	public function ajax_sync_prices() {
		$this->ajax_verify();
		$importer = $this->importer();
		if ( ! $importer ) {
			wp_send_json_error( array( 'message' => 'Importer is not available.' ), 500 );
		}
		$this->respond_importer_result( $importer->sync_prices( true ), 'Price sync failed.' );
	}

	/**
	 * AJAX: Recalculate all mapped prices from stored USD cost.
	 */
	public function ajax_recalculate_prices() {
		$this->ajax_verify();
		$importer = $this->importer();
		if ( ! $importer ) {
			wp_send_json_error( array( 'message' => 'Importer is not available.' ), 500 );
		}
		$this->respond_importer_result( $importer->recalculate_all_prices(), 'Price recalculation failed.' );
	}

	/**
	 * Ensure name-check tools are enabled before executing any name-check AJAX handler.
	 */
	protected function require_namecheck_enabled() {
		if ( ! $this->get( 'enable_namecheck_tools', false ) ) {
			wp_send_json_error( array( 'message' => 'Name-check tools are disabled in settings.' ), 403 );
		}
	}

	/**
	 * AJAX: Name-check status.
	 */
	public function ajax_namecheck_status() {
		$this->ajax_verify();
		$this->require_namecheck_enabled();
		$nc = $this->namecheck_client();
		if ( ! $nc ) {
			wp_send_json_error( array( 'message' => 'Name-check service is not available.' ), 500 );
		}
		$this->respond_namecheck_result( $nc->get_status() );
	}

	/**
	 * AJAX: Name-check games list.
	 */
	public function ajax_namecheck_games() {
		$this->ajax_verify();
		$this->require_namecheck_enabled();
		$nc = $this->namecheck_client();
		if ( ! $nc ) {
			wp_send_json_error( array( 'message' => 'Name-check service is not available.' ), 500 );
		}
		$this->respond_namecheck_result( $nc->get_games() );
	}

	/**
	 * AJAX: Name-check required fields for a game.
	 */
	public function ajax_namecheck_fields() {
		$this->ajax_verify();
		$this->require_namecheck_enabled();
		$game = $this->post_text( 'game' );
		if ( '' === $game ) {
			wp_send_json_error( array( 'message' => 'Game ID is required.' ), 400 );
		}
		$nc = $this->namecheck_client();
		if ( ! $nc ) {
			wp_send_json_error( array( 'message' => 'Name-check service is not available.' ), 500 );
		}
		$this->respond_namecheck_result( $nc->get_fields( $game ) );
	}

	/**
	 * AJAX: Name-check servers for a game.
	 */
	public function ajax_namecheck_servers() {
		$this->ajax_verify();
		$this->require_namecheck_enabled();
		$game = $this->post_text( 'game' );
		if ( '' === $game ) {
			wp_send_json_error( array( 'message' => 'Game ID is required.' ), 400 );
		}
		$nc = $this->namecheck_client();
		if ( ! $nc ) {
			wp_send_json_error( array( 'message' => 'Name-check service is not available.' ), 500 );
		}
		$this->respond_namecheck_result( $nc->get_servers( $game ) );
	}

	/**
	 * AJAX: Name-check validate player.
	 */
	public function ajax_namecheck_validate() {
		$this->ajax_verify();
		$this->require_namecheck_enabled();
		$game     = $this->post_text( 'game' );
		$userid   = $this->post_text( 'userid' );
		$zoneid   = $this->post_text( 'zoneid' );
		$charname = $this->post_text( 'charname' );

		if ( '' === $game || '' === $userid ) {
			wp_send_json_error( array( 'message' => 'Game ID and User ID are required.' ), 400 );
		}

		$nc = $this->namecheck_client();
		if ( ! $nc ) {
			wp_send_json_error( array( 'message' => 'Name-check service is not available.' ), 500 );
		}
		$this->respond_namecheck_result( $nc->validate( $game, $userid, $zoneid, $charname ) );
	}

	/**
	 * AJAX: Name-check MLBB region.
	 */
	public function ajax_namecheck_mlbb_region() {
		$this->ajax_verify();
		$this->require_namecheck_enabled();
		$userid = $this->post_text( 'userid' );
		$zoneid = $this->post_text( 'zoneid' );
		if ( '' === $userid || '' === $zoneid ) {
			wp_send_json_error( array( 'message' => 'User ID and Zone ID are required.' ), 400 );
		}
		$nc = $this->namecheck_client();
		if ( ! $nc ) {
			wp_send_json_error( array( 'message' => 'Name-check service is not available.' ), 500 );
		}
		$this->respond_namecheck_result( $nc->mlbb_region( $userid, $zoneid ) );
	}

	/**
	 * AJAX: Name-check MLBB double diamonds.
	 */
	public function ajax_namecheck_mlbb_double_diamonds() {
		$this->ajax_verify();
		$this->require_namecheck_enabled();
		$userid = $this->post_text( 'userid' );
		$zoneid = $this->post_text( 'zoneid' );
		if ( '' === $userid || '' === $zoneid ) {
			wp_send_json_error( array( 'message' => 'User ID and Zone ID are required.' ), 400 );
		}
		$nc = $this->namecheck_client();
		if ( ! $nc ) {
			wp_send_json_error( array( 'message' => 'Name-check service is not available.' ), 500 );
		}
		$this->respond_namecheck_result( $nc->mlbb_double_diamonds( $userid, $zoneid ) );
	}

	/**
	 * AJAX: Name-check Roblox username.
	 */
	public function ajax_namecheck_roblox() {
		$this->ajax_verify();
		$this->require_namecheck_enabled();
		$username = $this->post_text( 'username' );
		if ( '' === $username ) {
			wp_send_json_error( array( 'message' => 'Roblox username is required.' ), 400 );
		}
		$nc = $this->namecheck_client();
		if ( ! $nc ) {
			wp_send_json_error( array( 'message' => 'Name-check service is not available.' ), 500 );
		}
		$this->respond_namecheck_result( $nc->roblox( $username ) );
	}

	/**
	 * AJAX: Name-check buy level (wallet spend; explicit confirmation required).
	 */
	public function ajax_namecheck_buy() {
		$nonce_ok = ( false !== check_ajax_referer( 'breaktopup_namecheck_buy_nonce', 'nonce', false ) );
		if ( ! $nonce_ok || ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => 'Unauthorized. Administrator privileges are required for this action.' ),
				403
			);
		}
		$this->require_namecheck_enabled();

		$confirm = '1' === $this->post_raw( 'confirm' );
		if ( ! $confirm ) {
			wp_send_json_error( array( 'message' => 'Confirmation required' ), 400 );
		}

		$level = absint( $this->post_raw( 'level' ) );
		if ( ! in_array( $level, array( 2, 3, 4 ), true ) ) {
			wp_send_json_error( array( 'message' => 'Invalid level. Choose level 2, 3, or 4.' ), 400 );
		}

		$nc = $this->namecheck_client();
		if ( ! $nc ) {
			wp_send_json_error( array( 'message' => 'Name-check service is not available.' ), 500 );
		}

		$this->respond_namecheck_result( $nc->buy_level( $level, true ) );
	}
}
