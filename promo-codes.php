<?php
// don't call the file directly
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Import function moved here
function trafficmanager_fetch_promo_codes_and_import() {
	$debug = array(
		'ok' => false,
		'processed' => 0,
		'created' => 0,
		'updated' => 0,
		'skipped' => 0,
		'imported_codes' => array(),
		'skipped_codes' => array(),
		'errors' => array(),
		'request_url' => '',
		'request_headers' => array(),
		'response_status' => null,
		'response_body_preview' => ''
	);

	if ( ! function_exists( 'wc_get_coupon_id_by_code' ) || ! class_exists( 'WC_Coupon' ) ) {
		$debug['errors'][] = 'WooCommerce not available.';
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}

	$settings = get_option( 'woocommerce_trafficmanager-plugin_settings', array() );
	if ( empty( $settings ) || empty( $settings['user_id'] ) || empty( $settings['api_key'] ) ) {
		$debug['errors'][] = 'Missing credentials in settings.';
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}

	// Fetch admin domain from TrafficManager API
	$admin_domain_url = 'https://api.trafficmanager.com/v1/getAdminDomain/';
	$debug['admin_domain_request_url'] = $admin_domain_url;
	$adm_args = array(
		'timeout' => 20,
		'redirection' => 0,
		'headers' => array(
			'X-User-ID' => $settings['user_id'],
			'X-Api-Key' => $settings['api_key'],
			'Accept' => 'application/json',
			'Content-Type' => 'application/json',
		),
	);
	$adm_resp = wp_remote_get( $admin_domain_url, $adm_args );
	if ( is_wp_error( $adm_resp ) ) {
		$debug['errors'][] = 'Admin domain request failed - ' . $adm_resp->get_error_message();
		$debug['admin_domain_response_error'] = $adm_resp->get_error_message();
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}
	$adm_status = wp_remote_retrieve_response_code( $adm_resp );
	$adm_body = wp_remote_retrieve_body( $adm_resp );
	$debug['admin_domain_response_status'] = $adm_status;
	$debug['admin_domain_response_body_preview'] = substr( $adm_body, 0, 2000 );
	if ( $adm_status !== 200 ) {
		$debug['errors'][] = 'Admin domain API returned status ' . $adm_status;
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}
	$adm_json = json_decode( $adm_body, true );
	if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $adm_json ) ) {
		$debug['errors'][] = 'Invalid JSON from admin domain API - ' . json_last_error_msg();
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}
	if ( isset( $adm_json['status'] ) && intval( $adm_json['status'] ) === 400 ) {
		$debug['errors'][] = 'Invalid credentials (admin domain API).';
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}
	$admin_host = isset( $adm_json['domain'] ) ? $adm_json['domain'] : '';
	if ( ! $admin_host ) {
		$debug['errors'][] = 'Admin domain missing in API response.';
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}
	$base = 'https://' . $admin_host;
	$url = $base . '/api/promo-codes';
	$debug['request_url'] = $url;

	$args = array(
		'timeout' => 20,
		'redirection' => 0,
		'headers' => array(
			'X-User-ID' => $settings['user_id'],
			'X-Api-Key' => $settings['api_key'],
		),
	);
	$debug['request_headers'] = array(
		'X-User-ID' => $settings['user_id'],
		'X-Api-Key' => substr( $settings['api_key'], 0, 6 ) . '…'
	);

	$response = wp_remote_get( $url, $args );
	if ( is_wp_error( $response ) ) {
		$debug['errors'][] = 'API request failed - ' . $response->get_error_message();
		$debug['response_error'] = $response->get_error_message();
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}

	$status_code = wp_remote_retrieve_response_code( $response );
	$debug['response_status'] = $status_code;

	$body = wp_remote_retrieve_body( $response );
	$debug['response_body_preview'] = substr( $body, 0, 2000 );

	if ( $status_code !== 200 ) {
		$debug['errors'][] = 'API returned status ' . $status_code;
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}

	$data = json_decode( $body, true );
	if ( ! is_array( $data ) ) {
		$debug['errors'][] = 'Invalid JSON response - ' . json_last_error_msg();
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}

	$items = isset( $data['promo_codes'] ) && is_array( $data['promo_codes'] ) ? $data['promo_codes'] : array();
	if ( empty( $items ) ) {
		$debug['ok'] = true;
		update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
		return $debug;
	}

	$default_type   = apply_filters( 'trafficmanager_wc_promo_default_type', 'percent' );
	$default_amount = (float) apply_filters( 'trafficmanager_wc_promo_default_amount', 10 );
	$valid_types    = array( 'percent', 'fixed_cart', 'fixed_product' );
	if ( ! in_array( $default_type, $valid_types, true ) ) {
		$default_type = 'percent';
	}
	if ( $default_amount <= 0 ) {
		$default_amount = 10;
	}

	$processed_count = 0;
	$created_count = 0;
	$updated_count = 0;
	$skipped_count = 0;

	// Prepare status updates payload for platform callback (only created or skipped)
	$status_on_create = (int) apply_filters( 'trafficmanager_wc_promo_status_on_create', 1 );
	$status_on_skip   = (int) apply_filters( 'trafficmanager_wc_promo_status_on_skip', 2 );
	$updates_payload  = array();

	foreach ( $items as $item ) {
		$code = '';
		foreach ( array( 'name', 'code', 'coupon_code', 'promo_code' ) as $field ) {
			if ( isset( $item[ $field ] ) && ! empty( $item[ $field ] ) ) {
				$code = sanitize_text_field( $item[ $field ] );
				break;
			}
		}
		if ( ! $code || strlen( $code ) > 16 ) {
			continue;
		}

		$exp_raw = '';
		foreach ( array( 'expire_date', 'expireDate', 'expires', 'expiry', 'expiry_date', 'date_expires' ) as $field ) {
			if ( isset( $item[ $field ] ) && ! empty( $item[ $field ] ) ) {
				$exp_raw = (string) $item[ $field ];
				break;
			}
		}
		$expiry_timestamp = null;
		if ( $exp_raw ) {
			$ts = strtotime( $exp_raw . ' 23:59:59' );
			if ( $ts && $ts > time() ) {
				$expiry_timestamp = $ts;
			}
		}

		$discount_type = $default_type;
		if ( isset( $item['discount_type'] ) || isset( $item['discountType'] ) ) {
			$api_type = isset( $item['discount_type'] ) ? $item['discount_type'] : $item['discountType'];
			$type_mapping = array(
				'percentage' => 'percent',
				'percent'    => 'percent',
				'fixed_cart' => 'fixed_cart',
				'fixed_product' => 'fixed_product',
				'fixed'      => 'fixed_cart',
			);
			if ( isset( $type_mapping[ $api_type ] ) ) {
				$discount_type = $type_mapping[ $api_type ];
			}
		}

		$discount_amount = $default_amount;
		if ( isset( $item['discount_amount'] ) || isset( $item['discountAmount'] ) ) {
			$api_amount = isset( $item['discount_amount'] ) ? $item['discount_amount'] : $item['discountAmount'];
			$parsed_amount = (float) $api_amount;
			if ( $parsed_amount > 0 ) {
				$discount_amount = $parsed_amount;
			}
		}
		if ( $discount_type === 'percent' && $discount_amount > 100 ) {
			$discount_amount = 100;
		}

		$usage_limit = null;
		if ( isset( $item['usage_limit'] ) || isset( $item['usageLimit'] ) ) {
			$api_limit = isset( $item['usage_limit'] ) ? $item['usage_limit'] : $item['usageLimit'];
			$parsed_limit = (int) $api_limit;
			if ( $parsed_limit > 0 ) {
				$usage_limit = $parsed_limit;
			}
		}

		try {
			$existing_id = wc_get_coupon_id_by_code( $code );
			if ( $existing_id ) {
				$has_tm_import = (string) get_post_meta( $existing_id, 'tm_import', true ) === '1';
				if ( $has_tm_import ) {
					$coupon = new WC_Coupon( $existing_id );
					$needs_update = false;
					$current_expiry = $coupon->get_date_expires();
					$current_expiry_ts = $current_expiry ? $current_expiry->getTimestamp() : 0;
					if ( $current_expiry_ts !== $expiry_timestamp ) {
						$coupon->set_date_expires( $expiry_timestamp );
						$needs_update = true;
					}
					if ( $coupon->get_discount_type() !== $discount_type ) {
						$coupon->set_discount_type( $discount_type );
						$needs_update = true;
					}
					if ( (float) $coupon->get_amount() !== $discount_amount ) {
						$coupon->set_amount( $discount_amount );
						$needs_update = true;
					}
					$current_limit = $coupon->get_usage_limit();
					if ( $current_limit !== $usage_limit ) {
						$coupon->set_usage_limit( $usage_limit );
						$needs_update = true;
					}
					// Ensure per-user usage is not limited so users can reuse the code across orders
					$current_user_limit = $coupon->get_usage_limit_per_user();
					if ( null !== $current_user_limit ) {
						$coupon->set_usage_limit_per_user( null );
						$needs_update = true;
					}
					if ( $needs_update ) {
						$coupon->save();
						$updated_count++;
					}
				} else {
					$debug['skipped_codes'][] = $code;
					$skipped_count++;
					// Queue status update for skipped promo code (if source id is available)
					if ( isset( $item['id'] ) && is_numeric( $item['id'] ) ) {
						$updates_payload[] = array( 'id' => (int) $item['id'], 'status' => $status_on_skip );
					}
				}
			} else {
				$coupon = new WC_Coupon();
				$coupon->set_code( $code );
				$coupon->set_discount_type( $discount_type );
				$coupon->set_amount( $discount_amount );
				if ( $expiry_timestamp ) {
					$coupon->set_date_expires( $expiry_timestamp );
				}
				if ( $usage_limit ) {
					$coupon->set_usage_limit( $usage_limit );
				}
				$coupon->set_individual_use( false );
				// No per-user usage limit so the same customer can reuse the code
				$coupon->set_usage_limit_per_user( null );
				$coupon->set_limit_usage_to_x_items( null );
				$coupon->set_free_shipping( false );
				do_action( 'trafficmanager_wc_before_coupon_create', $coupon, $item );
				$coupon->save();
				if ( $coupon->get_id() ) {
					update_post_meta( $coupon->get_id(), 'tm_import', 1 );
				}
				$created_count++;
				$debug['imported_codes'][] = $code;
				// Queue status update for created promo code (if source id is available)
				if ( isset( $item['id'] ) && is_numeric( $item['id'] ) ) {
					$updates_payload[] = array( 'id' => (int) $item['id'], 'status' => $status_on_create );
				}
			}
			$processed_count++;
		} catch ( Exception $e ) {
			$debug['errors'][] = 'Failed to process coupon ' . $code . ' - ' . $e->getMessage();
			continue;
		}
	}

	// After import, notify platform only when there are created or skipped items
	if ( ( $created_count > 0 || $skipped_count > 0 ) && ! empty( $updates_payload ) ) {
		$status_url = $base . '/api/promo-codes/status';
		$debug['status_update_url'] = $status_url;
		$post_args = array(
			'timeout' => 20,
			'redirection' => 0,
			'headers' => array(
				'X-User-ID' => $settings['user_id'],
				'X-Api-Key' => $settings['api_key'],
				'Accept' => 'application/json',
				'Content-Type' => 'application/json',
			),
			'body' => wp_json_encode( array( 'updates' => $updates_payload ) ),
		);
		$resp = wp_remote_post( $status_url, $post_args );
		if ( is_wp_error( $resp ) ) {
			$debug['status_update_error'] = $resp->get_error_message();
		} else {
			$debug['status_update_response_status'] = wp_remote_retrieve_response_code( $resp );
			$debug['status_update_response_body_preview'] = substr( wp_remote_retrieve_body( $resp ), 0, 2000 );
		}
		$debug['status_updates_count'] = count( $updates_payload );
	}

	$debug['processed'] = $processed_count;
	$debug['created'] = $created_count;
	$debug['updated'] = $updated_count;
	$debug['skipped'] = $skipped_count;
	$debug['ok'] = empty( $debug['errors'] );

	update_option( 'trafficmanager_wc_last_import_result', array_merge( $debug, array( 'timestamp' => current_time( 'timestamp' ) ) ) );
	return $debug;
}

// Admin AJAX to manually import and get JSON response
add_action( 'wp_ajax_tm_import_promos', function() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json( array( 'ok' => false, 'errors' => array( 'Unauthorized' ) ), 403 );
	}
	$result = trafficmanager_fetch_promo_codes_and_import();
	wp_send_json( $result );
} );
