<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Identity;

/**
 * Normalizes Iranian mobile numbers for identity comparisons.
 */
final class Phone_Normalizer {
	public static function normalize( string $phone ): string {
		$phone = strtr(
			$phone,
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
			)
		);
		$phone = preg_replace( '/\D+/', '', $phone ) ?? '';
		if ( str_starts_with( $phone, '0098' ) ) {
			$phone = '0' . substr( $phone, 4 );
		} elseif ( str_starts_with( $phone, '98' ) ) {
			$phone = '0' . substr( $phone, 2 );
		} elseif ( 10 === strlen( $phone ) && str_starts_with( $phone, '9' ) ) {
			$phone = '0' . $phone;
		}
		return preg_match( '/^09\d{9}$/', $phone ) ? $phone : '';
	}

	public static function hash( string $phone ): string {
		$normalized = self::normalize( $phone );
		return $normalized ? hash_hmac( 'sha256', $normalized, wp_salt( 'auth' ) ) : '';
	}

	public static function mask( string $phone ): string {
		$normalized = self::normalize( $phone );
		return $normalized ? substr( $normalized, 0, 4 ) . '***' . substr( $normalized, -4 ) : '';
	}
}
