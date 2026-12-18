<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Admin;

use SaeedGholami\WCSmartCashback\Identity\Phone_Normalizer;

/** Formats customer phone numbers for privileged management screens. */
final class Customer_Phone {
	public static function display( mixed $phone ): string {
		if ( ! is_scalar( $phone ) ) {
			return '';
		}
		$original = trim( (string) $phone );
		$normalized = Phone_Normalizer::normalize( $original );
		return $normalized ?: $original;
	}
}
