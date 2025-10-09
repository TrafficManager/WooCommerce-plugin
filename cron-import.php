<?php
// don't call the file directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// -------------------------
// Promo codes cron (WP-Cron)
// -------------------------

// Add a 5-minute schedule (stable)
add_filter( 'cron_schedules', function( $schedules ) {
	$schedules['every_five_minutes'] = array(
		'interval' => 300,
		'display'  => __( 'Every 5 Minutes', 'trafficmanager-plugin' ),
	);
	return $schedules;
} );

// Schedule on activation (first run in 10s, then recur every five minutes)
register_activation_hook( defined( 'TRAFFICMANAGER_WC_PLUGIN_FILE' ) ? TRAFFICMANAGER_WC_PLUGIN_FILE : __FILE__, function () {
	if ( ! ( class_exists( 'WooCommerce' ) || class_exists( 'WC' ) ) ) {
		return;
	}
	if ( ! wp_next_scheduled( 'trafficmanager_wc_fetch_promo_codes' ) ) {
		wp_schedule_single_event( time() + 10, 'trafficmanager_wc_fetch_promo_codes' );
		wp_schedule_event( time() + 300, 'every_five_minutes', 'trafficmanager_wc_fetch_promo_codes' );
	}
} );

// Clear on deactivation
register_deactivation_hook( defined( 'TRAFFICMANAGER_WC_PLUGIN_FILE' ) ? TRAFFICMANAGER_WC_PLUGIN_FILE : __FILE__, function () {
	$timestamp = wp_next_scheduled( 'trafficmanager_wc_fetch_promo_codes' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'trafficmanager_wc_fetch_promo_codes' );
	}
} );

// Cron callback
add_action( 'trafficmanager_wc_fetch_promo_codes', function () {
	if ( ! ( class_exists( 'WooCommerce' ) || class_exists( 'WC' ) ) ) {
		return;
	}
	if ( function_exists( 'trafficmanager_fetch_promo_codes_and_import' ) ) {
		trafficmanager_fetch_promo_codes_and_import();
	}
} );

// Ensure cron is scheduled shortly after WooCommerce loads
add_action( 'plugins_loaded', function() {
	if ( ! ( class_exists( 'WooCommerce' ) || class_exists( 'WC' ) ) ) {
		return;
	}
	if ( function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( 'trafficmanager_wc_fetch_promo_codes' ) ) {
		wp_schedule_single_event( time() + 10, 'trafficmanager_wc_fetch_promo_codes' );
	}
} );

// After each cron run, ensure recurring schedule is set to every five minutes
add_action( 'trafficmanager_wc_fetch_promo_codes', function() {
	$next = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( 'trafficmanager_wc_fetch_promo_codes' ) : false;
	if ( ! $next ) {
		wp_schedule_event( time() + 300, 'every_five_minutes', 'trafficmanager_wc_fetch_promo_codes' );
	}
}, 1 );
