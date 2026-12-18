<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Wallet;

use RuntimeException;
use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Logger;
use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Message_Registry;

final class Expiration_Service {
	private const EXPIRY_ACTION = 'wcscw_expire_wallet_credits';
	private const BACKFILL_ACTION = 'wcscw_backfill_wallet_lots';
	private const GROUP = 'wcscw-wallet-expiry';
	private const SCHEDULE_CHECK_TRANSIENT = 'wcscw_schedule_check_wallet_expiration';

	public function register(): void {
		add_action( 'woocommerce_before_cart', array( $this, 'cart_notice' ) );
		add_filter( 'render_block_woocommerce/cart', array( $this, 'cart_block' ) );
		add_action( self::EXPIRY_ACTION, array( $this, 'run' ) );
		add_action( self::BACKFILL_ACTION, array( $this, 'backfill' ) );
		add_action( 'action_scheduler_init', array( $this, 'schedule_actions' ) );
		add_action( 'init', array( $this, 'schedule_fallback' ), 20 );
	}

	public function cart_notice(): void {
		echo $this->cart_block( '' ); // Escaped notice markup.
	}

	public function cart_block( string $content ): string {
		$user = get_current_user_id();
		if ( ! $user || is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ! WC()->cart || WC()->cart->is_empty() || is_feed() || is_preview() ) {
			return $content;
		}
		global $wpdb;
		$ledger = Database::table( 'transactions' );
		// Catch up if the scheduled worker has not run yet. Reuse its locks and reservation checks.
		$due = $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM $ledger WHERE user_id=%d AND direction='credit' AND expiration_status IN ('active','consumed')
			AND remaining_amount>0 AND expires_at<=%s ORDER BY expires_at,id LIMIT 10",
			$user, current_time( 'mysql', true )
		) );
		foreach ( $due as $id ) {
			try {
				$this->expire_credit( (int) $id );
			} catch ( \Throwable $error ) {
				Logger::log( 'error', 'Cart expiration failed: ' . $error->getMessage(), array( 'credit_transaction_id' => $id ) );
				break;
			}
		}
		$key = $wpdb->prefix . 'wcscw_seen_expiration';
		$seen = (int) get_user_meta( $user, $key, true );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT MAX(id) last_id,SUM(amount) amount FROM $ledger WHERE user_id=%d AND id>%d
			AND direction='debit' AND type='expiration' AND status='completed'",
			$user, $seen
		), ARRAY_A );
		if ( empty( $row['last_id'] ) || Money::units( $row['amount'] ) <= 0 ) {
			return $content;
		}
		$message = Message_Registry::render( 'wallet_missed_credit', array( 'cashback_amount' => wp_strip_all_tags( wc_price( $row['amount'] ) ) ) );
		$claimed = $seen ? update_user_meta( $user, $key, $row['last_id'], $seen ) : add_user_meta( $user, $key, $row['last_id'], true );
		return $claimed && $message ? '<div class="woocommerce-info" role="status">' . esc_html( $message ) . '</div>' . $content : $content;
	}

	public function schedule_actions(): void {
		if ( get_transient( self::SCHEDULE_CHECK_TRANSIENT ) ) {
			return;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$expiry_scheduled = (bool) as_has_scheduled_action( self::EXPIRY_ACTION, array(), self::GROUP );
		if ( ! $expiry_scheduled ) {
			$expiry_scheduled = (bool) as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::EXPIRY_ACTION, array(), self::GROUP, true );
		}
		$backfill_status = get_option( 'wcscw_wallet_backfill_status', array() );
		$backfill_scheduled = is_array( $backfill_status ) && ! empty( $backfill_status['complete'] );
		if ( ! $backfill_scheduled ) {
			$backfill_scheduled = (bool) as_has_scheduled_action( self::BACKFILL_ACTION, array(), self::GROUP );
			if ( ! $backfill_scheduled ) {
				$backfill_scheduled = (bool) as_schedule_single_action( time() + 30, self::BACKFILL_ACTION, array(), self::GROUP, true );
			}
		}
		if ( $expiry_scheduled && $backfill_scheduled ) {
			set_transient( self::SCHEDULE_CHECK_TRANSIENT, 1, HOUR_IN_SECONDS );
		}
	}

	public function schedule_fallback(): void {
		if ( did_action( 'action_scheduler_init' ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::EXPIRY_ACTION ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::EXPIRY_ACTION );
		}
		if ( ! wp_next_scheduled( self::BACKFILL_ACTION ) ) {
			wp_schedule_single_event( time() + 30, self::BACKFILL_ACTION );
		}
	}

	public function backfill(): void {
		$count = Wallet_Migration::run_batch( 50 );
		update_option(
			'wcscw_wallet_backfill_status',
			array( 'last_batch' => $count, 'updated_at' => current_time( 'mysql', true ), 'complete' => $count < 50 ),
			false
		);
		if ( 50 === $count ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 10, self::BACKFILL_ACTION, array(), self::GROUP, true );
			} else {
				wp_schedule_single_event( time() + 10, self::BACKFILL_ACTION );
			}
		}
	}

	public function run(): int {
		global $wpdb;
		$ledger = Database::table( 'transactions' );
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM $ledger WHERE direction='credit' AND expiration_status IN ('active','consumed') AND remaining_amount>0 AND expires_at IS NOT NULL AND expires_at<=%s ORDER BY expires_at ASC,id ASC LIMIT 100",
				current_time( 'mysql', true )
			)
		);
		$expired = 0;
		foreach ( $ids as $credit_id ) {
			try {
				$expired += $this->expire_credit( (int) $credit_id ) ? 1 : 0;
			} catch ( \Throwable $error ) {
				Logger::log( 'error', 'Wallet credit expiration failed: ' . $error->getMessage(), array( 'credit_transaction_id' => (int) $credit_id ) );
			}
		}
		if ( 100 === count( $ids ) ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 300, self::EXPIRY_ACTION, array(), self::GROUP, true );
			} elseif ( ! wp_next_scheduled( self::EXPIRY_ACTION, array( 'continuation' ) ) ) {
				wp_schedule_single_event( time() + 300, self::EXPIRY_ACTION, array( 'continuation' ) );
			}
		}
		return $expired;
	}

	public function expire_credit( int $credit_id ): bool {
		global $wpdb;
		$ledger = Database::table( 'transactions' );
		$wallets = Database::table( 'wallets' );
		$allocations = Database::table( 'wallet_allocations' );
		$reference = 'wallet-expiration-credit-' . $credit_id;
		$lock = 'wcscw_expire_credit_' . $credit_id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,5)', $lock ) ) ) {
			throw new RuntimeException( 'Wallet expiration lock is unavailable.' );
		}
		$wpdb->query( 'START TRANSACTION' );
		try {
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $ledger WHERE reference=%s", $reference ) );
			if ( $existing ) {
				$wpdb->query( 'COMMIT' );
				return false;
			}
			$credit_hint = $wpdb->get_row(
				$wpdb->prepare( "SELECT wallet_id FROM $ledger WHERE id=%d AND direction='credit'", $credit_id ),
				ARRAY_A
			);
			if ( ! $credit_hint ) {
				$wpdb->query( 'COMMIT' );
				return false;
			}
			// Keep the global financial lock order consistent with Balance_Service: wallet, then credit lots.
			$wallet = $wpdb->get_row( $wpdb->prepare( "SELECT id,balance FROM $wallets WHERE id=%d FOR UPDATE", $credit_hint['wallet_id'] ), ARRAY_A );
			if ( ! $wallet ) {
				throw new RuntimeException( 'Wallet for expiring credit is missing.' );
			}
			$credit = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM $ledger WHERE id=%d AND direction='credit' FOR UPDATE",
					$credit_id
				),
				ARRAY_A
			);
			if ( ! $credit || ! in_array( $credit['expiration_status'], array( 'active', 'consumed' ), true ) || Money::units( $credit['remaining_amount'] ) <= 0 || ! $credit['expires_at'] || $credit['expires_at'] > current_time( 'mysql', true ) ) {
				$wpdb->query( 'COMMIT' );
				return false;
			}
			$reserved = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(amount),0) FROM " . Database::table( 'wallet_reservations' ) . " WHERE wallet_id=%d AND status='wallet_reserved'",
					$wallet['id']
				)
			);
			if ( Money::units( $wallet['balance'] ) - Money::units( $reserved ?? 0 ) < Money::units( $credit['remaining_amount'] ) ) {
				$wpdb->query( 'COMMIT' );
				return false;
			}
			$amount_units = min( Money::units( $credit['remaining_amount'] ), Money::units( $wallet['balance'] ) );
			if ( $amount_units <= 0 ) {
				throw new RuntimeException( 'Expiring credit has no wallet balance coverage.' );
			}
			$now = current_time( 'mysql', true );
			$after = Money::units( $wallet['balance'] ) - $amount_units;
			$wallet_updated = $wpdb->query( $wpdb->prepare( "UPDATE $wallets SET balance=%s,updated_at=%s WHERE id=%d", Money::decimal( $after ), $now, $wallet['id'] ) );
			if ( 1 !== $wallet_updated ) {
				throw new RuntimeException( 'Wallet expiration balance update failed.' );
			}
			$debit_inserted = $wpdb->insert(
				$ledger,
				array(
					'uuid' => wp_generate_uuid4(), 'wallet_id' => $wallet['id'], 'user_id' => $credit['user_id'],
					'order_id' => $credit['order_id'], 'type' => 'expiration', 'direction' => 'debit',
					'amount' => Money::decimal( $amount_units ), 'balance_before' => $wallet['balance'],
					'balance_after' => Money::decimal( $after ), 'currency' => $credit['currency'],
					'status' => 'completed', 'source' => 'expiration', 'description' => 'Wallet credit expired',
					'reference' => $reference, 'parent_transaction_id' => $credit_id,
					'expiration_status' => 'not_applicable', 'created_at' => $now, 'updated_at' => $now,
					'metadata' => wp_json_encode( array( 'expired_credit_id' => $credit_id ), JSON_UNESCAPED_UNICODE ),
				)
			);
			if ( false === $debit_inserted ) {
				throw new RuntimeException( 'Wallet expiration ledger insert failed.' );
			}
			$debit_id = (int) $wpdb->insert_id;
			$allocation_inserted = $wpdb->insert(
				$allocations,
				array(
					'debit_transaction_id' => $debit_id,
					'credit_transaction_id' => $credit_id,
					'amount' => Money::decimal( $amount_units ),
					'created_at' => $now,
				)
			);
			if ( false === $allocation_inserted ) {
				throw new RuntimeException( 'Wallet expiration allocation insert failed.' );
			}
			$credit_updated = $wpdb->update(
				$ledger,
				array( 'remaining_amount' => '0', 'expiration_status' => 'expired', 'expired_at' => $now, 'updated_at' => $now ),
				array( 'id' => $credit_id, 'expiration_status' => $credit['expiration_status'] )
			);
			if ( 1 !== $credit_updated ) {
				throw new RuntimeException( 'Wallet expiration credit update failed.' );
			}
			$wpdb->query( 'COMMIT' );
			do_action( 'wcscw_wallet_credit_expired', $credit_id, (int) $credit['user_id'], Money::decimal( $amount_units ) );
			return true;
		} catch ( \Throwable $error ) {
			$wpdb->query( 'ROLLBACK' );
			throw $error;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}
