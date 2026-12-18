<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Identity\Phone_Normalizer;
use SaeedGholami\WCSmartCashback\Logger;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Wallet\Balance_Service;

final class Sms_Service {
	private const ACTION = 'wcscw_send_sms';
	private const DELIVERY_ACTION = 'wcscw_sms_delivery_check';
	private const GROUP  = 'wcscw-sms';
	private const SCHEDULE_CHECK_TRANSIENT = 'wcscw_schedule_check_sms_expiration';

	/** @var callable(string):Provider_Interface */
	private $provider_resolver;

	public function __construct( private readonly Provider_Interface $provider, ?callable $provider_resolver = null ) {
		$this->provider_resolver = $provider_resolver ?? static fn( string $key ): Provider_Interface => Provider_Factory::make( $key );
	}

	private function provider_for_log( array $log ): Provider_Interface {
		$key = sanitize_key( (string) ( $log['provider'] ?? '' ) );
		if ( '' === $key || $key === $this->provider->key() ) {
			return $this->provider;
		}
		return ( $this->provider_resolver )( $key );
	}

	public function register(): void {
		add_action( 'wcscw_cashback_processed', array( $this, 'enqueue_order' ), 10, 2 );
		add_action( 'wcscw_cashback_reversed', array( $this, 'enqueue_reversal' ), 10, 3 );
		add_action( 'wcscw_after_wallet_debit', array( $this, 'enqueue_wallet_usage' ), 10, 3 );
		add_action( 'wcscw_guest_coupon_transferred', array( $this, 'enqueue_transfer' ), 10, 2 );
		add_action( 'wcscw_wallet_manually_adjusted', array( $this, 'enqueue_manual_adjustment' ), 10, 4 );
		add_action( 'wcscw_coupon_issuance_failed', array( $this, 'enqueue_admin_failure' ), 10, 2 );
		add_action( 'wcscw_sms_expiration_scan', array( $this, 'scan_expiring_coupons' ) );
		add_action( self::ACTION, array( $this, 'send_log' ), 10, 1 );
		add_action( self::DELIVERY_ACTION, array( $this, 'check_delivery' ), 10, 1 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_status_changed' ), 40, 4 );
		add_action( 'action_scheduler_init', array( $this, 'schedule_expiration_scan' ) );
		add_action( 'init', array( $this, 'schedule_expiration_scan_fallback' ), 20 );
	}

	public function schedule_expiration_scan(): void {
		if ( get_transient( self::SCHEDULE_CHECK_TRANSIENT ) ) {
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			$scheduled = (bool) as_has_scheduled_action( 'wcscw_sms_expiration_scan', array(), self::GROUP );
			if ( ! $scheduled ) {
				$scheduled = (bool) as_schedule_recurring_action( time() + DAY_IN_SECONDS, DAY_IN_SECONDS, 'wcscw_sms_expiration_scan', array(), self::GROUP, true );
			}
			if ( $scheduled ) {
				set_transient( self::SCHEDULE_CHECK_TRANSIENT, 1, HOUR_IN_SECONDS );
			}
		}
	}

	public function schedule_expiration_scan_fallback(): void {
		if ( did_action( 'action_scheduler_init' ) || wp_next_scheduled( 'wcscw_sms_expiration_scan' ) ) {
			return;
		}
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', 'wcscw_sms_expiration_scan' );
	}

	public function on_order_status_changed( $order_id, $from, $to, $order = null ): void {
		try {
			if ( (string) $to !== Settings::get( 'sms_cashback_status', 'processing' ) ) {
				return;
			}
			if ( ! $order instanceof \WC_Order ) {
				$order = function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : false;
			}
			if ( ! $order instanceof \WC_Order ) {
				Logger::log( 'warning', 'SMS status hook received an invalid order.', array( 'order_id' => absint( $order_id ) ) );
				return;
			}
			$order->update_meta_data( '_wcscw_sms_cashback_trigger_reached', (string) $to );
			$order->save();
			global $wpdb;
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT customer_type,status FROM ' . Database::table( 'order_cashbacks' ) . ' WHERE order_id=%d', absint( $order_id ) ),
				ARRAY_A
			);
			if ( ! $row || ! in_array( $row['status'], array( 'credited', 'coupon_created' ), true ) ) {
				return;
			}
			$this->enqueue_order( absint( $order_id ), 'member' === $row['customer_type'] ? 'cashback_member' : 'guest_coupon' );
		} catch ( \Throwable $error ) {
			try {
				Logger::log( 'error', 'SMS order-status hook failed: ' . $error->getMessage(), array( 'order_id' => absint( $order_id ), 'to' => (string) $to ) );
			} catch ( \Throwable $logging_error ) {
				// An order status update must never fail because diagnostic logging is unavailable.
			}
		}
	}

