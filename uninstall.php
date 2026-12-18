<?php
/**
 * Financial data is removed only after explicit opt-in.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$settings = get_option( 'wcscw_settings', array() );
if ( ! is_array( $settings ) || 'yes' !== ( $settings['delete_data_on_uninstall'] ?? 'no' ) ) {
	return;
}

global $wpdb;
foreach ( array( 'sms_logs', 'wallet_reservations', 'guest_profiles', 'wallet_allocations', 'transactions', 'order_cashbacks', 'wallets', 'rules' ) as $suffix ) {
	$table = $wpdb->prefix . 'wcscw_' . $suffix;
	$wpdb->query( "DROP TABLE IF EXISTS `$table`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}

delete_option( 'wcscw_settings' );
delete_option( 'wcscw_db_version' );
delete_option( 'wcscw_messages' );
delete_option( 'wcscw_wallet_backfill_status' );
delete_option( 'wcscw_wallet_legacy_policy_progress' );
wp_clear_scheduled_hook( 'wcscw_expire_wallet_credits' );
wp_clear_scheduled_hook( 'wcscw_backfill_wallet_lots' );
wp_clear_scheduled_hook( 'wcscw_release_pending_cashback' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'wcscw_expire_wallet_credits', array(), 'wcscw-wallet-expiry' );
	as_unschedule_all_actions( 'wcscw_backfill_wallet_lots', array(), 'wcscw-wallet-expiry' );
	as_unschedule_all_actions( 'wcscw_release_pending_cashback', null, 'wcscw-cashback' );
}

foreach ( array( 'administrator', 'shop_manager' ) as $role_name ) {
	$role = get_role( $role_name );
	if ( $role ) {
		foreach ( array( 'manage_wcscw', 'manage_wcscw_wallets', 'manage_wcscw_rules', 'manage_wcscw_sms', 'view_wcscw_reports', 'print_wcscw_cards', 'edit_wcscw_wallets', 'export_wcscw_data' ) as $capability ) {
			$role->remove_cap( $capability );
		}
	}
}

// Delete only coupons positively identified as created by this plugin.
$coupon_ids = get_posts(
	array(
		'post_type' => 'shop_coupon', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1,
		'meta_key' => '_wcscw_guest_cashback', 'meta_value' => 'yes',
	)
);
foreach ( $coupon_ids as $coupon_id ) {
	wp_delete_post( (int) $coupon_id, true );
}
