<?php
/*
Plugin Name: TrafficManager WC
Plugin URI: https://www.trafficmanager.com/woocommerce-plugin/
Description: Official integration plugin between WooCommerce and the TrafficManager tracking platform.
Version: 1.5.5
Requires at least: 5.3
Requires PHP: 5.6.20
Author: Traffic Manager Group SRL
Author URI: https://www.trafficmanager.com/
License: GPL3
License URI: https://www.gnu.org/licenses/gpl-3.0.html
*/

/**
 * Released under the GPL license version 3
 * http://www.opensource.org/licenses/gpl-license.php
 *
 * This is an add-on for WordPress
 * http://wordpress.org/
 *
 * **********************************************************************
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 * **********************************************************************
 */

// don't call the file directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}


class TrafficManagerPlugin {

	/**
	 * Start up
	 */
	public function __construct() {
		// Use plugins_loaded hook to ensure WooCommerce is available
		add_action( 'plugins_loaded', array( $this, 'init_integration' ) );
	}

	/**
	 * Initialize integration after plugins are loaded
	 */
	public function init_integration() {
		// Check if WooCommerce is active using multiple methods
		if ( ! $this->is_woocommerce_active() ) {
			add_action( 'admin_notices', array( $this, 'woocommerce_missing_notice' ) );
			return;
		}

		// Register WooCommerce integrations
		add_filter( 'woocommerce_integrations', array( $this, 'register_integration' ) );

		// Plugin links
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );
	}

	/**
	 * Check if WooCommerce is active
	 */
	private function is_woocommerce_active() {
		// Method 1: Check if WC class exists (most reliable)
		if ( class_exists( 'WooCommerce' ) || class_exists( 'WC' ) ) {
			return true;
		}

		// Method 2: Check active plugins
		if ( function_exists( 'get_option' ) ) {
			$active_plugins = get_option( 'active_plugins', array() );
			if ( in_array( 'woocommerce/woocommerce.php', $active_plugins ) ) {
				return true;
			}
		}

		// Method 3: Check for multisite
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$plugins = get_site_option( 'active_sitewide_plugins' );
			if ( isset( $plugins['woocommerce/woocommerce.php'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Admin notice when WooCommerce is missing
	 */
	public function woocommerce_missing_notice() {
		echo '<div class="notice notice-error"><p><strong>TrafficManager WC:</strong> WooCommerce plugin is required and must be activated.</p></div>';
	}


	/**
	 * Initializes the TrafficManagerPlugin class
	 *
	 * Checks for an existing TrafficManagerPlugin() instance
	 * and if it doesn't find one, creates it.
	 */
	public static function init() {
		static $instance = false;

		if ( ! $instance ) {
			$instance = new TrafficManagerPlugin();
		}

		return $instance;
	}

	/**
	 * Register integration with WooCommerce
	 *
	 * @param array $integrations
	 *
	 * @return array
	 */
	function register_integration( $integrations ) {

		include_once __DIR__ . '/integration.php';

		if ( class_exists( 'TrafficManagerWc_Integration' ) ) {
			$integrations[] = 'TrafficManagerWc_Integration';
		} else {
			// Debug: Add admin notice if class doesn't exist
			add_action( 'admin_notices', function() {
				echo '<div class="notice notice-error"><p><strong>TrafficManager WC:</strong> Integration class could not be loaded.</p></div>';
			});
		}

		return $integrations;
	}

	/**
	 * Plugin action links
	 *
	 * @param array $links
	 *
	 * @return array
	 */
	function plugin_action_links( $links ) {

		$links[] = '<a href="https://www.trafficmanager.com/woocommerce-plugin/" target="_blank">' . __( 'Help', 'trafficmanager-plugin' ) . '</a>';
		$links[] = '<a href="' . admin_url( 'admin.php?page=wc-settings&tab=integration&section=trafficmanager-plugin' ) . '">' . __( 'Settings', 'trafficmanager-plugin' ) . '</a>';

		return $links;
	}

}

$trfmng = TrafficManagerPlugin::init();

// Define plugin file constant for hooks and includes
if ( ! defined( 'TRAFFICMANAGER_WC_PLUGIN_FILE' ) ) {
    define( 'TRAFFICMANAGER_WC_PLUGIN_FILE', __FILE__ );
}

// Load cron logic (import promo codes)
require_once __DIR__ . '/cron-import.php';

// Load promo codes endpoints and helpers
require_once __DIR__ . '/promo-codes.php';

// Add admin action to manually trigger cron for testing
add_action( 'wp_ajax_trafficmanager_cron', function() {
	// Check user capability
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized user.' );
	}

	error_log( 'TrafficManager: Manual cron trigger initiated' );
	do_action( 'trafficmanager_wc_fetch_promo_codes' );
	wp_die( 'Cron job triggered manually. Check logs for results.' );
} );

// Add "Import promo codes from TrafficManager" button on WooCommerce coupons page
add_action( 'manage_posts_extra_tablenav', function( $which ) {
	// Only show on top of the coupons list page
	if ( 'top' !== $which ) {
		return;
	}
	
	$screen = get_current_screen();
	if ( ! $screen || 'edit-shop_coupon' !== $screen->id ) {
		return;
	}
	
	// Check user capability
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	
	$action_url = admin_url( 'admin-post.php' );
	$nonce = wp_create_nonce( 'tm_run_import_coupons' );
	
	echo '<div class="alignleft actions">';
	echo '<a class="button button-primary" href="' . esc_url( $action_url . '?action=tm_run_import_coupons&_wpnonce=' . $nonce ) . '" style="margin-left: 8px;">';
	echo esc_html__( 'Import promo codes from TrafficManager', 'trafficmanager-plugin' );
	echo '</a>';
	echo '</div>';
} );

// Handler for the import button on coupons page
add_action( 'admin_post_tm_run_import_coupons', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Unauthorized' );
	}
	check_admin_referer( 'tm_run_import_coupons' );
	
	if ( function_exists( 'trafficmanager_fetch_promo_codes_and_import' ) ) {
		trafficmanager_fetch_promo_codes_and_import();
	}
	
	// Redirect back to coupons page with success message
	$url = add_query_arg( 'tm_import_done', '1', admin_url( 'edit.php?post_type=shop_coupon' ) );
	wp_safe_redirect( $url );
	exit;
} );

