<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Cashback;

use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Wallet\Order_Payment_Amount;

/**
 * Cashback eligibility total before wallet credit is applied as payment.
 */
final class Eligible_Order_Total {
	public static function calculate( \WC_Order $order ): string {
		$wallet_payment = Order_Payment_Amount::resolve( $order );

		// Wallet credit is a payment source, not a discount on eligible merchandise.
		return Money::add( (string) $order->get_total(), $wallet_payment );
	}
}