	public function enqueue_order( int $order_id, string $event ): void {
		if ( 'yes' !== Settings::get( 'sms_enabled', 'no' ) ) {
			return;
		}
		if ( 'yes' !== Settings::get( 'sms_event_' . $event, 'no' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( in_array( $event, array( 'cashback_member', 'guest_coupon' ), true ) ) {
			$trigger = (string) Settings::get( 'sms_cashback_status', 'processing' );
			$trigger_reached = (string) $order->get_meta( '_wcscw_sms_cashback_trigger_reached' );
			if ( 'after_credit' !== $trigger && ! $order->has_status( $trigger ) && $trigger_reached !== $trigger ) {
				return;
			}
		}
		$phone = Phone_Normalizer::normalize( $order->get_billing_phone() );
		if ( '' === $phone ) {
			return;
		}
		$template = $this->template( $event );
		$message = $this->resolve( $template, $order );
		if ( preg_match( '/\{[a-z_]+\}/i', $message ) ) {
			Logger::log( 'warning', 'SMS template contains unresolved placeholders.', array( 'order_id' => $order_id, 'event' => $event ) );
			return;
		}
		$pattern = (string) Settings::get( 'guest_coupon' === $event ? 'sms_guest_pattern' : 'sms_member_pattern', '' );
		$mode    = (string) Settings::get( 'sms_mode', 'automatic' );
		if ( 'text' === $mode ) {
			$pattern = '';
		} elseif ( 'pattern' === $mode && '' === $pattern ) {
			Logger::log( 'warning', 'SMS pattern mode requires an event pattern code.', array( 'order_id' => $order_id, 'event' => $event ) );
			return;
		}
		if ( $pattern ) {
			$template = (string) Settings::get( 'guest_coupon' === $event ? 'sms_guest_pattern_map' : 'sms_member_pattern_map', $template );
			$message  = $this->resolve( $template, $order );
		}
		$this->queue( $order, $event, $phone, $template, $message, $pattern );
	}

	private function queue( \WC_Order $order, string $event, string $phone, string $template, string $message, string $pattern = '' ): void {
		$hash = hash( 'sha256', $event . '|' . $order->get_id() . '|' . Phone_Normalizer::hash( $phone ) . '|' . $message . '|' . $pattern );
		global $wpdb;
		$now = current_time( 'mysql', true );
		$ok  = $wpdb->insert(
			Database::table( 'sms_logs' ),
			array(
				'uuid' => wp_generate_uuid4(), 'provider' => $this->provider->key(), 'event' => $event,
				'order_id' => $order->get_id(), 'user_id' => $order->get_user_id() ?: null,
				'mobile_masked' => Phone_Normalizer::mask( $phone ), 'mobile_hash' => Phone_Normalizer::hash( $phone ),
				'message_template' => $message, 'resolved_message_hash' => $hash, 'pattern_code' => $pattern ?: null,
				'status' => 'queued', 'created_at' => $now, 'updated_at' => $now,
				'metadata' => wp_json_encode( array( 'attempt' => 0 ), JSON_UNESCAPED_UNICODE ),
			)
		);
		if ( false === $ok ) {
			return; // Duplicate event/message is intentionally ignored.
		}
		$log_id = (int) $wpdb->insert_id;
		$action = $this->schedule( $log_id );
		if ( ! $action ) {
			$this->fail( $log_id, 0, 'queue_unavailable', 'صف پیامک غیرفعال است یا زمان‌بندی انجام نشد.' );
			return;
		}
		$wpdb->update( Database::table( 'sms_logs' ), array( 'scheduled_action_id' => $action ), array( 'id' => $log_id ) );
	}

	public function enqueue_reversal( int $order_id, string $amount, int $refund_id ): void {
		$this->enqueue_order( $order_id, 'cashback_reversed' );
	}

	public function enqueue_wallet_usage( int $transaction_id, int $user_id, string $amount ): void {
		global $wpdb;
		$order_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT order_id FROM " . Database::table( 'transactions' ) . " WHERE id=%d AND type='order_payment'",
				$transaction_id
			)
		);
		if ( $order_id ) {
			$this->enqueue_order( (int) $order_id, 'wallet_usage' );
		}
	}

