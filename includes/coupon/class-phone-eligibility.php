<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Coupon;

use SaeedGholami\WCSmartCashback\Identity\Phone_Normalizer;

final class Phone_Eligibility {
	public const NOT_AVAILABLE = 'PHONE_NOT_AVAILABLE';
	public const MATCHED       = 'PHONE_MATCHED';
	public const MISMATCHED    = 'PHONE_MISMATCHED';

	public static function evaluate( string $phone, string $expected_hash ): string {
		$normalized = Phone_Normalizer::normalize( $phone );
		if ( '' === $normalized ) {
			return self::NOT_AVAILABLE;
		}
		$actual_hash = Phone_Normalizer::hash( $normalized );
		return $expected_hash && hash_equals( $expected_hash, $actual_hash ) ? self::MATCHED : self::MISMATCHED;
	}
}
