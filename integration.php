<?php

/**
 * Class TrafficManagerWc_Integration
 *
 * Version: 1.5.4
 * Traffic Manager Group SRL
 * https://www.trafficmanager.com/woocommerce-plugin/
 */
class TrafficManagerWc_Integration extends WC_Integration {

	/**
	 * Default tracking cookie TTL
	 */
	const DEFAULT_TTL = 259200;
	const DEFAULT_STATUS = 'wc-completed';
    const DEFAULT_CANCEL_STATUS = '';


	function __construct() {

		$this->id                 = 'trafficmanager-plugin';
		$this->method_title       = __( 'TrafficManager Plugin', 'trafficmanager-plugin' );
		$this->method_description = __( 'Integration with the TrafficManager Tracking Platform', 'trafficmanager-plugin' );

		// Load the settings
		$this->init_form_fields();
		$this->init_settings();

		// Save settings if we are in the right section
		if ( isset( $_POST['section'] ) && $this->id === $_POST['section'] ) {
			add_action( 'woocommerce_update_options_integration', array( $this, 'process_admin_options' ) );
		}

		add_action( 'wp_footer', array( $this, 'set_cookie' ) );
		add_action( 'woocommerce_add_to_cart', array( $this, 'add_to_cart' ) );


        add_action( 'woocommerce_order_status_changed', array(
            $this,
            'action_woocommerce_order_status_changed',
        ), 10, 1 );

        add_action( 'woocommerce_update_order', array(
            $this,
            'action_woocommerce_update_order',
        ), 10, 1 );


		// Check cookie when the order is made and send postback
		add_action( 'woocommerce_checkout_update_order_meta', array( $this, 'add_cookie_to_order' ) );

        // Safety net if an order slipped through without meta
        add_action( 'woocommerce_thankyou', array( $this, 'handle_missing_clickid' ) );

        // Display the clickid in the order admin page
        add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'display_clickid_in_admin' ) );
	}

	/**
	 * Set the tracking cookie if the proper GET parameter is present
	 */
	public function set_cookie() {
		$ttl = isset( $this->settings['cookie_ttl'] ) ? $this->settings['cookie_ttl'] : self::DEFAULT_TTL;
		echo '<script>!function(){var e=new URL(window.location.href).searchParams.get("tmclk");if(e&&e.match(/^[A-Z][A-Z][A-Z]?[0-9a-f]{32}/)){var t=new Date;t.setTime(t.getTime()+1e3*' . $ttl . '),document.cookie="tm_clickid="+e+";path=/;expires="+t.toGMTString()}}();</script>';
	}

	function add_cookie_to_order( $order_id ) {
		if ( isset( $_COOKIE['tm_clickid'] ) && preg_match( '/^[A-Z][A-Z][A-Z]?[0-9a-f]{32}$/', $_COOKIE['tm_clickid'] ) ) {
			$tm_clickid = sanitize_text_field( $_COOKIE['tm_clickid'] );
			$order = wc_get_order( $order_id );
			$order->update_meta_data( 'tm_clickid', $tm_clickid );
			$order->save();

			if ( isset( $this->settings['leads_mode'] ) && $this->settings['leads_mode'] == 'yes' ) {
                // If leads mode is enabled, don't send pending postback
                return;
            }

			if ( isset( $this->settings['send_pending_conv'] ) && $this->settings['send_pending_conv'] == 'yes' ) {
                // Send the conversion postback if 'send_pending_conv' is enabled (and not in leads mode)
				$this->postback($order_id, 'new_order', $tm_clickid);
			}

            return;
		}

        // If there is no clickid but the order has a promo code, send the postback as well
        $order = wc_get_order( $order_id );
        $promoCode = $this->getCouponFromOrder( $order );
        if ( $promoCode ) {
            $this->postback($order_id, 'new_order');
        }
	}

	/**
	 * This handles cases when a product is directly added to card from a tracking link, for example from a pre-landing, and the user lands on an url such as:
	 * /?add-to-cart=29&tmclk=TM8e1b53e6e4458dc4a49d2278f81869fa
	 * And a redirect is made immediately, so js code is not executed, we need to set the cookie server-side
	 */
    function add_to_cart() {
	    if ( isset($_GET['tmclk']) && preg_match( '/^[A-Z][A-Z][A-Z]?[0-9a-f]{32}$/', $_GET['tmclk'] ) ) {
		    $ttl = isset( $this->settings['cookie_ttl'] ) ? $this->settings['cookie_ttl'] : self::DEFAULT_TTL;
            setcookie('tm_clickid', $_GET['tmclk'], time() + $ttl, '/');
        }
    }

	/**
	 * Processes and saves options.
	 * If there is an error thrown, will continue to save and validate fields, but will leave the erroring field out.
	 * @return bool was anything saved?
	 */
	public function process_admin_options() {
		$this->init_settings();

		$post_data = $this->get_post_data();
		$credentials = array();

		foreach ( $this->get_form_fields() as $key => $field ) {
			if ( 'title' !== $this->get_field_type( $field ) ) {
				try {
					$value = $this->get_field_value( $key, $field, $post_data );
					if ( 'api_key' === $key || 'user_id' === $key ) {
						$credentials[ $key ] = $value;
					} else {
						$this->settings[ $key ] = $value;
					}
				} catch ( Exception $e ) {
					WC_Admin_Settings::add_error( $e->getMessage() );
				}
			}
		}

		if ( isset( $credentials['user_id'], $credentials['api_key'] ) ) {
			$this->update_connection( $credentials );
		}

		return update_option( $this->get_option_key(), apply_filters( 'woocommerce_settings_api_sanitized_fields_' . $this->id, $this->settings ) );
	}

	private function update_connection( $credentials ) {
		if ( '' === $credentials['user_id'] || '' === $credentials['api_key'] ) {
			$this->settings = array_merge( $this->settings, $credentials, array( 'networkName' => '', 'username' => '', 'postbackUrl' => '' ) );
			return;
		}

		$response = wp_remote_get( 'https://api.trafficmanager.com/v1/getPostbackUrl/', array(
			'redirection' => 0,
			'headers' => array(
				'X-User-ID' => $credentials['user_id'],
				'X-Api-Key' => $credentials['api_key'],
			),
		) );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$url = isset( $data['postbackUrl'] ) && is_string( $data['postbackUrl'] ) ? parse_url( $data['postbackUrl'] ) : false;
		$postback_args = array();
		if ( isset( $url['query'] ) ) {
			parse_str( $url['query'], $postback_args );
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response )
			|| ! isset( $data['status'], $data['networkName'], $data['username'], $url['scheme'], $url['host'] )
			|| ! in_array( $data['status'], array( 200, '200' ), true )
			|| ! is_string( $data['networkName'] ) || ! is_string( $data['username'] )
			|| 'https' !== $url['scheme'] || empty( $url['host'] )
			|| empty( $postback_args['key'] ) || ! is_string( $postback_args['key'] )
		) {
			$message = isset( $data['message'] ) && is_string( $data['message'] ) ? esc_html( $data['message'] )
				: esc_html__( 'Could not verify the TrafficManager credentials. Please try again later.', 'trafficmanager-plugin' );
			WC_Admin_Settings::add_error( $message );
			return;
		}

		$this->settings = array_merge( $this->settings, $credentials, array(
			'networkName' => $data['networkName'],
			'username'    => $data['username'],
			'postbackUrl' => $data['postbackUrl'],
		) );
	}

	/**
	 * Initialize integration settings form fields.
	 */
	public function init_form_fields() {

		$this->form_fields = array(
			'user_id'    => array(
				'title'       => __( 'Your user ID', 'trafficmanager-plugin' ),
				'type'        => 'text',
				'description' => __( 'Enter your user ID. You can find it in the security page on your platform (Profile menu > Security).', 'trafficmanager-plugin' ),
				'desc_tip'    => true,
				'default'     => ''
			),
			'api_key'    => array(
				'title'       => __( 'API token or legacy API key', 'trafficmanager-plugin' ),
				'type'        => 'text',
				'description' => __( 'Create a read-and-write API token in Profile > Security, or enter your existing API key.', 'trafficmanager-plugin' ),
				'desc_tip'    => true,
				'default'     => ''
			),
			'cookie_ttl' => array(
				'title'       => __( 'Cookie TTL', 'trafficmanager-plugin' ),
				'type'        => 'select',
				'description' => __( 'The user tracking ID is stored in a cookie for a certain amount of time. After this period, the user will not be considered led by the affiliate anymore.', 'trafficmanager-plugin' ),
				'desc_tip'    => true,
				'default'     => self::DEFAULT_TTL,
				'options'     => array(
					3600    => '1 hour',
					10800   => '3 hours',
					//21600 => '6 hours',
					43200   => '12 hours',
					86400   => '1 day',
					172800  => '2 days',
					259200  => '3 days',
					604800  => '7 days',
					1296000 => '15 days',
					2592000 => '30 days',
				)
			),
            'send_pending_conv'    => array(
                'label'       => __( 'Send pending conversion when the order is received', 'trafficmanager-plugin' ),
                'description' => __( 'Send a pending conversion as soon as the order is made. For this feature to work properly, the option "Allow multiple conversions for the same clickid" must be enabled in the offer settings.', 'trafficmanager-plugin' ),
                'type'        => 'checkbox',
                'desc_tip'    => true,
            ),

            'order_status' => array(
                'title'       => __( 'Send conversion postback when the order status changes to:', 'trafficmanager-plugin' ),
                'type'        => 'select',
                'default'     => self::DEFAULT_STATUS,
                'options'     => wc_get_order_statuses()
            ),

            'send_canceled_conv' => array(
                'title'       => __( 'Send canceled conversion when the order status changes to:', 'trafficmanager-plugin' ),
                'type'        => 'select',
                'default'     => self::DEFAULT_CANCEL_STATUS,
                'options'     => array_merge(["" => "Select an option"] , wc_get_order_statuses())
            ),
			'pay_upsells'    => array(
				'label'       => __( 'Pay upsells', 'trafficmanager-plugin' ),
				'description' => __( 'If you enable this option, additional conversions will be fired when the order is edited after being submitted, and the order total is increased. For this feature to work, the option "Allow multiple conversions for the same clickid" must be enabled in the offer settings.', 'trafficmanager-plugin' ),
				'type'        => 'checkbox',
				'desc_tip'    => true,
			),
			'leads_mode'    => array(
				'title'       => __( 'Enable leads mode - read description', 'trafficmanager-plugin' ),
				'label'       => __( 'Enable leads mode (BETA)', 'trafficmanager-plugin' ),
				'description' => __( 'This requires the "Offer products and leads management" feature to be enabled in your TrafficManager network. '
				                     . 'If you enable this option, the order data will be sent to TrafficManager as a lead. Use this option to handle the orders through TrafficManager or with an integrated CRM. ', 'trafficmanager-plugin' ),
				'type'        => 'checkbox',
				'desc_tip'    => true,
			),

			'info' => array(
				//'title'             => __( 'TrafficManager network info', 'trafficmanager-plugin' ),
				'type' => 'network_info',
			),
		);
	}

	public function validate_user_id_field( $key, $value ) {
		if ( null !== $value && '' !== $value && ( ! is_string( $value ) || ! preg_match( '/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $value ) ) ) {
			throw new Exception( esc_html__( 'Invalid user ID.', 'trafficmanager-plugin' ) );
		}

		return $value;
	}

	public function validate_api_key_field( $key, $value ) {
		if ( null !== $value && '' !== $value && ( ! is_string( $value ) || ! preg_match( '/\A[A-Z]{2,3}(?:[a-f0-9]{40}|tk_[a-f0-9]{48})\z/', $value ) ) ) {
			throw new Exception( esc_html__( 'Invalid API token or legacy API key.', 'trafficmanager-plugin' ) );
		}

		return $value;
	}

	/**
	 * Shows the TrafficManager network info in the settings page, if available
	 * @return string
	 */
	public function generate_network_info_html() {
		ob_start();

		if ( ! isset( $this->settings['networkName'] ) || ! $this->settings['networkName'] ) {
			echo '<div class="notice notice-warning"><p>' . __( 'The TrafficManager plugin is not active. Enter your user ID and a read-and-write API token or legacy API key to enable the plugin.', 'trafficmanager-plugin' ) . '</p></div>';
		} else {
			echo '<div class="notice notice-success"><p>' . sprintf( esc_html__( 'The TrafficManager plugin is active. Completed sales are sent to the %s tracking platform.', 'trafficmanager-plugin' ), esc_html( $this->settings['networkName'] ) ) . '</p></div>';
			?>
            <tr valign="top">
                <th scope="row" class="titledesc"><?= __( 'Network name', 'trafficmanager-plugin' ) ?></th>
                <td class="forminp"><strong><?= esc_html( $this->settings['networkName'] ) ?></strong></td>
            </tr>
            <tr valign="top">
                <th scope="row" class="titledesc"
                    style="padding-top:0"><?= __( 'Username', 'trafficmanager-plugin' ) ?></th>
                <td class="forminp" style="padding-top:0"><strong><?= esc_html( $this->settings['username'] ) ?></strong></td>
                </td>
            </tr>
			<?php
		}

		return ob_get_clean();
	}

	public function admin_options() {
		ob_start();
		parent::admin_options();
		$left = ob_get_clean();

		echo '<div class="tm-layout" style="display:flex; gap:24px; align-items:flex-start;">';
		// Left: default settings (includes Save)
		echo '<div class="tm-left" style="flex:1 1 60%">' . $left . '</div>';
		// Right: Promo Codes panel
		echo '<div class="tm-right" style="flex:1 1 40%">';
		echo '<h2>' . esc_html__( 'Promo Codes', 'trafficmanager-plugin' ) . '</h2>';
		$last = get_option( 'trafficmanager_wc_last_import_result', array() );
		if ( isset( $_GET['tm_import_done'] ) ) {
			$processed = isset( $last['processed'] ) ? intval( $last['processed'] ) : 0;
			$created = isset( $last['created'] ) ? intval( $last['created'] ) : 0;
			$updated = isset( $last['updated'] ) ? intval( $last['updated'] ) : 0;
			$skipped = isset( $last['skipped'] ) ? intval( $last['skipped'] ) : 0;
			echo '<p><strong>' . esc_html__( 'Manual import finished.', 'trafficmanager-plugin' ) . '</strong> ' . esc_html__( 'Processed', 'trafficmanager-plugin' ) . ': ' . $processed . ', ' . esc_html__( 'Created', 'trafficmanager-plugin' ) . ': ' . $created . ', ' . esc_html__( 'Updated', 'trafficmanager-plugin' ) . ': ' . $updated . ', ' . esc_html__( 'Skipped', 'trafficmanager-plugin' ) . ': ' . $skipped . '.</p>';
		}
		$action_url = admin_url( 'admin-post.php' );
		$nonce = wp_create_nonce( 'tm_run_import' );
		echo '<p><a class="button button-primary" href="' . esc_url( $action_url . '?action=tm_run_import&_wpnonce=' . $nonce ) . '">' . esc_html__( 'Run manual import', 'trafficmanager-plugin' ) . '</a></p>';

		$last = get_option( 'trafficmanager_wc_last_import_result', array() );
		echo '<h3>' . esc_html__( 'Last Import', 'trafficmanager-plugin' ) . '</h3>';
		if ( $last ) {
			$when_site = isset( $last['timestamp'] ) ? wp_date( 'Y-m-d H:i:s', $last['timestamp'] ) : '-';
			echo '<table class="form-table"><tbody>';
			echo '<tr><th>' . esc_html__( 'When', 'trafficmanager-plugin' ) . '</th><td>' . esc_html( $when_site ) . '</td></tr>';
			echo '<tr><th>' . esc_html__( 'Processed', 'trafficmanager-plugin' ) . '</th><td>' . intval( $last['processed'] ) . '</td></tr>';
			echo '<tr><th>' . esc_html__( 'Created', 'trafficmanager-plugin' ) . '</th><td>' . intval( $last['created'] ) . '</td></tr>';
			echo '<tr><th>' . esc_html__( 'Updated', 'trafficmanager-plugin' ) . '</th><td>' . intval( $last['updated'] ) . '</td></tr>';
			echo '<tr><th>' . esc_html__( 'Skipped', 'trafficmanager-plugin' ) . '</th><td>' . intval( $last['skipped'] ) . '</td></tr>';
			echo '</tbody></table>';
			if ( ! empty( $last['imported_codes'] ) ) {
				echo '<p><strong>' . esc_html__( 'Imported codes', 'trafficmanager-plugin' ) . ':</strong></p><ul>';
				foreach ( $last['imported_codes'] as $c ) {
					echo '<li>' . esc_html( $c ) . '</li>';
				}
				echo '</ul>';
			}
			if ( ! empty( $last['skipped_codes'] ) ) {
				echo '<p><strong>' . esc_html__( 'Skipped codes (already existed, not imported)', 'trafficmanager-plugin' ) . ':</strong></p><ul>';
				foreach ( $last['skipped_codes'] as $c ) {
					echo '<li>' . esc_html( $c ) . '</li>';
				}
				echo '</ul>';
			}
		} else {
			echo '<p>' . esc_html__( 'No imports yet.', 'trafficmanager-plugin' ) . '</p>';
		}

		$next = function_exists( 'wp_next_scheduled' ) ? wp_next_scheduled( 'trafficmanager_wc_fetch_promo_codes' ) : false;
		$next_human_site = $next ? wp_date( 'Y-m-d H:i:s', $next ) : '-';
		$next_human_utc = $next ? gmdate( 'Y-m-d H:i:s', $next ) : '-';
		echo '<h3>' . esc_html__( 'Import Cron Status', 'trafficmanager-plugin' ) . '</h3>';
		echo '<table class="form-table"><tbody>';
		echo '<tr><th>' . esc_html__( 'Next run (site TZ)', 'trafficmanager-plugin' ) . '</th><td>' . esc_html( $next_human_site ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Next run (UTC)', 'trafficmanager-plugin' ) . '</th><td>' . esc_html( $next_human_utc ) . '</td></tr>';
		echo '</tbody></table>';

		echo '</div>'; // right
		echo '</div>'; // layout
	}


    /**
     * Sends the S2S postback
     *
     * @param $orderId
     */
    public function action_woocommerce_order_status_changed($orderId) {
        $order = new WC_Order( $orderId );

	    if ( isset( $this->settings['leads_mode'] ) && $this->settings['leads_mode'] == 'yes' ) {
		    $this->sendLead( $order );
            return;
	    }

        $this->sendPostback($orderId, $order->get_status());
    }

    public function action_woocommerce_update_order ($orderId) {

	    if ( isset( $this->settings['leads_mode'] ) && $this->settings['leads_mode'] == 'yes' ) {
		    $order = new WC_Order( $orderId );
		    $this->sendLead( $order );
		    return;
	    }

        if (isset($this->settings['pay_upsells']) && $this->settings['pay_upsells'] == 'yes') {
            $this->postback($orderId, 'new_order');
        }
    }

	private function sendLead( $order ) {
        /** @var WC_Order $order */

		// Parse the postback url to get the postback domain and key
		$postbackUrl = empty( $this->settings['postbackUrl'] ) ? false : parse_url( $this->settings['postbackUrl'] );
		if ( ! isset( $postbackUrl['host'], $postbackUrl['query'] ) ) {
			return;
		}
		parse_str( $postbackUrl['query'], $args );
		if ( empty( $args['key'] ) || ! is_string( $args['key'] ) ) {
			return;
		}

		$items = [];
		foreach ( $order->get_items() as $item ) {
			$items[] = (array) $item;
		}

		$orderAmount = $order->get_subtotal();
		$totalDiscount = $order->get_total_discount();
		if ( $totalDiscount ) {
			$orderAmount = $orderAmount - $totalDiscount;
		}

		$status = $order->get_status();

		if ( isset( $this->settings['send_canceled_conv'] ) && 'wc-' . $status == $this->settings['send_canceled_conv'] ) {
			$action = 'cancel';
		} elseif ( isset( $this->settings['order_status'] ) && 'wc-' . $status == $this->settings['order_status'] ) {
			$action = 'confirm';
		} else {
			$action = '';
		}

		// Detect UA and IP similar to postback
		$ua = '';
		if ( isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
			$ua = sanitize_text_field( substr( (string) $_SERVER['HTTP_USER_AGENT'], 0, 512 ) );
		}
		$ip = $this->detectClientIp();

        $order_data = $order->get_data();

        // Add promo code used on the order, if any
        $promoCode = $this->getCouponFromOrder( $order );
        if ( $promoCode ) {
        	$order_data['promo_code'] = $promoCode;
        }

		wp_remote_post( 'https://' . $postbackUrl['host'] . '/lead/woocommerce/?key=' . $args['key'], array(
			'body' => array(
				'data'   => json_encode( $order_data ),
				'items'  => json_encode( $items ),
				'amount' => $orderAmount,
				'action' => $action,
				'ua'     => $ua,
				'ip'     => $ip,
			)
		) );
	}

	private function sendPostback( $orderId, $status ) {
	    if ( isset( $this->settings['send_canceled_conv'] ) && 'wc-' . $status == $this->settings['send_canceled_conv'] ) {
		    $this->postback( $orderId, $status );
	    } elseif ( isset( $this->settings['order_status'] ) && 'wc-' . $status == $this->settings['order_status'] ) {
		    $this->postback( $orderId, $status );
	    }
    }

    private function postback( $orderId, $status, $clickId = null ) {
        if ( empty( $this->settings['postbackUrl'] ) ) {
            return;
        }

        try {
            $order = new WC_Order( $orderId );

	        if ( is_null( $clickId ) && $order->get_meta( 'tm_clickid' ) ) {
		        $clickId = $order->get_meta( 'tm_clickid' );
	        }

			// Determine promo code if any (single code)
			$promoCode = $this->getCouponFromOrder( $order );

			if ( ! $clickId && ! $promoCode ) {
				// No clickid and no promo code: don't send postback
				error_log( "No clickId or promo code" );
				return;
			}

            $isPendingEnabled = isset($this->settings['send_pending_conv']) && $this->settings['send_pending_conv'] == 'yes';

	        $orderAmount = $order->get_subtotal();
	        $totalDiscount = $order->get_total_discount();
	        if ( $totalDiscount ) {
		        $orderAmount = $orderAmount - $totalDiscount;
	        }

			// Build the url
			$url = $this->settings['postbackUrl'];
			$url = str_replace( '{clickid}', (string) $clickId, $url );
			$url = str_replace( '{transaction_id}', (string) $orderId, $url );
			$url = str_replace( '{amount}', (string) $orderAmount, $url );

			// Append promo code used on the order, if any (single code)
			if ( $promoCode ) {
				$url .= '&promo_code=' . rawurlencode( $promoCode );
			}

			// Append user agent and client IP if available
			$ua = '';
			if ( isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
				$ua = sanitize_text_field( substr( (string) $_SERVER['HTTP_USER_AGENT'], 0, 512 ) );
			}
			$ip = $this->detectClientIp();
			if ( $ua ) {
				$url .= '&ua=' . rawurlencode( $ua );
			}
			if ( $ip ) {
				$url .= '&ip=' . rawurlencode( $ip );
			}

	        if ( $status == 'new_order' && $isPendingEnabled ) {
		        // The postback must be sent, without 'approve' parameter
	        } elseif ( isset( $this->settings['order_status'] ) && 'wc-' . $status == $this->settings['order_status'] ) {
                if ($isPendingEnabled) {
	                $url .= '&approve=1';
                }
            } elseif (isset($this->settings['send_canceled_conv']) && 'wc-' . $status == $this->settings['send_canceled_conv']) {
                if ($isPendingEnabled) {
	                $url .= '&approve=0';
                } else {
                    return;
                }
            } else {
                // No postback to be sent
                return;
            }

            $url .= '&pb_source=wc-plugin';

            // Send the postback
            $response = wp_remote_get( $url );
            $code = (int) wp_remote_retrieve_response_code( $response );
            $body = trim( wp_remote_retrieve_body( $response ) );
            if ( $code !== 200 || ! preg_match( '/^OK(?:$|\.| - )/', $body ) ) {
                error_log( 'TrafficManager postback failed for order ' . (int) $orderId . ' (HTTP ' . $code . ')' );
            }
        } catch ( Exception $ex ) {
            error_log( 'TrafficManager postback failed for order ' . (int) $orderId );
        }
    }

	private function detectClientIp() {
		$candidates = array();
		if ( isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$candidates[] = trim( (string) $_SERVER['HTTP_CF_CONNECTING_IP'] );
		}
		if ( isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$xff = explode( ',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'] );
			if ( ! empty( $xff ) ) {
				$candidates[] = trim( (string) $xff[0] );
			}
		}
		if ( isset( $_SERVER['HTTP_CLIENT_IP'] ) ) {
			$candidates[] = trim( (string) $_SERVER['HTTP_CLIENT_IP'] );
		}
		if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
			$candidates[] = trim( (string) $_SERVER['REMOTE_ADDR'] );
		}
		foreach ( $candidates as $candidate ) {
			if ( $candidate && filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				return $candidate;
			}
		}
		return '';
	}

    public function handle_missing_clickid( $order_id ) {
        if ( ! $order_id ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( $order && ! $order->get_meta( 'tm_clickid' ) && isset( $_COOKIE['tm_clickid'] ) &&
             preg_match( '/^[A-Z][A-Z][A-Z]?[0-9a-f]{32}$/', $_COOKIE['tm_clickid'] ) ) {
            $order->update_meta_data( 'tm_clickid', sanitize_text_field( $_COOKIE['tm_clickid'] ) );
            $order->save();
        }
    }

    public function display_clickid_in_admin( $order ) {
        $lead_id = $order->get_meta( 'tm_lead_id' );
		if ( $lead_id ) {
            echo '<p class="form-field"><strong>TM lead ID:</strong> ' . esc_html( $lead_id ) . '</p>';
        }

        $clickId = $order->get_meta( 'tm_clickid' );
        if ( $clickId ) {
            echo '<p class="form-field"><strong>TM clickid:</strong> ' . esc_html( $clickId ) . '</p>';
        }

        $promoCode = $this->getCouponFromOrder( $order );
        if ( $promoCode ) {
            echo '<p class="form-field"><strong>Promo code:</strong> ' . esc_html( $promoCode ) . '</p>';
        }

        if ( ! $clickId && ! $promoCode ) {
            echo '<p class="form-field"><strong>No TM clickid or promo code associated with this order.</strong></p>';
        }
    }

    private function getCouponFromOrder( $order ) {
        $coupons = method_exists( $order, 'get_coupon_codes' ) ? $order->get_coupon_codes() : ( method_exists( $order, 'get_used_coupons' ) ? $order->get_used_coupons() : array() );
        if ( ! empty( $coupons ) ) {
            $first_code = is_array( $coupons ) ? reset( $coupons ) : $coupons;
            if ( $first_code ) {
                return (string) $first_code;
            }
        }
        return null;
    }
}

add_action( 'admin_post_tm_run_import', function() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Unauthorized' );
    }
    check_admin_referer( 'tm_run_import' );
    if ( function_exists( 'trafficmanager_fetch_promo_codes_and_import' ) ) {
        trafficmanager_fetch_promo_codes_and_import();
    }
    $url = add_query_arg( 'tm_import_done', '1', admin_url( 'admin.php?page=wc-settings&tab=integration&section=trafficmanager-plugin' ) );
    wp_safe_redirect( $url );
    exit;
} );