	public function enqueue_transfer( int $order_id, int $user_id ): void {
		$this->enqueue_order( $order_id, 'guest_transferred' );
	}

	public function enqueue_manual_adjustment( int $transaction_id, int $user_id, string $amount, string $direction ): void {
		if ( 'yes' !== Settings::get( 'sms_enabled', 'no' ) || 'yes' !== Settings::get( 'sms_event_manual_adjustment', 'no' ) ) {
			return;
		}
		$user  = get_userdata( $user_id );
		$phone = Phone_Normalizer::normalize( (string) get_user_meta( $user_id, 'billing_phone', true ) );
		if ( ! $user || '' === $phone ) {
			return;
		}
		$template = (string) Settings::get( 'sms_manual_adjustment_template', '' );
		$message  = strtr(
			$template,
			array(
				'{customer_name}' => $user->display_name,
				'{amount}' => wp_strip_all_tags( wc_price( $amount ) ),
				'{wallet_balance}' => wp_strip_all_tags( wc_price( ( new Balance_Service() )->balance( $user_id ) ) ),
				'{direction}' => 'credit' === $direction ? 'افزایش' : 'کاهش',
				'{site_name}' => get_bloginfo( 'name' ),
				'{site_url}' => home_url( '/' ),
			)
		);
		if ( preg_match( '/\{[a-z_]+\}/i', $message ) ) {
			Logger::log( 'warning', 'Manual wallet SMS contains unresolved placeholders.', array( 'transaction_id' => $transaction_id ) );
			return;
		}
		global $wpdb;
		$hash = hash( 'sha256', 'manual_adjustment|' . $transaction_id . '|' . Phone_Normalizer::hash( $phone ) . '|' . $message );
		$now  = current_time( 'mysql', true );
		$ok   = $wpdb->insert(
			Database::table( 'sms_logs' ),
			array(
				'uuid' => wp_generate_uuid4(), 'provider' => $this->provider->key(), 'event' => 'manual_adjustment',
				'user_id' => $user_id, 'transaction_id' => $transaction_id,
				'mobile_masked' => Phone_Normalizer::mask( $phone ), 'mobile_hash' => Phone_Normalizer::hash( $phone ),
				'message_template' => $message, 'resolved_message_hash' => $hash, 'status' => 'queued',
				'created_at' => $now, 'updated_at' => $now, 'metadata' => wp_json_encode( array( 'attempt' => 0 ), JSON_UNESCAPED_UNICODE ),
			)
		);
		if ( false === $ok ) {
			return;
		}
		$log_id = (int) $wpdb->insert_id;
		$action = $this->schedule( $log_id );
		if ( ! $action ) {
			$this->fail( $log_id, 0, 'queue_unavailable', 'صف پیامک غیرفعال است یا زمان‌بندی انجام نشد.' );
			return;
		}
		$wpdb->update( Database::table( 'sms_logs' ), array( 'scheduled_action_id' => $action ), array( 'id' => $log_id ) );
	}

