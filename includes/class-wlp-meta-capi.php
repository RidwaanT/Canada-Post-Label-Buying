<?php
/**
 * Purpose: Sends consented wholesale CRM outcomes through the existing Meta for WooCommerce connection.
 *
 * @package WooLogisticsPlugin
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meta Conversions API bridge for wholesale lead-quality outcomes.
 */
final class WLP_Meta_CAPI {
	private const EVENT_VERSION = 'v1';
	private const META_PREFIX = '_wlp_meta_capi_';
	private static string $active_event_id = '';
    private static array $wire_summary = array();
    private static array $http_response = array();
    private static array $response_redactions = array();

	/** Queue only successfully saved quotes that entered through Peptigo. */
	public static function queue_submission( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order
			|| $order->get_meta( '_pg_quote_entry_site' ) !== 'peptigo.ca'
			|| $order->get_meta( '_pg_meta_measurement_allowed' ) !== 'yes'
			|| $order->get_meta( '_pg_wholesale_test' ) === 'yes'
			|| ! $order->get_meta( '_pg_wholesale_submission_fingerprint' ) ) {
			return;
		}
		as_enqueue_async_action( 'wlp_peptigo_quote_capi', array( $order_id, 0 ), 'woo-logistics-plugin', true );
	}

	public static function send_submission( int $order_id, int $attempt = 0 ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$result = self::send_outcome( $order, 'submitted' );
		if ( $result['status'] === 'failed' && $attempt < 4 ) {
			as_schedule_single_action( time() + 60 * ( 2 ** $attempt ), 'wlp_peptigo_quote_capi',
				array( $order_id, $attempt + 1 ), 'woo-logistics-plugin', true );
		}
	}

	/**
	 * Sends one deduplicated CRM outcome for a wholesale order.
	 *
	 * @return array{status:string,message:string,event_id:string}
	 */
	public static function send_outcome( WC_Order $order, string $outcome ): array {
		$outcome = sanitize_key( $outcome );
		// Never send wholesale purchases to the unrelated retail plugin connection.
		if ( 'purchase' === $outcome ) {
			return class_exists( 'WLP_Wholesale_Purchase' )
				? WLP_Wholesale_Purchase::queue( $order )
				: self::result( 'skipped', 'Wholesale Purchase connection is unavailable.' );
		}
		$configs = array(
			'submitted' => array(
				'event_name' => 'WholesaleQuoteSubmitted',
				'label'      => __( 'Peptigo wholesale quote submitted', 'woo-logistics-plugin' ),
			),
			'qualified' => array(
				'event_name' => 'QualifiedLead',
				'label'      => __( 'qualified lead', 'woo-logistics-plugin' ),
			),
			'purchase' => array(
				'event_name' => 'Purchase',
				'label'      => __( 'verified purchase', 'woo-logistics-plugin' ),
			),
		);

		if ( ! isset( $configs[ $outcome ] ) ) {
			return self::result( 'skipped', __( 'Unknown Meta outcome.', 'woo-logistics-plugin' ) );
		}

		if ( 'yes' !== $order->get_meta( '_pg_meta_measurement_allowed', true ) ) {
			return self::result( 'skipped', __( 'Meta measurement was not permitted for this quote.', 'woo-logistics-plugin' ) );
		}
		if ( $outcome === 'submitted'
			&& ( $order->get_meta( '_pg_quote_entry_site' ) !== 'peptigo.ca'
				|| $order->get_meta( '_pg_wholesale_test' ) === 'yes'
				|| ! $order->get_meta( '_pg_wholesale_submission_fingerprint' ) ) ) {
			return self::result( 'skipped', 'This is not an eligible Peptigo quote submission.' );
		}

		$sent_meta = self::META_PREFIX . $outcome . '_sent_at';
		$event_id  = self::event_id( $order, $outcome );
		if ( '' !== trim( (string) $order->get_meta( $sent_meta, true ) ) ) {
			return self::result( 'already_sent', __( 'This Meta outcome was already sent.', 'woo-logistics-plugin' ), $event_id );
		}

		if (
			! function_exists( 'facebook_for_woocommerce' )
			|| ! class_exists( '\\WooCommerce\\Facebook\\Events\\Event' )
		) {
			return self::record_failure( $order, $outcome, __( 'Meta for WooCommerce is unavailable.', 'woo-logistics-plugin' ), $event_id );
		}

		$user_data = array(
			'em'                  => sanitize_email( (string) $order->get_billing_email() ),
			'ph'                  => preg_replace( '/[^0-9]/', '', (string) $order->get_billing_phone() ),
			'fn'                  => sanitize_text_field( (string) $order->get_billing_first_name() ),
			'ln'                  => sanitize_text_field( (string) $order->get_billing_last_name() ),
			'country'             => strtolower( (string) $order->get_billing_country() ),
			'external_id'         => 'pg-wholesale-' . $order->get_id(),
			'click_id'            => self::tracking_value( $order, '_pg_meta_fbc' ),
			'browser_id'          => self::tracking_value( $order, '_pg_meta_fbp' ),
			'client_ip_address'   => '',
			'client_user_agent'   => '',
		);
		foreach ( array( 'em', 'ph', 'fn', 'ln', 'country', 'click_id', 'browser_id' ) as $optional_key ) {
			if ( null === $user_data[ $optional_key ] || '' === $user_data[ $optional_key ] ) {
				unset( $user_data[ $optional_key ] );
			}
		}

		$custom_data = array(
			'event_source'      => 'crm',
			'lead_event_source' => 'PeptideGo CRM',
		);
		if ( $outcome === 'submitted' ) {
			$custom_data = array( 'entry_site' => 'peptigo.ca' );
		}
		if ( 'purchase' === $outcome ) {
			$value = (float) $order->get_total();
			if ( $value <= 0 ) {
				$value = (float) $order->get_meta( '_pg_wholesale_estimated_total', true );
			}
			$custom_data = array_merge(
				$custom_data,
				array(
				'currency' => strtoupper( (string) ( $order->get_currency() ?: 'CAD' ) ),
				'value'    => round( max( 0, $value ), 2 ),
				)
			);
		}

		try {
			$event_class = '\\WooCommerce\\Facebook\\Events\\Event';
			$event = new $event_class(
				array(
					'event_name'       => $configs[ $outcome ]['event_name'],
					'event_time'       => $outcome === 'submitted' ? $order->get_date_created()->getTimestamp() : time(),
					'event_id'         => $event_id,
					'action_source'    => $outcome === 'submitted' ? 'website' : 'system_generated',
					'event_source_url' => 'https://peptigo.ca/wholesale/quote-submitted/',
					'user_data'        => $user_data,
					'custom_data'      => $custom_data,
				)
			);

			$meta = facebook_for_woocommerce();
			$pixel_id = $outcome === 'submitted' ? '1104563785949675'
				: trim( (string) $meta->get_integration()->get_facebook_pixel_id() );
			if ( '' === $pixel_id ) {
				throw new RuntimeException( __( 'The connected Meta pixel is missing.', 'woo-logistics-plugin' ) );
			}

			self::$wire_summary = array();
            self::$http_response = array();
            self::$response_redactions = array_values( array_filter( $user_data, static fn( $value ): bool => is_string( $value ) && strlen( $value ) >= 3 ) );
            self::$active_event_id = $event_id;
            add_filter( 'http_request_args', array( self::class, 'capture_wire_summary' ), PHP_INT_MAX, 2 );
            add_action( 'http_api_debug', array( self::class, 'capture_http_response' ), PHP_INT_MAX, 5 );
			add_filter( 'wc_facebook_api_pixel_event_request_data', array( self::class, 'scrub_admin_request_data' ), 999, 2 );
			try {
				$api = $meta->get_api();
                $peptigo_token = $outcome === 'submitted' ? self::peptigo_token() : '';
                if ( $peptigo_token !== '' ) {
                    // Independent client: never change the retail/QualifiedLead connection.
                    $api = new \WooCommerce\Facebook\API( $peptigo_token );
                }
                $response = $api->send_pixel_events( $pixel_id, array( $event ) );
			} finally {
				remove_filter( 'wc_facebook_api_pixel_event_request_data', array( self::class, 'scrub_admin_request_data' ), 999 );
				remove_filter( 'http_request_args', array( self::class, 'capture_wire_summary' ), PHP_INT_MAX );
                remove_action( 'http_api_debug', array( self::class, 'capture_http_response' ), PHP_INT_MAX );
                self::$active_event_id = '';
                self::$response_redactions = array();
                // Persist before the SDK error is handled, including transport failures.
                $order->update_meta_data( self::META_PREFIX . $outcome . '_response', array(
                    'event_id' => $event_id,
                    'dataset_id' => $pixel_id,
                    'checked_at_utc' => gmdate( 'c' ),
                    'http' => self::$http_response,
                ) );
                $order->save_meta_data();
			}
			if ( is_object( $response ) && method_exists( $response, 'has_api_error' ) && $response->has_api_error() ) {
				$error_code = method_exists( $response, 'get_api_error_code' ) ? (string) $response->get_api_error_code() : '';
                $detail = method_exists( $response, 'get_api_error_message' ) ? (string) $response->get_api_error_message() : '';
                $user_detail = method_exists( $response, 'get_user_error_message' ) ? (string) $response->get_user_error_message() : '';
                throw new RuntimeException( 'Meta rejected the event (code ' . $error_code . '). ' . $detail . ' ' . $user_detail );
			}


            // Keep only non-personal receipt fields; never persist the raw payload/token.
            $body = is_object( $response ) && method_exists( $response, 'to_string' )
                ? json_decode( $response->to_string(), true ) : null;
            $receipt = array(
                'events_received' => is_array( $body ) ? ( $body['events_received'] ?? null ) : null,
                'fbtrace_id' => is_array( $body ) ? sanitize_text_field( (string) ( $body['fbtrace_id'] ?? '' ) ) : '',
                'dataset_id' => $pixel_id,
                'test_event_code' => self::$wire_summary['test_event_code'] ?? '',
                'outbound' => self::$wire_summary,
                'checked_at_utc' => gmdate( 'c' ),
            );
            $order->update_meta_data( self::META_PREFIX . $outcome . '_receipt', $receipt );
            $order->save_meta_data();
            if ( ! is_numeric( $receipt['events_received'] ) || (int) $receipt['events_received'] !== 1 ) {
                throw new RuntimeException( 'Meta did not confirm events_received=1. Receipt saved for investigation.' );
            }

			$now = current_time( 'mysql' );
			$order->update_meta_data( $sent_meta, $now );
			$order->update_meta_data( self::META_PREFIX . $outcome . '_event_id', $event_id );
			$order->update_meta_data( self::META_PREFIX . $outcome . '_status', 'accepted' );
			$order->delete_meta_data( self::META_PREFIX . $outcome . '_error' );
			$order->save_meta_data();
			$order->add_order_note(
				sprintf(
					/* translators: %s: CRM outcome label. */
					__( 'Meta CRM outcome accepted: %s. Contact fields were normalized and SHA-256 hashed by Meta for WooCommerce before transmission.', 'woo-logistics-plugin' ),
					$configs[ $outcome ]['label']
				),
				false,
				true
			);

			return self::result( 'accepted', __( 'Meta accepted the CRM outcome.', 'woo-logistics-plugin' ), $event_id );
		} catch ( Throwable $error ) {
			return self::record_failure( $order, $outcome, $error->getMessage(), $event_id );
		}
	}

	/**
	 * Removes Logistics-admin request identifiers added by Meta's generic Event defaults.
	 *
	 * @param array<string, mixed> $payload Outbound Meta request payload.
	 * @param mixed                $request Meta request object.
	 * @return array<string, mixed>
	 */
	public static function scrub_admin_request_data( array $payload, $request ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		foreach ( $payload['data'] ?? array() as $index => $event ) {
			if ( ! is_array( $event ) || ( $event['event_id'] ?? '' ) !== self::$active_event_id ) {
				continue;
			}

			unset( $payload['data'][ $index ]['referrer_url'] );
			if ( isset( $payload['data'][ $index ]['user_data'] ) && is_array( $payload['data'][ $index ]['user_data'] ) ) {
				$payload['data'][ $index ]['user_data'] = array_filter(
					$payload['data'][ $index ]['user_data'],
					static fn( $value ): bool => null !== $value && '' !== $value
				);
			}
		}

		return $payload;
	}

    /** Audit only routing metadata from the final HTTP body, never user data or credentials. */
    public static function capture_wire_summary( array $args, string $url ): array {
        if ( self::$active_event_id === '' || parse_url( $url, PHP_URL_HOST ) !== 'graph.facebook.com' ) { return $args; }
        $body = $args['body'] ?? '';
        $payload = is_string( $body ) ? json_decode( $body, true ) : $body;
        if ( ! is_array( $payload ) ) { return $args; }
        $events = $payload['data'] ?? array();
        if ( is_string( $events ) ) { $events = json_decode( $events, true ); }
        foreach ( is_array( $events ) ? $events : array() as $event ) {
            if ( ! is_array( $event ) || ( $event['event_id'] ?? '' ) !== self::$active_event_id ) { continue; }
            self::$wire_summary = array(
                'path' => (string) parse_url( $url, PHP_URL_PATH ),
                'event_name' => (string) ( $event['event_name'] ?? '' ),
                'event_id' => (string) $event['event_id'],
                'event_time' => (int) ( $event['event_time'] ?? 0 ),
                'action_source' => (string) ( $event['action_source'] ?? '' ),
                'test_event_code' => (string) ( $payload['test_event_code'] ?? '' ),
            );
        }
        return $args;
    }

    /** Capture the matching HTTP result before the SDK can throw; never record the request. */
    public static function capture_http_response( $response, string $context, $transport, array $args, string $url ): void {
        if ( $context !== 'response' || self::$active_event_id === '' || parse_url( $url, PHP_URL_HOST ) !== 'graph.facebook.com' ) { return; }
        $payload = $args['body'] ?? '';
        $payload = is_string( $payload ) ? json_decode( $payload, true ) : $payload;
        $events = is_array( $payload ) ? ( $payload['data'] ?? array() ) : array();
        $events = is_string( $events ) ? json_decode( $events, true ) : $events;
        $matches = false;
        foreach ( is_array( $events ) ? $events : array() as $event ) {
            if ( is_array( $event ) && ( $event['event_id'] ?? '' ) === self::$active_event_id ) {
                $matches = true;
                self::remember_response_redactions( $event['user_data'] ?? array() );
            }
        }
        if ( ! $matches ) { return; }
        parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
        self::remember_response_redactions( $query['access_token'] ?? '' );
        self::remember_response_redactions( $payload['access_token'] ?? '' );
        foreach ( (array) ( $args['headers'] ?? array() ) as $key => $value ) {
            if ( strtolower( (string) $key ) === 'authorization' && is_string( $value ) ) {
                self::remember_response_redactions( preg_replace( '/^Bearer\s+/i', '', $value ) );
            }
        }
        if ( is_wp_error( $response ) ) {
            self::$http_response = array(
                'transport_error_codes' => $response->get_error_codes(),
                'transport_error_messages' => self::redact_response( $response->get_error_messages() ),
            );
            return;
        }
        $raw = wp_remote_retrieve_body( $response );
        $decoded = json_decode( $raw, true );
        $is_json = json_last_error() === JSON_ERROR_NONE;
        $headers = array();
        foreach ( array( 'date', 'content-type', 'x-fb-trace-id', 'x-fb-request-id', 'facebook-api-version' ) as $name ) {
            $value = wp_remote_retrieve_header( $response, $name );
            if ( $value !== '' ) { $headers[ $name ] = self::redact_response( $value ); }
        }
        self::$http_response = array(
            'status' => wp_remote_retrieve_response_code( $response ),
            'reason' => self::redact_response( wp_remote_retrieve_response_message( $response ) ),
            'headers' => $headers,
            'body_format' => $is_json ? 'json' : 'text',
            // Preserve all response fields/messages, without truncation; redact echoed private values.
            'body' => self::redact_response( $is_json ? $decoded : $raw ),
        );
    }

    private static function remember_response_redactions( $value ): void {
        if ( is_array( $value ) ) {
            foreach ( $value as $item ) { self::remember_response_redactions( $item ); }
        } elseif ( is_string( $value ) && strlen( $value ) >= 3 ) {
            self::$response_redactions[] = $value;
        }
    }

    private static function redact_response( $value ) {
        if ( is_array( $value ) ) {
            foreach ( $value as $key => $item ) {
                $value[ $key ] = preg_match( '/^(access_token|authorization|user_data|email|phone|em|ph|fn|ln|fbc|fbp|external_id|client_ip_address|client_user_agent)$/i', (string) $key )
                    ? '[redacted]' : self::redact_response( $item );
            }
            return $value;
        }
        if ( ! is_string( $value ) ) { return $value; }
        $value = str_replace( self::$response_redactions, '[redacted]', $value );
        return preg_replace( array( '~https?://[^\s"<>]+~i', '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '/[A-Za-z0-9_\-]{40,}/' ), '[redacted]', $value );
    }

    private static function peptigo_token(): string {
        $sealed = get_option( 'wlp_peptigo_capi_secret', '' );
        if ( ! is_string( $sealed ) || $sealed === '' || ! function_exists( 'sodium_crypto_secretbox_open' ) ) { return ''; }
        $raw = base64_decode( $sealed, true );
        if ( $raw === false || strlen( $raw ) <= 40 ) { return ''; }
        try {
            $token = sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), hash( 'sha256', wp_salt( 'auth' ) . '|peptigo-capi', true ) );
            return is_string( $token ) ? $token : '';
        } catch ( Throwable $e ) { return ''; }
    }

    public static function save_peptigo_token(): void {
        if ( ! current_user_can( 'manage_options' ) || ! is_ssl() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { wp_die( 'Secure administrator POST required.' ); }
        check_admin_referer( 'wlp_peptigo_capi_token' );
        $token = trim( (string) wp_unslash( $_POST['token'] ?? '' ) );
        if ( ! preg_match( '/^[A-Za-z0-9_.|\-]{20,4096}$/D', $token ) || ! function_exists( 'sodium_crypto_secretbox' ) ) { wp_die( 'Token was not saved.' ); }
        $nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
        $sealed = base64_encode( $nonce . sodium_crypto_secretbox( $token, $nonce, hash( 'sha256', wp_salt( 'auth' ) . '|peptigo-capi', true ) ) );
        update_option( 'wlp_peptigo_capi_secret', $sealed, false );
        wp_safe_redirect( admin_url( 'admin.php?page=wlp-peptigo-capi&quote_id=3818' ) );
        exit;
    }

    /** Private, nonce-protected resend for a saved, eligible quote only. */
    public static function diagnostic_page(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) { wp_die( 'Access denied.' ); }
        $id = absint( $_GET['quote_id'] ?? 3818 );
        $order = wc_get_order( $id );
        echo '<div class="wrap"><h1>Peptigo quote CAPI</h1><p>Pixel: 1104563785949675 · Event: WholesaleQuoteSubmitted · Mode: Production</p>';
        if ( current_user_can( 'manage_options' ) && is_ssl() ) {
            echo '<h2>Peptigo pixel access token</h2><p>' . ( self::peptigo_token() !== '' ? 'Dedicated token saved privately.' : 'Dedicated token missing. The existing WooCommerce connection was denied access to the Peptigo pixel.' ) . '</p>';
            echo '<p>In Meta Events Manager, select peptigo wholesale (1104563785949675), then Settings → Conversions API → Set up direct integration → Generate access token. Enter it here, never in chat.</p>';
            echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" autocomplete="off">';
            wp_nonce_field( 'wlp_peptigo_capi_token' );
            echo '<input type="hidden" name="action" value="wlp_peptigo_capi_token"><label>Peptigo CAPI access token <input type="password" name="token" autocomplete="new-password" required maxlength="4096"></label>';
            submit_button( 'Save Peptigo token privately' );
            echo '</form><p>Stored encrypted on this server and never displayed. Used only for Peptigo quote events.</p>';
        }
        if ( $order instanceof WC_Order ) {
            echo '<pre>' . esc_html( wp_json_encode( $order->get_meta( '_wlp_meta_capi_submitted_receipt' ), JSON_PRETTY_PRINT ) ) . '</pre>';
            echo '<h2>HTTP response (private values redacted)</h2><pre>' . esc_html( wp_json_encode( $order->get_meta( '_wlp_meta_capi_submitted_response' ), JSON_PRETTY_PRINT ) ) . '</pre>';
            echo '<h2>Quote #' . $id . '</h2><p>Status: ' . esc_html( (string) $order->get_meta( '_wlp_meta_capi_submitted_status' ) ) . '</p><p>' . esc_html( (string) $order->get_meta( '_wlp_meta_capi_submitted_error' ) ) . '</p>';
        }
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        wp_nonce_field( 'wlp_peptigo_quote_resend' );
        echo '<input type="hidden" name="action" value="wlp_peptigo_quote_resend"><label>Quote ID <input type="number" name="quote_id" min="1" value="' . $id . '" required></label>';
        submit_button( 'Send eligible quote to Meta' );
        echo '</form><p>This sends the existing quote event. It does not change quote status, send customer emails or record a purchase. A legacy send without a receipt can be checked once using the same event ID; confirmed receipts are not resent.</p></div>';
    }

    public static function diagnostic_resend(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { wp_die( 'Administrator POST required.' ); }
        check_admin_referer( 'wlp_peptigo_quote_resend' );
        $id = absint( $_POST['quote_id'] ?? 0 );
        $order = wc_get_order( $id );
        if ( $order instanceof WC_Order ) {
            if ( ! $order->get_meta( '_wlp_meta_capi_submitted_receipt' ) ) {
                $order->delete_meta_data( '_wlp_meta_capi_submitted_sent_at' );
                $order->save_meta_data();
            }
            self::send_outcome( $order, 'submitted' );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=wlp-peptigo-capi&quote_id=' . $id ) );
        exit;
    }

	private static function event_id( WC_Order $order, string $outcome ): string {
		if ( $outcome === 'submitted' ) {
			return sprintf( 'pg_wholesale_%d_lead_v1', $order->get_id() );
		}
		return sprintf( 'pg_wholesale_%d_%s_%s', $order->get_id(), $outcome, self::EVENT_VERSION );
	}

	private static function tracking_value( WC_Order $order, string $key ): string {
		$value = trim( (string) $order->get_meta( $key, true ) );
		return strlen( $value ) <= 512 ? $value : '';
	}

	/**
	 * @return array{status:string,message:string,event_id:string}
	 */
	private static function record_failure( WC_Order $order, string $outcome, string $message, string $event_id ): array {
		$safe_message = sanitize_text_field( $message );
        // Never store payloads, tokens, URLs or contact values in diagnostic notes.
        $safe_message = preg_replace( array( '~https?://[^\s]+~i', '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '/[A-Za-z0-9_\-]{40,}/' ), '[redacted]', $safe_message );
		$order->update_meta_data( self::META_PREFIX . $outcome . '_status', 'failed' );
		$order->update_meta_data( self::META_PREFIX . $outcome . '_error', substr( $safe_message, 0, 1500 ) );
		$order->update_meta_data( self::META_PREFIX . $outcome . '_last_attempt_at', current_time( 'mysql' ) );
		$order->save_meta_data();
		$order->add_order_note(
			sprintf(
				/* translators: %s: non-sensitive Meta API error. */
				__( 'Meta CRM outcome was not sent: %s The wholesale workflow was not blocked.', 'woo-logistics-plugin' ),
				$safe_message
			),
			false,
			true
		);

		return self::result( 'failed', $safe_message, $event_id );
	}

	/**
	 * @return array{status:string,message:string,event_id:string}
	 */
	private static function result( string $status, string $message, string $event_id = '' ): array {
		return array(
			'status'   => $status,
			'message'  => $message,
			'event_id' => $event_id,
		);
	}
}
