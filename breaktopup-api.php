<?php
/**
 * Plugin Name: BreakTopup for WooCommerce
 * Plugin URI: https://github.com/Emoncht/Break-topup-Api-intigration-for-Woocommerce
 * Description: Automated game top-up, prepaid voucher, and digital code fulfillment for WooCommerce powered by the BreakTopup Reseller API — with one-click product/variation attaching, automatic USD-to-BDT pricing, scheduled stock sync, and HMAC-signed webhooks.
 * Version: 1.1.0
 * Author: BreakTopup
 * Author URI: https://breaktopup.com
 * Text Domain: breaktopup-api
 * Domain Path: /languages
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 9.9
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package BreakTopup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'BREAKTOPUP_VERSION' ) ) {
	define( 'BREAKTOPUP_VERSION', '1.1.0' );
}
if ( ! defined( 'BREAKTOPUP_PLUGIN_DIR' ) ) {
	define( 'BREAKTOPUP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'BREAKTOPUP_PLUGIN_URL' ) ) {
	define( 'BREAKTOPUP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'BREAKTOPUP_PLUGIN_BASENAME' ) ) {
	define( 'BREAKTOPUP_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
}
if ( ! defined( 'BREAKTOPUP_API_BASE' ) ) {
	define( 'BREAKTOPUP_API_BASE', 'https://breaktopup.com/api/v1' );
}

/**
 * Check whether WooCommerce is active and queue an admin notice when it is not.
 *
 * @return bool
 */
function breaktopup_check_woocommerce() {
	if ( class_exists( 'WooCommerce' ) ) {
		return true;
	}

	add_action( 'admin_notices', 'breaktopup_woocommerce_missing_notice' );
	return false;
}

/**
 * Render the admin notice shown when WooCommerce is missing.
 *
 * @return void
 */
function breaktopup_woocommerce_missing_notice() {
	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'BreakTopup for WooCommerce', 'breaktopup-api' ) . '</strong> ' . esc_html__( 'requires WooCommerce to be installed and active.', 'breaktopup-api' ) . '</p></div>';
}

/**
 * Load every class file from includes/class-breaktopup-*.php.
 *
 * The API client and logger load first; the rest load in a stable order.
 *
 * @return void
 */
function breaktopup_load_classes() {
	$includes = BREAKTOPUP_PLUGIN_DIR . 'includes/';

	$core = array(
		'class-breaktopup-api.php',
		'class-breaktopup-logger.php',
	);

	foreach ( $core as $filename ) {
		$file = $includes . $filename;
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}

	$files = glob( $includes . 'class-breaktopup-*.php' );
	if ( ! is_array( $files ) ) {
		return;
	}

	sort( $files, SORT_STRING );

	foreach ( $files as $file ) {
		if ( in_array( basename( $file ), $core, true ) ) {
			continue;
		}
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS).
 *
 * @return void
 */
function breaktopup_declare_hpos_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'breaktopup_declare_hpos_compatibility' );

/**
 * Initialize the plugin once all plugins are loaded.
 *
 * @return void
 */
function breaktopup_init() {
	if ( ! breaktopup_check_woocommerce() ) {
		return;
	}

	breaktopup_load_classes();

	$components = array(
		'Breaktopup_Settings',
		'Breaktopup_Product',
		'Breaktopup_Importer',
		'Breaktopup_Order',
		'Breaktopup_Webhook',
		'Breaktopup_Admin',
		'Breaktopup_Namecheck',
	);

	foreach ( $components as $class_name ) {
		if ( class_exists( $class_name ) && method_exists( $class_name, 'instance' ) ) {
			$class_name::instance();
		}
	}
}
add_action( 'plugins_loaded', 'breaktopup_init' );

/**
 * Add a Settings link on the Plugins screen.
 *
 * @param array $links Existing action links.
 * @return array
 */
function breaktopup_plugin_action_links( $links ) {
	if ( ! is_array( $links ) ) {
		$links = array();
	}

	$settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=breaktopup-settings' ) ) . '">' . esc_html__( 'Settings', 'breaktopup-api' ) . '</a>';
	array_unshift( $links, $settings_link );

	return $links;
}
add_filter( 'plugin_action_links_' . BREAKTOPUP_PLUGIN_BASENAME, 'breaktopup_plugin_action_links' );

/**
 * Run on plugin activation: create the protected log directory and schedule sync.
 *
 * @return void
 */
function breaktopup_activate() {
	$uploads = wp_upload_dir();
	if ( is_array( $uploads ) && empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
		$log_dir = trailingslashit( $uploads['basedir'] ) . 'breaktopup-logs';
		if ( ! file_exists( $log_dir ) ) {
			wp_mkdir_p( $log_dir );
		}
		if ( is_dir( $log_dir ) ) {
			if ( ! file_exists( $log_dir . '/.htaccess' ) ) {
				@file_put_contents( $log_dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
			}
			if ( ! file_exists( $log_dir . '/index.php' ) ) {
				@file_put_contents( $log_dir . '/index.php', "<?php\n// Silence is golden.\n" );
			}
		}
	}

	if ( class_exists( 'WooCommerce' ) ) {
		if ( ! class_exists( 'Breaktopup_Importer' ) ) {
			breaktopup_load_classes();
		}

		if (
			class_exists( 'Breaktopup_Importer' )
			&& method_exists( 'Breaktopup_Importer', 'instance' )
			&& method_exists( 'Breaktopup_Importer', 'reschedule_sync' )
		) {
			try {
				$importer = Breaktopup_Importer::instance();
				if ( is_object( $importer ) && method_exists( $importer, 'reschedule_sync' ) ) {
					$importer->reschedule_sync();
				}
			} catch ( \Throwable $e ) {
				// Never block activation if the sync schedule cannot be refreshed.
				unset( $e );
			}
		}
	}
}
register_activation_hook( __FILE__, 'breaktopup_activate' );

/**
 * Run on plugin deactivation: clear scheduled sync, submit, poll and apply hooks.
 *
 * @return void
 */
function breaktopup_deactivate() {
	$hooks = array(
		'breaktopup_sync_prices',
		'breaktopup_submit_item',
		'breaktopup_poll_order',
		'breaktopup_apply_order_update',
		'breaktopup_forward_webhook',
		'breaktopup_retry_awaiting_balance',
	);

	foreach ( $hooks as $hook ) {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			try {
				as_unschedule_all_actions( $hook );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( $hook );
		} else {
			wp_clear_scheduled_hook( $hook );
		}
	}
}
register_deactivation_hook( __FILE__, 'breaktopup_deactivate' );
