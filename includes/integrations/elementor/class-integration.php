<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Integrations\Elementor;

use SaeedGholami\WCSmartCashback\Message_Registry;

final class Integration {
	public function register(): void {
		if ( defined( 'WCSCWE_VERSION' ) ) {
			add_action( 'admin_notices', array( $this, 'legacy_notice' ) );
			return;
		}
		if ( did_action( 'elementor/loaded' ) ) {
			$this->initialize();
		} else {
			add_action( 'elementor/loaded', array( $this, 'initialize' ) );
		}
	}

	public function initialize(): void {
		if ( ! defined( 'ELEMENTOR_VERSION' ) || version_compare( ELEMENTOR_VERSION, '3.20.0', '<' ) ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ), 5 );
		add_action( 'elementor/elements/categories_registered', array( $this, 'category' ) );
		add_action( 'elementor/widgets/register', array( $this, 'widgets' ), 5 );
		add_action( 'elementor/dynamic_tags/register', array( $this, 'dynamic_tags' ) );
	}

	public function register_assets(): void {
		wp_register_style( 'wcscwe-widgets', WCSCW_URL . 'assets/css/elementor-widgets.css', array(), WCSCW_VERSION );
		wp_register_script( 'wcscwe-widgets', WCSCW_URL . 'assets/js/elementor-widgets.js', array(), WCSCW_VERSION, true );
		wp_localize_script( 'wcscwe-widgets', 'wcscwElementor', array( 'copied' => Message_Registry::get( 'interface_copy_success' ) ) );
	}

	public function category( \Elementor\Elements_Manager $manager ): void {
		$manager->add_category( 'wcscw', array( 'title' => 'کش‌بک و کیف پول', 'icon' => 'fa fa-wallet' ) );
	}

	public function widgets( \Elementor\Widgets_Manager $manager ): void {
		require_once WCSCW_PATH . 'includes/integrations/elementor/class-widgets.php';
		foreach (
			array(
				\SaeedGholami\WCSCWElementor\Wallet_Balance_Widget::class,
				\SaeedGholami\WCSCWElementor\Wallet_Transactions_Widget::class,
				\SaeedGholami\WCSCWElementor\Order_Cashback_Widget::class,
				\SaeedGholami\WCSCWElementor\Product_Cashback_Widget::class,
				\SaeedGholami\WCSCWElementor\Cashback_Estimate_Widget::class,
				\SaeedGholami\WCSCWElementor\Wallet_Redeem_Widget::class,
				\SaeedGholami\WCSCWElementor\Guest_Coupon_Widget::class,
				\SaeedGholami\WCSCWElementor\Cashback_History_Widget::class,
				\SaeedGholami\WCSCWElementor\Wallet_Stats_Widget::class,
				\SaeedGholami\WCSCWElementor\Wallet_Button_Widget::class,
			) as $widget
		) {
			$manager->register( new $widget() );
		}
	}

	public function dynamic_tags( \Elementor\Core\DynamicTags\Manager $manager ): void {
		if ( ! class_exists( '\Elementor\Core\DynamicTags\Tag' ) || ! class_exists( '\Elementor\Modules\DynamicTags\Module' ) ) {
			return;
		}
		require_once WCSCW_PATH . 'includes/integrations/elementor/class-dynamic-tags.php';
		$manager->register_group( 'wcscw', array( 'title' => __( 'کش‌بک و کیف پول', 'wc-smart-cashback-wallet' ) ) );
		$manager->register( new Wallet_Balance_Tag() );
		$manager->register( new Product_Cashback_Tag() );
		$manager->register( new Order_Cashback_Tag() );
	}

	public function legacy_notice(): void {
		echo '<div class="notice notice-warning"><p><strong>ویجت‌های Elementor اکنون داخل افزونه اصلی هستند.</strong> برای جلوگیری از تداخل، ادان قدیمی فعلاً ویجت‌ها را مدیریت می‌کند. پس از غیرفعال‌کردن ادان مستقل، ویجت‌های داخلی با همان نام‌ها فعال می‌شوند.</p></div>';
	}
}
