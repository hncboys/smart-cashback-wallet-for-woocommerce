<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Cashback;

/**
 * Resolves a single expiry policy for the combined cashback issued by an order.
 */
final class Expiry_Resolver {
	public static function component_days( array $calculation ): ?int {
		$days       = array();
		$components = array_key_exists( 'applied_components', $calculation )
			? $calculation['applied_components']
			: ( $calculation['components'] ?? array() );
		foreach ( $components as $component ) {
			$snapshot = is_array( $component['snapshot'] ?? null ) ? $component['snapshot'] : $component;
			$value    = (int) ( $snapshot['expiry_days'] ?? 0 );
			if ( $value > 0 ) {
				$days[] = $value;
			}
		}
		return $days ? min( $days ) : null;
	}

	/** Backward-compatible alias retained for integrations released before rule expiry. */
	public static function product_days( array $calculation ): ?int {
		return self::component_days( $calculation );
	}
}
