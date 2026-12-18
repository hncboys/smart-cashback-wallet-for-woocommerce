<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Cashback;

use SaeedGholami\WCSmartCashback\Money;

/**
 * Pure cashback calculation boundary. Amounts are decimal strings.
 */
final class Calculator {
	public function calculate( string $eligible, array $components, string $mode = 'sum', int $decimals = 2 ): array {
		do_action( 'wcscw_before_cashback_calculated', $eligible, $components );
		$values = array();
		foreach ( $components as $component ) {
			if ( empty( $component['enabled'] ) ) {
				continue;
			}
			$base   = isset( $component['base'] ) ? (string) $component['base'] : $eligible;
			$value  = (string) ( $component['value'] ?? '0' );
			$amount = match ( $component['type'] ?? 'fixed' ) {
				'percentage', 'cart_percentage' => Money::percentage( $base, $value ),
				'fixed_per_unit' => Money::multiply( $value, (int) ( $component['quantity'] ?? 1 ) ),
				default => wc_format_decimal( $value, $decimals ),
			};
			if ( isset( $component['cap'] ) && Money::units( $component['cap'] ) >= 0 ) {
				$amount = Money::decimal( min( Money::units( $amount ), Money::units( $component['cap'] ) ) );
			}
			if ( Money::units( $amount ) > 0 ) {
				$values[] = array(
					'key'      => sanitize_key( (string) ( $component['key'] ?? 'rule' ) ),
					'amount'   => $amount,
					'priority' => (int) ( $component['priority'] ?? 10 ),
					'snapshot' => $component,
				);
			}
		}
		$numbers = array_map( static fn( array $row ): int => Money::units( $row['amount'] ), $values );
		$total   = match ( $mode ) {
			'product_only' => $this->sum_kind( $values, 'product', $decimals ),
			'cart_only' => $this->sum_kind( $values, 'cart', $decimals ),
			'maximum' => Money::decimal( $numbers ? max( $numbers ) : 0 ),
			'minimum' => Money::decimal( $numbers ? min( $numbers ) : 0 ),
			'priority' => $this->priority( $values, $decimals ),
			default => Money::decimal( array_sum( $numbers ) ),
		};
		$total = (string) apply_filters( 'wcscw_calculated_cashback_amount', $total, $eligible, $values );
		$result = array(
			'eligible_amount'    => wc_format_decimal( $eligible, $decimals ),
			'amount'             => $total,
			'components'         => $values,
			'applied_components' => $this->applied_components( $values, $mode ),
		);
		do_action( 'wcscw_after_cashback_calculated', $result );
		return $result;
	}

	private function applied_components( array $values, string $mode ): array {
		if ( 'product_only' === $mode || 'cart_only' === $mode ) {
			$kind = 'product_only' === $mode ? 'product' : 'cart';
			return array_values(
				array_filter( $values, static fn( array $row ): bool => str_starts_with( $row['key'], $kind ) )
			);
		}
		if ( in_array( $mode, array( 'maximum', 'minimum' ), true ) ) {
			if ( ! $values ) {
				return array();
			}
			$amounts = array_map( static fn( array $row ): int => Money::units( $row['amount'] ), $values );
			$target  = 'maximum' === $mode ? max( $amounts ) : min( $amounts );
			return array_values(
				array_filter( $values, static fn( array $row ): bool => Money::units( $row['amount'] ) === $target )
			);
		}
		if ( 'priority' === $mode ) {
			usort( $values, static fn( array $a, array $b ): int => $b['priority'] <=> $a['priority'] );
			if ( ! $values ) {
				return array();
			}
			$highest = $values[0]['priority'];
			return array_values(
				array_filter( $values, static fn( array $row ): bool => $row['priority'] === $highest )
			);
		}
		return $values;
	}

	private function sum_kind( array $values, string $kind, int $decimals ): string {
		$total = 0;
		foreach ( $values as $row ) {
			if ( str_starts_with( $row['key'], $kind ) ) {
				$total += Money::units( $row['amount'] );
			}
		}
		return Money::decimal( $total );
	}

	private function priority( array $values, int $decimals ): string {
		usort( $values, static fn( array $a, array $b ): int => $b['priority'] <=> $a['priority'] );
		return wc_format_decimal( $values[0]['amount'] ?? 0, $decimals );
	}
}
