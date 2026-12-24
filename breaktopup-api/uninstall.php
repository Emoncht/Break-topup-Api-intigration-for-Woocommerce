<?php
/**
 * Uninstall BreakTopup for WooCommerce.
 *
 * Removes plugin options, transients, scheduled actions and log files.
 * WooCommerce order/item meta (_bt_*) is kept unless the site owner opted in
 * with the breaktopup_delete_order_meta_on_uninstall option or the
 * BREAKTOPUP_DELETE_ORDER_META constant.
 *
 * @package BreakTopup
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'breaktopup_uninstall_delete_dir' ) ) {
	/**
	 * Recursively delete a directory and its contents.
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	function breaktopup_uninstall_delete_dir( $dir ) {
		if ( ! is_string( $dir ) || '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ( $iterator as $item ) {
				$path = $item->getPathname();
				if ( $item->isLink() || $item->isFile() ) {
					@unlink( $path );
				} elseif ( $item->isDir() ) {
					@rmdir( $path );
				}
			}
		} catch ( \Throwable $e ) {
			// Best-effort removal continues below.
			unset( $e );
		}

		@rmdir( $dir );
	}
}

if ( ! function_exists( 'breaktopup_uninstall_cleanup_site' ) ) {
	/**
	 * Clean up BreakTopup data for the current site.
	 *
	 * @return void
	 */
	function breaktopup_uninstall_cleanup_site() {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}

		// Read the opt-in flags before deleting options.
		$delete_order_meta_raw = get_option( 'breaktopup_delete_order_meta_on_uninstall', false );
		$delete_order_meta     = is_string( $delete_order_meta_raw )
			? filter_var( $delete_order_meta_raw, FILTER_VALIDATE_BOOLEAN )
			: (bool) $delete_order_meta_raw;
		if ( ! $delete_order_meta && defined( 'BREAKTOPUP_DELETE_ORDER_META' ) && BREAKTOPUP_DELETE_ORDER_META ) {
			$delete_order_meta = true;
		}

		// Unschedule Action Scheduler actions and WP-Cron hooks.
		$hooks = array(
			'breaktopup_sync_prices',
			'breaktopup_submit_item',
			'breaktopup_poll_order',
			'breaktopup_apply_order_update',
			'breaktopup_forward_webhook',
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
			} elseif ( function_exists( 'wp_clear_scheduled_hook' ) ) {
				wp_clear_scheduled_hook( $hook );
			}
		}

		// Delete plugin options and transients (including timeout rows).
		$escape   = "ESCAPE '\\\\'";
		$patterns = array(
			$wpdb->esc_like( 'breaktopup_' ) . '%',
			$wpdb->esc_like( '_transient_breaktopup_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_breaktopup_' ) . '%',
			$wpdb->esc_like( '_site_transient_breaktopup_' ) . '%',
			$wpdb->esc_like( '_site_transient_timeout_breaktopup_' ) . '%',
		);

		$where  = array();
		$params = array();
		foreach ( $patterns as $pattern ) {
			$where[]  = 'option_name LIKE %s ' . $escape;
			$params[] = $pattern;
		}

		if ( ! empty( $where ) ) {
			$sql = "DELETE FROM {$wpdb->options} WHERE " . implode( ' OR ', $where );
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are prepared below.
			$wpdb->query( $wpdb->prepare( $sql, $params ) );
		}

		// Delete uploads/breaktopup-logs recursively.
		if ( function_exists( 'wp_upload_dir' ) ) {
			$uploads = wp_upload_dir();
			if ( is_array( $uploads ) && empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
				breaktopup_uninstall_delete_dir( trailingslashit( $uploads['basedir'] ) . 'breaktopup-logs' );
			}
		}

		// Optionally delete WooCommerce order and item meta (_bt_*).
		if ( $delete_order_meta ) {
			$meta_like = $wpdb->esc_like( '_bt_' ) . '%';

			$postmeta_keys = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s {$escape}",
					$meta_like
				)
			);
			if ( is_array( $postmeta_keys ) ) {
				foreach ( $postmeta_keys as $meta_key ) {
					$wpdb->delete( $wpdb->postmeta, array( 'meta_key' => $meta_key ), array( '%s' ) );
				}
			}

			$itemmeta_table = $wpdb->prefix . 'woocommerce_order_itemmeta';
			$table_exists   = $wpdb->get_var(
				$wpdb->prepare(
					'SHOW TABLES LIKE %s',
					$wpdb->esc_like( $itemmeta_table )
				)
			);
			if ( $table_exists === $itemmeta_table ) {
				$itemmeta_keys = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT meta_key FROM {$itemmeta_table} WHERE meta_key LIKE %s {$escape}",
						$meta_like
					)
				);
				if ( is_array( $itemmeta_keys ) ) {
					foreach ( $itemmeta_keys as $meta_key ) {
						$wpdb->delete( $itemmeta_table, array( 'meta_key' => $meta_key ), array( '%s' ) );
					}
				}
			}

			// Also clean HPOS order meta table when present.
			$hpos_meta_table = $wpdb->prefix . 'wc_orders_meta';
			$hpos_exists     = $wpdb->get_var(
				$wpdb->prepare(
					'SHOW TABLES LIKE %s',
					$wpdb->esc_like( $hpos_meta_table )
				)
			);
			if ( $hpos_exists === $hpos_meta_table ) {
				$hpos_keys = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT meta_key FROM {$hpos_meta_table} WHERE meta_key LIKE %s {$escape}",
						$meta_like
					)
				);
				if ( is_array( $hpos_keys ) ) {
					foreach ( $hpos_keys as $meta_key ) {
						$wpdb->delete( $hpos_meta_table, array( 'meta_key' => $meta_key ), array( '%s' ) );
					}
				}
			}
		}

		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
	}
}

if ( ! function_exists( 'breaktopup_uninstall_run' ) ) {
	/**
	 * Run cleanup for every site on multisite, or just the current site.
	 *
	 * @return void
	 */
	function breaktopup_uninstall_run() {
		if ( is_multisite() && function_exists( 'get_sites' ) ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);

			if ( is_array( $site_ids ) && ! empty( $site_ids ) ) {
				foreach ( $site_ids as $site_id ) {
					switch_to_blog( (int) $site_id );
					breaktopup_uninstall_cleanup_site();
					restore_current_blog();
				}
				return;
			}
		}

		breaktopup_uninstall_cleanup_site();
	}
}

breaktopup_uninstall_run();
