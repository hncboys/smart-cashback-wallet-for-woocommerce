<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Cashback;

use WC_Order;
use SaeedGholami\WCSmartCashback\Coupon\Guest_Coupon;
use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Logger;
use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Wallet\Balance_Service;
use SaeedGholami\WCSmartCashback\Identity\Guest_Profile;

final class Order_Processor {
	private const RELEASE_ACTION = 'wcscw_release_pending_cashback';

	public function __construct(
		private readonly Calculator $calculator,
		private readonly Rule_Engine $rules,
		private readonly Balance_Service $wallet,
		private readonly Guest_Coupon $guest_coupon,
		private readonly Guest_Profile $guest_profile
	) {}

	public function on_status_changed( $order_id, $from, $to, $order = null ): void {
		try {
			if ( ! $order instanceof WC_Order ) {
				$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : false;
			}
			if ( ! $order instanceof WC_Order ) {
				Logger::log( 'warning', 'Cashback status hook received an invalid order.', array( 'order_id' => absint( $order_id ) ) );
				return;
			}
			$to = Order_Status_Gate::normalize( (string) $to );
			if ( 'on-hold' === $to ) {
				$this->prepare( $order );
				return;
			}
			if ( in_array( $to, array( 'processing', 'completed' ), true ) ) {
				$this->prepare( $order );
				$this->finalize( $order );
				return;
			}
			if ( Release_Policy::must_invalidate( $to ) ) {
				$this->invalidate( $order );
			}
		} catch ( \Throwable $error ) {
			try {
				Logger::log( 'error', 'Cashback order-status hook failed: ' . $error->getMessage(), array( 'order_id' => absint( $order_id ), 'to' => (string) $to ) );
			} catch ( \Throwable $logging_error ) {
				// An order status update must never fail because diagnostic logging is unavailable.
			}
		}
	}

	public function release_pending( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( $order && $order->has_status( array( 'processing', 'completed' ) ) ) {
			$this->finalize( $order );
		}
	}

	public function prepare_by_id( $order_id ): void {
		try {
			$order = wc_get_order( absint( $order_id ) );
			if ( $order instanceof WC_Order && $order->has_status( array( 'on-hold', 'processing', 'completed' ) ) ) {
				$this->prepare( $order );
				$this->finalize( $order );
			}
		} catch ( \Throwable $error ) {
			try {
				Logger::log( 'error', 'Cashback payment preparation failed: ' . $error->getMessage(), array( 'order_id' => absint( $order_id ) ) );
			} catch ( \Throwable $logging_error ) {
				// Payment completion must remain available when diagnostic logging fails.
			}
		}
	}

	/**
	 * Persist the immutable calculation snapshot as soon as checkout creates the order.
	 *
	 * The credit/coupon is intentionally not issued here. That remains the job of
	 * process() once the configured order status has been reached.
	 */
	public function create_pending_snapshot( WC_Order $order ): void {
		if ( $order->has_status( array( 'processing', 'completed' ) ) ) {
			$this->prepare( $order );
		}
	}

