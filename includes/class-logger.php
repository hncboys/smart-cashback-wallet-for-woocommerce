<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

final class Logger {
	public static function log( string $level, string $message, array $context = array() ): void {
		if ( 'debug' === $level && 'yes' !== Settings::get( 'debug' ) ) {
			return;
		}
		$context['source'] = 'wc-smart-cashback-wallet';
		wc_get_logger()->log( $level, self::mask( $message ), $context );
	}

	private static function mask( string $value ): string {
		return (string) preg_replace( '/\b(09\d{2})\d{3}(\d{4})\b/u', '$1***$2', $value );
	}
}
