<?php
/**
 * Plugin Name:       کیف پول و کش‌بک هوشمند ووکامرس
 * Plugin URI:        https://saeedgholami.ir/product/wordpress/plugin/wc-smart-cashback-wallet/
 * Description:       کیف پول، کش‌بک محصول و سفارش، کوپن مهمان و دفترکل مالی برای ووکامرس.
 * Version:           1.6.17
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * WC requires at least: 9.0
 * WC tested up to: 11.3.2
 * Author:            SaeedGholami.ir
 * Author URI:        https://saeedgholami.ir
 * Text Domain:       wc-smart-cashback-wallet
 * Domain Path:       /languages
 *
 * @package WCSmartCashbackWallet
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'WCSCW_VERSION', '1.6.17' );
define( 'WCSCW_DB_VERSION', '1.4.0' );
define( 'WCSCW_FILE', __FILE__ );
define( 'WCSCW_PATH', plugin_dir_path( __FILE__ ) );
define( 'WCSCW_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'SaeedGholami\\WCSmartCashback\\';
		if ( 0 !== strncmp( $class, $prefix, strlen( $prefix ) ) ) {
			return;
		}
		$relative = substr( $class, strlen( $prefix ) );
		$parts    = explode( '\\', $relative );
		$name     = 'class-' . strtolower( str_replace( '_', '-', array_pop( $parts ) ) ) . '.php';
		$folders  = array_map( 'strtolower', $parts );
		$file     = WCSCW_PATH . 'includes/' . ( $folders ? implode( '/', $folders ) . '/' : '' ) . $name;
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

if ( ! function_exists( 'wcscw' ) ) {
	/**
	 * Public, read-only entry point for integrations such as Elementor.
	 */
	function wcscw(): SaeedGholami\WCSmartCashback\Plugin {
		return SaeedGholami\WCSmartCashback\Plugin::instance();
	}
}

register_activation_hook( __FILE__, array( SaeedGholami\WCSmartCashback\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( SaeedGholami\WCSmartCashback\Deactivator::class, 'deactivate' ) );

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WCSCW_FILE, true );
		}
	}
);

add_action(
	'init',
	static function (): void {
		load_plugin_textdomain( 'wc-smart-cashback-wallet', false, dirname( plugin_basename( WCSCW_FILE ) ) . '/languages' );
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>' .
						esc_html__( 'افزونه کش‌بک و کیف پول هوشمند به ووکامرس نسخه ۹.۰ یا جدیدتر نیاز دارد.', 'wc-smart-cashback-wallet' ) .
						'</p></div>';
				}
			);
			return;
		}
		SaeedGholami\WCSmartCashback\Plugin::instance()->boot();
	},
	0
);
