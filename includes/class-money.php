<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

/**
 * Currency arithmetic through WooCommerce's integer precision helpers.
 */
final class Money {
	public static function try_normalize_input( mixed $amount ): ?string {
		if ( ! is_scalar( $amount ) ) {
			return null;
		}
		$value = strtr(
			trim( (string) $amount ),
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
				'٬' => '', '،' => '', ',' => '', '٫' => '.',
			)
		);
		$value = str_ireplace( array( 'تومان', 'ریال', 'irt', 'irr' ), '', $value );
		$value = preg_replace( '/[\s\x{200c}\x{200f}\x{00a0}]+/u', '', $value ) ?? '';
		if ( ! preg_match( '/^-?\d+(?:\.\d+)?$/', $value ) ) {
			return null;
		}
		return wc_format_decimal( $value, wc_get_price_decimals() );
	}

	public static function normalize_input( mixed $amount ): string {
		return self::try_normalize_input( $amount ) ?? '0';
	}

	public static function units( mixed $amount ): int {
		$decimal = self::normalize_input( $amount );
		return (int) wc_add_number_precision( (float) $decimal );
	}

	public static function decimal( int $units ): string {
		return wc_format_decimal( wc_remove_number_precision( $units ), wc_get_price_decimals() );
	}

	public static function percentage( mixed $base, mixed $percentage ): string {
		$normalized   = wc_format_decimal( $percentage, 4 );
		$ten_thousandths = (int) str_replace( '.', '', $normalized );
		$product      = self::units( $base ) * $ten_thousandths;
		return self::decimal( intdiv( $product + 500000, 1000000 ) );
	}

	public static function multiply( mixed $amount, int $quantity ): string {
		return self::decimal( self::units( $amount ) * max( 0, $quantity ) );
	}

	public static function add( mixed ...$amounts ): string {
		return self::decimal( array_sum( array_map( array( self::class, 'units' ), $amounts ) ) );
	}
}
