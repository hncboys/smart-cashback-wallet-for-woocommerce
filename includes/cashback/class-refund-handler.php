<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Cashback;

use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Wallet\Balance_Service;

final class Refund_Handler {
	public function __construct( private readonly Balance_Service $wallet ) {}

	public function handle( int $order_id, int $refund_id ): void {
		global $wpdb;
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		$table  = Database::table( 'order_cashbacks' );
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE order_id=%d", $order_id ), ARRAY_A );
		$idempotency_meta = '_wcscw_cashback_refund_' . $refund_id;
		if ( ! $order || ! $refund || ! $row || $order->get_meta( $idempotency_meta ) || Money::units( $row['cashback_amount'] ) <= 0 ) {
			return;
		}
		if ( in_array( $row['status'], array( 'pending_activation', 'pending_holding_period' ), true ) ) {
			if ( ! empty( $row['coupon_id'] ) ) {
				$coupon = new \WC_Coupon( (int) $row['coupon_id'] );
				if ( $coupon->get_id() ) {
					$coupon->set_status( 'draft' );
					$coupon->update_meta_data( '_wcscw_activation_state', 'cancelled' );
					$coupon->save();
				}
			}
			$wpdb->update( $table, array( 'status' => 'cancelled', 'coupon_status' => 'cancelled', 'available_at' => null, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $row['id'] ) );
			$order->delete_meta_data( '_wcscw_cashback_amount' );
			$order->delete_meta_data( '_wcscw_cashback_snapshot' );
			$order->delete_meta_data( '_wcscw_guest_coupon_code' );
			$order->update_meta_data( $idempotency_meta, current_time( 'mysql', true ) );
			$order->save_meta_data();
			return;
		}
		$eligible_units = max( 1, Money::units( $row['eligible_amount'] ) );
		$refund_units   = min( $eligible_units, abs( Money::units( $refund->get_amount() ) ) );
		$amount_units   = intdiv( Money::units( $row['cashback_amount'] ) * $refund_units, $eligible_units );
		$outstanding_units = max( 0, Money::units( $row['cashback_amount'] ) - Money::units( $row['reversed_amount'] ?? 0 ) );
		$amount_units = min( $amount_units, $outstanding_units );
		$amount         = Money::decimal( $amount_units );
		if ( $amount_units <= 0 ) {
			return;
		}
		if ( $row['user_id'] ) {
			if ( ! empty( $row['wallet_transaction_id'] ) ) {
				$this->wallet->revoke_credit(
					(int) $row['user_id'],
					(int) $row['wallet_transaction_id'],
					'cashback:refund:' . $refund_id,
					array(
						'order_id' => $order_id,
						'amount' => $amount,
						'currency' => $row['currency'],
						'description' => 'Cashback reversed after order refund',
					)
				);
			}
		} elseif ( $row['coupon_id'] ) {
			$coupon = new \WC_Coupon( (int) $row['coupon_id'] );
			if ( $coupon->get_id() && 0 === $coupon->get_usage_count() ) {
				$coupon->set_amount( Money::decimal( max( 0, Money::units( $coupon->get_amount() ) - $amount_units ) ) );
				$coupon->save();
			}
		}
		$new_reversed = Money::add( $row['reversed_amount'], $amount );
		$status       = Money::units( $new_reversed ) >= Money::units( $row['cashback_amount'] ) ? 'reversed' : 'partially_reversed';
		$wpdb->update( $table, array( 'reversed_amount' => $new_reversed, 'status' => $status, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $row['id'] ) );
		$order->update_meta_data( $idempotency_meta, current_time( 'mysql', true ) );
		$order->save_meta_data();
		do_action( 'wcscw_cashback_reversed', $order_id, $amount, $refund_id );
	}
}
