<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

final class Safe_Message_Html {
	/**
	 * Sanitize the deliberately small formatting language supported by customer copy.
	 */
	public static function sanitize( string $html ): string {
		$html = preg_replace( '/<\s*bold\s*>/iu', '<strong>', $html ) ?? '';
		$html = preg_replace( '/<\s*\/\s*bold\s*>/iu', '</strong>', $html ) ?? '';
		$html = preg_replace( '/<\s*italic\s*>/iu', '<em>', $html ) ?? '';
		$html = preg_replace( '/<\s*\/\s*italic\s*>/iu', '</em>', $html ) ?? '';
		$html = preg_replace_callback(
			'/<\s*color\s+value\s*=\s*(["\'])(#[0-9a-f]{3}|#[0-9a-f]{6})\1\s*>/iu',
			static fn( array $match ): string => '<span style="color:' . strtolower( $match[2] ) . '">',
			$html
		) ?? '';
		$html = preg_replace( '/<\s*\/\s*color\s*>/iu', '</span>', $html ) ?? '';
		$html = preg_replace_callback(
			'/<span\b([^>]*)>/iu',
			static function ( array $match ): string {
				if ( preg_match( '/\bstyle\s*=\s*(["\'])\s*color\s*:\s*(#[0-9a-f]{3}|#[0-9a-f]{6})\s*;?\s*\1/iu', $match[1], $style ) ) {
					return '<span style="color:' . strtolower( $style[2] ) . '">';
				}
				return '<span>';
			},
			$html
		) ?? '';

		return wp_kses(
			$html,
			array(
				'p' => array(),
				'br' => array(),
				'strong' => array(),
				'b' => array(),
				'em' => array(),
				'i' => array(),
				'span' => array( 'style' => true ),
			)
		);
	}

	/**
	 * Escape data placeholders before rendering sanitized merchant-authored markup.
	 *
	 * @param array<string,scalar|null> $values
	 */
	public static function render( string $html, array $values = array() ): string {
		$replace = array();
		foreach ( $values as $key => $value ) {
			$replace[ '{' . $key . '}' ] = esc_html( (string) $value );
		}
		return self::sanitize( strtr( $html, $replace ) );
	}
}
