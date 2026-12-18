<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Cashback;

/**
 * Central policy for when cashback becomes spendable and when it must be revoked.
 */
final class Release_Policy {
	public static function required_status( string $status ): string {
		$status = Order_Status_Gate::normalize( $status );
		return in_array( $status, array( 'processing', 'completed' ), true ) ? $status : 'processing';
	}

	public static function can_release( string $current_status, string $required_status ): bool {
		return Order_Status_Gate::reached(
			Order_Status_Gate::normalize( $current_status ),
			self::required_status( $required_status )
		);
	}

	public static function must_invalidate( string $status ): bool {
		return in_array(
			Order_Status_Gate::normalize( $status ),
			array( 'cancelled', 'failed', 'refunded' ),
			true
		);
	}
}
