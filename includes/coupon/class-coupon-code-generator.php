<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Coupon;

use InvalidArgumentException;

final class Coupon_Code_Generator {
	private const RANDOM_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

	public static function render( string $pattern, array $context ): string {
		self::validate_pattern( $pattern );
		$now = wp_date( 'Y-m-d', null, wp_timezone() );
		$values = array(
			'{prefix}'       => (string) ( $context['prefix'] ?? 'CB' ),
			'{order_id}'     => (string) absint( $context['order_id'] ?? 0 ),
			'{order_number}' => preg_replace( '/[^A-Za-z0-9_-]/', '', (string) ( $context['order_number'] ?? '' ) ),
			'{year}'         => substr( $now, 0, 4 ),
			'{month}'        => substr( $now, 5, 2 ),
			'{day}'          => substr( $now, 8, 2 ),
			'{timestamp}'    => (string) time(),
			'{phone_last4}'  => substr( preg_replace( '/\D+/', '', (string) ( $context['phone_last4'] ?? '' ) ), -4 ),
			'{customer_id}'  => (string) absint( $context['customer_id'] ?? 0 ),
		);
		$code = strtr( $pattern, $values );
		$code = preg_replace_callback(
			'/\{random:(4|6|8|10)\}/',
			static fn( array $matches ): string => self::random( (int) $matches[1] ),
			$code
		);
		if ( preg_match( '/\{[^}]+\}/', $code ) ) {
			throw new InvalidArgumentException( 'Unknown coupon pattern placeholder.' );
		}
		$code = strtoupper( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $code ) );
		$code = trim( preg_replace( '/[-_]{2,}/', '-', $code ), '-_' );
		if ( strlen( $code ) < 8 || strlen( $code ) > 64 ) {
			throw new InvalidArgumentException( 'Coupon code length is outside the safe range.' );
		}
		return $code;
	}

	public static function validate_pattern( string $pattern ): void {
		if ( preg_match( '/\{(?:phone|email|customer_name|full_name)\}/i', $pattern ) ) {
			throw new InvalidArgumentException( 'Sensitive placeholders are not allowed in coupon codes.' );
		}
		if ( ! preg_match( '/\{random:(4|6|8|10)\}/', $pattern ) ) {
			throw new InvalidArgumentException( 'A cryptographically random component is required.' );
		}
		$without_known = preg_replace( '/\{(?:prefix|order_id|order_number|year|month|day|timestamp|phone_last4|customer_id|random:(?:4|6|8|10))\}/', '', $pattern );
		if ( str_contains( (string) $without_known, '{' ) || str_contains( (string) $without_known, '}' ) ) {
			throw new InvalidArgumentException( 'Unknown coupon pattern placeholder.' );
		}
	}

	private static function random( int $length ): string {
		$value = '';
		$max   = strlen( self::RANDOM_ALPHABET ) - 1;
		for ( $index = 0; $index < $length; $index++ ) {
			$value .= self::RANDOM_ALPHABET[ random_int( 0, $max ) ];
		}
		return $value;
	}
}
