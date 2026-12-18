<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Coupon;

use SaeedGholami\WCSmartCashback\Identity\Phone_Normalizer;
use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Logger;
use SaeedGholami\WCSmartCashback\Message_Registry;
use SaeedGholami\WCSmartCashback\Cashback\Release_Policy;

/**
 * Enforces ownership of guest cashback coupons.
 */
final class Coupon_Validator {
	private static string $request_phone = '';

	public static function with_request_phone( string $phone, callable $callback ): mixed {
		$previous = self::$request_phone;
		self::$request_phone = Phone_Normalizer::normalize( $phone );
		try {
			return $callback();
		} finally {
			self::$request_phone = $previous;
		}
	}

	public function register(): void {
		add_filter( 'woocommerce_coupon_error', array( $this, 'expiry_message' ), 20, 3 );
		add_filter( 'woocommerce_coupon_is_valid', array( $this, 'validate' ), 20, 3 );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'sync_classic_phone' ), 5 );
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic_checkout' ), 20, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_store_checkout' ), 20, 2 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'mark_used' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'mark_used' ) );
	}

	public function expiry_message( $message, $code, $coupon ) {
		if ( ! $coupon instanceof \WC_Coupon || (int) $code !== \WC_Coupon::E_WC_COUPON_EXPIRED
			|| 'yes' !== $coupon->get_meta( '_wcscw_guest_cashback' ) || $coupon->get_usage_count() > 0
			|| 'publish' !== $coupon->get_status() || (float) $coupon->get_amount() <= 0 ) {
			return $message;
		}
		return Message_Registry::render( 'coupon_missed_credit', array( 'cashback_amount' => wp_strip_all_tags( wc_price( $coupon->get_amount() ) ) ) );
	}

	public function validate( bool $valid, \WC_Coupon $coupon, \WC_Discounts $discounts ): bool {
		if ( ! $valid || 'yes' !== $coupon->get_meta( '_wcscw_guest_cashback' ) ) {
			return $valid;
		}
		if ( $this->expired( $coupon ) || ! $this->source_is_active( $coupon ) ) {
			return false;
		}
		$phone = self::$request_phone ?: $this->current_phone();
		$state = Phone_Eligibility::evaluate( $phone, (string) $coupon->get_meta( '_wcscw_phone_hash' ) );
		$this->debug( $coupon, $state, 'coupon_filter' );
		if ( Phone_Eligibility::NOT_AVAILABLE === $state ) {
			$this->guide_notice();
			return true;
		}
		if ( Phone_Eligibility::MISMATCHED === $state ) {
			if ( is_checkout() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
				return true; // Keep the coupon recoverable; final checkout validation still blocks an invalid phone.
			}
			throw new \Exception( Message_Registry::get( 'coupon_validation_mismatch' ) );
		}
		return true;
	}

	public function sync_classic_phone( string $posted_data ): void {
		parse_str( $posted_data, $posted );
		$phone = isset( $posted['billing_phone'] ) ? wc_clean( $posted['billing_phone'] ) : '';
		self::$request_phone = Phone_Normalizer::normalize( $phone );
		$this->clear_phone_notices();
	}

	public function validate_classic_checkout( array $data, \WP_Error $errors ): void {
		$this->validate_applied_coupons( (string) ( $data['billing_phone'] ?? '' ), $errors );
	}

	public function validate_store_checkout( \WC_Order $order, \WP_REST_Request $request ): void {
		$errors = new \WP_Error();
		$this->validate_applied_coupons( $order->get_billing_phone(), $errors, $order->get_coupon_codes() );
		if ( $errors->has_errors() ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
				'wcscw_coupon_phone_invalid',
				(string) $errors->get_error_message(),
				400
			);
		}
	}

	private function validate_applied_coupons( string $phone, \WP_Error $errors, ?array $codes = null ): void {
		$codes ??= WC()->cart ? WC()->cart->get_applied_coupons() : array();
		foreach ( $codes as $code ) {
			$coupon = new \WC_Coupon( $code );
			if ( 'yes' !== $coupon->get_meta( '_wcscw_guest_cashback' ) ) {
				continue;
			}
			if ( $this->expired( $coupon ) ) {
				$errors->add( 'wcscw_coupon_expired', $coupon->get_coupon_error( \WC_Coupon::E_WC_COUPON_EXPIRED ) );
				continue;
			}
			if ( ! $this->source_is_active( $coupon ) ) {
				$errors->add( 'wcscw_coupon_not_active', Message_Registry::get( 'coupon_validation_deferred' ) );
				continue;
			}
			$state = Phone_Eligibility::evaluate( $phone, (string) $coupon->get_meta( '_wcscw_phone_hash' ) );
			$this->debug( $coupon, $state, 'checkout_final' );
			if ( Phone_Eligibility::NOT_AVAILABLE === $state ) {
				$errors->add( 'wcscw_phone_required', Message_Registry::get( 'coupon_validation_required' ) );
			} elseif ( Phone_Eligibility::MISMATCHED === $state ) {
				$errors->add( 'wcscw_phone_mismatch', Message_Registry::get( 'coupon_validation_mismatch' ) );
			}
		}
	}

	private function expired( \WC_Coupon $coupon ): bool {
		$expiry = $coupon->get_date_expires();
		return $expiry && $expiry->getTimestamp() < time();
	}

	private function source_is_active( \WC_Coupon $coupon ): bool {
		$cashback_id = max( 0, (int) $coupon->get_meta( '_wcscw_cashback_id' ) );
		$order_id = max( 0, (int) $coupon->get_meta( '_wcscw_source_order_id' ) );
		if ( ! $cashback_id && ! $order_id ) {
			return true; // Legacy coupons without lifecycle metadata retain their prior validation path.
		}
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT status,coupon_status,order_id,required_status FROM ' . Database::table( 'order_cashbacks' ) . ' WHERE id=%d', $cashback_id ),
			ARRAY_A
		);
		$order = wc_get_order( $order_id ?: max( 0, (int) ( $row['order_id'] ?? 0 ) ) );
		if ( ! $row || ! $order || ! Release_Policy::can_release( $order->get_status(), (string) ( $row['required_status'] ?? 'processing' ) ) ) {
			return false;
		}
		if ( 'coupon_created' !== $row['status'] || 'active' !== ( $row['coupon_status'] ?? '' ) ) {
			return false;
		}
		return true;
	}

	private function current_phone(): string {
		if ( isset( $_POST['post_data'] ) ) {
			parse_str( (string) wp_unslash( $_POST['post_data'] ), $posted );
			if ( ! empty( $posted['billing_phone'] ) ) {
				return wc_clean( $posted['billing_phone'] );
			}
		}
		if ( isset( $_POST['billing_phone'] ) ) {
			return wc_clean( wp_unslash( $_POST['billing_phone'] ) );
		}
		return WC()->customer ? (string) WC()->customer->get_billing_phone() : '';
	}

	private function guide_notice(): void {
		$message = Message_Registry::get( is_checkout() ? 'coupon_validation_required' : 'coupon_validation_deferred' );
		if ( ! wc_has_notice( $message, 'notice' ) ) {
			wc_add_notice( $message, 'notice' );
		}
	}

	private function clear_phone_notices(): void {
		if ( ! function_exists( 'wc_get_notices' ) || ! function_exists( 'wc_set_notices' ) ) {
			return;
		}
		$needles = array_filter( array( Message_Registry::get( 'coupon_validation_required' ), Message_Registry::get( 'coupon_validation_mismatch' ), Message_Registry::get( 'coupon_validation_deferred' ) ) );
		$notices = wc_get_notices();
		foreach ( $notices as $type => $items ) {
			$notices[ $type ] = array_values(
				array_filter(
					$items,
					static function ( array $notice ) use ( $needles ): bool {
						$text = wp_strip_all_tags( (string) ( $notice['notice'] ?? '' ) );
						foreach ( $needles as $needle ) {
							if ( str_contains( $text, $needle ) ) {
								return false;
							}
						}
						return true;
					}
				)
			);
		}
		wc_set_notices( $notices );
	}

	private function debug( \WC_Coupon $coupon, string $state, string $phase ): void {
		if ( ! class_exists( Logger::class ) ) {
			return;
		}
		Logger::log(
			'debug',
			'Guest coupon phone validation.',
			array(
				'coupon_id' => $coupon->get_id(),
				'source_order_id' => absint( $coupon->get_meta( '_wcscw_source_order_id' ) ),
				'phone_state' => $state,
				'phone_hash' => $state === Phone_Eligibility::NOT_AVAILABLE ? '' : substr( Phone_Normalizer::hash( self::$request_phone ?: $this->current_phone() ), 0, 12 ),
				'checkout_type' => defined( 'REST_REQUEST' ) && REST_REQUEST ? 'blocks' : 'classic',
				'validation_phase' => $phase,
			)
		);
	}

	public function mark_used( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		global $wpdb;
		foreach ( $order->get_coupon_codes() as $code ) {
			$coupon = new \WC_Coupon( $code );
			$cashback_id = absint( $coupon->get_meta( '_wcscw_cashback_id' ) );
			if ( ! $cashback_id || 'yes' !== $coupon->get_meta( '_wcscw_guest_cashback' ) ) {
				continue;
			}
			$wpdb->update(
				Database::table( 'order_cashbacks' ),
				array( 'coupon_status' => 'used', 'coupon_used_at' => current_time( 'mysql', true ), 'coupon_used_order_id' => $order_id, 'updated_at' => current_time( 'mysql', true ) ),
				array( 'id' => $cashback_id, 'coupon_status' => 'active' )
			);
		}
	}
}
