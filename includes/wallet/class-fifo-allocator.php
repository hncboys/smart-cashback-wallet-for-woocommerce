<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Wallet;

/**
 * Pure nearest-expiry-first allocator. Non-expiring lots are consumed last.
 */
final class Fifo_Allocator {
	public static function allocate( array $lots, int $required ): array {
		$required = max( 0, $required );
		usort(
			$lots,
			static function ( array $left, array $right ): int {
				$left_expiry  = $left['expires_at'] ?? null;
				$right_expiry = $right['expires_at'] ?? null;
				if ( $left_expiry === $right_expiry ) {
					return (int) $left['id'] <=> (int) $right['id'];
				}
				if ( null === $left_expiry || '' === $left_expiry ) {
					return 1;
				}
				if ( null === $right_expiry || '' === $right_expiry ) {
					return -1;
				}
				return strcmp( (string) $left_expiry, (string) $right_expiry );
			}
		);
		$allocations = array();
		$allocated   = 0;
		foreach ( $lots as $lot ) {
			if ( $allocated >= $required ) {
				break;
			}
			$remaining = max( 0, (int) $lot['remaining'] );
			$amount    = min( $remaining, $required - $allocated );
			if ( $amount <= 0 ) {
				continue;
			}
			$allocations[] = array( 'credit_id' => (int) $lot['id'], 'amount' => $amount );
			$allocated += $amount;
		}
		return array(
			'allocated'   => $allocated,
			'unallocated' => max( 0, $required - $allocated ),
			'allocations' => $allocations,
		);
	}
}
