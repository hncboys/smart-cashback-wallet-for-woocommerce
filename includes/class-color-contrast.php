<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

/** Selects a readable black or white foreground for a hexadecimal color. */
final class Color_Contrast {
	public static function foreground( string $hex ): string {
		$hex = strtolower( trim( $hex ) );
		if ( preg_match( '/^#([0-9a-f]{3})$/', $hex, $matches ) ) {
			$short = $matches[1];
			$hex = '#' . $short[0] . $short[0] . $short[1] . $short[1] . $short[2] . $short[2];
		}
		if ( ! preg_match( '/^#([0-9a-f]{6})$/', $hex, $matches ) ) {
			return '#ffffff';
		}

		$rgb = array(
			hexdec( substr( $matches[1], 0, 2 ) ),
			hexdec( substr( $matches[1], 2, 2 ) ),
			hexdec( substr( $matches[1], 4, 2 ) ),
		);
		$channels = array_map(
			static function ( int $channel ): float {
				$value = $channel / 255;
				return $value <= 0.04045 ? $value / 12.92 : ( ( $value + 0.055 ) / 1.055 ) ** 2.4;
			},
			$rgb
		);
		$luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

		return $luminance > 0.179 ? '#000000' : '#ffffff';
	}
}
