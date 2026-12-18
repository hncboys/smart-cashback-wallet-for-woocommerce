<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

final class Deactivator {
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'wcscw_daily_expiration' );
		wp_clear_scheduled_hook( 'wcscw_expire_wallet_credits' );
		wp_clear_scheduled_hook( 'wcscw_backfill_wallet_lots' );
		wp_clear_scheduled_hook( 'wcscw_sms_delivery_check' );
		wp_clear_scheduled_hook( 'wcscw_release_pending_cashback' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'wcscw_release_expired_wallet_reservations', array(), 'wcscw-wallet' );
			as_unschedule_all_actions( 'wcscw_send_sms', null, 'wcscw-sms' );
			as_unschedule_all_actions( 'wcscw_sms_expiration_scan', array(), 'wcscw-sms' );
			as_unschedule_all_actions( 'wcscw_sms_delivery_check', null, 'wcscw-sms' );
			as_unschedule_all_actions( 'wcscw_expire_wallet_credits', array(), 'wcscw-wallet-expiry' );
			as_unschedule_all_actions( 'wcscw_backfill_wallet_lots', array(), 'wcscw-wallet-expiry' );
			as_unschedule_all_actions( 'wcscw_release_pending_cashback', null, 'wcscw-cashback' );
		}
		flush_rewrite_rules();
	}
}
