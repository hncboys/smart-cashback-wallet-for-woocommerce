<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

final class Activator {
	public static function activate(): void {
		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			deactivate_plugins( plugin_basename( WCSCW_FILE ) );
			wp_die( esc_html__( 'برای اجرای افزونه، PHP نسخه ۸.۱ یا جدیدتر لازم است.', 'wc-smart-cashback-wallet' ) );
		}
		Database::migrate();
		Settings::install_defaults();
		self::capabilities();
		add_rewrite_endpoint( 'wallet', EP_ROOT | EP_PAGES );
		add_rewrite_endpoint( 'wallet-transactions', EP_ROOT | EP_PAGES );
		flush_rewrite_rules();
	}

	private static function capabilities(): void {
		foreach ( array( 'administrator', 'shop_manager' ) as $role_name ) {
			$role = get_role( $role_name );
			if ( $role ) {
				foreach ( array( 'manage_wcscw', 'manage_wcscw_wallets', 'manage_wcscw_rules', 'manage_wcscw_sms', 'view_wcscw_reports', 'print_wcscw_cards', 'edit_wcscw_wallets', 'export_wcscw_data' ) as $capability ) {
					$role->add_cap( $capability );
				}
			}
		}
	}
}
