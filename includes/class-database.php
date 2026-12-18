<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

final class Database {
	private const SCHEMA_SIGNATURE_OPTION = 'wcscw_schema_signature';
	private const SCHEMA_SIGNATURE = '1.4.7-dbdelta-layout-v2';
	private const MIGRATION_LOCK = 'wcscw_database_migration_lock';

	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'wcscw_' . $name;
	}

	public static function needs_migration(): bool {
		return WCSCW_DB_VERSION !== (string) get_option( 'wcscw_db_version', '0.0.0' )
			|| self::SCHEMA_SIGNATURE !== (string) get_option( self::SCHEMA_SIGNATURE_OPTION, '' );
	}

	public static function maybe_migrate(): bool {
		if ( ! self::needs_migration() || get_transient( self::MIGRATION_LOCK ) ) {
			return false;
		}
		set_transient( self::MIGRATION_LOCK, 1, 300 );
		try {
			self::migrate();
		} catch ( \Throwable $error ) {
			update_option( 'wcscw_schema_repair_error', sanitize_text_field( $error->getMessage() ), false );
			return false;
		}
		if ( self::needs_migration() ) {
			return false;
		}
		delete_transient( self::MIGRATION_LOCK );
		return true;
	}

	public static function migrate(): void {
		global $wpdb;
		$from_version = (string) get_option( 'wcscw_db_version', '0.0.0' );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$sql = array(
			'CREATE TABLE ' . self::table( 'wallets' ) . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				user_id bigint unsigned NOT NULL,
				balance decimal(26,8) NOT NULL DEFAULT 0,
				pending_balance decimal(26,8) NOT NULL DEFAULT 0,
				status varchar(20) NOT NULL DEFAULT 'active',
				currency char(3) NOT NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY user_id (user_id),
				KEY status (status)
			) $charset;",
			'CREATE TABLE ' . self::table( 'transactions' ) . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				wallet_id bigint unsigned NOT NULL,
				user_id bigint unsigned NOT NULL,
				order_id bigint unsigned NULL,
				order_item_id bigint unsigned NULL,
				coupon_id bigint unsigned NULL,
				type varchar(40) NOT NULL,
				direction varchar(10) NOT NULL,
				amount decimal(26,8) NOT NULL,
				balance_before decimal(26,8) NOT NULL,
				balance_after decimal(26,8) NOT NULL,
				currency char(3) NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'completed',
				source varchar(40) NOT NULL,
				description text NULL,
				reference varchar(191) NOT NULL,
				parent_transaction_id bigint unsigned NULL,
				created_by bigint unsigned NULL,
				remaining_amount decimal(26,8) NULL,
				expires_at datetime NULL,
				expired_at datetime NULL,
				expiration_status varchar(20) NOT NULL DEFAULT 'not_applicable',
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				metadata longtext NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY reference (reference),
				KEY wallet_created (wallet_id,created_at),
				KEY user_created (user_id,created_at),
				KEY order_id (order_id),
				KEY parent_transaction_id (parent_transaction_id),
				KEY expiry_queue (direction,expiration_status,expires_at),
				KEY user_remaining (user_id,direction,remaining_amount)
			) $charset;",
			'CREATE TABLE ' . self::table( 'wallet_allocations' ) . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				debit_transaction_id bigint unsigned NOT NULL,
				credit_transaction_id bigint unsigned NOT NULL,
				amount decimal(26,8) NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY debit_credit (debit_transaction_id,credit_transaction_id),
				KEY credit_transaction_id (credit_transaction_id)
			) $charset;",
			'CREATE TABLE ' . self::table( 'rules' ) . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				title varchar(191) NOT NULL,
				status varchar(20) NOT NULL,
				type varchar(40) NOT NULL,
				amount decimal(26,8) NOT NULL,
				priority int NOT NULL DEFAULT 10,
				stop_processing tinyint(1) NOT NULL DEFAULT 0,
				combinable tinyint(1) NOT NULL DEFAULT 1,
				conditions longtext NULL,
				starts_at datetime NULL,
				ends_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY status_dates (status,starts_at,ends_at),
				KEY priority (priority)
			) $charset;",
			'CREATE TABLE ' . self::table( 'order_cashbacks' ) . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				order_id bigint unsigned NOT NULL,
				user_id bigint unsigned NULL,
				guest_profile_id bigint unsigned NULL,
				customer_type varchar(10) NOT NULL,
				gross_order_amount decimal(26,8) NOT NULL,
				eligible_amount decimal(26,8) NOT NULL,
				cashback_amount decimal(26,8) NOT NULL,
				currency char(3) NOT NULL,
				rule_snapshot longtext NULL,
				calculation_details longtext NULL,
				status varchar(30) NOT NULL,
				wallet_transaction_id bigint unsigned NULL,
				coupon_id bigint unsigned NULL,
				coupon_code varchar(191) NULL,
				processed_at datetime NULL,
				reversed_amount decimal(26,8) NOT NULL DEFAULT 0,
				coupon_status varchar(20) NULL,
				coupon_issued_at datetime NULL,
				coupon_expires_at datetime NULL,
				coupon_used_at datetime NULL,
				coupon_used_order_id bigint unsigned NULL,
				required_status varchar(30) NULL,
				available_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY order_id (order_id),
				KEY status (status),
				KEY user_created (user_id,created_at),
				KEY coupon_id (coupon_id),
				KEY guest_profile_id (guest_profile_id)
			) $charset;",
			'CREATE TABLE ' . self::table( 'wallet_reservations' ) . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				wallet_id bigint unsigned NOT NULL,
				user_id bigint unsigned NOT NULL,
				order_id bigint unsigned NOT NULL,
				amount decimal(26,8) NOT NULL,
				currency char(3) NOT NULL,
				status varchar(30) NOT NULL,
				reference varchar(191) NOT NULL,
				transaction_id bigint unsigned NULL,
				expires_at datetime NULL,
				captured_at datetime NULL,
				released_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				metadata longtext NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY reference (reference),
				UNIQUE KEY order_id (order_id),
				KEY wallet_status (wallet_id,status),
				KEY expires_at (expires_at)
			) $charset;",
			'CREATE TABLE ' . self::table( 'guest_profiles' ) . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				normalized_phone varchar(32) NULL,
				phone_hash char(64) NULL,
				normalized_email varchar(191) NULL,
				first_name varchar(100) NULL,
				last_name varchar(100) NULL,
				linked_user_id bigint unsigned NULL,
				status varchar(20) NOT NULL DEFAULT 'active',
				linked_at datetime NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				metadata longtext NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY phone_hash (phone_hash),
				KEY normalized_email (normalized_email),
				KEY linked_user_id (linked_user_id),
				KEY status (status)
			) $charset;",
			'CREATE TABLE ' . self::table( 'sms_logs' ) . " (
				id bigint unsigned NOT NULL AUTO_INCREMENT,
				uuid char(36) NOT NULL,
				provider varchar(40) NOT NULL,
				event varchar(50) NOT NULL,
				order_id bigint unsigned NULL,
				user_id bigint unsigned NULL,
				guest_profile_id bigint unsigned NULL,
				transaction_id bigint unsigned NULL,
				coupon_id bigint unsigned NULL,
				mobile_masked varchar(32) NULL,
				mobile_hash char(64) NULL,
				message_template longtext NULL,
				resolved_message_hash char(64) NULL,
				pattern_code varchar(100) NULL,
				provider_message_id varchar(191) NULL,
				status varchar(20) NOT NULL,
				attempt_count int NOT NULL DEFAULT 0,
				response_code varchar(50) NULL,
				response_message text NULL,
				scheduled_action_id bigint unsigned NULL,
				accepted_at datetime NULL,
				sent_at datetime NULL,
				delivered_at datetime NULL,
				delivery_status varchar(20) NULL,
				delivery_attempt_count int NOT NULL DEFAULT 0,
				delivery_checked_at datetime NULL,
				delivery_response longtext NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				metadata longtext NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY uuid (uuid),
				UNIQUE KEY event_reference (event,resolved_message_hash),
				KEY status_created (status,created_at),
				KEY order_id (order_id),
				KEY coupon_id (coupon_id)
			) $charset;",
		);
		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}
		if ( version_compare( $from_version, '1.4.0', '<' ) ) {
			$sms_logs = self::table( 'sms_logs' );
			$wpdb->query(
				"UPDATE $sms_logs SET status='accepted',delivery_status='accepted',accepted_at=COALESCE(accepted_at,sent_at,updated_at),updated_at=UTC_TIMESTAMP()
				WHERE status='sent' AND delivered_at IS NULL AND (delivery_status IS NULL OR delivery_status IN ('','sent'))"
			);
			$sms_migrated = (int) $wpdb->rows_affected;
			$legacy_settings = get_option( Settings::OPTION, array() );
			$current_messages = get_option( Message_Registry::OPTION, array() );
			if ( is_array( $legacy_settings ) && is_array( $current_messages ) ) {
				$map = array(
					'product_message' => 'product_available',
					'print_message' => 'print_thanks',
				);
				foreach ( $map as $old_key => $message_key ) {
					if ( ! isset( $current_messages[ $message_key ] ) && ! empty( $legacy_settings[ $old_key ] ) ) {
						$current_messages[ $message_key ] = array( 'enabled' => true, 'value' => sanitize_textarea_field( (string) $legacy_settings[ $old_key ] ) );
					}
				}
				update_option( Message_Registry::OPTION, $current_messages, false );
			}
			update_option(
				'wcscw_migration_140_status',
				array(
					'from' => $from_version,
					'sms_statuses_migrated' => $sms_migrated,
					'wallet_backfill' => 'scheduled',
					'legacy_credits_policy' => 'no_expiry',
					'updated_at' => current_time( 'mysql', true ),
				),
				false
			);
		}
		if ( ! self::schema_ready() ) {
			update_option(
				'wcscw_schema_repair_error',
				array(
					'message' => 'The cashback wallet database schema is incomplete.',
					'updated_at' => current_time( 'mysql', true ),
				),
				false
			);
			return;
		}

		delete_option( 'wcscw_schema_repair_error' );
		update_option( 'wcscw_db_version', WCSCW_DB_VERSION );
		update_option( self::SCHEMA_SIGNATURE_OPTION, self::SCHEMA_SIGNATURE, false );
	}

	public static function schema_ready(): bool {
		global $wpdb;
		$required = array(
			'wallets' => array(
				'id', 'user_id', 'balance', 'pending_balance', 'status', 'currency', 'created_at', 'updated_at',
			),
			'transactions' => array(
				'id', 'uuid', 'wallet_id', 'user_id', 'order_id', 'order_item_id', 'coupon_id', 'type',
				'direction', 'amount', 'balance_before', 'balance_after', 'currency', 'status', 'source',
				'description', 'reference', 'parent_transaction_id', 'created_by', 'remaining_amount',
				'expires_at', 'expired_at', 'expiration_status', 'created_at', 'updated_at', 'metadata',
			),
			'wallet_allocations' => array(
				'id', 'debit_transaction_id', 'credit_transaction_id', 'amount', 'created_at',
			),
			'rules' => array(
				'id', 'title', 'status', 'type', 'amount', 'priority', 'stop_processing', 'combinable',
				'conditions', 'starts_at', 'ends_at', 'created_at', 'updated_at',
			),
			'order_cashbacks' => array(
				'id', 'order_id', 'user_id', 'guest_profile_id', 'customer_type', 'gross_order_amount',
				'eligible_amount', 'cashback_amount', 'currency', 'rule_snapshot', 'calculation_details',
				'status', 'wallet_transaction_id', 'coupon_id', 'coupon_code', 'processed_at',
				'reversed_amount', 'coupon_status', 'coupon_issued_at', 'coupon_expires_at',
				'coupon_used_at', 'coupon_used_order_id', 'required_status', 'available_at',
				'created_at', 'updated_at',
			),
			'wallet_reservations' => array(
				'id', 'uuid', 'wallet_id', 'user_id', 'order_id', 'amount', 'currency', 'status',
				'reference', 'transaction_id', 'expires_at', 'captured_at', 'released_at', 'created_at',
				'updated_at', 'metadata',
			),
			'guest_profiles' => array(
				'id', 'normalized_phone', 'phone_hash', 'normalized_email', 'first_name', 'last_name',
				'linked_user_id', 'status', 'linked_at', 'created_at', 'updated_at', 'metadata',
			),
			'sms_logs' => array(
				'id', 'uuid', 'provider', 'event', 'order_id', 'user_id', 'guest_profile_id',
				'transaction_id', 'coupon_id', 'mobile_masked', 'mobile_hash', 'message_template',
				'resolved_message_hash', 'pattern_code', 'provider_message_id', 'status', 'attempt_count',
				'response_code', 'response_message', 'scheduled_action_id', 'accepted_at', 'sent_at',
				'delivered_at', 'delivery_status', 'delivery_attempt_count', 'delivery_checked_at',
				'delivery_response', 'created_at', 'updated_at', 'metadata',
			),
		);

		foreach ( $required as $name => $required_columns ) {
			$table = self::table( $name );
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
				return false;
			}
			$columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `$table`", 0 );
			if ( array_diff( $required_columns, $columns ) ) {
				return false;
			}
		}

		return true;
	}

	public static function health(): array {
		global $wpdb;
		$result = array();
		foreach ( array( 'wallets', 'transactions', 'wallet_allocations', 'rules', 'order_cashbacks', 'wallet_reservations', 'guest_profiles', 'sms_logs' ) as $name ) {
			$table = self::table( $name );
			$result[ $name ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		}
		$result['schema'] = self::schema_ready();
		return $result;
	}
}
