<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

/**
 * Maps Melipayamak delivery codes conservatively.
 *
 * Unrecognised codes remain unknown and their raw provider response is retained;
 * the plugin never upgrades an accepted request to delivered by inference.
 */
final class Delivery_Status_Mapper {
	public static function map( string $provider_code ): string {
		return match ( trim( $provider_code ) ) {
			'1' => 'delivered',
			'2', '16' => 'undelivered',
			'3', '4', '5', '8' => 'sent',
			'35' => 'rejected',
			'100' => 'unknown',
			default => 'unknown',
		};
	}

	public static function terminal( string $status ): bool {
		return in_array( $status, array( 'delivered', 'undelivered', 'rejected', 'expired' ), true );
	}
}