// Display success message after import on coupons page
add_action( 'admin_notices', function() {
	$screen = get_current_screen();
	if ( ! $screen || 'edit-shop_coupon' !== $screen->id ) {
		return;
	}
	
	if ( ! isset( $_GET['tm_import_done'] ) ) {
		return;
	}
	
	$last = get_option( 'trafficmanager_wc_last_import_result', array() );
	if ( $last ) {
		$processed = isset( $last['processed'] ) ? intval( $last['processed'] ) : 0;
		$created = isset( $last['created'] ) ? intval( $last['created'] ) : 0;
		$updated = isset( $last['updated'] ) ? intval( $last['updated'] ) : 0;
		$skipped = isset( $last['skipped'] ) ? intval( $last['skipped'] ) : 0;
		
		echo '<div class="notice notice-success is-dismissible"><p>';
		echo '<strong>' . esc_html__( 'TrafficManager import finished.', 'trafficmanager-plugin' ) . '</strong> ';
		echo esc_html__( 'Processed', 'trafficmanager-plugin' ) . ': ' . $processed . ', ';
		echo esc_html__( 'Created', 'trafficmanager-plugin' ) . ': ' . $created . ', ';
		echo esc_html__( 'Updated', 'trafficmanager-plugin' ) . ': ' . $updated . ', ';
		echo esc_html__( 'Skipped', 'trafficmanager-plugin' ) . ': ' . $skipped . '.';
		echo '</p></div>';
	}
} );