	public function enqueue_admin_failure( int $order_id, string $error ): void {
		if ( 'yes' !== Settings::get( 'sms_enabled', 'no' ) || 'yes' !== Settings::get( 'sms_event_coupon_failure_admin', 'no' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		$phone = Phone_Normalizer::normalize( (string) Settings::get( 'sms_admin_phone', '' ) );
		if ( ! $order || ! $phone ) {
			return;
		}
		$template = $this->template( 'coupon_failure_admin' );
		$message  = $this->resolve( $template, $order );
		if ( preg_match( '/\{[a-z_]+\}/i', $message ) ) {
			return;
		}
		$this->queue( $order, 'coupon_failure_admin', $phone, $template, $message );
	}

	public function scan_expiring_coupons(): void {
		if ( 'yes' !== Settings::get( 'sms_enabled', 'no' ) || 'yes' !== Settings::get( 'sms_event_coupon_expiring', 'no' ) ) {
			return;
		}
		global $wpdb;
		$days = max( 1, min( 30, absint( Settings::get( 'sms_expiry_notice_days', 3 ) ) ) );
		$from = current_time( 'mysql', true );
		$to   = gmdate( 'Y-m-d H:i:s', time() + ( $days * DAY_IN_SECONDS ) );
		$order_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT order_id FROM ' . Database::table( 'order_cashbacks' ) . " WHERE coupon_status='active' AND coupon_expires_at BETWEEN %s AND %s ORDER BY coupon_expires_at ASC LIMIT 100",
				$from,
				$to
			)
		);
		foreach ( $order_ids as $order_id ) {
			$this->enqueue_order( (int) $order_id, 'coupon_expiring' );
		}
	}

