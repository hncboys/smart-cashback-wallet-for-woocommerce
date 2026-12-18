<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Wallet;

use SaeedGholami\WCSmartCashback\Money;

/**
 * Resolves wallet payment from durable order data across Classic and Blocks checkout.
 */
final class Order_Payment_Amount {
	public static function resolve( \WC_Order $order ): string {
		$stored = (string) (
			$order->get_meta( '_wcscw_wallet_payment_amount' )
			?: $order->get_meta( '_wcscw_wallet_reserved_amount' )
			?: '0'
		);
		if ( Money::units( $stored ) > 0 ) {
			return wc_format_decimal( $stored, wc_get_price_decimals() );
		}

		foreach ( $order->get_items( 'fee' ) as $fee ) {
			$is_wallet_fee = 'yes' === (string) $fee->get_meta( '_wcscw_wallet_fee', true )
				|| 'اعتبار کیف پول' === trim( (string) $fee->get_name() );
			$total_units = Money::units( (string) $fee->get_total() );
			if ( $is_wallet_fee && $total_units < 0 ) {
				return Money::decimal( abs( $total_units ) );
			}
		}

		return '0';
	}
}
