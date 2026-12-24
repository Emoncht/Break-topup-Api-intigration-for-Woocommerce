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
		if ( ! is_string( $dir ) || '' === $dir ) {
			return;
		}

		if ( is_link( $dir ) ) {
			@unlink( $dir );
			return;
		}

		if ( ! is_dir( $dir ) ) {
			return;
		}

		$real_dir = realpath( $dir );
		if ( false === $real_dir ) {
			return;
		}

		if ( function_exists( 'wp_upload_dir' ) ) {
			$uploads = wp_upload_dir();
			if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
				return;
			}
			$real_base = realpath( $uploads['basedir'] );
			if ( false === $real_base ) {
				return;
			}
			$expected = rtrim( str_replace( '\\', '/', $real_base ), '/' ) . '/breaktopup-logs';
			$actual   = rtrim( str_replace( '\\', '/', $real_dir ), '/' );
			if ( $actual !== $expected ) {
				return;
			}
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
			$allowed_meta_keys = array(
				'_bt_404_count',
				'_bt_amount',
				'_bt_attempt_count',
				'_bt_auto_price',
				'_bt_auto_reprice_count',
				'_bt_auto_stock',
				'_bt_availability',
				'_bt_cart_key',
				'_bt_charname',
				'_bt_codes_json',
				'_bt_cost_usd',
				'_bt_delivery',
				'_bt_expected_price',
				'_bt_first_404_at',
				'_bt_game_id',
				'_bt_game_id_snapshot',
				'_bt_has_items',
				'_bt_image_url',
				'_bt_last_checked_at',
				'_bt_last_error_code',
				'_bt_last_error_message',
				'_bt_last_event_at',
				'_bt_last_http_status',
				'_bt_last_price_sync',
				'_bt_last_sync_at',
				'_bt_manual_404_count',
				'_bt_manual_price',
				'_bt_max_quantity',
				'_bt_new_cost_usd',
				'_bt_old_cost_usd',
				'_bt_orderid',
				'_bt_pack_id',
				'_bt_player_email',
				'_bt_poll_count',
				'_bt_prices_at',
				'_bt_product_id',
				'_bt_product_name',
				'_bt_reference',
				'_bt_refund_note_added',
				'_bt_refunded_amount',
				'_bt_remote_id',
				'_bt_remote_message',
				'_bt_requires_charname',
				'_bt_requires_player_email',
				'_bt_requires_userid',
				'_bt_requires_zoneid',
				'_bt_review_reason',
				'_bt_review_resolved',
				'_bt_sell_price_bdt',
				'_bt_servers_json',
				'_bt_stale',
				'_bt_status',
				'_bt_submitted_at',
				'_bt_updated_at_remote',
				'_bt_usdt_rate_used',
				'_bt_user_id_label',
				'_bt_userid',
				'_bt_username',
				'_bt_zoneid',
			);
			$placeholders      = implode( ', ', array_fill( 0, count( $allowed_meta_keys ), '%s' ) );

			$post_sql = "DELETE pm FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type IN ('product', 'product_variation', 'shop_order') AND pm.meta_key IN ({$placeholders})";
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are prepared below.
			$wpdb->query( $wpdb->prepare( $post_sql, $allowed_meta_keys ) );

			$itemmeta_table = $wpdb->prefix . 'woocommerce_order_itemmeta';
			$table_exists   = $wpdb->get_var(
				$wpdb->prepare(
					'SHOW TABLES LIKE %s',
					$wpdb->esc_like( $itemmeta_table )
				)
			);
			if ( $table_exists === $itemmeta_table ) {
				$item_sql = "DELETE FROM {$itemmeta_table} WHERE meta_key IN ({$placeholders})";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are prepared below.
				$wpdb->query( $wpdb->prepare( $item_sql, $allowed_meta_keys ) );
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
				$hpos_sql = "DELETE FROM {$hpos_meta_table} WHERE meta_key IN ({$placeholders})";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are prepared below.
				$wpdb->query( $wpdb->prepare( $hpos_sql, $allowed_meta_keys ) );
			}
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
		global $wpdb;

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
			} else {
				breaktopup_uninstall_cleanup_site();
			}

			if ( isset( $wpdb ) && is_object( $wpdb ) && ! empty( $wpdb->sitemeta ) ) {
				$escape   = "ESCAPE '\\\\'";
				$patterns = array(
					$wpdb->esc_like( '_site_transient_breaktopup_' ) . '%',
					$wpdb->esc_like( '_site_transient_timeout_breaktopup_' ) . '%',
				);
				$sql      = "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s {$escape} OR meta_key LIKE %s {$escape}";
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are prepared below.
				$wpdb->query( $wpdb->prepare( $sql, $patterns ) );
			}

			if ( function_exists( 'wp_cache_flush' ) ) {
				wp_cache_flush();
			}
			return;
		}

		breaktopup_uninstall_cleanup_site();

		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
	}
}

breaktopup_uninstall_run();
