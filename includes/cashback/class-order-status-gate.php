<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Cashback;

/**
 * Determines whether an order has reached the configured cashback release status.
 */
final class Order_Status_Gate {
	public static function reached( string $current, string $required ): bool {
		$current = self::normalize( $current );
		$required = self::normalize( $required );
		if ( $current === $required ) {
			return true;
		}

		// A completed order has necessarily passed the processing milestone.
		return 'processing' === $required && 'completed' === $current;
	}

	public static function normalize( string $status ): string {
		return str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}
}
