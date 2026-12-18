<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Coupon;

use WC_Coupon;
use WC_Order;
use RuntimeException;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Identity\Phone_Normalizer;

final class Guest_Coupon {
	public function create( WC_Order $order, string $amount, int $cashback_id = 0, ?int $expiry_days = null ): WC_Coupon {
		$coupon = $this->create_pending( $order, $amount, $cashback_id, $expiry_days );
		return $this->activate( $order, $expiry_days );
	}

	public function create_pending( WC_Order $order, string $amount, int $cashback_id = 0, ?int $expiry_days = null ): WC_Coupon {
		if ( 'yes' !== Settings::get( 'guest_coupon_enabled' ) ) {
			throw new RuntimeException( 'Guest cashback coupon is disabled.' );
		}
		$email = sanitize_email( $order->get_billing_email() );
		$phone = Phone_Normalizer::normalize( $order->get_billing_phone() );
		if ( ! $phone ) {
			throw new RuntimeException( 'Guest cashback requires a valid Iranian billing phone.' );
		}
		$existing_id = absint( $order->get_meta( '_wcscw_guest_coupon_id' ) );
		if ( $existing_id ) {
			$existing = new WC_Coupon( $existing_id );
			if ( $existing->get_id() && 'yes' === $existing->get_meta( '_wcscw_guest_cashback' ) ) {
				return $existing;
			}
		}
		$attempt = 0;
		do {
			++$attempt;
			$phone_digits = preg_replace( '/\D+/', '', $phone );
			$code = Coupon_Code_Generator::render(
				(string) Settings::get( 'guest_coupon_pattern', 'CB-{order_id}-{random:8}' ),
				array(
					'prefix'       => sanitize_key( (string) Settings::get( 'guest_coupon_prefix', 'CB' ) ),
					'order_id'     => $order->get_id(),
					'order_number' => $order->get_order_number(),
					'phone_last4'  => substr( $phone_digits, -4 ),
					'customer_id'  => $order->get_user_id(),
				)
			);
			$separator = (string) Settings::get( 'guest_coupon_separator', '-' );
			$code = str_replace( array( '-', '_' ), $separator, $code );
			$code = 'lower' === Settings::get( 'guest_coupon_case', 'upper' ) ? strtolower( $code ) : strtoupper( $code );
			$code = (string) apply_filters( 'wcscw_guest_coupon_code', $code, $order );
			if ( $attempt >= 10 && wc_get_coupon_id_by_code( $code ) ) {
				throw new RuntimeException( 'A unique guest coupon code could not be generated.' );
			}
		} while ( wc_get_coupon_id_by_code( $code ) );
		$coupon = new WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( $amount );
		$coupon->set_individual_use( 'yes' === Settings::get( 'guest_coupon_individual' ) );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_minimum_amount( (string) Settings::get( 'guest_coupon_minimum', '0' ) );
		$coupon->set_maximum_amount( (string) Settings::get( 'guest_coupon_maximum', '' ) );
		$coupon->set_exclude_sale_items( 'yes' === Settings::get( 'guest_coupon_exclude_sale' ) );
		$coupon->set_product_ids( $this->ids( (string) Settings::get( 'guest_coupon_products', '' ) ) );
		$coupon->set_product_categories( $this->ids( (string) Settings::get( 'guest_coupon_categories', '' ) ) );
		$coupon->set_free_shipping( false );
		$coupon->set_status( 'draft' );
		if ( $email ) {
			$coupon->set_email_restrictions( array( $email ) );
		}
		$coupon->add_meta_data( '_wcscw_guest_cashback', 'yes', true );
		$coupon->add_meta_data( '_wcscw_generated_coupon', 'yes', true );
		$coupon->add_meta_data( '_wcscw_source_order_id', $order->get_id(), true );
		$coupon->add_meta_data( '_wcscw_cashback_id', $cashback_id, true );
		$coupon->add_meta_data( '_wcscw_phone_hash', Phone_Normalizer::hash( $phone ), true );
		$coupon->add_meta_data( '_wcscw_normalized_phone', $phone, true );
		$coupon->add_meta_data( '_wcscw_expiry_days', max( 1, $expiry_days ?? absint( Settings::get( 'guest_coupon_expiry_days', 30 ) ) ), true );
		$coupon->add_meta_data( '_wcscw_activation_state', 'pending', true );
		$coupon->save();
		$order->update_meta_data( '_wcscw_guest_coupon_id', $coupon->get_id() );
		$order->update_meta_data( '_wcscw_guest_coupon_code', $coupon->get_code() );
		$order->save();
		do_action( 'wcscw_guest_coupon_prepared', $coupon, $order, $amount );
		return $coupon;
	}

	public function activate( WC_Order $order, ?int $expiry_days = null ): WC_Coupon {
		$coupon_id = absint( $order->get_meta( '_wcscw_guest_coupon_id' ) );
		$coupon = $coupon_id ? new WC_Coupon( $coupon_id ) : new WC_Coupon();
		if ( ! $coupon->get_id() || 'yes' !== $coupon->get_meta( '_wcscw_guest_cashback' ) ) {
			throw new RuntimeException( 'Prepared guest cashback coupon was not found.' );
		}
		if ( 'active' === $coupon->get_meta( '_wcscw_activation_state' ) ) {
			return $coupon;
		}
		$validity_days = max( 1, $expiry_days ?? absint( $coupon->get_meta( '_wcscw_expiry_days' ) ?: Settings::get( 'guest_coupon_expiry_days', 30 ) ) );
		$expiry = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->modify( '+' . $validity_days . ' days' );
		$expiry = apply_filters( 'wcscw_guest_coupon_expiry', $expiry, $order );
		$coupon->set_date_expires( $expiry->getTimestamp() );
		$coupon->set_status( 'publish' );
		$coupon->update_meta_data( '_wcscw_activation_state', 'active' );
		$coupon->save();
		do_action( 'wcscw_guest_coupon_created', $coupon, $order, $coupon->get_amount() );
		return $coupon;
	}

	public function disable( int $coupon_id ): void {
		$coupon = new WC_Coupon( $coupon_id );
		if ( ! $coupon->get_id() || 'yes' !== $coupon->get_meta( '_wcscw_guest_cashback' ) ) {
			return;
		}
		$coupon->set_status( 'draft' );
		$coupon->update_meta_data( '_wcscw_activation_state', 'cancelled' );
		$coupon->save();
	}

	private function ids( string $value ): array {
		return array_values( array_filter( array_map( 'absint', explode( ',', $value ) ) ) );
	}
}