	/** Prepare an immutable, non-spendable cashback artifact at payment success. */
	public function prepare( WC_Order $order ): void {
		if ( ! $order->has_status( array( 'on-hold', 'processing', 'completed' ) ) ) {
			return;
		}
		global $wpdb;
		$table = Database::table( 'order_cashbacks' );
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE order_id=%d", $order->get_id() ), ARRAY_A );
		if ( $existing ) {
			return;
		}
		$lock = 'wcscw_order_' . $order->get_id();
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,5)', $lock ) ) ) {
			Logger::log( 'warning', 'Cashback preparation lock unavailable for order ' . $order->get_id() );
			return;
		}
		try {
			if ( ! $order->has_status( array( 'on-hold', 'processing', 'completed' ) ) ) {
				return;
			}
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE order_id=%d", $order->get_id() ), ARRAY_A );
			if ( $existing ) {
				return;
			}
			$snapshot = $this->calculate_order( $order );
			if ( ! $snapshot ) {
				$order->delete_meta_data( '_wcscw_cashback_prepare_error' );
				$order->update_meta_data( '_wcscw_cashback_prepare_state', 'not_eligible' );
				$order->save_meta_data();
				return;
			}
			$now = current_time( 'mysql', true );
			$inserted = $wpdb->insert(
				$table,
				array(
					'order_id'            => $order->get_id(),
					'user_id'             => $order->get_user_id() ?: null,
					'customer_type'       => $order->get_user_id() ? 'member' : 'guest',
					'gross_order_amount'  => $order->get_total(),
					'eligible_amount'     => $snapshot['result']['eligible_amount'],
					'cashback_amount'     => $snapshot['result']['amount'],
					'currency'            => $order->get_currency(),
					'rule_snapshot'       => wp_json_encode( $snapshot['components'], JSON_UNESCAPED_UNICODE ),
					'calculation_details' => wp_json_encode( $snapshot['result'], JSON_UNESCAPED_UNICODE ),
					'status'              => 'pending_activation',
					'required_status'     => Release_Policy::required_status( (string) Settings::get( 'credit_status', 'processing' ) ),
					'created_at'          => $now,
					'updated_at'          => $now,
				)
			);
			if ( false === $inserted ) {
				throw new \RuntimeException( 'Pending cashback snapshot could not be stored.' );
			}
			$cashback_id = (int) $wpdb->insert_id;
			if ( ! $order->get_user_id() ) {
				$profile_id = $this->guest_profile->upsert_from_order( $order );
				$expiry_days = Expiry_Resolver::component_days( $snapshot['result'] );
				$coupon = $this->guest_coupon->create_pending( $order, $snapshot['result']['amount'], $cashback_id, $expiry_days );
				$wpdb->update(
					$table,
					array(
						'guest_profile_id' => $profile_id ?: null,
						'coupon_id' => $coupon->get_id(),
						'coupon_code' => $coupon->get_code(),
						'coupon_status' => 'pending',
						'updated_at' => $now,
					),
					array( 'id' => $cashback_id )
				);
			}
			$order->update_meta_data( '_wcscw_cashback_amount', $snapshot['result']['amount'] );
			$order->update_meta_data( '_wcscw_cashback_snapshot', wp_json_encode( $snapshot['result'], JSON_UNESCAPED_UNICODE ) );
			$order->delete_meta_data( '_wcscw_cashback_prepare_error' );
			$order->delete_meta_data( '_wcscw_cashback_prepare_state' );
			$order->save_meta_data();
			do_action( 'wcscw_cashback_snapshot_created', $order->get_id(), $cashback_id );
		} catch ( \Throwable $error ) {
			try {
				$order->update_meta_data( '_wcscw_cashback_prepare_error', sanitize_text_field( $error->getMessage() ) );
				$order->update_meta_data( '_wcscw_cashback_prepare_state', 'failed' );
				$order->save_meta_data();
			} catch ( \Throwable $meta_error ) {
				// The original calculation failure is logged below.
			}
			Logger::log( 'error', 'Pending cashback snapshot failed: ' . $error->getMessage(), array( 'order_id' => $order->get_id() ) );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Backward-compatible entry point that follows the configured release milestone. */
	public function process( WC_Order $order ): void {
		if ( $order->has_status( array( 'processing', 'completed' ) ) ) {
			$this->prepare( $order );
			$this->finalize( $order );
		} elseif ( $order->has_status( array( 'on-hold', 'processing' ) ) ) {
			$this->prepare( $order );
		}
	}

	public function finalize( WC_Order $order ): void {
		global $wpdb;
		$table = Database::table( 'order_cashbacks' );
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE order_id=%d", $order->get_id() ), ARRAY_A );
		$required_status = Release_Policy::required_status( (string) ( $existing['required_status'] ?? Settings::get( 'credit_status', 'processing' ) ) );
		if ( ! Release_Policy::can_release( $order->get_status(), $required_status ) ) {
			return;
		}
		if ( ! $existing || in_array( $existing['status'], array( 'credited', 'coupon_created', 'partially_reversed', 'reversed', 'expired', 'cancelled', 'failed' ), true ) ) {
			return;
		}
		$lock = 'wcscw_order_' . $order->get_id();
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,5)', $lock ) ) ) {
			Logger::log( 'warning', 'Cashback lock unavailable for order ' . $order->get_id() );
			return;
		}
		try {
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE order_id=%d", $order->get_id() ), ARRAY_A );
			$required_status = Release_Policy::required_status( (string) ( $existing['required_status'] ?? Settings::get( 'credit_status', 'processing' ) ) );
			if ( ! Release_Policy::can_release( $order->get_status(), $required_status ) ) {
				return;
			}
			if ( ! $existing || in_array( $existing['status'], array( 'credited', 'coupon_created', 'partially_reversed', 'reversed', 'expired', 'cancelled', 'failed' ), true ) ) {
				return;
			}
			$now = current_time( 'mysql', true );
			if ( 'pending_holding_period' === $existing['status'] ) {
				if ( empty( $existing['available_at'] ) || $existing['available_at'] > $now ) {
					return;
				}
			} elseif ( 'pending_activation' === $existing['status'] ) {
				$holding_days = max( 0, absint( Settings::get( 'cashback_holding_days', 0 ) ) );
				if ( $holding_days > 0 ) {
					$available_at = gmdate( 'Y-m-d H:i:s', time() + $holding_days * DAY_IN_SECONDS );
					$updated = $wpdb->update(
						$table,
						array( 'status' => 'pending_holding_period', 'available_at' => $available_at, 'updated_at' => $now ),
						array( 'id' => $existing['id'] )
					);
					if ( false === $updated ) {
						throw new \RuntimeException( 'Cashback holding period could not be stored.' );
					}
					$timestamp = strtotime( $available_at . ' UTC' ) ?: time() + $holding_days * DAY_IN_SECONDS;
					if ( function_exists( 'as_schedule_single_action' ) ) {
						as_schedule_single_action( $timestamp, self::RELEASE_ACTION, array( $order->get_id() ), 'wcscw-cashback', true );
					} elseif ( ! wp_next_scheduled( self::RELEASE_ACTION, array( $order->get_id() ) ) ) {
						wp_schedule_single_event( $timestamp, self::RELEASE_ACTION, array( $order->get_id() ) );
					}
					return;
				}
			}
			$result      = json_decode( (string) $existing['calculation_details'], true, 512, JSON_THROW_ON_ERROR );
			$cashback_id = (int) $existing['id'];
			$expiry_days = Expiry_Resolver::component_days( $result );
			if ( $order->get_user_id() ) {
				$expires_at  = $expiry_days ? $this->wallet_expiry_at( $expiry_days, $now ) : null;
				$transaction = $this->wallet->credit(
					(int) $order->get_user_id(),
					$result['amount'],
					'cashback:order:' . $order->get_id(),
					array(
						'order_id'   => $order->get_id(),
						'currency'   => $order->get_currency(),
						'type'       => 'cashback_credit',
						'expires_at' => $expires_at,
						'description' => 'Order cashback',
					)
				);
				$wpdb->update( $table, array( 'status' => 'credited', 'wallet_transaction_id' => $transaction, 'processed_at' => $now, 'updated_at' => $now ), array( 'id' => $cashback_id ) );
			} else {
				$coupon = $this->guest_coupon->activate( $order, $expiry_days );
				$expires    = $coupon->get_date_expires();
				$wpdb->update(
					$table,
					array(
						'status' => 'coupon_created',
						'coupon_id' => $coupon->get_id(), 'coupon_code' => $coupon->get_code(),
						'coupon_status' => 'active', 'coupon_issued_at' => $now,
						'coupon_expires_at' => $expires ? gmdate( 'Y-m-d H:i:s', $expires->getTimestamp() ) : null,
						'processed_at' => $now, 'updated_at' => $now,
					),
					array( 'id' => $cashback_id )
				);
			}
			$order->update_meta_data( '_wcscw_cashback_amount', $result['amount'] );
			$order->update_meta_data( '_wcscw_cashback_snapshot', wp_json_encode( $result, JSON_UNESCAPED_UNICODE ) );
			$order->add_order_note( sprintf( __( 'کش‌بک به مبلغ %s با موفقیت پردازش شد.', 'wc-smart-cashback-wallet' ), wc_price( $result['amount'], array( 'currency' => $order->get_currency() ) ) ) );
			$order->save();
			do_action( 'wcscw_cashback_processed', $order->get_id(), $order->get_user_id() ? 'cashback_member' : 'guest_coupon' );
		} catch ( \Throwable $error ) {
			if ( ! empty( $cashback_id ) ) {
				$wpdb->update( $table, array( 'status' => 'failed', 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $cashback_id ) );
			}
			Logger::log( 'error', 'Cashback processing failed: ' . $error->getMessage(), array( 'order_id' => $order->get_id() ) );
			if ( ! $order->get_user_id() ) {
				do_action( 'wcscw_coupon_issuance_failed', $order->get_id(), $error->getMessage() );
			}
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public function invalidate( WC_Order $order ): void {
		global $wpdb;
		$table = Database::table( 'order_cashbacks' );
		$lock = 'wcscw_order_' . $order->get_id();
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,5)', $lock ) ) ) {
			return;
		}
		try {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE order_id=%d", $order->get_id() ), ARRAY_A );
			if ( ! $row || in_array( $row['status'], array( 'cancelled', 'reversed', 'expired', 'failed' ), true ) ) {
				return;
			}
			if ( ! empty( $row['coupon_id'] ) ) {
				$this->guest_coupon->disable( (int) $row['coupon_id'] );
			}
			$issued = in_array( $row['status'], array( 'credited', 'coupon_created', 'partially_reversed' ), true );
			if ( $issued && ! empty( $row['user_id'] ) && ! empty( $row['wallet_transaction_id'] ) ) {
				$this->wallet->revoke_credit(
					(int) $row['user_id'],
					(int) $row['wallet_transaction_id'],
					'cashback:cancel:' . $order->get_id(),
					array(
						'order_id' => $order->get_id(),
						'currency' => $order->get_currency(),
						'description' => 'Cashback revoked after source order cancellation',
					)
				);
			}
			$now = current_time( 'mysql', true );
			$wpdb->update(
				$table,
				array(
					'status' => $issued ? 'reversed' : 'cancelled',
					'reversed_amount' => $issued ? $row['cashback_amount'] : ( $row['reversed_amount'] ?? '0' ),
					'coupon_status' => ! empty( $row['coupon_id'] ) ? ( $issued ? 'voided' : 'cancelled' ) : $row['coupon_status'],
					'available_at' => null,
					'updated_at' => $now,
				),
				array( 'id' => $row['id'] )
			);
			$order->delete_meta_data( '_wcscw_cashback_amount' );
			$order->delete_meta_data( '_wcscw_cashback_snapshot' );
			$order->delete_meta_data( '_wcscw_guest_coupon_code' );
			$order->save_meta_data();
			do_action( 'wcscw_cashback_invalidated', $order->get_id() );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public function estimate_cart(): string {
		if ( ! WC()->cart ) {
			return '0';
		}
		$components = array();
		$cart_items = WC()->cart->get_cart();
		foreach ( $cart_items as $item ) {
			$product = $item['data'];
			$enabled = 'yes' === $product->get_meta( '_wcscw_enabled' );
			if ( ! $enabled && $product->is_type( 'variation' ) && 'yes' === $product->get_meta( '_wcscw_inherit' ) ) {
				$product = wc_get_product( $product->get_parent_id() );
				$enabled = $product && 'yes' === $product->get_meta( '_wcscw_enabled' );
			}
			if ( $enabled ) {
				if ( ! $this->product_is_eligible( $product, (int) $item['quantity'] ) ) {
					continue;
				}
				$components[] = array(
					'key' => 'product_' . $product->get_id(), 'enabled' => true,
					'type' => $product->get_meta( '_wcscw_type' ) ?: 'fixed',
					'value' => $product->get_meta( '_wcscw_value' ), 'base' => $item['line_total'],
					'quantity' => $item['quantity'], 'cap' => $product->get_meta( '_wcscw_cap' ) ?: null,
				);
			}
		}
		$eligible = wc_format_decimal( WC()->cart->get_cart_contents_total(), wc_get_price_decimals() );
		if ( isset( $this->rules ) ) {
			$components = array_merge( $components, $this->rules->components_for_cart( $cart_items, $eligible ) );
		}
		$exclusive = array_values(
			array_filter(
				$components,
				static fn( array $component ): bool => array_key_exists( 'combinable', $component ) && ! $component['combinable']
			)
		);
		if ( $exclusive ) {
			usort( $exclusive, static fn( array $a, array $b ): int => (int) ( $b['priority'] ?? 0 ) <=> (int) ( $a['priority'] ?? 0 ) );
			$components = array( $exclusive[0] );
		}
		return $this->calculator->calculate( $eligible, $components, (string) Settings::get( 'combination_mode', 'sum' ), wc_get_price_decimals() )['amount'];
	}

	public function recalculate( WC_Order $order ): bool {
		global $wpdb;
		$table = Database::table( 'order_cashbacks' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE order_id=%d", $order->get_id() ), ARRAY_A );
		if ( ! $row || ! in_array( $row['status'], array( 'pending', 'pending_order_status', 'pending_processing', 'failed', 'cancelled' ), true ) || $row['wallet_transaction_id'] || $row['coupon_id'] ) {
			return false;
		}
		$snapshot = $this->calculate_order( $order );
		if ( ! $snapshot ) {
			return false;
		}
		$result     = $snapshot['result'];
		$components = $snapshot['components'];
		$updated = $wpdb->update(
			$table,
			array(
				'eligible_amount' => $result['eligible_amount'],
				'cashback_amount' => $result['amount'],
				'rule_snapshot' => wp_json_encode( $components, JSON_UNESCAPED_UNICODE ),
				'calculation_details' => wp_json_encode( $result, JSON_UNESCAPED_UNICODE ),
				'status' => 'pending',
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $row['id'] )
		);
		if ( false === $updated ) {
			return false;
		}
		$required_status = (string) ( $row['required_status'] ?: Settings::get( 'credit_status', 'processing' ) );
		if ( $order->has_status( $required_status ) ) {
			$this->process( $order );
		} else {
			$wpdb->update(
				$table,
				array( 'status' => 'pending_order_status', 'required_status' => $required_status, 'updated_at' => current_time( 'mysql', true ) ),
				array( 'id' => $row['id'] )
			);
		}
		return true;
	}

	/**
	 * @return array{result: array, components: array}|null
	 */
	private function calculate_order( WC_Order $order ): ?array {
		$eligible   = $this->eligible_amount( $order );
		$components = $this->components( $order, $eligible );
		$result     = $this->calculator->calculate( $eligible, $components, (string) Settings::get( 'combination_mode', 'sum' ), wc_get_price_decimals() );
		$maximum    = Settings::get( 'maximum_order_cashback', '' );
		if ( '' !== $maximum && Money::units( $maximum ) > 0 ) {
			$result['amount'] = Money::decimal( min( Money::units( $result['amount'] ), Money::units( $maximum ) ) );
		}
		if (
			Money::units( $result['amount'] ) <= 0
			|| Money::units( $result['amount'] ) < Money::units( Settings::get( 'minimum_credit_amount', '0' ) )
		) {
			return null;
		}
		return array( 'result' => $result, 'components' => $components );
	}

	private function eligible_amount( WC_Order $order ): string {
		$basis = (string) Settings::get( 'calculation_basis', 'items_after_discount_ex_tax' );
		if ( 'order_total' === $basis ) {
			$eligible_before_wallet = Eligible_Order_Total::calculate( $order );
			return (string) apply_filters( 'wcscw_cashback_eligible_amount', wc_format_decimal( $eligible_before_wallet, wc_get_price_decimals() ), $order );
		}
		$amount = '0';
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$amount = Money::add( $amount, $item->get_total() );
			if ( 'items_after_discount_inc_tax' === $basis ) {
				$amount = Money::add( $amount, $item->get_total_tax() );
			}
		}
		return (string) apply_filters( 'wcscw_cashback_eligible_amount', wc_format_decimal( $amount, wc_get_price_decimals() ), $order );
	}

	private function components( WC_Order $order, string $eligible ): array {
		if ( 'yes' !== Settings::get( 'allow_coupon_orders' ) && $order->get_coupon_codes() ) {
			return array();
		}
		$components = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item->get_product();
			if ( ! $product ) {
				continue;
			}
			$source  = $product;
			$enabled = 'yes' === $source->get_meta( '_wcscw_enabled' );
			if ( ! $enabled && $product->is_type( 'variation' ) && 'yes' === $product->get_meta( '_wcscw_inherit' ) ) {
				$source  = wc_get_product( $product->get_parent_id() );
				$enabled = $source && 'yes' === $source->get_meta( '_wcscw_enabled' );
			}
			if ( $enabled ) {
				if ( ! $this->product_is_eligible( $source, (int) $item->get_quantity(), $order ) ) {
					continue;
				}
				$components[] = array(
					'key' => 'product_' . $source->get_id(), 'enabled' => true,
					'type' => $source->get_meta( '_wcscw_type' ) ?: 'fixed',
					'value' => $source->get_meta( '_wcscw_value' ), 'base' => $item->get_total(),
					'quantity' => $item->get_quantity(), 'cap' => $source->get_meta( '_wcscw_cap' ) ?: null,
					'priority' => (int) $source->get_meta( '_wcscw_priority' ),
					'combinable' => 'no' !== $source->get_meta( '_wcscw_combinable' ),
					'expiry_days' => absint( $source->get_meta( '_wcscw_expiry_days' ) ),
				);
			}
		}
		$rules = $this->rules->components_for_order( $order, $eligible );
		$all = array_merge( $components, $rules );
		$exclusive = array_values(
			array_filter(
				$all,
				static fn( array $component ): bool => array_key_exists( 'combinable', $component ) && ! $component['combinable']
			)
		);
		if ( $exclusive ) {
			usort( $exclusive, static fn( array $a, array $b ): int => (int) ( $b['priority'] ?? 0 ) <=> (int) ( $a['priority'] ?? 0 ) );
			return array( $exclusive[0] );
		}
		return $all;
	}

	private function wallet_expiry_at( int $days, string $now ): string {
		$parts  = array_map( 'intval', explode( ':', (string) Settings::get( 'wallet_expiry_hour', '23:59' ) ) );
		$hour   = min( 23, max( 0, $parts[0] ?? 23 ) );
		$minute = min( 59, max( 0, $parts[1] ?? 59 ) );
		$base   = new \DateTimeImmutable( $now, new \DateTimeZone( 'UTC' ) );
		return $base
			->setTimezone( wp_timezone() )
			->modify( '+' . max( 1, $days ) . ' days' )
			->setTime( $hour, $minute, 59 )
			->setTimezone( new \DateTimeZone( 'UTC' ) )
			->format( 'Y-m-d H:i:s' );
	}

	private function product_is_eligible( \WC_Product $product, int $quantity, ?WC_Order $order = null ): bool {
		if ( 'yes' !== Settings::get( 'allow_sale_products' ) && $product->is_on_sale() ) {
			return false;
		}
		$minimum = max( 1, (int) $product->get_meta( '_wcscw_min_quantity' ) );
		if ( $quantity < $minimum ) {
			return false;
		}
		$maximum = (int) $product->get_meta( '_wcscw_max_quantity' );
		if ( $maximum > 0 && $quantity > $maximum ) {
			return false;
		}
		$timestamp = $order && $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
		$today  = wp_date( 'Y-m-d', $timestamp, wp_timezone() );
		$starts = (string) $product->get_meta( '_wcscw_starts_at' );
		$ends   = (string) $product->get_meta( '_wcscw_ends_at' );
		return ( ! $starts || $today >= $starts ) && ( ! $ends || $today <= $ends );
	}
}
