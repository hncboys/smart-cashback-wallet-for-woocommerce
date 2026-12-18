<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Public_Api;

use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Wallet\Balance_Service;
use SaeedGholami\WCSmartCashback\Frontend\Product_Cashback_View_Service;
use SaeedGholami\WCSmartCashback\Cashback\Expiry_Presentation;

/**
 * Sanitized, read-only facade for frontend and third-party integrations.
 */
final class View_Service {
	private readonly Product_Cashback_View_Service $product_views;

	public function __construct( private readonly Balance_Service $wallet, ?Product_Cashback_View_Service $product_views = null ) {
		$this->product_views = $product_views ?? new Product_Cashback_View_Service();
	}

	public function get_user_wallet_summary( int $user_id ): array {
		$this->private_response();
		if ( $user_id <= 0 ) {
			return array(
				'balance' => '0', 'pending_balance' => '0', 'expired_balance' => '0',
				'total_earned' => '0', 'total_spent' => '0', 'transaction_count' => 0,
				'currency' => get_woocommerce_currency(), 'status' => 'guest',
			);
		}
		global $wpdb;
		$summary = $this->wallet->summary( $user_id );
		$summary['transaction_count'] = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM ' . Database::table( 'transactions' ) . ' WHERE user_id=%d', $user_id )
		);
		return array_map(
			static fn( mixed $value ): mixed => is_string( $value ) ? sanitize_text_field( $value ) : $value,
			$summary
		);
	}

	public function get_user_transactions( int $user_id, array $args = array() ): array {
		$this->private_response();
		if ( $user_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$limit  = max( 1, min( 100, absint( $args['limit'] ?? 20 ) ) );
		$offset = max( 0, absint( $args['offset'] ?? 0 ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,type,direction,amount,remaining_amount,balance_after,currency,order_id,status,expiration_status,expires_at,expired_at,description,created_at FROM ' . Database::table( 'transactions' ) . ' WHERE user_id=%d ORDER BY id DESC LIMIT %d OFFSET %d',
				$user_id,
				$limit,
				$offset
			),
			ARRAY_A
		);
		return array_map(
			static function ( array $row ): array {
				foreach ( $row as $key => $value ) {
					$row[ $key ] = is_string( $value ) ? sanitize_text_field( $value ) : $value;
				}
				return $row;
			},
			$rows ?: array()
		);
	}

	public function can_view_order_cashback( \WC_Order $order, array $context = array() ): bool {
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		$user_id = get_current_user_id();
		if ( $user_id > 0 ) {
			return $order->get_user_id() === $user_id;
		}
		$key = sanitize_text_field( (string) ( $context['order_key'] ?? '' ) );
		if ( ! $key || ! hash_equals( $order->get_order_key(), $key ) ) {
			return false;
		}
		$resolved_id = wc_get_order_id_by_order_key( $key );
		return (int) $resolved_id === $order->get_id();
	}

	public function get_order_cashback_view( \WC_Order $order ): array {
		$this->private_response();
		$order_status = method_exists( $order, 'get_status' ) ? sanitize_key( (string) $order->get_status() ) : 'completed';
		if ( in_array( $order_status, array( 'cancelled', 'failed', 'refunded' ), true ) ) {
			return $this->empty_order_cashback_view( $order );
		}
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . Database::table( 'order_cashbacks' ) . ' WHERE order_id=%d', $order->get_id() ),
			ARRAY_A
		);
		if ( $row && ! in_array( $order_status, array( 'on-hold', 'processing', 'completed' ), true ) ) {
			return $this->empty_order_cashback_view( $order );
		}
		if ( ! $row ) {
			if ( ! in_array( $order_status, array( 'on-hold', 'processing', 'completed' ), true ) ) {
				return $this->empty_order_cashback_view( $order );
			}
			$amount = (string) $order->get_meta( '_wcscw_cashback_amount' );
			$coupon_code = (string) $order->get_meta( '_wcscw_guest_coupon_code' );
			$has_legacy_result = Money::units( $amount ) > 0 || '' !== $coupon_code;
			$legacy_calculation = json_decode( (string) $order->get_meta( '_wcscw_cashback_snapshot' ), true );
			$legacy_expiry = Expiry_Presentation::resolve(
				array( 'customer_type' => $order->get_user_id() ? 'member' : 'guest', 'status' => $has_legacy_result ? 'pending_activation' : 'no_cashback' ),
				is_array( $legacy_calculation ) ? $legacy_calculation : array()
			);
			return array(
				'order_id' => $order->get_id(), 'order_number' => $order->get_order_number(),
				'status' => $has_legacy_result ? ( $coupon_code ? 'coupon_created' : 'pending_order_status' ) : 'no_cashback',
				'customer_type' => $order->get_user_id() ? 'member' : 'guest',
				'amount' => $has_legacy_result ? wc_format_decimal( $amount, wc_get_price_decimals() ) : '0',
				'currency' => $order->get_currency(),
				'coupon_code' => sanitize_text_field( $coupon_code ),
				'coupon_status' => $coupon_code ? 'active' : '',
				'coupon_expires_at' => '',
				'minimum_amount' => '0',
				'processed_at' => '',
				'required_status' => sanitize_key( (string) Settings::get( 'credit_status', 'processing' ) ),
				'available_at' => '',
				'wallet_balance' => '0',
				'expiry' => $legacy_expiry,
			);
		}
		$status = sanitize_key( (string) $row['status'] );
		if ( in_array( $status, array( 'cancelled', 'failed', 'reversed' ), true ) ) {
			return $this->empty_order_cashback_view( $order );
		}
		if ( 'coupon_created' === $status && 'used' === ( $row['coupon_status'] ?? '' ) ) {
			$status = 'used';
		} elseif ( 'coupon_created' === $status && 'expired' === ( $row['coupon_status'] ?? '' ) ) {
			$status = 'expired';
		}
		$minimum = '';
		if ( ! empty( $row['coupon_id'] ) ) {
			$coupon = new \WC_Coupon( (int) $row['coupon_id'] );
			$minimum = (string) $coupon->get_minimum_amount();
		}
		$summary = $order->get_user_id() ? $this->get_user_wallet_summary( (int) $order->get_user_id() ) : array();
		$calculation = json_decode( (string) ( $row['calculation_details'] ?? '{}' ), true );
		$calculation = is_array( $calculation ) ? $calculation : array();
		$transaction = ! empty( $row['wallet_transaction_id'] )
			? $wpdb->get_row( $wpdb->prepare( 'SELECT expires_at FROM ' . Database::table( 'transactions' ) . ' WHERE id=%d', (int) $row['wallet_transaction_id'] ), ARRAY_A )
			: null;
		$expiry = Expiry_Presentation::resolve( $row, $calculation, is_array( $transaction ) ? $transaction : null );
		return array(
			'order_id'          => $order->get_id(),
			'order_number'      => sanitize_text_field( (string) $order->get_order_number() ),
			'status'            => $status,
			'customer_type'     => sanitize_key( (string) $row['customer_type'] ),
			'amount'            => wc_format_decimal( $row['cashback_amount'], wc_get_price_decimals() ),
			'currency'          => sanitize_text_field( (string) $row['currency'] ),
			'coupon_code'       => sanitize_text_field( (string) ( $row['coupon_code'] ?? '' ) ),
			'coupon_status'     => sanitize_key( (string) ( $row['coupon_status'] ?? '' ) ),
			'coupon_expires_at' => sanitize_text_field( (string) ( $row['coupon_expires_at'] ?? '' ) ),
			'minimum_amount'    => wc_format_decimal( $minimum ?: '0', wc_get_price_decimals() ),
			'processed_at'      => sanitize_text_field( (string) ( $row['processed_at'] ?? '' ) ),
			'required_status'   => sanitize_key( (string) ( $row['required_status'] ?? '' ) ),
			'available_at'      => sanitize_text_field( (string) ( $row['available_at'] ?? '' ) ),
			'wallet_balance'    => sanitize_text_field( (string) ( $summary['balance'] ?? '0' ) ),
			'expiry'            => $expiry,
		);
	}

	private function empty_order_cashback_view( \WC_Order $order ): array {
		return array(
			'order_id' => $order->get_id(), 'order_number' => $order->get_order_number(),
			'status' => 'no_cashback', 'customer_type' => $order->get_user_id() ? 'member' : 'guest',
			'amount' => '0', 'currency' => $order->get_currency(), 'coupon_code' => '',
			'coupon_status' => '', 'coupon_expires_at' => '', 'minimum_amount' => '0',
			'processed_at' => '', 'required_status' => 'completed', 'available_at' => '', 'wallet_balance' => '0',
			'expiry' => array( 'mode' => 'no_expiry', 'days' => null, 'expires_at' => '', 'label' => '' ),
		);
	}

	public function get_product_cashback_view( \WC_Product $product, array $context = array() ): array {
		return $this->product_views->resolve( $product, $context );
	}

	public function get_cart_cashback_estimate(): array {
		$this->private_response();
		$processor = \SaeedGholami\WCSmartCashback\Plugin::instance()->processor();
		$amount = $processor ? $processor->estimate_cart() : '0';
		return array( 'amount' => $amount, 'currency' => get_woocommerce_currency() );
	}

	private function private_response(): void {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
			header( 'Vary: Cookie', false );
		}
	}
}
