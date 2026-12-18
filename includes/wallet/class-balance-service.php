<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Wallet;

use RuntimeException;
use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Settings;

/**
 * Atomic ledger writer. Existing transactions are never edited.
 */
final class Balance_Service {
	public function balance( int $user_id ): string {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT balance FROM ' . Database::table( 'wallets' ) . ' WHERE user_id = %d', $user_id ) );
		$expired = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(remaining_amount),0) FROM ' . Database::table( 'transactions' ) . " WHERE user_id=%d AND direction='credit' AND remaining_amount>0 AND expires_at IS NOT NULL AND expires_at<=%s AND expiration_status IN ('active','legacy_no_expiry','consumed')",
				$user_id,
				current_time( 'mysql', true )
			)
		);
		return Money::decimal( max( 0, Money::units( $value ?? 0 ) - Money::units( $expired ?? 0 ) ) );
	}

	public function summary( int $user_id ): array {
		global $wpdb;
		$wallet = $wpdb->get_row(
			$wpdb->prepare( 'SELECT balance,pending_balance,currency,status FROM ' . Database::table( 'wallets' ) . ' WHERE user_id=%d', $user_id ),
			ARRAY_A
		);
		$totals = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(CASE WHEN direction='credit' THEN amount ELSE 0 END),0) total_earned,
					COALESCE(SUM(CASE WHEN direction='debit' THEN amount ELSE 0 END),0) total_spent
				FROM " . Database::table( 'transactions' ) . ' WHERE user_id=%d AND status=%s',
				$user_id,
				'completed'
			),
			ARRAY_A
		);
		$expiry = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COALESCE(SUM(CASE WHEN direction='debit' AND type='expiration' THEN amount ELSE 0 END),0) expired_balance,
					MIN(CASE WHEN direction='credit' AND expiration_status IN ('active','consumed') AND remaining_amount>0 AND expires_at>%s THEN expires_at ELSE NULL END) nearest_expiry
				FROM " . Database::table( 'transactions' ) . ' WHERE user_id=%d',
				current_time( 'mysql', true ),
				$user_id
			),
			ARRAY_A
		);
		$reserved = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount),0) FROM " . Database::table( 'wallet_reservations' ) . " WHERE user_id=%d AND status='reserved' AND expires_at>%s",
				$user_id,
				current_time( 'mysql', true )
			)
		);
		return array(
			'balance' => $this->balance( $user_id ),
			'pending_balance' => $wallet['pending_balance'] ?? '0',
			'currency' => $wallet['currency'] ?? get_woocommerce_currency(),
			'status' => $wallet['status'] ?? 'active',
			'total_earned' => $totals['total_earned'] ?? '0',
			'total_spent' => $totals['total_spent'] ?? '0',
			'expiring_soon' => $this->expiring_soon( $user_id ),
			'expired_balance' => $expiry['expired_balance'] ?? '0',
			'nearest_expiry' => $expiry['nearest_expiry'] ?? null,
			'reserved_balance' => $reserved ?? '0',
		);
	}

	public function expiring_soon( int $user_id ): string {
		global $wpdb;
		$days = max( 1, absint( Settings::get( 'wallet_expiry_notice_days', 7 ) ) );
		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(remaining_amount),0) FROM ' . Database::table( 'transactions' ) . " WHERE user_id=%d AND direction='credit' AND expiration_status IN ('active','consumed') AND remaining_amount>0 AND expires_at>%s AND expires_at<=%s",
				$user_id,
				current_time( 'mysql', true ),
				gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS )
			)
		);
		return wc_format_decimal( $value ?? 0, wc_get_price_decimals() );
	}

	public function credit( int $user_id, string $amount, string $reference, array $data = array() ): int {
		return $this->post( $user_id, $amount, 'credit', $reference, $data );
	}

	public function debit( int $user_id, string $amount, string $reference, array $data = array() ): int {
		return $this->post( $user_id, $amount, 'debit', $reference, $data );
	}

	/**
	 * Revoke only the still-unspent remainder of one specific credit lot.
	 *
	 * This is intentionally separate from a normal FIFO debit: cancellation of
	 * an earned cashback must never consume unrelated wallet credit.
	 */
	public function revoke_credit( int $user_id, int $credit_transaction_id, string $reference, array $data = array() ): int {
		if ( $user_id <= 0 || $credit_transaction_id <= 0 || '' === $reference ) {
			throw new RuntimeException( 'Invalid credit revocation.' );
		}
		global $wpdb;
		$wallets = Database::table( 'wallets' );
		$ledger = Database::table( 'transactions' );
		$allocations = Database::table( 'wallet_allocations' );
		$now = current_time( 'mysql', true );
		$wpdb->query( 'START TRANSACTION' );
		try {
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $ledger WHERE reference = %s", $reference ) );
			if ( $existing ) {
				$wpdb->query( 'COMMIT' );
				return (int) $existing;
			}
			$credit = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id,wallet_id,user_id,remaining_amount,status FROM $ledger WHERE id=%d AND user_id=%d AND direction='credit' FOR UPDATE",
					$credit_transaction_id,
					$user_id
				),
				ARRAY_A
			);
			if ( ! $credit || 'completed' !== (string) $credit['status'] || Money::units( $credit['remaining_amount'] ?? 0 ) <= 0 ) {
				$wpdb->query( 'COMMIT' );
				return 0;
			}
			$wallet = $wpdb->get_row(
				$wpdb->prepare( "SELECT id,balance,status FROM $wallets WHERE id=%d AND user_id=%d FOR UPDATE", (int) $credit['wallet_id'], $user_id ),
				ARRAY_A
			);
			if ( ! $wallet || 'active' !== (string) $wallet['status'] ) {
				throw new RuntimeException( 'Wallet is unavailable.' );
			}
			$before = Money::units( $wallet['balance'] );
			$remaining_units = Money::units( $credit['remaining_amount'] );
			$requested_units = array_key_exists( 'amount', $data ) ? Money::units( $data['amount'] ) : $remaining_units;
			$amount_units = min( $before, $remaining_units, max( 0, $requested_units ) );
			if ( $amount_units <= 0 ) {
				$wpdb->query( 'COMMIT' );
				return 0;
			}
			$amount = Money::decimal( $amount_units );
			$after = $before - $amount_units;
			$remaining = max( 0, $remaining_units - $amount_units );
			do_action( 'wcscw_before_wallet_debit', $user_id, $amount, $reference );
			$updated = $wpdb->query(
				$wpdb->prepare( "UPDATE $wallets SET balance=%s,updated_at=%s WHERE id=%d", Money::decimal( $after ), $now, (int) $wallet['id'] )
			);
			if ( 1 !== $updated ) {
				throw new RuntimeException( 'Wallet revocation update failed.' );
			}
			$inserted = $wpdb->insert(
				$ledger,
				array(
					'uuid' => wp_generate_uuid4(), 'wallet_id' => (int) $wallet['id'], 'user_id' => $user_id,
					'order_id' => $data['order_id'] ?? null, 'order_item_id' => null, 'coupon_id' => null,
					'type' => 'cashback_reversal', 'direction' => 'debit', 'amount' => $amount,
					'balance_before' => Money::decimal( $before ), 'balance_after' => Money::decimal( $after ),
					'currency' => $data['currency'] ?? get_woocommerce_currency(), 'status' => 'completed',
					'source' => $data['source'] ?? 'system', 'description' => $data['description'] ?? 'Cashback revoked after order cancellation',
					'reference' => $reference, 'parent_transaction_id' => $credit_transaction_id,
					'remaining_amount' => null, 'expires_at' => null, 'expiration_status' => 'not_applicable',
					'created_by' => get_current_user_id() ?: null, 'created_at' => $now, 'updated_at' => $now,
					'metadata' => wp_json_encode( $data['metadata'] ?? array(), JSON_UNESCAPED_UNICODE ),
				)
			);
			if ( false === $inserted ) {
				throw new RuntimeException( 'Wallet revocation ledger insert failed.' );
			}
			$debit_id = (int) $wpdb->insert_id;
			$credit_updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE $ledger SET remaining_amount=%s,expiration_status=%s,updated_at=%s WHERE id=%d",
					Money::decimal( $remaining ),
					0 === $remaining ? 'reversed' : 'active',
					$now,
					$credit_transaction_id
				)
			);
			if ( 1 !== $credit_updated ) {
				throw new RuntimeException( 'Cashback credit lot could not be revoked.' );
			}
			if ( false === $wpdb->insert(
				$allocations,
				array(
					'debit_transaction_id' => $debit_id,
					'credit_transaction_id' => $credit_transaction_id,
					'amount' => $amount,
					'created_at' => $now,
				)
			) ) {
				throw new RuntimeException( 'Cashback revocation allocation insert failed.' );
			}
			$wpdb->query( 'COMMIT' );
			do_action( 'wcscw_after_wallet_debit', $debit_id, $user_id, $amount );
			return $debit_id;
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		}
	}

	private function post( int $user_id, string $amount, string $direction, string $reference, array $data ): int {
		global $wpdb;
		$amount = wc_format_decimal( $amount, wc_get_price_decimals() );
		if ( $user_id <= 0 || Money::units( $amount ) <= 0 || ! in_array( $direction, array( 'credit', 'debit' ), true ) ) {
			throw new RuntimeException( 'Invalid ledger entry.' );
		}
		$wallets = Database::table( 'wallets' );
		$ledger  = Database::table( 'transactions' );
		$allocations_table = Database::table( 'wallet_allocations' );
		$now     = current_time( 'mysql', true );
		if ( 'debit' === $direction ) {
			Wallet_Migration::backfill_user( $user_id );
		}
		$wpdb->query( 'START TRANSACTION' );
		try {
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $ledger WHERE reference = %s", $reference ) );
			if ( $existing ) {
				$wpdb->query( 'COMMIT' );
				return (int) $existing;
			}
			$wpdb->query(
				$wpdb->prepare(
					"INSERT INTO $wallets (user_id,balance,pending_balance,status,currency,created_at,updated_at)
					VALUES (%d,0,0,'active',%s,%s,%s) ON DUPLICATE KEY UPDATE updated_at=VALUES(updated_at)",
					$user_id, get_woocommerce_currency(), $now, $now
				)
			);
			$wallet = $wpdb->get_row( $wpdb->prepare( "SELECT id,balance,status FROM $wallets WHERE user_id=%d FOR UPDATE", $user_id ), ARRAY_A );
			if ( ! $wallet || 'active' !== $wallet['status'] ) {
				throw new RuntimeException( 'Wallet is unavailable.' );
			}
			$before = Money::units( $wallet['balance'] );
			$due = Money::units(
				$wpdb->get_var(
					$wpdb->prepare(
						"SELECT COALESCE(SUM(remaining_amount),0) FROM $ledger WHERE user_id=%d AND direction='credit' AND remaining_amount>0 AND expires_at IS NOT NULL AND expires_at<=%s AND expiration_status IN ('active','consumed')",
						$user_id,
						$now
					)
				) ?? 0
			);
			$is_reserved_capture = 'debit' === $direction
				&& 'order_payment' === ( $data['type'] ?? '' )
				&& ! empty( $data['order_id'] )
				&& (bool) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM " . Database::table( 'wallet_reservations' ) . " WHERE order_id=%d AND user_id=%d AND status='wallet_reserved' AND amount>=%s LIMIT 1",
						(int) $data['order_id'],
						$user_id,
						$amount
					)
				);
			if ( 'debit' === $direction && ! $is_reserved_capture && Money::units( $amount ) > max( 0, $before - $due ) ) {
				throw new RuntimeException( 'Insufficient non-expired wallet balance.' );
			}
			$after  = 'credit' === $direction ? $before + Money::units( $amount ) : $before - Money::units( $amount );
			if ( $after < 0 ) {
				throw new RuntimeException( 'Insufficient wallet balance.' );
			}
			do_action( 'credit' === $direction ? 'wcscw_before_wallet_credit' : 'wcscw_before_wallet_debit', $user_id, $amount, $reference );
			$updated = $wpdb->query(
				$wpdb->prepare( "UPDATE $wallets SET balance=%s,updated_at=%s WHERE id=%d", Money::decimal( $after ), $now, $wallet['id'] )
			);
			if ( 1 !== $updated ) {
				throw new RuntimeException( 'Wallet update failed.' );
			}
			$expires_at = $data['expires_at'] ?? null;
			if ( 'credit' === $direction && ! $expires_at && 'yes' === Settings::get( 'wallet_expiry_enabled', 'no' ) && ( $data['type'] ?? 'cashback_credit' ) === 'cashback_credit' ) {
				$days = max( 1, absint( Settings::get( 'wallet_expiry_days', 365 ) ) );
				$basis = (string) Settings::get( 'wallet_expiry_basis', 'finalized' );
				$base = new \DateTimeImmutable( $now, new \DateTimeZone( 'UTC' ) );
				if ( 'created' === $basis && ! empty( $data['order_id'] ) ) {
					$order = wc_get_order( (int) $data['order_id'] );
					if ( $order?->get_date_created() ) {
						$base = \DateTimeImmutable::createFromInterface( $order->get_date_created() )->setTimezone( new \DateTimeZone( 'UTC' ) );
					}
				}
				[ $hour, $minute ] = array_map( 'intval', explode( ':', (string) Settings::get( 'wallet_expiry_hour', '23:59' ) ) );
				$local_expiry = $base->setTimezone( wp_timezone() )->modify( '+' . $days . ' days' )->setTime( $hour, $minute, 59 );
				$expires_at = $local_expiry->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
			$inserted = $wpdb->insert(
				$ledger,
				array(
					'uuid' => wp_generate_uuid4(), 'wallet_id' => $wallet['id'], 'user_id' => $user_id,
					'order_id' => $data['order_id'] ?? null, 'order_item_id' => $data['order_item_id'] ?? null,
					'coupon_id' => $data['coupon_id'] ?? null, 'type' => $data['type'] ?? ( 'credit' === $direction ? 'cashback_credit' : 'wallet_debit' ),
					'direction' => $direction, 'amount' => $amount, 'balance_before' => Money::decimal( $before ),
					'balance_after' => Money::decimal( $after ), 'currency' => $data['currency'] ?? get_woocommerce_currency(),
					'status' => 'completed', 'source' => $data['source'] ?? 'system', 'description' => $data['description'] ?? '',
					'reference' => $reference, 'parent_transaction_id' => $data['parent_transaction_id'] ?? null,
					'remaining_amount' => 'credit' === $direction ? $amount : null,
					'expires_at' => 'credit' === $direction ? $expires_at : null,
					'expiration_status' => 'credit' === $direction ? ( $expires_at ? 'active' : 'no_expiry' ) : 'not_applicable',
					'created_by' => get_current_user_id() ?: null, 'created_at' => $now, 'updated_at' => $now,
					'metadata' => wp_json_encode( $data['metadata'] ?? array(), JSON_UNESCAPED_UNICODE ),
				)
			);
			if ( false === $inserted ) {
				throw new RuntimeException( 'Ledger insert failed.' );
			}
			$id = (int) $wpdb->insert_id;
			if ( 'debit' === $direction ) {
				$preferred_credit_id = absint( $data['preferred_credit_id'] ?? 0 );
				$lots = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT id,remaining_amount,expires_at FROM $ledger WHERE user_id=%d AND direction='credit' AND status='completed' AND remaining_amount>0 AND (expires_at IS NULL OR expires_at>%s OR %d=1) ORDER BY (id=%d) DESC,expires_at IS NULL ASC,expires_at ASC,id ASC FOR UPDATE",
						$user_id,
						$now,
						$is_reserved_capture ? 1 : 0,
						$preferred_credit_id
					),
					ARRAY_A
				);
				$allocation = Fifo_Allocator::allocate(
					array_map(
						static fn( array $lot ): array => array(
							'id' => (int) $lot['id'],
							'remaining' => Money::units( $lot['remaining_amount'] ),
							'expires_at' => $lot['expires_at'] ?: null,
						),
						$lots
					),
					Money::units( $amount )
				);
				if ( $allocation['unallocated'] > 0 ) {
					throw new RuntimeException( 'Credit allocation could not cover the wallet debit.' );
				}
				foreach ( $allocation['allocations'] as $item ) {
					$lot_updated = $wpdb->query(
						$wpdb->prepare(
							"UPDATE $ledger SET expiration_status=IF(remaining_amount<=%s,'consumed',expiration_status),remaining_amount=remaining_amount-%s,updated_at=%s WHERE id=%d AND remaining_amount>=%s",
							Money::decimal( $item['amount'] ),
							Money::decimal( $item['amount'] ),
							$now,
							$item['credit_id'],
							Money::decimal( $item['amount'] )
						)
					);
					if ( 1 !== $lot_updated ) {
						throw new RuntimeException( 'Credit lot allocation update failed.' );
					}
					$allocation_inserted = $wpdb->insert(
						$allocations_table,
						array(
							'debit_transaction_id' => $id,
							'credit_transaction_id' => $item['credit_id'],
							'amount' => Money::decimal( $item['amount'] ),
							'created_at' => $now,
						)
					);
					if ( false === $allocation_inserted ) {
						throw new RuntimeException( 'Wallet allocation insert failed.' );
					}
				}
			}
			$wpdb->query( 'COMMIT' );
			do_action( 'credit' === $direction ? 'wcscw_after_wallet_credit' : 'wcscw_after_wallet_debit', $id, $user_id, $amount );
			return $id;
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		}
	}
}
