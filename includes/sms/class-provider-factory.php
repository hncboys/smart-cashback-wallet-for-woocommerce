<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

use SaeedGholami\WCSmartCashback\Settings;

final class Provider_Factory {
	public static function make( ?string $key = null ): Provider_Interface {
		$key = strtolower( trim( $key ?? (string) Settings::get( 'sms_provider', 'melipayamak' ) ) );
		$definition = Provider_Registry::definitions()[ $key ] ?? null;
		if ( ! is_array( $definition ) || empty( $definition['class'] ) ) {
			return new Null_Provider();
		}

		$class = $definition['class'];
		if ( ! class_exists( $class ) ) {
			return new Null_Provider();
		}

		try {
			$provider = new $class();
		} catch ( \Throwable ) {
			return new Null_Provider();
		}

		return $provider instanceof Provider_Interface ? $provider : new Null_Provider();
	}
}