	public function send_log( int $log_id ): void {
		global $wpdb;
		$table = Database::table( 'sms_logs' );
		$log   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%d", $log_id ), ARRAY_A );
		$max_attempts = max( 1, min( 5, absint( Settings::get( 'sms_max_attempts', 3 ) ) ) );
		if ( ! $log || ! in_array( $log['status'], array( 'queued', 'retrying' ), true ) || (int) $log['attempt_count'] >= $max_attempts ) {
			return;
		}
		$attempt = (int) $log['attempt_count'] + 1;
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE $table SET status='sending',attempt_count=%d,updated_at=%s WHERE id=%d AND status=%s AND attempt_count=%d",
				$attempt,
				current_time( 'mysql', true ),
				$log_id,
				$log['status'],
				$log['attempt_count']
			)
		);
		if ( 1 !== $claimed ) {
			return;
		}
		$order = $log['order_id'] ? wc_get_order( (int) $log['order_id'] ) : null;
		if ( 'coupon_failure_admin' === ( $log['event'] ?? '' ) ) {
			$phone = Phone_Normalizer::normalize( (string) Settings::get( 'sms_admin_phone', '' ) );
		} elseif ( 'manual_adjustment' === ( $log['event'] ?? '' ) ) {
			$phone = Phone_Normalizer::normalize( (string) get_user_meta( (int) $log['user_id'], 'billing_phone', true ) );
		} elseif ( 'manual_test' === ( $log['event'] ?? '' ) ) {
			$phone = Phone_Normalizer::normalize( (string) get_transient( 'wcscw_sms_test_phone_' . $log_id ) );
		} else {
			$phone = $order ? Phone_Normalizer::normalize( $order->get_billing_phone() ) : '';
		}
		$order_required = ! in_array( (string) ( $log['event'] ?? '' ), array( 'manual_adjustment', 'manual_test' ), true );
		if ( '' === $phone || ! hash_equals( (string) $log['mobile_hash'], Phone_Normalizer::hash( $phone ) ) || ( $order_required && ! $order ) ) {
			$this->fail( $log_id, $attempt, 'recipient_unavailable', 'شماره گیرنده سفارش در دسترس یا معتبر نیست.' );
			$this->cleanup_test_recipient( $log );
			return;
		}
		$message = (string) $log['message_template'];
		if ( preg_match( '/\{[a-z_]+\}/i', $message ) ) {
			$this->fail( $log_id, $attempt, 'unresolved_placeholder', 'قالب پیامک دارای متغیر حل‌نشده است.' );
			$this->cleanup_test_recipient( $log );
			return;
		}
		$provider = $this->provider_for_log( $log );
		if ( $log['pattern_code'] ) {
			try {
				$parameters = Pattern_Parameter_Parser::parse( $message );
				$result     = $provider->send_pattern( $phone, new Pattern_Request( (string) $log['pattern_code'], $parameters['positional'], $parameters['named'] ) );
			} catch ( \InvalidArgumentException $exception ) {
				$this->fail( $log_id, $attempt, 'pattern_parameters_invalid', $exception->getMessage() );
				$this->cleanup_test_recipient( $log );
				return;
			}
		} else {
			$result = $provider->send_text( $phone, $message );
		}
		if ( $result->success ) {
			$metadata = array_merge( json_decode( (string) $log['metadata'], true ) ?: array(), array( 'provider' => $result->safe_context() ) );
			$wpdb->update(
				$table,
				array(
					'status' => 'accepted',
					'delivery_status' => 'accepted',
					'attempt_count' => $attempt,
					'provider_message_id' => $result->value,
					'response_code' => $result->code,
					'response_message' => $result->message,
					'accepted_at' => current_time( 'mysql', true ),
					'updated_at' => current_time( 'mysql', true ),
					'metadata' => wp_json_encode( $metadata, JSON_UNESCAPED_UNICODE ),
				),
				array( 'id' => $log_id )
			);
			$this->schedule_delivery_check( $log_id, 120 );
			$this->update_health( $result );
			if ( 'manual_test' === ( $log['event'] ?? '' ) ) {
				delete_transient( 'wcscw_sms_test_phone_' . $log_id );
			}
			return;
		}
		$this->fail( $log_id, $attempt, $result->code, $result->message, $result );
		$this->update_health( $result );
		if ( $result->retryable && $attempt < $max_attempts ) {
			$delays = array_values( array_filter( array_map( 'absint', explode( ',', (string) Settings::get( 'sms_retry_delays', '60,300,900' ) ) ) ) );
			$delay  = $delays[ $attempt - 1 ] ?? ( $delays ? $delays[ array_key_last( $delays ) ] : 900 );
			$timestamp = time() + max( 30, min( DAY_IN_SECONDS, $delay ) );
			$action = function_exists( 'as_schedule_single_action' )
				? (int) as_schedule_single_action( $timestamp, self::ACTION, array( $log_id ), self::GROUP, true )
				: ( wp_schedule_single_event( $timestamp, self::ACTION, array( $log_id ) ) ? $timestamp : 0 );
			if ( $action ) {
				$wpdb->update( $table, array( 'status' => 'retrying', 'scheduled_action_id' => $action ), array( 'id' => $log_id ) );
				return;
			}
		}
		$this->cleanup_test_recipient( $log );
	}

	public function check_delivery( int $log_id ): void {
		global $wpdb;
		$table = Database::table( 'sms_logs' );
		$log = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id=%d", $log_id ), ARRAY_A );
		if (
			! $log
			|| empty( $log['provider_message_id'] )
			|| Delivery_Status_Mapper::terminal( (string) ( $log['delivery_status'] ?? '' ) )
			|| (int) $log['delivery_attempt_count'] >= 3
		) {
			return;
		}
		$attempt = (int) $log['delivery_attempt_count'] + 1;
		$result = $this->provider_for_log( $log )->delivery_status( (string) $log['provider_message_id'] );
		$internal = $result->success ? Delivery_Status_Mapper::map( $result->value ) : 'unknown';
		$now = current_time( 'mysql', true );
		$data = array(
			'status' => $internal,
			'delivery_status' => $internal,
			'delivery_attempt_count' => $attempt,
			'delivery_checked_at' => $now,
			'delivery_response' => wp_json_encode( $result->safe_context(), JSON_UNESCAPED_UNICODE ),
			'response_code' => $result->code,
			'response_message' => $result->message,
			'updated_at' => $now,
		);
		if ( 'delivered' === $internal ) {
			$data['delivered_at'] = $now;
		} elseif ( 'sent' === $internal && empty( $log['sent_at'] ) ) {
			$data['sent_at'] = $now;
		}
		$wpdb->update( $table, $data, array( 'id' => $log_id ) );
		if ( ! Delivery_Status_Mapper::terminal( $internal ) && $attempt < 3 ) {
			// Offsets from acceptance are 2, 10 and 30 minutes.
			$delays = array( 480, 1200 );
			$this->schedule_delivery_check( $log_id, $delays[ $attempt - 1 ] ?? 1200 );
		}
	}

	public function schedule_delivery_check( int $log_id, int $delay ): int {
		$timestamp = time() + max( 60, $delay );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			return (int) as_schedule_single_action( $timestamp, self::DELIVERY_ACTION, array( $log_id ), self::GROUP, true );
		}
		return wp_schedule_single_event( $timestamp, self::DELIVERY_ACTION, array( $log_id ) ) ? $timestamp : 0;
	}

	private function cleanup_test_recipient( array $log ): void {
		if ( 'manual_test' === ( $log['event'] ?? '' ) ) {
			delete_transient( 'wcscw_sms_test_phone_' . absint( $log['id'] ?? 0 ) );
		}
	}

	private function fail( int $log_id, int $attempt, string $code, string $message, ?Provider_Result $result = null ): void {
		global $wpdb;
		$metadata = $result ? wp_json_encode( array( 'provider' => $result->safe_context() ), JSON_UNESCAPED_UNICODE ) : null;
		$data = array( 'status' => 'failed', 'attempt_count' => $attempt, 'response_code' => $code, 'response_message' => sanitize_text_field( $message ), 'updated_at' => current_time( 'mysql', true ) );
		if ( $metadata ) {
			$data['metadata'] = $metadata;
		}
		$wpdb->update(
			Database::table( 'sms_logs' ),
			$data,
			array( 'id' => $log_id )
		);
		Logger::log( 'warning', 'SMS delivery failed: ' . $code . ' - ' . $message, array( 'sms_log_id' => $log_id ) );
	}

	public function queue_test( string $phone, string $message ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$hash = hash( 'sha256', 'manual_test|' . microtime( true ) . '|' . Phone_Normalizer::hash( $phone ) );
		$wpdb->insert(
			Database::table( 'sms_logs' ),
			array(
				'uuid' => wp_generate_uuid4(), 'provider' => $this->provider->key(), 'event' => 'manual_test',
				'mobile_masked' => Phone_Normalizer::mask( $phone ), 'mobile_hash' => Phone_Normalizer::hash( $phone ),
				'message_template' => $message, 'resolved_message_hash' => $hash, 'status' => 'queued',
				'created_at' => $now, 'updated_at' => $now, 'metadata' => wp_json_encode( array( 'attempt' => 0 ), JSON_UNESCAPED_UNICODE ),
			)
		);
		$log_id = (int) $wpdb->insert_id;
		if ( $log_id ) {
			set_transient( 'wcscw_sms_test_phone_' . $log_id, $phone, HOUR_IN_SECONDS );
			$action = $this->schedule( $log_id );
			$wpdb->update( Database::table( 'sms_logs' ), array( 'scheduled_action_id' => $action ?: null ), array( 'id' => $log_id ) );
			if ( ! $action ) {
				delete_transient( 'wcscw_sms_test_phone_' . $log_id );
				$this->fail( $log_id, 0, 'queue_unavailable', 'صف پیامک غیرفعال است یا زمان‌بندی انجام نشد.' );
				return 0;
			}
		}
		return $log_id;
	}

	private function schedule( int $log_id ): int {
		if ( 'yes' !== Settings::get( 'sms_queue_enabled', 'yes' ) ) {
			return 0;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			return (int) as_enqueue_async_action( self::ACTION, array( $log_id ), self::GROUP, true );
		}
		$timestamp = time() + 5;
		return wp_schedule_single_event( $timestamp, self::ACTION, array( $log_id ) ) ? $timestamp : 0;
	}

	private function update_health( Provider_Result $result ): void {
		$health = wp_parse_args( get_option( 'wcscw_sms_health', array() ), array( 'credit' => '—' ) );
		$health['provider'] = $result->provider;
		$health['status'] = $result->success ? 'ok' : 'error';
		$health['tested_at'] = current_time( 'mysql', true );
		$health['last_success_at'] = $result->success ? current_time( 'mysql', true ) : ( $health['last_success_at'] ?? '' );
		$health['last_error_at'] = $result->success ? ( $health['last_error_at'] ?? '' ) : current_time( 'mysql', true );
		$health['error'] = $result->success ? '' : $result->message;
		$health['last_result'] = $result->safe_context();
		update_option( 'wcscw_sms_health', $health, false );
	}

	private function resolve( string $template, \WC_Order $order ): string {
		$coupon_id = absint( $order->get_meta( '_wcscw_guest_coupon_id' ) );
		$coupon    = $coupon_id ? new \WC_Coupon( $coupon_id ) : null;
		$coupon_code = (string) $order->get_meta( '_wcscw_guest_coupon_code' );
		if ( '' === $coupon_code && $coupon && $coupon->get_id() ) {
			$coupon_code = (string) $coupon->get_code();
		}
		$expiry    = $coupon && $coupon->get_date_expires() ? wc_format_datetime( $coupon->get_date_expires() ) : '';
		$balance   = $order->get_user_id() ? ( new Balance_Service() )->balance( (int) $order->get_user_id() ) : '0';
		$cashback  = (string) $order->get_meta( '_wcscw_cashback_amount' );
		return strtr(
			$template,
			array(
				'{customer_name}'  => $order->get_formatted_billing_full_name(),
				'{customer}'       => $order->get_formatted_billing_full_name(),
				'{first_name}'     => $order->get_billing_first_name(),
				'{last_name}'      => $order->get_billing_last_name(),
				'{phone}'          => Phone_Normalizer::normalize( $order->get_billing_phone() ),
				'{order_number}'   => (string) $order->get_order_number(),
				'{order_total}'    => $this->plain_money( $order->get_total(), $order->get_currency() ),
				'{cashback_amount}' => $this->plain_money( $cashback, $order->get_currency() ),
				'{amount}'         => $this->plain_money( $cashback, $order->get_currency() ),
				'{wallet_balance}' => $this->plain_money( $balance, $order->get_currency() ),
				'{coupon_code}'    => $coupon_code,
				'{expiry_date}'    => $expiry,
				'{site_name}'      => get_bloginfo( 'name' ),
				'{site_url}'       => home_url( '/' ),
			)
		);
	}

	/**
	 * Convert WooCommerce price HTML to delimiter-safe plain text for SMS.
	 *
	 * wc_price() contains entities such as &nbsp;. Leaving the entity encoded
	 * makes its semicolon look like a pattern separator and shifts every value
	 * that follows it, including the guest coupon code.
	 */
	private function plain_money( mixed $amount, string $currency ): string {
		$value = wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) );
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = preg_replace( '/[\s\x{00A0}]+/u', ' ', $value );

		return trim( is_string( $value ) ? $value : '' );
	}

	private function template( string $event ): string {
		$map = array(
			'guest_coupon' => 'sms_guest_template',
			'cashback_reversed' => 'sms_reversed_template',
			'wallet_usage' => 'sms_wallet_usage_template',
			'guest_transferred' => 'sms_transfer_template',
			'manual_adjustment' => 'sms_manual_adjustment_template',
			'coupon_expiring' => 'sms_coupon_expiring_template',
			'coupon_failure_admin' => 'sms_coupon_failure_admin_template',
		);
		return (string) Settings::get( $map[ $event ] ?? 'sms_member_template', 'پیام کش‌بک سفارش {order_number}' );
	}
}
