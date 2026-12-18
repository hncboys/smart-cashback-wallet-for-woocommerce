<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

final class Provider_Health {
	public static function credit_after_test( array $health, string $provider_key, string $mode, ?Provider_Result $result ): string {
		if ( 'credit' === $mode ) {
			return $result?->success ? $result->value : '—';
		}
		return $provider_key === (string) ( $health['provider'] ?? '' ) ? (string) ( $health['credit'] ?? '—' ) : '—';
	}
}
