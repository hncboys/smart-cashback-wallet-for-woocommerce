<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

final class Pattern_Parameter_Parser {
	public static function parse( string $mapping ): array {
		$mapping = html_entity_decode( $mapping, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$mapping = (string) preg_replace( '/[\x{00A0}]+/u', ' ', $mapping );
		$parts = array_values( array_filter( array_map( 'trim', explode( ';', $mapping ) ), 'strlen' ) );
		$has_named = array_reduce( $parts, static fn( bool $found, string $part ): bool => $found || str_contains( $part, '=' ), false );
		if ( ! $has_named ) {
			return array( 'positional' => $parts, 'named' => array() );
		}

		$named = array();
		foreach ( $parts as $part ) {
			if ( ! str_contains( $part, '=' ) ) {
				throw new \InvalidArgumentException( 'پارامترهای نام‌دار و ترتیبی را نمی‌توان هم‌زمان استفاده کرد.' );
			}
			[ $name, $value ] = array_map( 'trim', explode( '=', $part, 2 ) );
			if ( ! preg_match( '/^[A-Za-z][A-Za-z0-9_]*$/', $name ) || '' === $value || isset( $named[ $name ] ) ) {
				throw new \InvalidArgumentException( 'نگاشت پارامتر پترن معتبر نیست.' );
			}
			$named[ $name ] = $value;
		}

		return array( 'positional' => array(), 'named' => $named );
	}
}
