<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

use SaeedGholami\WCSmartCashback\Admin\Admin_Menu;
use SaeedGholami\WCSmartCashback\Admin\Dashboard;
use SaeedGholami\WCSmartCashback\Admin\Product_Fields;
use SaeedGholami\WCSmartCashback\Admin\Rules_Admin;
use SaeedGholami\WCSmartCashback\Admin\Order_Actions;
use SaeedGholami\WCSmartCashback\Admin\Guest_Coupon_Report;
use SaeedGholami\WCSmartCashback\Admin\Message_Admin;
use SaeedGholami\WCSmartCashback\Admin\Wallet_Expiry_Report;
use SaeedGholami\WCSmartCashback\Cashback\Calculator;
use SaeedGholami\WCSmartCashback\Cashback\Order_Processor;
use SaeedGholami\WCSmartCashback\Cashback\Refund_Handler;
use SaeedGholami\WCSmartCashback\Cashback\Rule_Engine;
use SaeedGholami\WCSmartCashback\Coupon\Guest_Coupon;
use SaeedGholami\WCSmartCashback\Coupon\Coupon_Validator;
use SaeedGholami\WCSmartCashback\Coupon\Guest_Coupon_Link;
use SaeedGholami\WCSmartCashback\Identity\Guest_Profile;
use SaeedGholami\WCSmartCashback\Frontend\My_Account;
use SaeedGholami\WCSmartCashback\Frontend\Displays;
use SaeedGholami\WCSmartCashback\Frontend\Order_Cashback;
use SaeedGholami\WCSmartCashback\Public_Api\View_Service;
use SaeedGholami\WCSmartCashback\Wallet\Balance_Service;
use SaeedGholami\WCSmartCashback\Wallet\Checkout_Wallet;
use SaeedGholami\WCSmartCashback\Wallet\Payment_Gateway;
use SaeedGholami\WCSmartCashback\Wallet\Reservation_Service;
use SaeedGholami\WCSmartCashback\Wallet\Expiration_Service;
use SaeedGholami\WCSmartCashback\Sms\Provider_Factory;
use SaeedGholami\WCSmartCashback\Sms\Sms_Service;
use SaeedGholami\WCSmartCashback\Integrations\Elementor\Integration as Elementor_Integration;

final class Plugin {
	private static ?self $instance = null;
	private ?Order_Processor $processor = null;
	private ?View_Service $views = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	public function views(): View_Service {
		if ( ! $this->views ) {
			$this->views = new View_Service( new Balance_Service() );
		}
		return $this->views;
	}

	public function processor(): ?Order_Processor {
		return $this->processor;
	}

	public static function register_wallet_gateway( array $gateways ): array {
		if ( 'yes' !== Settings::get( 'wallet_enabled', 'yes' ) || 'yes' === Settings::get( 'allow_partial_payment', 'yes' ) ) {
			return $gateways;
		}
		$gateways[] = Payment_Gateway::class;
		return $gateways;
	}

	public function boot(): void {
		Database::maybe_migrate();
		Settings::migrate_print_content();
		if ( is_admin() ) {
			if ( get_option( 'wcscw_schema_repair_error' ) ) {
				add_action(
					'admin_notices',
					static function (): void {
						echo '<div class="notice notice-error"><p>' . esc_html__( 'تعمیر جداول کیف پول کامل نشد. دسترسی دیتابیس را بررسی کنید و سپس یک‌بار صفحه مدیریت را تازه‌سازی کنید.', 'wc-smart-cashback-wallet' ) . '</p></div>';
					}
				);
			}
			$guest_coupon_report  = new Guest_Coupon_Report();
			$message_admin        = new Message_Admin();
			$wallet_expiry_report = new Wallet_Expiry_Report();
			( new Admin_Menu( $guest_coupon_report, $message_admin, $wallet_expiry_report, new Dashboard() ) )->register();
			$guest_coupon_report->register();
			$message_admin->register();
			$wallet_expiry_report->register();
			( new Product_Fields() )->register();
			( new Rules_Admin() )->register();
		}
		if ( 'yes' !== Settings::get( 'enabled', 'yes' ) ) {
			return;
		}
		$wallet          = new Balance_Service();
		$this->views     = new View_Service( $wallet );
		$guest_profile   = new Guest_Profile();
		$this->processor = new Order_Processor( new Calculator(), new Rule_Engine(), $wallet, new Guest_Coupon(), $guest_profile );
		$refund          = new Refund_Handler( $wallet );
		$account         = new My_Account( $wallet );
		$displays        = new Displays( $this->processor, $wallet, $this->views );
		$order_cashback  = new Order_Cashback( $this->views, $this->processor );
		$checkout_wallet = new Checkout_Wallet( new Reservation_Service( $wallet ) );
		$expiration      = new Expiration_Service();
		$sms             = new Sms_Service( Provider_Factory::make() );
		if ( is_admin() ) {
			( new Order_Actions( $this->processor, $wallet, new Guest_Coupon() ) )->register();
		}

		add_action( 'woocommerce_order_status_changed', array( $this->processor, 'on_status_changed' ), 20, 4 );
		add_action( 'woocommerce_payment_complete', array( $this->processor, 'prepare_by_id' ), 20, 1 );
		add_action( 'woocommerce_order_status_on-hold', array( $this->processor, 'prepare_by_id' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this->processor, 'prepare_by_id' ), 20, 1 );
		add_action( 'wcscw_release_pending_cashback', array( $this->processor, 'release_pending' ) );
		add_action( 'woocommerce_order_refunded', array( $refund, 'handle' ), 20, 2 );
		add_filter( 'woocommerce_payment_gateways', array( self::class, 'register_wallet_gateway' ) );
		$account->register();
		$displays->register();
		$order_cashback->register();
		$checkout_wallet->register();
		$expiration->register();
		$sms->register();
		if ( class_exists( Elementor_Integration::class ) ) {
			try {
				( new Elementor_Integration() )->register();
			} catch ( \Throwable $error ) {
				Logger::log( 'error', 'Elementor integration could not be initialized: ' . $error->getMessage() );
			}
		} elseif ( is_admin() ) {
			add_action(
				'admin_notices',
				static function (): void {
					echo '<div class="notice notice-error"><p>' .
						esc_html__( 'فایل‌های یکپارچه‌سازی المنتور کامل نیستند. لطفاً نسخه سالم افزونه را دوباره نصب کنید؛ سایر بخش‌های سایت همچنان فعال می‌مانند.', 'wc-smart-cashback-wallet' ) .
						'</p></div>';
				}
			);
		}
		( new Coupon_Validator() )->register();
		( new Guest_Coupon_Link() )->register();
		add_action( 'user_register', array( $guest_profile, 'link_user' ), 20 );
		add_action( 'profile_update', array( $guest_profile, 'link_user' ), 20 );
		do_action( 'wcscw_loaded', $this );

	}
}
