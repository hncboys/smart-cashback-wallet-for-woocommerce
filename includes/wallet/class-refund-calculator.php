<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Wallet;

use SaeedGholami\WCSmartCashback\Money;

final class Refund_Calculator {
	public static function wallet_share( string $wallet_paid, string $gateway_paid, string $refund_amount ): string {
		$wallet_units  = max( 0, Money::units( $wallet_paid ) );
		$gateway_units = max( 0, Money::units( $gateway_paid ) );
		$refund_units  = abs( Money::units( $refund_amount ) );
		if ( 0 === $wallet_units ) {
			return Money::decimal( 0 );
		}
		if ( 0 === $gateway_units ) {
			return Money::decimal( min( $wallet_units, $refund_units > 0 ? $refund_units : $wallet_units ) );
		}
		return Money::decimal( min( $wallet_units, intdiv( $wallet_units * $refund_units, $gateway_units ) ) );
	}
}
