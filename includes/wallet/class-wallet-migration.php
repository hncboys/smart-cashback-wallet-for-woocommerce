<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Wallet;

use RuntimeException;
use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Money;

/**
 * Resumable per-user reconstruction of legacy credit lots.
 */
final class Wallet_Migration {
	public static function backfill_user( int $user_id ): bool {
		global $wpdb;
		$ledger = Database::table( 'transactions' );
		$allocations = Database::table( 'wallet_allocations' );
		$needs_backfill = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM $ledger WHERE user_id=%d AND direction='credit' AND remaining_amount IS NULL LIMIT 1",
				$user_id
			)
		);
		if ( ! $needs_backfill ) {
			return false;
		}
		$lock = 'wcscw_expiry_backfill_' . $user_id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,5)', $lock ) ) ) {
			throw new RuntimeException( 'Wallet migration lock is unavailable.' );
		}
		$wpdb->query( 'START TRANSACTION' );
		try {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id,direction,amount,remaining_amount,created_at FROM $ledger WHERE user_id=%d AND status='completed' ORDER BY created_at ASC,id ASC FOR UPDATE",
					$user_id
				),
				ARRAY_A
			);
			$existing = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT debit_transaction_id,credit_transaction_id,amount FROM $allocations WHERE debit_transaction_id IN (SELECT id FROM $ledger WHERE user_id=%d)",
					$user_id
				),
				ARRAY_A
			);
			$allocated_by_debit = array();
			$allocated_by_credit = array();
			foreach ( $existing as $allocation ) {
				$debit_id = (int) $allocation['debit_transaction_id'];
				$credit_id = (int) $allocation['credit_transaction_id'];
				$units = Money::units( $allocation['amount'] );
				$allocated_by_debit[ $debit_id ] = ( $allocated_by_debit[ $debit_id ] ?? 0 ) + $units;
				$allocated_by_credit[ $credit_id ] = ( $allocated_by_credit[ $credit_id ] ?? 0 ) + $units;
			}
			$lots = array();
			foreach ( $rows as $row ) {
				$id = (int) $row['id'];
				if ( 'credit' === $row['direction'] ) {
					$lots[ $id ] = max( 0, Money::units( $row['amount'] ) - ( $allocated_by_credit[ $id ] ?? 0 ) );
					continue;
				}
				$required = max( 0, Money::units( $row['amount'] ) - ( $allocated_by_debit[ $id ] ?? 0 ) );
				foreach ( $lots as $credit_id => $remaining ) {
					if ( $required <= 0 ) {
						break;
					}
					$take = min( $remaining, $required );
					if ( $take <= 0 ) {
						continue;
					}
					$wpdb->query(
						$wpdb->prepare(
							"INSERT IGNORE INTO $allocations (debit_transaction_id,credit_transaction_id,amount,created_at) VALUES (%d,%d,%s,%s)",
							$id,
							$credit_id,
							Money::decimal( $take ),
							current_time( 'mysql', true )
						)
					);
					$lots[ $credit_id ] -= $take;
					$required -= $take;
				}
			}
			foreach ( $lots as $credit_id => $remaining ) {
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE $ledger SET remaining_amount=%s,expiration_status=IF(expires_at IS NULL,'legacy_no_expiry','active'),updated_at=%s WHERE id=%d AND remaining_amount IS NULL",
						Money::decimal( $remaining ),
						current_time( 'mysql', true ),
						$credit_id
					)
				);
			}
			$wpdb->query( 'COMMIT' );
			return true;
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function run_batch( int $limit = 50 ): int {
		global $wpdb;
		$ledger = Database::table( 'transactions' );
		$user_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT user_id FROM $ledger WHERE direction='credit' AND remaining_amount IS NULL ORDER BY user_id ASC LIMIT %d",
				max( 1, min( 200, $limit ) )
			)
		);
		foreach ( $user_ids as $user_id ) {
			self::backfill_user( (int) $user_id );
		}
		return count( $user_ids );
	}
}
