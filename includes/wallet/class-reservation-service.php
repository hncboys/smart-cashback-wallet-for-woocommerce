<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Wallet;

use RuntimeException;
use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Money;

/**
 * Atomic wallet reservation lifecycle for split payments.
 */
final class Reservation_Service {
	public function __construct( private readonly Balance_Service $wallet ) {}

	public function available( int $user_id ): string {
		global $wpdb;
		$balance  = Money::units( $this->wallet->balance( $user_id ) );
		$reserved = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(amount),0) FROM ' . Database::table( 'wallet_reservations' ) . " WHERE user_id=%d AND status='wallet_reserved'",
				$user_id
			)
		);
		return Money::decimal( max( 0, $balance - Money::units( $reserved ?? 0 ) ) );
	}

	public function reserve( int $user_id, int $order_id, string $amount, string $currency ): int {
		global $wpdb;
		$amount_units = Money::units( $amount );
		if ( $user_id <= 0 || $order_id <= 0 || $amount_units <= 0 ) {
			throw new RuntimeException( 'Invalid wallet reservation.' );
		}
		$table     = Database::table( 'wallet_reservations' );
		$wallets   = Database::table( 'wallets' );
		$reference = 'wallet-reserve-order-' . $order_id;
		$wpdb->query( 'START TRANSACTION' );
		try {
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id,amount,status FROM $table WHERE reference=%s FOR UPDATE", $reference ), ARRAY_A );
			if ( $existing ) {
				if ( Money::units( $existing['amount'] ) !== $amount_units ) {
					throw new RuntimeException( 'Reservation amount mismatch.' );
				}
				$wpdb->query( 'COMMIT' );
				return (int) $existing['id'];
			}
			$wallet = $wpdb->get_row( $wpdb->prepare( "SELECT id,balance,status FROM $wallets WHERE user_id=%d FOR UPDATE", $user_id ), ARRAY_A );
			if ( ! $wallet || 'active' !== $wallet['status'] ) {
				throw new RuntimeException( 'Wallet is unavailable.' );
			}
			$reserved = $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount),0) FROM $table WHERE wallet_id=%d AND status='wallet_reserved'", $wallet['id'] ) );
			$expired_due = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(remaining_amount),0) FROM " . Database::table( 'transactions' ) . " WHERE wallet_id=%d AND direction='credit' AND expiration_status IN ('active','consumed') AND remaining_amount>0 AND expires_at IS NOT NULL AND expires_at<=%s",
					$wallet['id'],
					current_time( 'mysql', true )
				)
			);
			if ( Money::units( $wallet['balance'] ) - Money::units( $reserved ?? 0 ) - Money::units( $expired_due ?? 0 ) < $amount_units ) {
				throw new RuntimeException( 'Insufficient available wallet balance.' );
			}
			$now = current_time( 'mysql', true );
			$ok  = $wpdb->insert(
				$table,
				array(
					'uuid' => wp_generate_uuid4(), 'wallet_id' => $wallet['id'], 'user_id' => $user_id,
					'order_id' => $order_id, 'amount' => Money::decimal( $amount_units ), 'currency' => $currency,
					'status' => 'wallet_reserved', 'reference' => $reference,
					'expires_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ),
					'created_at' => $now, 'updated_at' => $now, 'metadata' => '{}',
				)
			);
			if ( false === $ok ) {
				throw new RuntimeException( 'Reservation insert failed.' );
			}
			$id = (int) $wpdb->insert_id;
			$wpdb->query( 'COMMIT' );
			return $id;
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		}
	}

	public function capture( int $order_id ): int {
		global $wpdb;
		$table = Database::table( 'wallet_reservations' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE order_id=%d", $order_id ), ARRAY_A );
		if ( ! $row ) {
			return 0;
		}
		if ( 'wallet_captured' === $row['status'] ) {
			return (int) $row['transaction_id'];
		}
		if ( 'wallet_reserved' !== $row['status'] ) {
			throw new RuntimeException( 'Reservation is not capturable.' );
		}
		$transaction = $this->wallet->debit(
			(int) $row['user_id'],
			(string) $row['amount'],
			'wallet-capture-order-' . $order_id,
			array( 'order_id' => $order_id, 'type' => 'order_payment', 'currency' => $row['currency'], 'source' => 'checkout' )
		);
		$updated = $wpdb->update( $table, array( 'status' => 'wallet_captured', 'transaction_id' => $transaction, 'captured_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $row['id'], 'status' => 'wallet_reserved' ) );
		if ( 1 !== $updated ) {
			$current = $wpdb->get_row( $wpdb->prepare( "SELECT status,transaction_id FROM $table WHERE id=%d", $row['id'] ), ARRAY_A );
			if ( ! $current || 'wallet_captured' !== $current['status'] ) {
				throw new RuntimeException( 'Reservation capture state update failed.' );
			}
			return (int) $current['transaction_id'];
		}
		return $transaction;
	}

	public function release( int $order_id ): bool {
		global $wpdb;
		$updated = $wpdb->update(
			Database::table( 'wallet_reservations' ),
			array( 'status' => 'wallet_released', 'released_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ) ),
			array( 'order_id' => $order_id, 'status' => 'wallet_reserved' )
		);
		return false !== $updated;
	}

	public function refund( int $order_id, int $refund_id, string $amount ): int {
		global $wpdb;
		$lock = 'wcscw_wallet_refund_' . $order_id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,5)', $lock ) ) ) {
			throw new RuntimeException( 'Wallet refund lock is unavailable.' );
		}
		try {
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'wallet_reservations' ) . " WHERE order_id=%d AND status='wallet_captured'", $order_id ), ARRAY_A );
		if ( ! $row || Money::units( $amount ) <= 0 ) {
			return 0;
		}
		$refunded = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount),0) FROM " . Database::table( 'transactions' ) . " WHERE order_id=%d AND type='refund_credit' AND parent_transaction_id=%d AND status='completed'",
				$order_id,
				$row['transaction_id']
			)
		);
		$remaining = max( 0, Money::units( $row['amount'] ) - Money::units( $refunded ?? 0 ) );
		$amount    = Money::decimal( min( $remaining, Money::units( $amount ) ) );
		if ( Money::units( $amount ) <= 0 ) {
			return 0;
		}
		return $this->wallet->credit(
			(int) $row['user_id'],
			$amount,
			'wallet-refund-' . $refund_id,
			array( 'order_id' => $order_id, 'type' => 'refund_credit', 'currency' => $row['currency'], 'parent_transaction_id' => $row['transaction_id'], 'source' => 'refund' )
		);
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public function release_expired(): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$table = Database::table( 'wallet_reservations' );
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id,order_id FROM $table WHERE status='wallet_reserved' AND expires_at IS NOT NULL AND expires_at<=%s LIMIT 100", $now ),
			ARRAY_A
		);
		$released = 0;
		foreach ( $rows as $row ) {
			$order = wc_get_order( (int) $row['order_id'] );
			if ( $order && ! in_array( $order->get_status(), array( 'failed', 'cancelled', 'trash' ), true ) ) {
				continue;
			}
			$updated = $wpdb->update(
				$table,
				array( 'status' => 'wallet_released', 'released_at' => $now, 'updated_at' => $now ),
				array( 'id' => $row['id'], 'status' => 'wallet_reserved' )
			);
			$released += 1 === $updated ? 1 : 0;
		}
		return $released;
	}
}
