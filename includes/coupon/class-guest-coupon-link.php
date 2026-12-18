<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Coupon;

use SaeedGholami\WCSmartCashback\Identity\Phone_Normalizer;
use SaeedGholami\WCSmartCashback\Message_Registry;

/**
 * Short-lived signed link used by printable guest-coupon QR codes.
 */
final class Guest_Coupon_Link {
	public const SESSION_KEY = 'wcscw_pending_guest_coupon';
	private bool $blocks_registered = false;

	public function register(): void {
		add_action( 'template_redirect', array( $this, 'accept_link' ) );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'apply_pending' ) );
		add_action( 'woocommerce_blocks_loaded', array( $this, 'register_blocks_update' ) );
		$this->register_blocks_update();
	}

	public function register_blocks_update(): void {
		if ( $this->blocks_registered || ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		$this->blocks_registered = true;
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => 'wcscw-guest-coupon',
				'callback' => function ( array $data ): void {
					if ( ! WC()->session ) {
						throw new \Exception( Message_Registry::get( 'coupon_session_invalid' ) );
					}
					$coupon_id = absint( WC()->session->get( self::SESSION_KEY, 0 ) );
					$coupon    = $coupon_id ? new \WC_Coupon( $coupon_id ) : null;
					$phone     = Phone_Normalizer::normalize( (string) ( $data['phone'] ?? '' ) );
					if ( ! $coupon || ! $coupon->get_id() || ! $phone ) {
						throw new \Exception( Message_Registry::get( 'coupon_phone_required' ) );
					}
					Coupon_Validator::with_request_phone(
						$phone,
						fn() => $this->try_apply( $coupon, $phone )
					);
					if ( ! WC()->cart || ! WC()->cart->has_discount( $coupon->get_code() ) ) {
						throw new \Exception( Message_Registry::get( 'coupon_phone_mismatch' ) );
					}
				},
			)
		);
	}

	public function signed_url( \WC_Coupon $coupon ): string {
		$expires = time() + ( 7 * DAY_IN_SECONDS );
		if ( $coupon->get_date_expires() ) {
			$expires = min( $expires, $coupon->get_date_expires()->getTimestamp() );
		}
		$payload = $coupon->get_id() . '|' . $expires;
		$token   = hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
		return add_query_arg(
			array(
				'wcscw_coupon_apply' => 1,
				'coupon_id' => $coupon->get_id(),
				'expires' => $expires,
				'token' => $token,
			),
			wc_get_checkout_url()
		);
	}

	public function accept_link(): void {
		if ( ! isset( $_GET['wcscw_coupon_apply'] ) ) {
			return;
		}
		$coupon_id = absint( $_GET['coupon_id'] ?? 0 );
		$expires   = absint( $_GET['expires'] ?? 0 );
		$token     = sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );
		$expected  = hash_hmac( 'sha256', $coupon_id . '|' . $expires, wp_salt( 'auth' ) );
		$coupon    = $coupon_id ? new \WC_Coupon( $coupon_id ) : null;
		if ( ! $coupon || ! $coupon->get_id() || $expires < time() || ! hash_equals( $expected, $token ) || 'yes' !== $coupon->get_meta( '_wcscw_guest_cashback' ) || 'publish' !== $coupon->get_status() ) {
			wc_add_notice( Message_Registry::get( 'coupon_link_invalid' ), 'error' );
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, $coupon->get_id() );
		}
		$this->try_apply( $coupon, WC()->customer ? WC()->customer->get_billing_phone() : '' );
		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	public function apply_pending( string $posted_data ): void {
		if ( ! WC()->session ) {
			return;
		}
		$coupon_id = absint( WC()->session->get( self::SESSION_KEY, 0 ) );
		if ( ! $coupon_id ) {
			return;
		}
		parse_str( $posted_data, $posted );
		$phone = isset( $posted['billing_phone'] ) ? wc_clean( $posted['billing_phone'] ) : '';
		$this->try_apply( new \WC_Coupon( $coupon_id ), $phone );
	}

	private function try_apply( \WC_Coupon $coupon, string $phone ): void {
		if ( ! WC()->cart || ! $coupon->get_id() || $coupon->get_usage_count() >= max( 1, (int) $coupon->get_usage_limit() ) ) {
			return;
		}
		$expected = (string) $coupon->get_meta( '_wcscw_phone_hash' );
		$actual   = Phone_Normalizer::hash( $phone );
		if ( ! $actual || ! $expected || ! hash_equals( $expected, $actual ) ) {
			wc_add_notice( Message_Registry::get( 'coupon_checkout_phone_required' ), 'notice' );
			return;
		}
		if ( ! WC()->cart->has_discount( $coupon->get_code() ) && WC()->cart->apply_coupon( $coupon->get_code() ) ) {
			WC()->session->set( self::SESSION_KEY, 0 );
			wc_add_notice( Message_Registry::get( 'coupon_applied' ), 'success' );
		}
	}
}
