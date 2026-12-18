<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Admin;

use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Identity\Phone_Normalizer;
use SaeedGholami\WCSmartCashback\Persian_Date;
use SaeedGholami\WCSmartCashback\Plugin;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Sms\Pattern_Parameter_Parser;
use SaeedGholami\WCSmartCashback\Sms\Pattern_Request;
use SaeedGholami\WCSmartCashback\Sms\Provider_Factory;
use SaeedGholami\WCSmartCashback\Sms\Provider_Health;
use SaeedGholami\WCSmartCashback\Sms\Provider_Registry;
use SaeedGholami\WCSmartCashback\Sms\Provider_Result;
use SaeedGholami\WCSmartCashback\Sms\Sms_Service;
use SaeedGholami\WCSmartCashback\Wallet\Balance_Service;

/**
 * رابط فارسی مدیریت افزونه.
 */
final class Admin_Menu {
	private const SMS_HEALTH_OPTION = 'wcscw_sms_health';
	private const SUPPORT_ACTION = 'wcscw_send_support_message';
	private const SUPPORT_EMAIL = 'support@saeedgholami.ir';
	private const SUPPORT_PLUGIN_NAME = 'کیف پول و کش‌بک هوشمند ووکامرس';
	private const SUPPORT_MESSAGE_MAX_LENGTH = 5000;
	private const SUPPORT_ERROR_TRANSIENT_PREFIX = 'wcscw_support_mail_error_';
	private const SUPPORT_ERROR_TTL = 900;
	private const SUPPORT_SUBJECTS = array(
		'suggestion' => 'پیشنهاد',
		'bug'        => 'باگ',
		'contact'    => 'ارتباط',
	);
	private array $order_action_forms = array();

	public function __construct(
		private Guest_Coupon_Report $guest_coupon_report,
		private Message_Admin $message_admin,
		private Wallet_Expiry_Report $wallet_expiry_report,
		private Dashboard $dashboard_admin
	) {
	}

	public function register(): void {
		$this->dashboard_admin->register();
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_post_wcscw_save_settings', array( $this, 'save' ) );
		add_action( 'wp_ajax_wcscw_save_settings', array( $this, 'save_ajax' ) );
		add_action( 'wp_ajax_wcscw_search_categories', array( $this, 'search_categories' ) );
		add_action( 'wp_ajax_wcscw_search_states', array( $this, 'search_states' ) );
		add_action( 'admin_post_wcscw_print_card', array( $this, 'print_card' ) );
		add_action( 'admin_post_wcscw_sms_test', array( $this, 'sms_test' ) );
		add_action( 'admin_post_wcscw_sms_resend', array( $this, 'sms_resend' ) );
		add_action( 'admin_post_wcscw_sms_cancel', array( $this, 'sms_cancel' ) );
		add_action( 'admin_post_wcscw_sms_delivery_check', array( $this, 'sms_delivery_check' ) );
		add_action( 'admin_post_wcscw_wallet_adjust', array( $this, 'wallet_adjust' ) );
		add_action( 'admin_post_wcscw_rebuild_legacy', array( $this, 'rebuild_legacy' ) );
		add_action( 'admin_post_' . self::SUPPORT_ACTION, array( $this, 'send_support_message' ) );
		add_action( 'add_meta_boxes', array( $this, 'order_box' ) );
		add_action( 'admin_footer', array( $this, 'render_order_action_forms' ) );
	}

	public function menu(): void {
		add_menu_page( 'کش‌بک و کیف پول', 'کش‌بک و کیف پول', 'manage_wcscw', 'wcscw', array( $this, 'dashboard' ), 'dashicons-money-alt', 56 );
		$pages = array(
			'wcscw'                     => array( 'title' => 'داشبورد', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'dashboard' ), 'position' => 1 ),
			'wcscw-rules'               => array( 'title' => 'قوانین کش‌بک', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'rules' ), 'position' => 10 ),
			'wcscw-reports'             => array( 'title' => 'نمای کلی گزارش‌ها', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'reports' ), 'position' => 20 ),
			'wcscw-wallets'             => array( 'title' => 'کیف پول‌ها', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'wallets' ), 'position' => 21 ),
			'wcscw-transactions'        => array( 'title' => 'تراکنش‌ها', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'transactions' ), 'position' => 22 ),
			'wcscw-guest-coupons'       => array( 'title' => 'کوپن‌های مهمان', 'capability' => 'manage_wcscw', 'callback' => array( $this->guest_coupon_report, 'page' ), 'position' => 23 ),
			'wcscw-wallet-expiry'       => array( 'title' => 'انقضای اعتبار', 'capability' => 'manage_wcscw_wallets', 'callback' => array( $this->wallet_expiry_report, 'page' ), 'position' => 24 ),
			'wcscw-sms-logs'            => array( 'title' => 'گزارش پیامک', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'sms_logs' ), 'position' => 25 ),
			'wcscw-settings'            => array( 'title' => 'تنظیمات عمومی', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'settings' ), 'position' => 30 ),
			'wcscw-settings-wallet'     => array( 'title' => 'تنظیمات کیف پول', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'settings' ), 'position' => 31 ),
			'wcscw-settings-guest'      => array( 'title' => 'تنظیمات مشتری مهمان', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'settings' ), 'position' => 32 ),
			'wcscw-settings-display'    => array( 'title' => 'تنظیمات نمایش', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'settings' ), 'position' => 33 ),
			'wcscw-messages'            => array( 'title' => 'پیام‌ها و متن‌ها', 'capability' => 'manage_wcscw', 'callback' => array( $this->message_admin, 'page' ), 'position' => 34 ),
			'wcscw-settings-sms'        => array( 'title' => 'تنظیمات پیامک', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'settings' ), 'position' => 35 ),
			'wcscw-settings-shortcodes' => array( 'title' => 'شورتکدها', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'settings' ), 'position' => 36 ),
			'wcscw-print'               => array( 'title' => 'کارت چاپی', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'settings' ), 'position' => 37 ),
			'wcscw-settings-privacy'    => array( 'title' => 'حریم خصوصی', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'settings' ), 'position' => 38 ),
			'wcscw-status'              => array( 'title' => 'وضعیت سیستم', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'status' ), 'position' => 50 ),
			'wcscw-rebuild'             => array( 'title' => 'بازسازی داده‌های قدیمی', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'rebuild' ), 'position' => 51 ),
			'wcscw-help'                => array( 'title' => 'راهنما', 'capability' => 'manage_wcscw', 'callback' => array( $this, 'help' ), 'position' => 52 ),
		);
		foreach ( $pages as $slug => $page ) {
			add_submenu_page( 'wcscw', $page['title'], $page['title'], $page['capability'], $slug, $page['callback'], $page['position'] );
		}
	}

	public function assets( string $hook ): void {
		$is_plugin_page = str_contains( $hook, 'wcscw' );
		$is_product     = in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && 'product' === get_current_screen()?->post_type;
		$is_product_category = 'product_cat' === get_current_screen()?->taxonomy;
		$screen_id      = (string) get_current_screen()?->id;
		$is_order       = 'shop_order' === get_current_screen()?->post_type || str_contains( $screen_id, 'wc-orders' );
		if ( ! $is_plugin_page && ! $is_product && ! $is_product_category && ! $is_order ) {
			return;
		}
		wp_enqueue_style( 'wcscw-admin', WCSCW_URL . 'assets/css/admin.css', array(), WCSCW_VERSION );
		if ( str_contains( $hook, 'wcscw-print' ) ) {
			wp_enqueue_style( 'wcscw-print-preview', WCSCW_URL . 'assets/css/print.css', array(), WCSCW_VERSION );
			wp_enqueue_script( 'wcscw-print-qr', WCSCW_URL . 'assets/js/print-qr.js', array(), WCSCW_VERSION, true );
		}
		$dependencies = array( 'jquery' );
		$needs_enhanced_select = $is_plugin_page;
		if ( $needs_enhanced_select ) {
			wp_enqueue_style( 'woocommerce_admin_styles' );
			wp_enqueue_script( 'wc-enhanced-select' );
			$dependencies[] = 'wc-enhanced-select';
		}
		wp_enqueue_script( 'wcscw-admin', WCSCW_URL . 'assets/js/admin.js', $dependencies, WCSCW_VERSION, true );
		if ( $is_plugin_page || $is_product || $is_product_category ) {
			wp_enqueue_script( 'wcscw-jalali-datepicker', WCSCW_URL . 'assets/js/jalali-datepicker.js', array( 'wcscw-admin' ), WCSCW_VERSION, true );
		}
		if ( str_contains( $hook, 'wcscw-print' ) || ( str_contains( $hook, 'wcscw-settings' ) && 'print' === ( $_GET['tab'] ?? '' ) ) ) {
			wp_enqueue_media();
		}
		wp_localize_script(
			'wcscw-admin',
			'wcscwAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'wcscw_save_settings' ),
				'saving' => 'در حال ذخیره…',
				'saved' => 'تنظیمات با موفقیت ذخیره شد.',
				'error' => 'ذخیره تنظیمات انجام نشد. ورودی‌ها را بررسی و دوباره تلاش کنید.',
				'enabled' => 'فعال',
				'disabled' => 'غیرفعال',
				'categoryNonce' => wp_create_nonce( 'wcscw_search_categories' ),
				'stateNonce' => wp_create_nonce( 'wcscw_search_states' ),
				'searching' => 'در حال جست‌وجو…',
				'noResults' => 'نتیجه‌ای پیدا نشد.',
				'selectCountry' => 'ابتدا کشور را انتخاب کنید.',
			)
		);
	}

	private function header( string $title, string $description = '' ): void {
		echo '<div class="wrap wcscw-admin" dir="rtl"><header class="wcscw-admin__header"><div class="wcscw-admin__header-main"><span class="wcscw-admin__header-icon dashicons dashicons-money-alt" aria-hidden="true"></span><div><span class="wcscw-admin__eyebrow">کیف پول و کش‌بک هوشمند ووکامرس</span><h1>' . esc_html( $title ) . '</h1>';
		if ( $description ) {
			echo '<p>' . esc_html( $description ) . '</p>';
		}
		echo '</div></div><span class="wcscw-admin__version">نسخه ' . esc_html( WCSCW_VERSION ) . '</span></header>';
	}

	public function dashboard(): void {
		$this->dashboard_admin->page();
	}

	public function reports(): void {
		$this->header( 'گزارش‌ها', 'همه گزارش‌های مالی، عملیاتی و چرخه عمر اعتبار در یک بخش' );
		$reports = array(
			'wcscw-wallets'       => array( 'label' => 'کیف پول‌ها', 'capability' => 'manage_wcscw', 'icon' => 'dashicons-money-alt', 'description' => 'موجودی مشتریان و عملیات تعدیل کنترل‌شده' ),
			'wcscw-transactions'  => array( 'label' => 'تراکنش‌ها', 'capability' => 'manage_wcscw', 'icon' => 'dashicons-list-view', 'description' => 'دفترکل واریزها، برداشت‌ها و مانده پس از تراکنش' ),
			'wcscw-guest-coupons' => array( 'label' => 'کوپن‌های مهمان', 'capability' => 'manage_wcscw', 'icon' => 'dashicons-tickets-alt', 'description' => 'صدور، اعتبار، مصرف و اتصال کوپن‌های کش‌بک' ),
			'wcscw-sms-logs'      => array( 'label' => 'پیامک‌ها', 'capability' => 'manage_wcscw', 'icon' => 'dashicons-email-alt', 'description' => 'وضعیت صف، ارسال، تحویل و خطاهای پیامکی' ),
			'wcscw-wallet-expiry' => array( 'label' => 'انقضای اعتبار', 'capability' => 'manage_wcscw_wallets', 'icon' => 'dashicons-clock', 'description' => 'اعتبارهای فعال، نزدیک انقضا و منقضی‌شده' ),
		);
		echo '<section class="wcscw-help-grid wcscw-report-hub">';
		foreach ( $reports as $slug => $report ) {
			if ( ! current_user_can( $report['capability'] ) ) {
				continue;
			}
			echo '<a class="wcscw-panel wcscw-help-card wcscw-hub-card" href="' . esc_url( admin_url( 'admin.php?page=' . $slug ) ) . '"><span class="wcscw-help-card__icon dashicons ' . esc_attr( $report['icon'] ) . '" aria-hidden="true"></span><span class="wcscw-section-kicker">گزارش</span><h2>' . esc_html( $report['label'] ) . '</h2><p>' . esc_html( $report['description'] ) . '</p><span class="wcscw-hub-card__action">مشاهده گزارش ←</span></a>';
		}
		echo '</section></div>';
	}

	public function settings(): void {
		$s      = wp_parse_args( get_option( Settings::OPTION, array() ), Settings::defaults() );
		$tabs   = array( 'general' => 'عمومی', 'wallet' => 'کیف پول', 'guest' => 'مهمان', 'display' => 'نمایش', 'shortcodes' => 'شورتکدها', 'sms' => 'پیامک', 'print' => 'کارت چاپی', 'privacy' => 'حریم خصوصی' );
		$page_tabs = array_flip( $this->settings_pages() );
		$page = sanitize_key( $_GET['page'] ?? '' );
		$active = sanitize_key( $_GET['tab'] ?? ( $page_tabs[ $page ] ?? 'general' ) );
		if ( ! isset( $tabs[ $active ] ) ) {
			$active = 'general';
		}
		$this->header( 'تنظیمات — ' . $tabs[ $active ], 'تنظیمات این بخش به‌صورت امن و مستقل ذخیره می‌شوند.' );
		if ( isset( $_GET['updated'] ) ) {
			echo '<div class="wcscw-toast wcscw-toast--success" role="status">تنظیمات با موفقیت ذخیره شد.</div>';
		}
		if ( 'shortcodes' === $active ) {
			$this->shortcodes();
			echo '</div>';
			return;
		}
		echo '<form class="wcscw-settings-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'wcscw_save_settings' );
		echo '<input type="hidden" name="action" value="wcscw_save_settings"><input type="hidden" name="tab" value="' . esc_attr( $active ) . '"><section class="wcscw-panel">';
		$this->render_settings_group( $active, $s );
		echo '<footer class="wcscw-form-actions"><button class="button button-primary button-hero" type="submit">ذخیره تنظیمات</button><span>تغییرات پس از ذخیره اعمال می‌شوند.</span></footer></section></form>';
		if ( 'sms' === $active ) {
			$this->sms_tools();
		}
		echo '</div>';
	}

	private function settings_pages(): array {
		return array(
			'general'    => 'wcscw-settings',
			'wallet'     => 'wcscw-settings-wallet',
			'guest'      => 'wcscw-settings-guest',
			'display'    => 'wcscw-settings-display',
			'shortcodes' => 'wcscw-settings-shortcodes',
			'sms'        => 'wcscw-settings-sms',
			'print'      => 'wcscw-print',
			'privacy'    => 'wcscw-settings-privacy',
		);
	}

	private function render_settings_group( string $group, array $s ): void {
		$groups = array(
			'general' => array(
				'title' => 'تنظیمات عمومی',
				'description' => 'رفتار اصلی محاسبه و تعلق کش‌بک را کنترل کنید.',
				'fields' => array(
					array( 'enabled', 'فعال‌سازی افزونه', 'toggle', 'محاسبه و ثبت کش‌بک را فعال می‌کند.' ),
					array( 'credit_status', 'زمان فعال‌سازی کش‌بک', 'select', 'اعتبار کیف پول یا کوپن از لحظه رسیدن سفارش به این وضعیت قابل استفاده و تاریخ انقضای آن آغاز می‌شود. در لغو، ناموفق‌شدن یا استرداد سفارش، اعتبار صادرشده باطل خواهد شد.', array( 'processing' => 'در حال انجام (پس از پرداخت)', 'completed' => 'تکمیل‌شده' ) ),
					array( 'cashback_holding_days', 'دوره انتظار پس از وضعیت قطعی (روز)', 'number', 'صفر یعنی واریز یا صدور فوری؛ در مدت انتظار نتیجه سفارش pending می‌ماند.' ),
					array( 'calculation_basis', 'مبنای محاسبه', 'select', 'مبلغ پایه برای محاسبه کش‌بک.', array( 'items_after_discount_ex_tax' => 'اقلام پس از تخفیف، بدون مالیات و ارسال', 'items_after_discount_inc_tax' => 'اقلام پس از تخفیف، با مالیات', 'order_total' => 'مبلغ نهایی سفارش' ) ),
					array( 'combination_mode', 'روش ترکیب قوانین', 'select', 'هنگام وجود چند کش‌بک، نتیجه چگونه انتخاب شود.', array( 'sum' => 'جمع محصول و سبد', 'maximum' => 'بیشترین مبلغ', 'minimum' => 'کمترین مبلغ', 'product_only' => 'فقط محصول', 'cart_only' => 'فقط سبد', 'priority' => 'بالاترین اولویت' ) ),
					array( 'category_combination_mode', 'تعارض چند دسته', 'select', 'اگر محصول در چند دسته دارای کش‌بک بود.', array( 'maximum' => 'بیشترین مقدار', 'minimum' => 'کمترین مقدار', 'priority' => 'اولویت بالاتر', 'sum' => 'جمع قوانین', 'deepest' => 'دسته عمیق‌تر', 'parent' => 'دسته والد' ) ),
					array( 'maximum_order_cashback', 'سقف کش‌بک هر سفارش', 'number', 'خالی یعنی بدون سقف.' ),
					array( 'minimum_credit_amount', 'حداقل مبلغ قابل واریز', 'number', 'مبالغ کمتر از این مقدار واریز نمی‌شوند.' ),
					array( 'allow_sale_products', 'محصولات حراجی', 'toggle', 'به محصولات حراجی نیز کش‌بک تعلق بگیرد.' ),
					array( 'allow_coupon_orders', 'سفارش دارای کوپن', 'toggle', 'استفاده از کوپن مانع کش‌بک نباشد.' ),
				),
			),
			'wallet' => array(
				'title' => 'تنظیمات کیف پول',
				'description' => 'حدود مصرف موجودی در پرداخت سفارش.',
				'fields' => array(
					array( 'wallet_enabled', 'فعال‌سازی پرداخت با کیف پول', 'toggle', 'روش پرداخت کیف پول را در تسویه‌حساب نمایش می‌دهد.' ),
					array( 'wallet_usage_mode', 'نحوه استفاده از کیف پول', 'select', 'در حالت خودکار، با روشن‌کردن کلید بیشترین مبلغ مجاز اعمال می‌شود.', array( 'automatic' => 'استفاده خودکار از حداکثر موجودی', 'custom' => 'انتخاب مبلغ توسط مشتری', 'full_only' => 'فقط پرداخت کامل با کیف پول', 'disabled' => 'غیرفعال' ) ),
					array( 'wallet_minimum_spend', 'حداقل موجودی قابل مصرف', 'number', 'حداقل اعتبار لازم برای استفاده.' ),
					array( 'wallet_maximum_percent', 'حداکثر درصد قابل پرداخت', 'number', 'برای پرداخت کامل مقدار ۱۰۰ را وارد کنید؛ مقدار کمتر، درگاه کیف پول را پنهان می‌کند.' ),
					array( 'wallet_maximum_amount', 'سقف مبلغ مصرف در هر سفارش', 'number', 'خالی یعنی فقط سقف درصدی اعمال شود.' ),
					array( 'wallet_include_shipping', 'پرداخت هزینه ارسال', 'toggle', 'اعتبار برای هزینه ارسال نیز قابل مصرف باشد.' ),
					array( 'wallet_include_tax', 'پرداخت مالیات', 'toggle', 'اعتبار برای مالیات نیز قابل مصرف باشد.' ),
					array( 'wallet_allow_coupons', 'استفاده همراه کوپن', 'toggle', 'پرداخت کیف پول همراه کوپن مجاز باشد.' ),
					array( 'allow_partial_payment', 'پرداخت ترکیبی', 'toggle', 'بخشی از سفارش با کیف پول و باقی‌مانده با درگاه عادی پرداخت شود.' ),
					array( 'wallet_step_type', 'نوع گام کنترل مبلغ', 'select', 'دکمه‌های + و − با مبلغ ثابت یا درصدی از سقف حرکت کنند.', array( 'fixed' => 'مبلغ ثابت', 'percentage' => 'درصد از سقف قابل استفاده' ) ),
					array( 'wallet_step_value', 'مقدار هر گام', 'number', 'مبلغ یا درصد هر بار افزایش/کاهش.' ),
					array( '', 'نمایش اجزای کارت کیف پول در تسویه‌حساب', 'section', 'هر بخش را مستقل نمایش دهید یا پنهان کنید. کلید اصلی استفاده و پیام‌های ضروری همیشه در دسترس می‌مانند.' ),
					array( 'wallet_checkout_show_available', 'نمایش موجودی قابل استفاده', 'toggle', 'موجودی فعلی مشتری زیر عنوان کیف پول نمایش داده شود.' ),
					array( 'wallet_checkout_show_order_total', 'نمایش مبلغ سفارش', 'toggle', 'مبلغ قابل پرداخت سفارش در خلاصه کارت نمایش داده شود.' ),
					array( 'wallet_checkout_show_maximum', 'نمایش حداکثر قابل استفاده', 'toggle', 'سقف اعتبار مجاز برای سفارش نمایش داده شود.' ),
					array( 'wallet_checkout_show_selected', 'نمایش اعتبار انتخاب‌شده', 'toggle', 'مبلغ فعلی انتخاب‌شده از کیف پول نمایش داده شود.' ),
					array( 'wallet_checkout_show_remaining', 'نمایش مانده پرداخت', 'toggle', 'مبلغ باقی‌مانده برای پرداخت با درگاه نمایش داده شود.' ),
					array( 'wallet_checkout_show_payable', 'نمایش مبلغ نهایی قابل پرداخت', 'toggle', 'مبلغی که مشتری پس از کسر اعتبار باید پرداخت کند، به‌صورت برجسته در انتهای کارت نمایش داده شود.' ),
					array( 'wallet_checkout_show_amount_controls', 'نمایش کنترل انتخاب مبلغ', 'toggle', 'فیلد مبلغ، دکمه‌های + و − و دکمه «اعمال مبلغ» نمایش داده شوند.' ),
					array( 'wallet_checkout_show_helper', 'نمایش متن راهنما', 'toggle', 'راهنمای کوتاه زیر کنترل مبلغ نمایش داده شود.' ),
					array( 'wallet_checkout_show_use_all', 'نمایش دکمه استفاده از کل اعتبار', 'toggle', 'میان‌بر انتخاب و اعمال حداکثر مبلغ مجاز نمایش داده شود.' ),
					array( 'wallet_checkout_show_remove', 'نمایش دکمه حذف اعتبار', 'toggle', 'پس از اعمال اعتبار، امکان حذف آن در کارت نمایش داده شود.' ),
					array( 'wallet_expiry_enabled', 'انقضای اعتبارهای جدید', 'toggle', 'برای هر واریز کش‌بک یک تاریخ انقضای مستقل ثبت می‌شود.' ),
					array( 'wallet_expiry_days', 'مهلت اعتبار به روز', 'number', 'اعتبارهای قدیمی در مهاجرت به‌صورت بدون انقضا حفظ می‌شوند.' ),
					array( 'wallet_expiry_basis', 'مبدأ محاسبه انقضا', 'select', 'مبدأ زمانی هر lot اعتبار.', array( 'created' => 'تاریخ ایجاد کش‌بک', 'finalized' => 'تاریخ قطعی‌شدن', 'released' => 'تاریخ آزادشدن پس از Holding Period' ) ),
					array( 'wallet_expiry_hour', 'ساعت انقضا', 'text', 'ساعت محلی فروشگاه با قالب 23:59.' ),
					array( 'wallet_expiry_notice_days', 'هشدار انقضا از چند روز قبل', 'number', 'در خلاصه کیف پول نمایش داده می‌شود.' ),
				),
			),
			'guest' => array(
				'title' => 'کش‌بک مشتری مهمان',
				'description' => 'نحوه ساخت کوپن برای خریدهای بدون حساب کاربری.',
				'fields' => array(
					array( 'guest_coupon_enabled', 'فعال‌سازی کوپن مهمان', 'toggle', 'برای مهمان به‌جای کیف پول کوپن ایجاد می‌شود.' ),
					array( 'guest_coupon_prefix', 'پیشوند کوپن', 'text', 'پیشوند کوتاه و قابل تشخیص، مانند CB-.' ),
					array( 'guest_coupon_pattern', 'الگوی امن کد کوپن', 'text', 'متغیرها: {order_id}، {order_number}، {phone_last4} و الزاماً {random:4|6|8|10}.' ),
					array( 'guest_coupon_case', 'حروف کد کوپن', 'select', 'نمایش کد به حروف بزرگ یا کوچک.', array( 'upper' => 'حروف بزرگ', 'lower' => 'حروف کوچک' ) ),
					array( 'guest_coupon_separator', 'جداکننده کد', 'text', 'برای خوانایی معمولاً خط تیره مناسب است.' ),
					array( 'guest_coupon_expiry_days', 'اعتبار کوپن به روز', 'number', 'پس از این مدت کوپن منقضی می‌شود.' ),
					array( 'guest_coupon_individual', 'استفاده انفرادی', 'toggle', 'کوپن کش‌بک همراه کوپن دیگری استفاده نشود.' ),
					array( 'guest_coupon_minimum', 'حداقل مبلغ خرید بعدی', 'number', 'حداقل جمع سبد برای استفاده از کوپن.' ),
					array( 'guest_coupon_maximum', 'حداکثر مبلغ خرید بعدی', 'number', 'Maximum Spend ووکامرس؛ خالی یعنی بدون سقف خرید.' ),
					array( 'guest_coupon_exclude_sale', 'عدم اعمال روی حراجی‌ها', 'toggle', 'محصولات حراجی از محاسبه این کوپن کنار گذاشته شوند.' ),
					array( 'guest_coupon_products', 'محدودیت محصولات', 'ajax_products', 'نام یا شناسه محصول را جست‌وجو کنید؛ خالی یعنی همه محصولات.' ),
					array( 'guest_coupon_categories', 'محدودیت دسته‌ها', 'ajax_categories', 'نام دسته را جست‌وجو کنید؛ خالی یعنی همه دسته‌ها.' ),
					array( 'guest_link_behavior', 'رفتار پس از عضویت مهمان', 'select', 'سوابق مهمان به حساب جدید متصل شوند یا اعتبارهای مصرف‌نشده نیز منتقل شوند.', array( 'history_only' => 'فقط اتصال سوابق', 'transfer_open_credit' => 'اتصال سوابق و انتقال اعتبار باز' ) ),
					array( 'email_guest_enabled', 'ارسال اطلاع‌رسانی', 'toggle', 'اطلاعات کوپن برای مشتری ارسال شود.' ),
				),
			),
			'display' => array(
				'title' => 'نمایش و پیام‌ها',
				'description' => 'محل نمایش و متن پیام‌های قابل مشاهده مشتری.',
				'fields' => array(
					array( 'display_product_estimate', 'نمایش در محصول', 'toggle', 'تخمین کش‌بک در صفحه محصول.' ),
					array( 'display_product_quick_view', 'نمایش پیام کش‌بک در نمایش سریع محصول', 'toggle', 'در صورت فعال‌بودن، پیام کش‌بک داخل نمایش سریع قالب‌هایی مانند Woodmart نیز نمایش داده می‌شود.' ),
					array( 'product_notice_position', 'محل اعلان محصول', 'select', 'محل نمایش سازگار با قالب‌هایی مانند Woodmart.', array( 'before_title' => 'پیش از عنوان', 'after_title' => 'پس از عنوان', 'after_price' => 'پس از قیمت', 'before_add_to_cart' => 'پیش از افزودن به سبد', 'after_add_to_cart' => 'پس از افزودن به سبد' ) ),
					array( 'product_notice_priority', 'اولویت Hook اعلان', 'number', 'بین ۱ تا ۱۰۰؛ برای رفع تداخل قالب قابل تغییر است.' ),
					array( 'product_notice_debug', 'لاگ عیب‌یابی اعلان محصول', 'toggle', 'شناسه محصول، منبع قانون و دلیل عدم نمایش را ثبت می‌کند.' ),
					array( 'display_cart_estimate', 'نمایش در سبد خرید', 'toggle', 'ردیف کش‌بک در جمع سبد.' ),
					array( 'display_checkout_estimate', 'نمایش در تسویه‌حساب', 'toggle', 'ردیف کش‌بک در خلاصه سفارش.' ),
					array( 'display_thankyou', 'نمایش پس از خرید', 'toggle', 'پیام کش‌بک در صفحه تشکر.' ),
					array( 'product_message', 'پیام صفحه محصول', 'textarea', 'متغیر مجاز: {cashback_amount}' ),
					array( 'cart_message', 'پیام سبد خرید', 'textarea', 'متغیر مجاز: {cashback_amount}' ),
				),
			),
			'sms' => array(
				'title' => 'تنظیمات سامانه پیامکی',
				'description' => 'سامانه پیامکی را انتخاب و اطلاعات اتصال همان سرویس را وارد کنید. ارسال‌ها در پس‌زمینه انجام می‌شوند و اطلاعات محرمانه در گزارش ثبت نمی‌شود.',
				'fields' => array_merge(
					array(
					array( 'sms_section_connection', 'اتصال و روش ارسال', 'section', 'ابتدا اتصال سرویس را تنظیم و آزمایش کنید.' ),
					array( 'sms_enabled', 'فعال‌سازی پیامک', 'toggle', 'ارسال رویدادهای کش‌بک و کوپن مهمان را فعال می‌کند.' ),
					array( 'sms_provider', 'ارائه‌دهنده پیامک', 'select', 'پس از انتخاب، فقط اطلاعات اتصال همان سامانه نمایش داده می‌شود.', Provider_Registry::options() ),
					array( 'sms_mode', 'حالت ارسال', 'select', 'در حالت خودکار، وجود شناسه الگو تعیین‌کننده است.', array( 'automatic' => 'خودکار', 'text' => 'فقط متن عادی', 'pattern' => 'فقط پترن خدماتی' ) ),
					array( 'sms_timeout', 'مهلت پاسخ API', 'number', 'بین ۵ تا ۳۰ ثانیه.' ),
					),
					$this->sms_provider_fields(),
					array(
					array( 'sms_admin_phone', 'موبایل مدیر', 'text', 'گیرنده خطاهای جدی صدور کوپن.' ),
					array( 'sms_cashback_status', 'زمان ارسال پیامک کش‌بک', 'select', 'پیام فقط پس از صدور قطعی کش‌بک و رسیدن سفارش به این وضعیت صف‌بندی می‌شود.', array( 'after_credit' => 'بلافاصله پس از صدور کش‌بک', 'processing' => 'هنگام در حال انجام', 'completed' => 'هنگام تکمیل‌شده' ) ),
					array( 'sms_section_customer_events', 'رویدادهای مشتری', 'section', 'فقط رویدادهایی را روشن کنید که برای مشتری ارزش اطلاع‌رسانی دارند.' ),
					array( 'sms_event_cashback_member', 'پیامک واریز کیف پول', 'toggle', 'پس از واریز قطعی کش‌بک عضو.' ),
					array( 'sms_event_guest_coupon', 'پیامک کوپن مهمان', 'toggle', 'فقط پس از ساخت موفق کوپن.' ),
					array( 'sms_event_cashback_reversed', 'پیامک برگشت کش‌بک', 'toggle', 'پس از reversal کش‌بک.' ),
					array( 'sms_event_wallet_usage', 'پیامک مصرف کیف پول', 'toggle', 'پس از برداشت قطعی بابت سفارش.' ),
					array( 'sms_event_guest_transferred', 'پیامک انتقال کوپن', 'toggle', 'پس از انتقال اعتبار مهمان به کیف پول.' ),
					array( 'sms_event_manual_adjustment', 'پیامک تعدیل دستی', 'toggle', 'پس از افزایش یا کاهش دستی موجودی توسط مدیر.' ),
					array( 'sms_event_coupon_expiring', 'یادآوری انقضای کوپن', 'toggle', 'پیش از پایان اعتبار کوپن مهمان.' ),
					array( 'sms_section_admin_events', 'رویدادهای مدیر', 'section', 'هشدارهای عملیاتی را فقط برای شماره مدیر ارسال کنید.' ),
					array( 'sms_event_coupon_failure_admin', 'خطای صدور برای مدیر', 'toggle', 'فقط به موبایل مدیر تنظیم‌شده ارسال می‌شود.' ),
					array( 'sms_section_templates', 'قالب پیام‌ها', 'section', 'پیش‌نمایش، تعداد نویسه و متغیرهای مجاز زیر هر پیام نمایش داده می‌شود.' ),
					array( 'sms_member_template', 'متن واریز کیف پول', 'textarea', 'متغیرها: {cashback_amount}، {order_number}، {customer_name}، {wallet_balance} و {site_name}' ),
					array( 'sms_guest_template', 'متن کوپن مهمان', 'textarea', 'متغیرها: {coupon_code}، {expiry_date}، {order_number} و {customer_name}' ),
					array( 'sms_section_patterns', 'پترن‌ها', 'section', 'شناسه و ترتیب پارامترها باید دقیقاً با الگوی خدماتی پنل یکسان باشد.' ),
					array(
						'sms_member_pattern',
						'پترن واریز کیف پول مشتری عضو',
						'sms_pattern_card',
						'پس از ثبت واریز کش‌بک در کیف پول مشتری عضو استفاده می‌شود.',
						array(
							'kind'         => 'member',
							'map_key'      => 'sms_member_pattern_map',
							'event'        => 'واریز کش‌بک به کیف پول',
							'audience'     => 'مشتری عضو',
							'event_setting'=> 'sms_event_cashback_member',
							'placeholders' => array( '{cashback_amount}', '{order_number}', '{customer_name}', '{wallet_balance}', '{site_name}' ),
						),
					),
					array(
						'sms_guest_pattern',
						'پترن صدور کوپن مشتری مهمان',
						'sms_pattern_card',
						'پس از ساخته‌شدن کوپن کش‌بک برای سفارش مشتری مهمان استفاده می‌شود.',
						array(
							'kind'         => 'guest',
							'map_key'      => 'sms_guest_pattern_map',
							'event'        => 'صدور کوپن کش‌بک مهمان',
							'audience'     => 'مشتری مهمان',
							'event_setting'=> 'sms_event_guest_coupon',
							'placeholders' => array( '{customer_name}', '{cashback_amount}', '{order_number}', '{coupon_code}', '{expiry_date}', '{site_name}' ),
						),
					),
					array( 'sms_reversed_template', 'متن برگشت کش‌بک', 'textarea', 'placeholderهای عمومی قابل استفاده‌اند.' ),
					array( 'sms_wallet_usage_template', 'متن مصرف کیف پول', 'textarea', 'پس از capture کیف پول.' ),
					array( 'sms_transfer_template', 'متن انتقال مهمان', 'textarea', 'پس از انتقال قطعی.' ),
					array( 'sms_manual_adjustment_template', 'متن تعدیل دستی', 'textarea', 'متغیرها: {amount}، {wallet_balance}، {direction} و {customer_name}' ),
					array( 'sms_coupon_expiring_template', 'متن یادآوری انقضا', 'textarea', 'شامل {coupon_code} و {expiry_date}.' ),
					array( 'sms_coupon_failure_admin_template', 'متن خطای مدیر', 'textarea', 'اطلاعات حساس در این متن قرار ندهید.' ),
					array( 'sms_section_retry', 'تلاش مجدد و زمان‌بندی', 'section', 'ارسال ناموفق با فاصله کنترل‌شده دوباره صف‌بندی می‌شود.' ),
					array( 'sms_queue_enabled', 'فعال‌سازی صف', 'toggle', 'Action Scheduler و در نبود آن WP-Cron برای ارسال غیرهمزمان استفاده می‌شود.' ),
					array( 'sms_max_attempts', 'حداکثر تلاش', 'number', 'بین ۱ تا ۵.' ),
					array( 'sms_retry_delays', 'فاصله تلاش‌ها', 'text', 'ثانیه‌ها با ویرگول؛ نمونه 60,300,900.' ),
					array( 'sms_expiry_notice_days', 'یادآوری چند روز قبل', 'number', 'بین ۱ تا ۳۰ روز.' ),
					)
				),
			),
			'print' => array(
				'title' => 'طراحی کارت چاپی',
				'description' => 'رنگ، متن و اجزای کارت فارسی را تنظیم کنید.',
				'fields' => array(
					array( 'print_title', 'عنوان کارت', 'text', 'عنوان اصلی کارت هدیه.' ),
					array( 'print_message', 'پیام کارت', 'textarea', 'متغیرها: {customer_name} و {order_number}' ),
					array( 'print_template', 'قالب ظاهری', 'select', 'قالب مدرن اطلاعات را برجسته‌تر و قالب مینیمال خلوت‌تر نمایش می‌دهد.', array( 'modern' => 'مدرن', 'minimal' => 'مینیمال' ) ),
					array( 'print_preset', 'اندازه کارت', 'select', 'ابعاد استاندارد یا سفارشی.', array( 'small' => 'کارت کوچک ۱۰۰ × ۷۰ میلی‌متر', 'a6' => 'A6', 'a5' => 'A5', 'business' => 'کارت ویزیت ۸۵ × ۵۵ میلی‌متر', 'custom' => 'اندازه سفارشی' ) ),
					array( 'print_content_mode', 'محتوای پیش‌فرض چاپ', 'select', 'حالت بدون پس‌زمینه تمام نوشته‌ها، لوگو و QR را نگه می‌دارد و تصویر زمینه و آیکون‌های آن را چاپ نمی‌کند.', array( 'full' => 'کارت کامل با پس‌زمینه', 'content' => 'همه محتوا بدون پس‌زمینه و آیکون‌ها', 'variables' => 'فقط متغیرها برای کارت آماده' ) ),
					array( 'print_sheet_mode', 'کاغذ پیش‌فرض چاپ', 'select', 'کارت را در اندازه واقعی خودش یا در بالای یک برگه A4 قرار دهید.', array( 'card' => 'اندازه واقعی کارت', 'a4' => 'قرارگیری روی برگه A4' ) ),
					array( 'print_a4_offset_x', 'تنظیم افقی روی A4', 'number', 'جابجایی از مرکز بر حسب میلی‌متر؛ مقدار منفی به چپ و مقدار مثبت به راست.' ),
					array( 'print_a4_offset_y', 'فاصله از بالای A4', 'number', 'فاصله کارت از بالای برگه بر حسب میلی‌متر.' ),
					array( 'print_orientation', 'جهت کارت', 'select', 'جهت چاپ کارت.', array( 'portrait' => 'عمودی', 'landscape' => 'افقی' ) ),
					array( 'print_width', 'عرض سفارشی', 'number', 'فقط در اندازه سفارشی استفاده می‌شود.' ),
					array( 'print_height', 'ارتفاع سفارشی', 'number', 'فقط در اندازه سفارشی استفاده می‌شود.' ),
					array( 'print_unit', 'واحد سفارشی', 'select', 'واحد ابعاد سفارشی.', array( 'mm' => 'میلی‌متر', 'cm' => 'سانتی‌متر', 'px' => 'پیکسل', 'in' => 'اینچ' ) ),
					array( 'print_margin', 'حاشیه چاپ', 'number', 'بر حسب میلی‌متر.' ),
					array( 'print_padding', 'فاصله داخلی', 'number', 'بر حسب میلی‌متر.' ),
					array( 'print_primary_color', 'رنگ اصلی', 'color', 'رنگ کادر و مبلغ کش‌بک.' ),
					array( 'print_text_color', 'رنگ متن', 'color', 'رنگ اصلی نوشته‌ها.' ),
					array( 'print_overlay_color', 'رنگ پوشش پس‌زمینه', 'color', 'برای خوانایی متن روی تصویر.' ),
					array( 'print_overlay_opacity', 'شفافیت پوشش', 'number', 'بین صفر تا صد.' ),
					array( 'print_border_radius', 'گردی گوشه‌ها', 'number', 'مقدار بر حسب پیکسل.' ),
					array( 'print_border_width', 'ضخامت کادر', 'number', 'مقدار بر حسب پیکسل.' ),
					array( 'print_backgrounds_section', 'پس‌زمینه اختصاصی اندازه‌ها', 'section', 'برای هر قالب چاپ تصویر جداگانه انتخاب کنید؛ در صورت خالی‌بودن، طرح پیش‌فرض افزونه استفاده می‌شود.' ),
					array( 'print_background_a6_id', 'پس‌زمینه کارت A6', 'media', 'تصویر عمودی با نسبت ۱۰۵×۱۴۸؛ PNG یا JPG با کیفیت چاپ انتخاب کنید.', array( 'design' => 'a6', 'ratio' => '۱۰۵ × ۱۴۸ میلی‌متر' ) ),
					array( 'print_background_business_id', 'پس‌زمینه کارت ۸۵×۵۵', 'media', 'تصویر افقی با نسبت ۸۵×۵۵؛ PNG یا JPG با کیفیت چاپ انتخاب کنید.', array( 'design' => 'business', 'ratio' => '۸۵ × ۵۵ میلی‌متر' ) ),
					array( 'print_logo_id', 'لوگوی کارت', 'media', 'فقط تصویر انتخاب‌شده از Media Library.' ),
					array( 'print_background_size', 'اندازه تصویر', 'select', 'نحوه قرارگیری تصویر.', array( 'cover' => 'پوشش کامل', 'contain' => 'نمایش کامل', 'auto' => 'اندازه اصلی' ) ),
					array( 'print_background_repeat', 'تکرار تصویر', 'select', 'تکرار پس‌زمینه.', array( 'no-repeat' => 'بدون تکرار', 'repeat' => 'تکرار' ) ),
					array( 'print_background_position', 'موقعیت تصویر', 'select', 'محل قرارگیری تصویر.', array( 'center' => 'مرکز', 'top' => 'بالا', 'bottom' => 'پایین' ) ),
					array( 'print_show_customer', 'نمایش نام مشتری', 'toggle', 'نام خریدار روی کارت چاپ شود.' ),
					array( 'print_show_message', 'نمایش پیام شخصی کارت', 'toggle', 'پیام قابل‌ویرایش کارت را نمایش می‌دهد؛ برای حفظ چیدمان دقیق نمونه به‌صورت پیش‌فرض خاموش است.' ),
					array( 'print_show_logo', 'نمایش لوگو', 'toggle', 'لوگوی انتخاب‌شده روی کارت نمایش داده شود.' ),
					array( 'print_show_order', 'نمایش شماره سفارش', 'toggle', 'شماره سفارش روی کارت چاپ شود.' ),
					array( 'print_show_site', 'نمایش نام فروشگاه', 'toggle', 'نام فروشگاه در بالای کارت نمایش داده شود.' ),
					array( 'print_show_phone', 'نمایش موبایل ماسک‌شده', 'toggle', 'شماره کامل هرگز روی کارت چاپ نمی‌شود.' ),
					array( 'print_show_date', 'نمایش تاریخ سفارش', 'toggle', 'تاریخ ثبت سفارش نمایش داده شود.' ),
					array( 'print_show_order_total', 'نمایش مبلغ سفارش', 'toggle', 'جمع سفارش روی کارت نمایش داده شود.' ),
					array( 'print_show_cashback_type', 'نمایش نوع کش‌بک', 'toggle', 'کیف پول عضو یا کوپن مهمان.' ),
					array( 'print_show_expiry', 'نمایش انقضا', 'toggle', 'تاریخ انقضای کوپن مهمان نمایش داده شود.' ),
					array( 'print_show_qr', 'نمایش QR امن', 'toggle', 'لینک امضاشده و موقت اعمال کوپن روی کارت.' ),
					array( 'print_show_guide', 'نمایش راهنمای استفاده', 'toggle', 'راهنمای کوتاه زیر کارت.' ),
					array( 'print_guide', 'متن راهنما', 'textarea', 'نحوه استفاده از اعتبار یا کوپن.' ),
					array( 'print_show_site_url', 'نمایش آدرس سایت', 'toggle', 'آدرس اصلی فروشگاه.' ),
					array( 'print_show_terms', 'نمایش شرایط', 'toggle', 'شرایط کوتاه استفاده از کارت.' ),
					array( 'print_terms', 'متن شرایط', 'textarea', 'شرایط استفاده را کوتاه و روشن بنویسید.' ),
					array( 'print_debug', 'عیب‌یابی چاپ', 'toggle', 'اطلاعات اندازه و آماده‌شدن assetها را برای بررسی فنی ثبت می‌کند.' ),
				),
			),
			'privacy' => array(
				'title' => 'حریم خصوصی و نگهداری داده',
				'description' => 'حذف داده مالی تصمیم حساسی است؛ گزینه حذف به‌صورت پیش‌فرض خاموش است.',
				'fields' => array(
					array( 'log_retention_days', 'مدت نگهداری گزارش خطا', 'number', 'تعداد روزهای نگهداری لاگ.' ),
					array( 'debug', 'حالت عیب‌یابی', 'toggle', 'فقط هنگام بررسی مشکل فعال کنید.' ),
					array( 'delete_data_on_uninstall', 'حذف کامل هنگام پاک‌کردن افزونه', 'danger', 'با پاک‌کردن افزونه، جداول و داده‌های مالی افزونه حذف می‌شوند.' ),
				),
			),
		);
		$config = $groups[ $group ];
		echo '<div class="wcscw-panel__head"><div><h2>' . esc_html( $config['title'] ) . '</h2><p>' . esc_html( $config['description'] ) . '</p></div></div><div class="wcscw-fields">';
		foreach ( $config['fields'] as $field ) {
			$this->field( $field, $s );
		}
		echo '</div>';
		if ( 'print' === $group ) {
			$this->print_preview( $s );
		}
	}

	private function shortcodes(): void {
		$shortcodes = array(
			array(
				'code'        => '[wcscw_wallet_balance]',
				'title'       => 'موجودی کیف پول',
				'description' => 'موجودی فعلی کیف پول مشتری واردشده را نمایش می‌دهد.',
			),
			array(
				'code'        => '[wcscw_wallet_transactions]',
				'title'       => 'تراکنش‌های کیف پول',
				'description' => 'فهرست آخرین تراکنش‌های کیف پول مشتری را نمایش می‌دهد.',
			),
			array(
				'code'        => '[wcscw_cashback_estimate]',
				'title'       => 'تخمین کش‌بک سبد خرید',
				'description' => 'مبلغ تقریبی کش‌بک سبد خرید فعلی را نمایش می‌دهد.',
			),
			array(
				'code'        => '[wcscw_product_cashback]',
				'title'       => 'کش‌بک محصول',
				'description' => 'مقدار کش‌بک محصول جاری را در صفحه محصول نمایش می‌دهد.',
			),
		);

		echo '<section class="wcscw-panel wcscw-shortcodes"><div class="wcscw-panel__head"><div><h2>شورتکدهای افزونه</h2><p>کد موردنظر را کپی کنید و در برگه، نوشته، ابزارک یا قالب‌ساز قرار دهید.</p></div></div>';
		echo '<div class="wcscw-shortcode-grid">';
		foreach ( $shortcodes as $shortcode ) {
			echo '<article class="wcscw-shortcode-card">';
			echo '<div class="wcscw-shortcode-card__content"><h3>' . esc_html( $shortcode['title'] ) . '</h3><p>' . esc_html( $shortcode['description'] ) . '</p></div>';
			echo '<div class="wcscw-shortcode-card__copy"><code dir="ltr">' . esc_html( $shortcode['code'] ) . '</code><button type="button" class="button button-primary" data-wcscw-copy="' . esc_attr( $shortcode['code'] ) . '">کپی شورتکد</button></div>';
			echo '</article>';
		}
		echo '</div><div class="wcscw-callout"><b>راهنما:</b> شورتکدهای کیف پول فقط برای مشتری واردشده اطلاعات شخصی همان حساب را نمایش می‌دهند.</div></section>';
	}

	private function sms_tools(): void {
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=wcscw_sms_test' ), 'wcscw_sms_test' );
		$provider_key = (string) Settings::get( 'sms_provider', 'melipayamak' );
		$provider = Provider_Factory::make( $provider_key );
		$provider_label = Provider_Registry::options()[ $provider_key ] ?? $provider_key;
		$health = wp_parse_args( get_option( self::SMS_HEALTH_OPTION, array() ), array( 'status' => 'untested', 'credit' => '—', 'tested_at' => '', 'error' => '' ) );
		if ( isset( $health['provider'] ) && $provider_key !== $health['provider'] ) {
			$health = array( 'status' => 'untested', 'credit' => '—', 'tested_at' => '', 'error' => '', 'provider' => $provider_key );
		}
		$status_labels = array( 'ok' => 'اتصال برقرار', 'error' => 'نیازمند بررسی', 'untested' => 'آزمایش‌نشده' );
		$status_class = in_array( $health['status'], array( 'ok', 'error' ), true ) ? $health['status'] : 'neutral';
		$credit = is_numeric( $health['credit'] ) ? Persian_Date::digits( number_format_i18n( (float) $health['credit'], 2 ) ) : (string) $health['credit'];
		global $wpdb;
		$logs = Database::table( 'sms_logs' );
		$profiles = Database::table( 'guest_profiles' );
		$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $logs WHERE status IN ('queued','retrying','sending')" );
		$failed = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $logs WHERE status='failed'" );
		$scheduler = function_exists( 'as_enqueue_async_action' ) ? 'Action Scheduler' : ( wp_next_scheduled( 'wcscw_send_sms' ) ? 'WP-Cron' : 'WP-Cron آماده' );
		$last = $wpdb->get_results( "SELECT l.event,l.status,l.mobile_masked,l.mobile_hash,l.order_id,l.user_id,l.response_code,l.created_at,g.normalized_phone FROM $logs l LEFT JOIN $profiles g ON g.phone_hash=l.mobile_hash ORDER BY l.id DESC LIMIT 10" );
		echo '<section class="wcscw-panel wcscw-sms-diagnostics"><div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">سلامت سرویس پیامک</span><h2>عیب‌یابی ' . esc_html( $provider_label ) . '</h2><p>اتصال وب‌سرویس، پاسخ پنل و وضعیت صف را یکجا بررسی کنید.</p></div><span class="wcscw-status-pill wcscw-status-pill--' . esc_attr( $status_class ) . '">' . esc_html( $status_labels[ $health['status'] ] ?? 'نامشخص' ) . '</span></div>';
		echo '<div class="wcscw-sms-health"><div class="wcscw-health-card"><span>ارائه‌دهنده</span><b>' . esc_html( $provider_label ) . '</b><small>سامانه انتخاب‌شده</small></div><div class="wcscw-health-card wcscw-health-card--' . esc_attr( $status_class ) . '"><span>وضعیت اتصال</span><b>' . esc_html( $status_labels[ $health['status'] ] ?? 'نامشخص' ) . '</b><small>آخرین پاسخ واقعی API</small></div><div class="wcscw-health-card"><span>اعتبار پنل</span><b>' . esc_html( $credit ) . '</b><small>مانده گزارش‌شده سرویس</small></div><div class="wcscw-health-card"><span>زمان پاسخ</span><b>' . esc_html( isset( $health['last_result']['duration_ms'] ) ? Persian_Date::digits( (string) $health['last_result']['duration_ms'] ) . ' میلی‌ثانیه' : '—' ) . '</b><small>مدت آخرین درخواست</small></div><div class="wcscw-health-card"><span>موتور صف</span><b>' . esc_html( $scheduler ) . '</b><small>ارسال غیرهمزمان</small></div><div class="wcscw-health-card"><span>در انتظار</span><b>' . esc_html( Persian_Date::digits( (string) $pending ) ) . '</b><small>پیام آماده ارسال</small></div><div class="wcscw-health-card ' . ( $failed ? 'wcscw-health-card--error' : '' ) . '"><span>ناموفق</span><b>' . esc_html( Persian_Date::digits( (string) $failed ) ) . '</b><small>نیازمند بررسی</small></div><div class="wcscw-health-card"><span>آخرین آزمایش</span><b>' . esc_html( $health['tested_at'] ? Persian_Date::from_gmt( (string) $health['tested_at'] ) : '—' ) . '</b><small>زمان محلی فروشگاه</small></div></div>';
		if ( $health['error'] ) {
			echo '<div class="wcscw-toast wcscw-toast--error"><b>آخرین خطا:</b> ' . esc_html( $health['error'] ) . '</div>';
		}
		if ( $provider->supports( 'credit' ) ) {
			echo '<div class="wcscw-sms-primary-action"><div><b>بررسی سریع اتصال</b><p>بدون ارسال پیام، ورود به سرویس و اعتبار حساب را بررسی می‌کند.</p></div><a class="button button-secondary" href="' . esc_url( $url ) . '">آزمایش اتصال و دریافت اعتبار</a></div>';
		} else {
			echo '<div class="wcscw-sms-primary-action"><div><b>آزمایش اتصال با ارسال</b><p>این سامانه استعلام اعتبار مستقل ندارد؛ از فرم ارسال آزمایشی زیر استفاده کنید.</p></div></div>';
		}
		echo '<div class="wcscw-subsection-head"><div><h3>ارسال آزمایشی</h3><p>روش ارسال را انتخاب کنید و نتیجه را پیش از فعال‌سازی برای مشتری بررسی کنید.</p></div></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wcscw-sms-test-form">';
		wp_nonce_field( 'wcscw_sms_test' );
		echo '<input type="hidden" name="action" value="wcscw_sms_test"><div class="wcscw-sms-test-grid"><label><span>روش تست</span><select name="mode"><option value="direct_text">ارسال مستقیم متن</option><option value="direct_pattern">ارسال مستقیم پترن</option><option value="queue">ارسال متن از صف</option></select><small>مسیر فنی ارسال را مشخص کنید.</small></label><label><span>شماره موبایل تست</span><input name="test_phone" inputmode="tel" autocomplete="tel" placeholder="مثال: ۰۹۱۲۱۲۳۴۵۶۷" required><small>فقط برای همین آزمایش استفاده می‌شود.</small></label><label class="wcscw-sms-test-grid__message"><span>متن یا پارامترهای تست</span><input name="test_message" value="پیام آزمایشی افزونه کش‌بک" required><small>برای پترن، پارامترها را مطابق تنظیمات سرویس وارد کنید.</small></label><label><span>شناسه پترن (Body ID)</span><input name="test_pattern" inputmode="numeric" placeholder="اختیاری"><small>فقط در روش ارسال پترن لازم است.</small></label></div><footer class="wcscw-form-actions"><button class="button button-primary button-hero" type="submit">اجرای تست انتخاب‌شده</button><span>نتیجه واقعی سرویس در همین صفحه ثبت می‌شود.</span></footer></form>';
		if ( isset( $_GET['sms_test'] ) ) {
			echo '<div class="wcscw-toast ' . ( 'ok' === $_GET['sms_test'] ? 'wcscw-toast--success' : '' ) . '">' . esc_html( sanitize_text_field( wp_unslash( $_GET['message'] ?? '' ) ) ) . '</div>';
		}
		echo '<div class="wcscw-subsection-head"><div><h3>۱۰ گزارش آخر</h3><p>آخرین پاسخ‌های صف و سرویس برای عیب‌یابی سریع.</p></div><a href="' . esc_url( admin_url( 'admin.php?page=wcscw-sms-logs' ) ) . '">مشاهده گزارش کامل</a></div><div class="wcscw-table-wrap"><table class="wcscw-table"><thead><tr><th>رویداد</th><th>گیرنده</th><th>وضعیت</th><th>کد پاسخ</th><th>زمان</th></tr></thead><tbody>';
		foreach ( $last as $row ) {
			echo '<tr><td>' . esc_html( $this->sms_event_label( (string) $row->event ) ) . '</td><td><code>' . esc_html( $this->admin_sms_phone( $row ) ) . '</code></td><td><span class="wcscw-badge">' . esc_html( (string) $row->status ) . '</span></td><td><code>' . esc_html( (string) ( $row->response_code ?: '—' ) ) . '</code></td><td>' . esc_html( Persian_Date::from_gmt( (string) $row->created_at ) ) . '</td></tr>';
		}
		if ( ! $last ) {
			echo '<tr><td colspan="5">هنوز گزارشی ثبت نشده است.</td></tr>';
		}
		echo '</tbody></table></div></section>';
	}

	/**
	 * Build provider-specific connection fields from the runtime registry.
	 *
	 * @return array<int,array<int|string,mixed>>
	 */
	private function sms_provider_fields(): array {
		$field_types = array(
			'endpoint' => array( 'نشانی امن وب‌سرویس', 'url', 'نشانی HTTPS اختصاصی وب‌سرویس را از پنل سامانه دریافت کنید.' ),
			'username' => array( 'نام کاربری وب‌سرویس', 'text', 'نام کاربری اتصال به وب‌سرویس این سامانه.' ),
			'password' => array( 'رمز عبور وب‌سرویس', 'credential', 'برای نگه‌داشتن رمز فعلی، این فیلد را خالی بگذارید.' ),
			'api_key'  => array( 'کلید API', 'credential', 'برای نگه‌داشتن کلید فعلی، این فیلد را خالی بگذارید.' ),
			'sender'   => array( 'شماره یا خط فرستنده', 'text', 'خط ارسال متن عادی یا خدماتی این سامانه.' ),
		);
		$fields = array();
		foreach ( Provider_Registry::definitions() as $provider_key => $definition ) {
			$providers = array( $provider_key );
			$fields[] = array( '', 'اتصال ' . $definition['label'], 'section', 'اطلاعات این بخش فقط برای سامانه انتخاب‌شده استفاده می‌شود.', array(), $providers );
			foreach ( $definition['fields'] as $setting_key => $field_type ) {
				[ $label, $input_type, $help ] = $field_types[ $field_type ];
				$fields[] = array( $setting_key, $label, $input_type, $help, array(), $providers );
			}
		}
		return $fields;
	}

	private function field( array $config, array $settings ): void {
		[ $key, $label, $type, $help ] = $config;
		$providers = isset( $config[5] ) && is_array( $config[5] ) ? array_map( 'sanitize_key', $config[5] ) : array();
		$selected_provider = sanitize_key( (string) ( $settings['sms_provider'] ?? 'melipayamak' ) );
		$provider_visible = ! $providers || in_array( $selected_provider, $providers, true );
		$provider_attribute = $providers
			? ' data-wcscw-sms-providers="' . esc_attr( implode( ',', $providers ) ) . '"' . ( $provider_visible ? '' : ' hidden style="display:none"' )
			: '';
		if ( 'section' === $type ) {
			echo '<div class="wcscw-field-section"' . $provider_attribute . '><h3>' . esc_html( $label ) . '</h3><p>' . esc_html( $help ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute is escaped above.
			return;
		}
		if ( 'sms_pattern_card' === $type ) {
			$this->sms_pattern_card( $config, $settings );
			return;
		}
		$value = $settings[ $key ] ?? '';
		echo '<div class="wcscw-field" data-wcscw-field="' . esc_attr( $key ) . '"' . $provider_attribute . '><div class="wcscw-field__label"><label for="wcscw-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label><p>' . esc_html( $help ) . '</p></div><div class="wcscw-field__control">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute is escaped above.
		if ( in_array( $type, array( 'toggle', 'danger' ), true ) ) {
			echo '<input type="hidden" name="wcscw[' . esc_attr( $key ) . ']" value="no"><label class="wcscw-switch ' . ( 'danger' === $type ? 'wcscw-switch--danger' : '' ) . '"><input id="wcscw-' . esc_attr( $key ) . '" type="checkbox" name="wcscw[' . esc_attr( $key ) . ']" value="yes" ' . checked( $value, 'yes', false ) . '><span aria-hidden="true"></span><b>' . ( 'yes' === $value ? 'فعال' : 'غیرفعال' ) . '</b></label>';
		} elseif ( 'select' === $type ) {
			echo '<select id="wcscw-' . esc_attr( $key ) . '" name="wcscw[' . esc_attr( $key ) . ']">';
			foreach ( $config[4] as $option => $text ) {
				echo '<option value="' . esc_attr( $option ) . '" ' . selected( $value, $option, false ) . '>' . esc_html( $text ) . '</option>';
			}
			echo '</select>';
		} elseif ( 'textarea' === $type ) {
			$is_sms_template = str_starts_with( $key, 'sms_' ) && str_ends_with( $key, '_template' );
			echo '<textarea id="wcscw-' . esc_attr( $key ) . '" name="wcscw[' . esc_attr( $key ) . ']" rows="3"' . ( $is_sms_template ? ' data-wcscw-sms-template' : '' ) . '>' . esc_textarea( $value ) . '</textarea>';
			if ( in_array( $key, array( 'print_message', 'print_guide', 'print_terms' ), true ) ) {
				echo '<small class="wcscw-safe-html-help">قالب‌بندی امن: &lt;p&gt;، &lt;br&gt;، &lt;bold&gt;، &lt;italic&gt; و &lt;color value=&quot;#RRGGBB&quot;&gt;</small>';
			}
			if ( $is_sms_template ) {
				echo '<div class="wcscw-placeholder-picker" aria-label="درج متغیر پیامک">';
				foreach ( array( '{customer_name}', '{order_number}', '{cashback_amount}', '{wallet_balance}', '{coupon_code}', '{expiry_date}', '{amount}', '{site_name}' ) as $placeholder ) {
					echo '<button type="button" data-wcscw-placeholder="' . esc_attr( $placeholder ) . '">' . esc_html( $placeholder ) . '</button>';
				}
				echo '</div><div class="wcscw-sms-preview" aria-live="polite"><span><b data-wcscw-sms-count>0</b> نویسه</span><p data-wcscw-sms-preview></p></div>';
			}
		} elseif ( 'media' === $type ) {
			$image = $value ? wp_get_attachment_image_url( absint( $value ), 'medium' ) : '';
			$image_full = $value ? wp_get_attachment_image_url( absint( $value ), 'full' ) : '';
			$media = isset( $config[4] ) && is_array( $config[4] ) ? $config[4] : array();
			$media_design = in_array( $media['design'] ?? '', array( 'a6', 'business' ), true ) ? (string) $media['design'] : '';
			$fallback_url = $media_design ? WCSCW_URL . 'assets/images/print-card-' . $media_design . '-background.png' : '';
			$preview_alt = $media_design ? 'پیش‌نمایش ' . $label : 'پیش‌نمایش تصویر انتخاب‌شده';
			echo '<div class="wcscw-media-control" data-wcscw-media-design="' . esc_attr( $media_design ) . '" data-wcscw-media-fallback="' . esc_url( $fallback_url ) . '"><input id="wcscw-' . esc_attr( $key ) . '" type="hidden" name="wcscw[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '" data-wcscw-media-id data-wcscw-media-url="' . esc_url( $image_full ?: '' ) . '"><div class="wcscw-media-control__preview"><img data-wcscw-media-preview src="' . esc_url( $image ?: '' ) . '" alt="' . esc_attr( $preview_alt ) . '"' . ( $image ? '' : ' hidden' ) . '><span data-wcscw-media-empty' . ( $image ? ' hidden' : '' ) . '>طرح پیش‌فرض افزونه فعال است</span></div><div class="wcscw-media-control__actions"><button type="button" class="button button-secondary" data-wcscw-media-select>' . ( $image ? 'تعویض تصویر' : 'انتخاب تصویر' ) . '</button><button type="button" class="button-link-delete" data-wcscw-media-remove' . ( $image ? '' : ' disabled' ) . '>حذف تصویر</button></div>' . ( ! empty( $media['ratio'] ) ? '<small>نسبت پیشنهادی: ' . esc_html( (string) $media['ratio'] ) . '</small>' : '' ) . '</div>';
		} elseif ( 'ajax_products' === $type ) {
			echo Entity_Selector::products( 'wcscw[' . $key . ']', 'نام یا شناسه محصول را جست‌وجو و اضافه کنید…', true, $this->selected_products( (string) $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		} elseif ( 'credential' === $type ) {
			$masked = $value ? str_repeat( '•', min( 8, max( 4, strlen( (string) $value ) ) ) ) : 'تنظیم نشده';
			echo '<input id="wcscw-' . esc_attr( $key ) . '" type="password" autocomplete="new-password" name="wcscw[' . esc_attr( $key ) . ']" value="" placeholder="' . esc_attr( $masked ) . '">';
		} elseif ( 'ajax_categories' === $type ) {
			echo Entity_Selector::categories( 'wcscw[' . $key . ']', 'نام دسته را جست‌وجو و اضافه کنید…', true, $this->selected_categories( (string) $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		} else {
			$number_attributes = '';
			$date_attributes = in_array( $type, array( 'date', 'datetime-local' ), true )
				? ' data-wcscw-jalali-source data-wcscw-date-label="' . esc_attr( $label ) . '"'
				: '';
			if ( 'number' === $type ) {
				$minimum = 'guest_coupon_length' === $key ? 8 : 0;
				$maximum = 'wallet_maximum_percent' === $key ? 100 : ( 'guest_coupon_length' === $key ? 32 : '' );
				$number_attributes = ' min="' . esc_attr( (string) $minimum ) . '" step="any"' . ( '' !== $maximum ? ' max="' . esc_attr( (string) $maximum ) . '"' : '' );
			}
			$input_value = 'password' === $type ? '' : $value;
			echo '<input id="wcscw-' . esc_attr( $key ) . '" type="' . esc_attr( $type ) . '" name="wcscw[' . esc_attr( $key ) . ']" value="' . esc_attr( $input_value ) . '"' . $number_attributes . $date_attributes . '>';
		}
		echo '</div></div>';
	}

	/**
	 * Render one understandable pattern configuration without changing legacy option keys.
	 *
	 * @param array<int|string,mixed> $config   Field definition.
	 * @param array<string,mixed>     $settings Saved plugin settings.
	 */
	private function sms_pattern_card( array $config, array $settings ): void {
		[ $pattern_key, $title, , $description, $options ] = $config;
		$kind         = sanitize_key( (string) ( $options['kind'] ?? 'pattern' ) );
		$map_key      = sanitize_key( (string) ( $options['map_key'] ?? '' ) );
		$event        = (string) ( $options['event'] ?? '' );
		$audience     = (string) ( $options['audience'] ?? '' );
		$event_setting= sanitize_key( (string) ( $options['event_setting'] ?? '' ) );
		$placeholders = array_values( array_map( 'strval', (array) ( $options['placeholders'] ?? array() ) ) );
		$pattern      = (string) ( $settings[ $pattern_key ] ?? '' );
		$pattern_map  = (string) ( $settings[ $map_key ] ?? '' );
		$parameters   = array_values( array_filter( array_map( 'trim', explode( ';', $pattern_map ) ) ) );
		$mode         = sanitize_key( (string) ( $settings['sms_mode'] ?? 'automatic' ) );
		$title_id     = 'wcscw-' . str_replace( '_', '-', $pattern_key ) . '-title';
		$help_id      = 'wcscw-' . $pattern_key . '-help';
		$map_help_id  = 'wcscw-' . $map_key . '-help';
		$error_id     = 'wcscw-' . $pattern_key . '-error';
		$map_error_id = 'wcscw-' . $map_key . '-error';

		echo '<fieldset class="wcscw-sms-pattern-card" data-wcscw-sms-pattern-card data-wcscw-pattern-kind="' . esc_attr( $kind ) . '" data-wcscw-pattern-event-setting="' . esc_attr( $event_setting ) . '" data-wcscw-sms-mode="' . esc_attr( $mode ) . '" aria-labelledby="' . esc_attr( $title_id ) . '">';
		echo '<legend id="' . esc_attr( $title_id ) . '">' . esc_html( $title ) . '</legend><div class="wcscw-sms-pattern-card__head"><p>' . esc_html( $description ) . '</p><div class="wcscw-sms-pattern-card__context"><span><b>رویداد</b>' . esc_html( $event ) . '</span><span><b>گیرنده</b>' . esc_html( $audience ) . '</span></div></div>';
		echo '<div class="wcscw-sms-pattern-mode-notice" data-wcscw-pattern-mode-notice role="status" aria-live="polite"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><div><b data-wcscw-pattern-mode-title>حالت ارسال خودکار</b><p data-wcscw-pattern-mode-copy>اگر شناسه پترن وارد شده باشد، ارسال خدماتی انجام می‌شود؛ در غیر این صورت متن عادی ارسال خواهد شد.</p></div></div>';
		echo '<div class="wcscw-sms-pattern-card__grid">';
		echo '<div class="wcscw-sms-pattern-control"><label for="wcscw-' . esc_attr( $pattern_key ) . '">شناسه پترن این رویداد</label><p id="' . esc_attr( $help_id ) . '">شناسه Body ID یا Pattern Code را دقیقاً از پنل سامانه پیامکی کپی کنید.</p><input id="wcscw-' . esc_attr( $pattern_key ) . '" type="text" inputmode="numeric" autocomplete="off" name="wcscw[' . esc_attr( $pattern_key ) . ']" value="' . esc_attr( $pattern ) . '" aria-describedby="' . esc_attr( $help_id ) . ' ' . esc_attr( $error_id ) . '" aria-invalid="false" placeholder="مثال: 123456" data-wcscw-pattern-id><p class="wcscw-field-error" id="' . esc_attr( $error_id ) . '" data-wcscw-pattern-error="id" role="alert" hidden>برای رویداد فعال، شناسه پترن را وارد کنید.</p></div>';
		echo '<div class="wcscw-sms-pattern-control wcscw-sms-pattern-control--parameters"><div class="wcscw-sms-pattern-control__title"><div><span id="wcscw-' . esc_attr( $map_key ) . '-label">ترتیب پارامترهای پترن</span><p id="' . esc_attr( $map_help_id ) . '">ردیف ۱ باید با پارامتر اول تعریف‌شده در پنل پیامکی یکسان باشد و همین ترتیب تا آخر ادامه پیدا کند.</p></div><button type="button" class="button" data-wcscw-pattern-add>افزودن پارامتر</button></div>';
		echo '<input type="hidden" id="wcscw-' . esc_attr( $map_key ) . '" name="wcscw[' . esc_attr( $map_key ) . ']" value="' . esc_attr( $pattern_map ) . '" aria-labelledby="wcscw-' . esc_attr( $map_key ) . '-label" aria-describedby="' . esc_attr( $map_help_id ) . ' ' . esc_attr( $map_error_id ) . '" data-wcscw-pattern-map>';
		echo '<div class="wcscw-sms-pattern-rows" data-wcscw-pattern-rows>';
		foreach ( $parameters as $index => $parameter ) {
			$this->sms_pattern_parameter_row( $placeholders, $parameter, $index + 1 );
		}
		echo '</div><template data-wcscw-pattern-row-template>';
		$this->sms_pattern_parameter_row( $placeholders, (string) ( $placeholders[0] ?? '' ), 0 );
		echo '</template><p class="wcscw-sms-pattern-empty" data-wcscw-pattern-empty' . ( $parameters ? ' hidden' : '' ) . '>هنوز پارامتری انتخاب نشده است. ترتیب پارامترهای پنل را از ردیف اول اضافه کنید.</p><p class="wcscw-field-error" id="' . esc_attr( $map_error_id ) . '" data-wcscw-pattern-error="map" role="alert" hidden>حداقل یک پارامتر مطابق پترن پنل انتخاب کنید.</p></div></div>';
		echo '<div class="wcscw-sms-pattern-variables"><b>متغیرهای قابل استفاده برای این رویداد</b><div>';
		foreach ( $placeholders as $placeholder ) {
			echo '<code>' . esc_html( $placeholder ) . '</code>';
		}
		echo '</div></div></fieldset>';
	}

	/**
	 * @param array<int,string> $placeholders Allowed event placeholders.
	 */
	private function sms_pattern_parameter_row( array $placeholders, string $selected_parameter, int $position ): void {
		echo '<div class="wcscw-sms-pattern-row" data-wcscw-pattern-row><span class="wcscw-sms-pattern-row__number" data-wcscw-pattern-position>' . esc_html( (string) $position ) . '</span><select data-wcscw-pattern-parameter aria-label="پارامتر شماره ' . esc_attr( (string) $position ) . '">';
		foreach ( $placeholders as $placeholder ) {
			echo '<option value="' . esc_attr( $placeholder ) . '" ' . selected( $selected_parameter, $placeholder, false ) . '>' . esc_html( $placeholder ) . '</option>';
		}
		echo '</select><button type="button" class="button-link-delete" data-wcscw-pattern-remove aria-label="حذف پارامتر شماره ' . esc_attr( (string) $position ) . '">حذف</button></div>';
	}

	private function print_preview( array $settings ): void {
		$logo_id = absint( $settings['print_logo_id'] );
		$logo_url = $logo_id && wp_attachment_is_image( $logo_id ) ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
		$layout = \SaeedGholami\WCSmartCashback\Print_Layout::resolve( $settings, array() );
		$design = (string) $layout['design'];
		$artwork_url = \SaeedGholami\WCSmartCashback\Print_Layout::background_url(
			$settings,
			$design,
			'wp_attachment_is_image',
			static fn( int $attachment_id ): mixed => wp_get_attachment_image_url( $attachment_id, 'medium' ),
			WCSCW_URL . 'assets/images/print-card-' . $design . '-background.png'
		);
		$data = \SaeedGholami\WCSmartCashback\Print_Card_Content::preview_data();
		$data['cashback_type'] = \SaeedGholami\WCSmartCashback\Message_Registry::get( 'print_type_guest' );
		$data['amount'] = wc_price( 250000 );
		$data['order_total'] = wc_price( 320000 );
		$data['site_url'] = home_url( '/' );
		$data['expiry'] = array( 'label' => 'تاریخ انقضا: ' . $data['expiry'] );
		$message_values = array(
			'site_name' => get_bloginfo( 'name' ),
			'site_url' => $data['site_url'],
			'customer_name' => $data['customer'],
			'order_number' => $data['order_number'],
			'coupon_code' => $data['coupon_code'],
			'coupon_expiry' => $data['expiry']['label'],
		);
		$message = static fn( string $key ): string => \SaeedGholami\WCSmartCashback\Message_Registry::render( $key, $message_values );
		$content = \SaeedGholami\WCSmartCashback\Print_Card_Content::resolve( $settings, $message_values );
		$preview = true;
		echo '<aside class="wcscw-preview"><span>پیش‌نمایش واقعی کارت</span><div class="wcscw-preview__stage"><article class="wcscw-print-page wcscw-print-page--' . esc_attr( $design ) . ' wcscw-print-page--' . esc_attr( (string) $layout['content_mode'] ) . '" data-wcscw-preview style="--wcscw-card-width:' . esc_attr( (string) $layout['card_width_mm'] ) . 'mm;--wcscw-card-height:' . esc_attr( (string) $layout['card_height_mm'] ) . 'mm;--wcscw-print-primary:' . esc_attr( $settings['print_primary_color'] ) . ';--wcscw-print-text:' . esc_attr( $settings['print_text_color'] ) . ';--wcscw-artwork:url(\'' . esc_url( $artwork_url ) . '\');">';
		include WCSCW_PATH . 'templates/admin/print-card-body.php';
		echo '</article></div><div class="wcscw-preview__actions"><button type="button" class="button" data-wcscw-preview-print>چاپ آزمایشی پیش‌نمایش</button><button type="button" class="button" data-wcscw-preview-reset>بازنشانی طراحی</button></div></aside>';
	}

	public function save(): void {
		check_admin_referer( 'wcscw_save_settings' );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی شما برای انجام این عملیات کافی نیست.' );
		}
		try {
			$this->persist_settings();
		} catch ( \InvalidArgumentException $error ) {
			wp_die( esc_html( $error->getMessage() ) );
		}
		$tab = sanitize_key( $_POST['tab'] ?? 'general' );
		$page = $this->settings_pages()[ $tab ] ?? 'wcscw-settings';
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page . '&updated=1' ) );
		exit;
	}

	public function save_ajax(): void {
		check_ajax_referer( 'wcscw_save_settings', 'nonce' );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی شما برای انجام این عملیات کافی نیست.' ), 403 );
		}
		try {
			$this->persist_settings();
			wp_send_json_success( array( 'message' => 'تنظیمات با موفقیت ذخیره شد.' ) );
		} catch ( \InvalidArgumentException $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 422 );
		}
	}

	/**
	 * @return array<int,string>
	 */
	private function selected_products( string $ids ): array {
		$options = array();
		foreach ( array_filter( array_map( 'absint', explode( ',', $ids ) ) ) as $id ) {
			$product = wc_get_product( $id );
			$options[ $id ] = $product ? wp_strip_all_tags( $product->get_formatted_name() ) : sprintf( 'محصول حذف‌شده (#%d)', $id );
		}
		return $options;
	}

	/**
	 * @return array<int,string>
	 */
	private function selected_categories( string $ids ): array {
		$options = array();
		foreach ( array_filter( array_map( 'absint', explode( ',', $ids ) ) ) as $id ) {
			$term = get_term( $id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$options[ $id ] = $this->category_label( $term );
			} else {
				$options[ $id ] = sprintf( 'دسته حذف‌شده (#%d)', $id );
			}
		}
		return $options;
	}

	public function search_categories(): void {
		check_ajax_referer( 'wcscw_search_categories', 'security' );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی شما برای جست‌وجوی دسته‌ها کافی نیست.' ), 403 );
		}
		$term = sanitize_text_field( wp_unslash( $_GET['term'] ?? '' ) );
		$page = max( 1, absint( $_GET['page'] ?? 1 ) );
		$limit = 20;
		if ( ctype_digit( $term ) ) {
			$category = get_term( absint( $term ), 'product_cat' );
			if ( $category instanceof \WP_Term ) {
				wp_send_json(
					array(
						'results'    => array(
							array(
								'id'   => $category->term_id,
								'text' => $this->category_label( $category ),
							),
						),
						'pagination' => array( 'more' => false ),
					)
				);
			}
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'search'     => $term,
				'number'     => $limit + 1,
				'offset'     => ( $page - 1 ) * $limit,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		if ( is_wp_error( $terms ) ) {
			wp_send_json_error( array( 'message' => 'جست‌وجوی دسته‌ها انجام نشد.' ), 500 );
		}
		$more = count( $terms ) > $limit;
		$terms = array_slice( $terms, 0, $limit );
		wp_send_json(
			array(
				'results' => array_map(
					fn( \WP_Term $category ): array => array(
						'id'   => $category->term_id,
						'text' => $this->category_label( $category ),
					),
					$terms
				),
				'pagination' => array( 'more' => $more ),
			)
		);
	}

	public function search_states(): void {
		check_ajax_referer( 'wcscw_search_states', 'security' );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_send_json_error( array( 'message' => 'دسترسی شما برای جست‌وجوی استان‌ها کافی نیست.' ), 403 );
		}
		$raw_countries = isset( $_GET['countries'] ) && is_array( $_GET['countries'] ) ? wp_unslash( $_GET['countries'] ) : array();
		$countries     = array_values(
			array_filter(
				array_map(
					static fn( mixed $country ): string => strtoupper( sanitize_key( (string) $country ) ),
					$raw_countries
				),
				static fn( string $country ): bool => 2 === strlen( $country )
			)
		);
		if ( ! $countries ) {
			wp_send_json( array( 'results' => array() ) );
		}
		$term           = sanitize_text_field( wp_unslash( $_GET['term'] ?? '' ) );
		$country_labels = WC()->countries->get_countries();
		$results        = array();
		foreach ( $countries as $country_code ) {
			foreach ( (array) WC()->countries->get_states( $country_code ) as $state_code => $state_name ) {
				if ( $term && 0 !== strcasecmp( (string) $state_code, $term ) && false === stripos( (string) $state_name, $term ) ) {
					continue;
				}
				$label = ( $country_labels[ $country_code ] ?? $country_code ) . ' — ' . $state_name . ' (#' . $state_code . ')';
				if ( isset( $results[ $state_code ] ) ) {
					$results[ $state_code ]['text'] .= ' / ' . $label;
				} else {
					$results[ $state_code ] = array(
						'id'   => (string) $state_code,
						'text' => $label,
					);
				}
			}
		}
		wp_send_json( array( 'results' => array_values( $results ) ) );
	}

	private function category_label( \WP_Term $category ): string {
		$ancestors = array_reverse( get_ancestors( $category->term_id, 'product_cat', 'taxonomy' ) );
		$names = array();
		foreach ( $ancestors as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, 'product_cat' );
			if ( $ancestor && ! is_wp_error( $ancestor ) ) {
				$names[] = $ancestor->name;
			}
		}
		$names[] = $category->name;
		return implode( ' ← ', $names ) . ' (#' . $category->term_id . ')';
	}

	private function persist_settings(): void {
		$defaults = Settings::defaults();
		$current  = wp_parse_args( get_option( Settings::OPTION, array() ), $defaults );
		$input    = isset( $_POST['wcscw'] ) && is_array( $_POST['wcscw'] ) ? wp_unslash( $_POST['wcscw'] ) : array();
		$enums    = array(
			'credit_status' => array( 'processing', 'completed' ),
			'calculation_basis' => array( 'items_after_discount_ex_tax', 'items_after_discount_inc_tax', 'order_total' ),
			'combination_mode' => array( 'sum', 'maximum', 'minimum', 'product_only', 'cart_only', 'priority' ),
			'category_combination_mode' => array( 'maximum', 'minimum', 'priority', 'sum', 'deepest', 'parent' ),
			'guest_link_behavior' => array( 'history_only', 'transfer_open_credit' ),
			'wallet_usage_mode' => array( 'automatic', 'custom', 'full_only', 'disabled' ),
			'wallet_step_type' => array( 'fixed', 'percentage' ),
			'wallet_expiry_basis' => array( 'created', 'finalized', 'released' ),
			'guest_coupon_case' => array( 'upper', 'lower' ),
			'product_notice_position' => array( 'before_title', 'after_title', 'after_price', 'before_add_to_cart', 'after_add_to_cart' ),
			'sms_provider' => array_keys( Provider_Registry::options() ),
			'sms_mode' => array( 'automatic', 'text', 'pattern' ),
			'sms_cashback_status' => array( 'after_credit', 'processing', 'completed' ),
			'print_preset' => array( 'small', 'a6', 'a5', 'business', 'custom' ),
			'print_template' => array( 'modern', 'minimal' ),
			'print_content_mode' => array( 'full', 'content', 'variables' ),
			'print_sheet_mode' => array( 'card', 'a4' ),
			'print_unit' => array( 'mm', 'cm', 'px', 'in' ),
			'print_orientation' => array( 'portrait', 'landscape' ),
			'print_background_size' => array( 'cover', 'contain', 'auto' ),
			'print_background_repeat' => array( 'no-repeat', 'repeat' ),
			'print_background_position' => array( 'center', 'top', 'bottom' ),
		);
		$amounts = array( 'maximum_order_cashback', 'minimum_credit_amount', 'wallet_minimum_spend', 'wallet_maximum_amount', 'guest_coupon_minimum', 'guest_coupon_maximum' );
		$dimensions = array( 'print_width', 'print_height', 'print_margin', 'print_padding', 'print_border_width' );
		$calibration = array( 'print_a4_offset_x', 'print_a4_offset_y' );
		$numbers = array(
			'wallet_maximum_percent' => array( 0, 100 ),
			'wallet_expiry_days' => array( 0, 3650 ),
			'cashback_holding_days' => array( 0, 365 ),
			'wallet_step_value' => array( 1, 1000000000 ),
			'wallet_expiry_notice_days' => array( 1, 365 ),
			'product_notice_priority' => array( 1, 100 ),
			'guest_coupon_length' => array( 8, 32 ),
			'guest_coupon_expiry_days' => array( 1, 3650 ),
			'print_border_radius' => array( 0, 80 ),
			'print_overlay_opacity' => array( 0, 100 ),
			'print_background_opacity' => array( 0, 100 ),
			'log_retention_days' => array( 1, 3650 ),
			'sms_max_attempts' => array( 1, 5 ),
			'sms_expiry_notice_days' => array( 1, 30 ),
			'sms_timeout' => array( 5, 30 ),
		);
		foreach ( $input as $key => $value ) {
			if ( ! array_key_exists( $key, $defaults ) ) {
				continue;
			}
			if ( in_array( $key, array( 'guest_coupon_products', 'guest_coupon_categories' ), true ) ) {
				$ids = is_array( $value ) ? $value : explode( ',', (string) $value );
				$current[ $key ] = implode( ',', array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ) );
				continue;
			}
			if ( in_array( $key, Provider_Registry::sensitive_setting_keys(), true ) && '' === trim( (string) $value ) ) {
				continue;
			}
			if ( isset( $enums[ $key ] ) ) {
				if ( ! in_array( $value, $enums[ $key ], true ) ) {
					throw new \InvalidArgumentException( 'یکی از گزینه‌های انتخاب‌شده معتبر نیست.' );
				}
				$current[ $key ] = $value;
			} elseif ( in_array( $key, $dimensions, true ) ) {
				$normalized = $this->normalize_number( (string) $value );
				if ( ! preg_match( '/^\d+(?:\.\d+)?$/', $normalized ) ) {
					throw new \InvalidArgumentException( 'اندازه واردشده معتبر نیست.' );
				}
				$unit = in_array( $input['print_unit'] ?? '', array( 'mm', 'cm', 'px', 'in' ), true ) ? $input['print_unit'] : 'mm';
				$maximum = array( 'mm' => 500.0, 'cm' => 50.0, 'px' => 2000.0, 'in' => 20.0 )[ $unit ];
				if ( in_array( $key, array( 'print_margin', 'print_padding', 'print_border_width' ), true ) ) {
					$maximum = 100.0;
				} elseif ( (float) $normalized <= 0 ) {
					throw new \InvalidArgumentException( 'عرض و ارتفاع کارت باید بیشتر از صفر باشد.' );
				}
				if ( (float) $normalized > $maximum ) {
					throw new \InvalidArgumentException( 'اندازه واردشده از محدوده منطقی چاپ بیشتر است.' );
				}
				$current[ $key ] = rtrim( rtrim( number_format( (float) $normalized, 3, '.', '' ), '0' ), '.' );
			} elseif ( in_array( $key, $calibration, true ) ) {
				$normalized = $this->normalize_number( (string) $value );
				if ( ! preg_match( '/^-?\d+(?:\.\d+)?$/', $normalized ) ) {
					throw new \InvalidArgumentException( 'مقدار جابه‌جایی چاپ معتبر نیست.' );
				}
				$current[ $key ] = (string) max( -50.0, min( 50.0, (float) $normalized ) );
			} elseif ( in_array( $key, $amounts, true ) ) {
				$normalized = $this->normalize_number( (string) $value );
				if ( '' !== $normalized && ! preg_match( '/^\d+(?:\.\d+)?$/', $normalized ) ) {
					throw new \InvalidArgumentException( 'مبلغ واردشده معتبر نیست.' );
				}
				$current[ $key ] = '' === $normalized ? '' : wc_format_decimal( $normalized, wc_get_price_decimals() );
			} elseif ( isset( $numbers[ $key ] ) ) {
				[ $minimum, $maximum ] = $numbers[ $key ];
				$normalized = $this->normalize_number( (string) $value );
				if ( ! preg_match( '/^\d+$/', $normalized ) ) {
					throw new \InvalidArgumentException( 'مقدار عددی واردشده معتبر نیست.' );
				}
				$integer = (int) $normalized;
				if ( $integer < $minimum || $integer > $maximum ) {
					throw new \InvalidArgumentException( 'مقدار عددی خارج از محدوده مجاز است.' );
				}
				$current[ $key ] = (string) $integer;
			} elseif ( in_array( $key, array( 'print_primary_color', 'print_text_color', 'print_overlay_color' ), true ) ) {
				$color = sanitize_hex_color( $value );
				if ( ! $color ) {
					throw new \InvalidArgumentException( 'کد رنگ واردشده معتبر نیست.' );
				}
				$current[ $key ] = $color;
			} elseif ( in_array( $key, array( 'print_background_id', 'print_background_a6_id', 'print_background_business_id', 'print_logo_id' ), true ) ) {
				$id = absint( $value );
				if ( $id && ! wp_attachment_is_image( $id ) ) {
					throw new \InvalidArgumentException( 'فایل پس‌زمینه باید یک تصویر معتبر از کتابخانه رسانه باشد.' );
				}
				$current[ $key ] = (string) $id;
			} elseif ( 'wallet_expiry_hour' === $key ) {
				$hour = $this->normalize_number( (string) $value );
				if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $hour ) ) {
					throw new \InvalidArgumentException( 'ساعت انقضا باید با قالب 23:59 وارد شود.' );
				}
				$current[ $key ] = $hour;
			} elseif ( 'guest_coupon_pattern' === $key ) {
				$pattern = sanitize_text_field( (string) $value );
				\SaeedGholami\WCSmartCashback\Coupon\Coupon_Code_Generator::validate_pattern( $pattern );
				$current[ $key ] = $pattern;
			} elseif ( 'guest_coupon_separator' === $key ) {
				$separator = (string) $value;
				if ( ! in_array( $separator, array( '-', '_', '' ), true ) ) {
					throw new \InvalidArgumentException( 'جداکننده کد کوپن معتبر نیست.' );
				}
				$current[ $key ] = $separator;
			} elseif ( 'sms_retry_delays' === $key ) {
				$normalized = preg_replace(
					'/\s+/',
					'',
					strtr(
						(string) $value,
						array( '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '،' => ',' )
					)
				);
				if ( ! preg_match( '/^\d+(?:,\d+){0,4}$/', $normalized ) ) {
					throw new \InvalidArgumentException( 'فاصله تلاش‌های پیامک باید فهرستی از ثانیه‌ها با ویرگول باشد.' );
				}
				$current[ $key ] = implode( ',', array_map( static fn( string $delay ): int => max( 30, min( DAY_IN_SECONDS, (int) $delay ) ), explode( ',', $normalized ) ) );
			} elseif ( in_array( $key, array( 'sms_member_pattern_map', 'sms_guest_pattern_map' ), true ) ) {
				$pattern_map = trim( sanitize_text_field( (string) $value ) );
				$allowed = array( '{customer_name}', '{order_number}', '{cashback_amount}', '{wallet_balance}', '{coupon_code}', '{expiry_date}', '{amount}', '{site_name}' );
				$parts = '' === $pattern_map ? array() : array_map( 'trim', explode( ';', $pattern_map ) );
				if ( array_diff( $parts, $allowed ) ) {
					throw new \InvalidArgumentException( 'پارامترهای پترن پیامک شامل placeholder نامعتبر است.' );
				}
				$current[ $key ] = implode( ';', $parts );
			} elseif ( in_array( $key, array( 'print_message', 'print_guide', 'print_terms' ), true ) ) {
				$current[ $key ] = \SaeedGholami\WCSmartCashback\Safe_Message_Html::sanitize( (string) $value );
			} elseif ( in_array( $key, array( 'product_message', 'cart_message', 'sms_member_template', 'sms_guest_template', 'sms_reversed_template', 'sms_wallet_usage_template', 'sms_transfer_template', 'sms_manual_adjustment_template', 'sms_coupon_expiring_template', 'sms_coupon_failure_admin_template' ), true ) ) {
				$current[ $key ] = wp_kses_post( $value );
			} else {
				$current[ $key ] = sanitize_text_field( $value );
			}
		}
		update_option( Settings::OPTION, $current );
	}

	private function normalize_number( string $value ): string {
		return strtr(
			trim( $value ),
			array(
				'۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
				'۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
				'٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
				'٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
				'٫' => '.', '٬' => '', ',' => '',
			)
		);
	}

	public function wallets(): void {
		global $wpdb;
		$table   = Database::table( 'wallets' );
		$rows    = $wpdb->get_results( "SELECT * FROM $table ORDER BY updated_at DESC LIMIT 50" );
		$summary = $wpdb->get_row(
			"SELECT COUNT(*) total_wallets,
				SUM(CASE WHEN status='active' THEN 1 ELSE 0 END) active_wallets,
				COALESCE(SUM(CASE WHEN status='active' THEN balance ELSE 0 END),0) active_balance
			FROM $table"
		);
		$this->header( 'کیف پول‌ها', 'آخرین کیف پول‌های فعال و موجودی قابل استفاده' );
		if ( isset( $_GET['adjusted'] ) ) {
			echo '<div class="wcscw-toast wcscw-toast--success" role="status">تعدیل موجودی با موفقیت در دفترکل ثبت شد.</div>';
		}
		echo '<section class="wcscw-stat-grid wcscw-wallet-overview">';
		echo '<article class="wcscw-stat-card"><span>کل کیف پول‌ها</span><strong>' . esc_html( number_format_i18n( (int) ( $summary->total_wallets ?? 0 ) ) ) . '</strong><small>تمام کیف پول‌های ساخته‌شده</small></article>';
		echo '<article class="wcscw-stat-card wcscw-stat-card--success"><span>کیف پول فعال</span><strong>' . esc_html( number_format_i18n( (int) ( $summary->active_wallets ?? 0 ) ) ) . '</strong><small>قابل استفاده در تسویه‌حساب</small></article>';
		echo '<article class="wcscw-stat-card wcscw-stat-card--wallet"><span>تعهد جاری فروشگاه</span><strong>' . wp_kses_post( wc_price( $summary->active_balance ?? 0 ) ) . '</strong><small>مجموع موجودی قابل‌استفاده مشتریان</small></article>';
		echo '<article class="wcscw-stat-card wcscw-stat-card--muted"><span>نمایش فعلی</span><strong>' . esc_html( number_format_i18n( count( $rows ) ) ) . '</strong><small>آخرین کیف پول‌های به‌روزشده</small></article></section>';
		echo '<section class="wcscw-panel wcscw-action-card wcscw-wallet-adjust-card"><div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">عملیات مالی کنترل‌شده</span><h2>تعدیل دستی موجودی</h2><p>هر تغییر به‌صورت تراکنش غیرقابل‌ویرایش و همراه با شناسه مدیر ثبت می‌شود.</p></div><span class="wcscw-status-pill wcscw-status-pill--warning">نیازمند دقت</span></div><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wcscw-action-form">';
		wp_nonce_field( 'wcscw_wallet_adjust' );
		echo '<input type="hidden" name="action" value="wcscw_wallet_adjust"><div class="wcscw-action-form__grid"><label class="wcscw-filter-field"><span>کاربر</span>' . Entity_Selector::customers( 'user_id', 'نام، ایمیل یا شناسه کاربر را جست‌وجو و اضافه کنید…', true ) . '<small>حساب مشتری را با نام، ایمیل یا شناسه پیدا کنید.</small></label><label class="wcscw-filter-field"><span>نوع تعدیل</span><select name="direction"><option value="credit">افزایش موجودی</option><option value="debit">کاهش موجودی</option></select><small>افزایش یا کاهش موجودی فعلی</small></label><label class="wcscw-filter-field"><span>مبلغ</span><input type="number" min="0.01" step="any" name="amount" required><small>بر اساس واحد پول فروشگاه</small></label><label class="wcscw-filter-field wcscw-filter-field--wide"><span>دلیل تعدیل</span><input type="text" name="description" maxlength="190" required placeholder="مثلاً اصلاح اعتبار سفارش شماره…"><small>این توضیح برای حسابرسی در دفترکل نگهداری می‌شود.</small></label></div><div class="wcscw-form-actions"><button class="button button-primary" type="submit">ثبت تعدیل در دفترکل</button><span>پس از ثبت، برای برگشت باید تراکنش جبرانی ایجاد شود.</span></div></form></section>';
		echo '<section class="wcscw-data-section"><div class="wcscw-page-toolbar"><div><span class="wcscw-section-kicker">نمای کلی مشتریان</span><h2>آخرین کیف پول‌ها</h2><p>فهرست بر اساس آخرین تغییر موجودی مرتب شده است.</p></div><a class="button wcscw-secondary-button" href="' . esc_url( admin_url( 'admin.php?page=wcscw-transactions' ) ) . '">مشاهده دفترکل تراکنش‌ها</a></div><div class="wcscw-table-wrap"><table class="widefat striped wcscw-report-table"><thead><tr><th>مشتری</th><th>موجودی</th><th>وضعیت</th><th>آخرین تغییر</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$user = get_userdata( (int) $row->user_id );
			echo '<tr><td><b>' . esc_html( $user?->display_name ?: 'کاربر حذف‌شده' ) . '</b><small>' . esc_html( $user?->user_email ?: '' ) . '</small></td><td>' . wp_kses_post( wc_price( $row->balance, array( 'currency' => $row->currency ) ) ) . '</td><td><span class="wcscw-badge">' . ( 'active' === $row->status ? 'فعال' : 'مسدود' ) . '</span></td><td>' . esc_html( Persian_Date::from_gmt( (string) $row->updated_at ) ) . '</td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="4"><div class="wcscw-empty"><b>هنوز کیف پولی ساخته نشده است.</b><span>پس از نخستین تراکنش مشتری، کیف پول اینجا نمایش داده می‌شود.</span></div></td></tr>';
		}
		echo '</tbody></table></div></section></div>';
	}

	public function transactions(): void {
		global $wpdb;
		$table   = Database::table( 'transactions' );
		$rows    = $wpdb->get_results( "SELECT * FROM $table ORDER BY id DESC LIMIT 100" );
		$summary = $wpdb->get_row(
			"SELECT COUNT(*) total_transactions,
				COALESCE(SUM(CASE WHEN direction='credit' THEN amount ELSE 0 END),0) credit_total,
				COALESCE(SUM(CASE WHEN direction='debit' THEN amount ELSE 0 END),0) debit_total
			FROM $table"
		);
		$this->header( 'تراکنش‌ها', 'دفترکل فقط‌خواندنی تمام واریزها و برداشت‌ها' );
		echo '<section class="wcscw-stat-grid wcscw-ledger-overview"><article class="wcscw-stat-card"><span>کل تراکنش‌ها</span><strong>' . esc_html( number_format_i18n( (int) ( $summary->total_transactions ?? 0 ) ) ) . '</strong><small>دفترکل غیرقابل‌ویرایش</small></article><article class="wcscw-stat-card wcscw-stat-card--success"><span>مجموع واریزها</span><strong>' . wp_kses_post( wc_price( $summary->credit_total ?? 0 ) ) . '</strong><small>تمام اعتبارهای افزوده‌شده</small></article><article class="wcscw-stat-card wcscw-stat-card--warning"><span>مجموع برداشت‌ها</span><strong>' . wp_kses_post( wc_price( $summary->debit_total ?? 0 ) ) . '</strong><small>مصرف، انقضا و تعدیل کاهشی</small></article></section>';
		echo '<section class="wcscw-data-section"><div class="wcscw-page-toolbar"><div><span class="wcscw-section-kicker">حسابرسی مالی</span><h2>آخرین تراکنش‌ها</h2><p>۱۰۰ رویداد اخیر همراه با مانده پس از تراکنش نمایش داده می‌شود.</p></div><span class="wcscw-status-pill wcscw-status-pill--ok">فقط‌خواندنی</span></div><div class="wcscw-table-wrap"><table class="widefat striped wcscw-report-table"><thead><tr><th>شناسه</th><th>نوع</th><th>مبلغ</th><th>مانده</th><th>تاریخ</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td><code>' . esc_html( $row->reference ) . '</code></td><td>' . esc_html( $this->transaction_label( $row->type ) ) . '</td><td class="' . ( 'debit' === $row->direction ? 'is-debit' : 'is-credit' ) . '">' . ( 'debit' === $row->direction ? '− ' : '+ ' ) . wp_kses_post( wc_price( $row->amount, array( 'currency' => $row->currency ) ) ) . '</td><td>' . wp_kses_post( wc_price( $row->balance_after, array( 'currency' => $row->currency ) ) ) . '</td><td>' . esc_html( Persian_Date::from_gmt( (string) $row->created_at ) ) . '</td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="5"><div class="wcscw-empty"><b>تراکنشی وجود ندارد.</b><span>رویدادهای مالی پس از ثبت، قابل حذف یا ویرایش نیستند.</span></div></td></tr>';
		}
		echo '</tbody></table></div></section></div>';
	}

	public function rules(): void {
		( new Rules_Admin() )->page();
	}

	public function sms_logs(): void {
		global $wpdb;
		$logs = Database::table( 'sms_logs' );
		$profiles = Database::table( 'guest_profiles' );
		$rows = $wpdb->get_results( "SELECT l.*,g.normalized_phone FROM $logs l LEFT JOIN $profiles g ON g.phone_hash=l.mobile_hash ORDER BY l.id DESC LIMIT 100" );
		$this->header( 'گزارش پیامک', 'وضعیت صف، ارسال، گیرنده مشتری و پاسخ ملی‌پیامک' );
		echo '<section class="wcscw-data-section"><div class="wcscw-page-toolbar"><div><span class="wcscw-section-kicker">پایش ارسال</span><h2>۱۰۰ گزارش آخر</h2><p>وضعیت صف، شماره کامل مشتری، پاسخ سرویس و تحویل پیام.</p></div><a class="button wcscw-secondary-button" href="' . esc_url( admin_url( 'admin.php?page=wcscw-settings-sms' ) ) . '">تنظیمات و آزمون اتصال</a></div><div class="wcscw-table-wrap"><table class="widefat striped wcscw-report-table"><thead><tr><th>تاریخ</th><th>رویداد</th><th>سفارش</th><th>گیرنده</th><th>نوع</th><th>ارائه‌دهنده</th><th>وضعیت</th><th>تلاش</th><th>شناسه پیام</th><th>عملیات</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$labels = array(
				'queued' => 'در صف',
				'sending' => 'در حال ارسال',
				'retrying' => 'تلاش مجدد',
				'accepted' => 'پذیرفته‌شده (تحویل تأیید نشده)',
				'sent' => 'ارسال‌شده به شبکه',
				'delivered' => 'تحویل‌شده به گوشی',
				'undelivered' => 'تحویل‌نشده',
				'rejected' => 'ردشده',
				'unknown' => 'نامشخص',
				'failed' => 'ناموفق',
				'cancelled' => 'لغوشده',
			);
			$operations = array();
			if ( 'failed' === $row->status ) {
				$operations[] = '<a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcscw_sms_resend&id=' . $row->id ), 'wcscw_sms_resend_' . $row->id ) ) . '">ارسال مجدد</a>';
			}
			if ( in_array( $row->status, array( 'queued', 'retrying' ), true ) ) {
				$operations[] = '<a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcscw_sms_cancel&id=' . $row->id ), 'wcscw_sms_cancel_' . $row->id ) ) . '">لغو صف</a>';
			}
			if ( $row->provider_message_id && ! in_array( $row->status, array( 'delivered', 'undelivered', 'rejected', 'expired', 'cancelled' ), true ) ) {
				$operations[] = '<a class="button button-small" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcscw_sms_delivery_check&id=' . $row->id ), 'wcscw_sms_delivery_check_' . $row->id ) ) . '">استعلام وضعیت تحویل</a>';
			}
			$error = trim( (string) $row->response_code . ' ' . (string) $row->response_message );
			$delivery_detail = sprintf(
				'وضعیت داخلی: %s | آخرین استعلام: %s | تعداد استعلام: %d',
				(string) ( $row->delivery_status ?: 'ثبت نشده' ),
				(string) ( $row->delivery_checked_at ?: '—' ),
				(int) $row->delivery_attempt_count
			);
			$operations[] = '<details class="wcscw-sms-detail"><summary>جزئیات</summary><code>' . esc_html( $delivery_detail . ' | ' . ( $error ?: 'پاسخ فنی ثبت نشده است.' ) ) . '</code>' . ( $error ? '<button type="button" class="button-link" data-wcscw-copy="' . esc_attr( $error ) . '">کپی خطا</button>' : '' ) . '</details>';
			$order_object = $row->order_id ? wc_get_order( (int) $row->order_id ) : null;
			$order_link = $order_object ? '<a href="' . esc_url( $order_object->get_edit_order_url() ) . '">#' . esc_html( (string) $row->order_id ) . '</a>' : '—';
			echo '<tr><td>' . esc_html( Persian_Date::from_gmt( (string) $row->created_at ) ) . '</td><td>' . esc_html( $this->sms_event_label( (string) $row->event ) ) . '</td><td>' . $order_link . '</td><td><code>' . esc_html( $this->admin_sms_phone( $row ) ) . '</code></td><td>' . ( $row->pattern_code ? 'پترن' : 'متن' ) . '</td><td>' . esc_html( $row->provider ) . '</td><td><span class="wcscw-badge">' . esc_html( $labels[ $row->status ] ?? $row->status ) . '</span></td><td>' . esc_html( (string) $row->attempt_count ) . '</td><td><code>' . esc_html( $row->provider_message_id ?: '—' ) . '</code></td><td><div class="wcscw-row-actions">' . implode( '', $operations ) . '</div></td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- All operation fragments are escaped above.
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="10"><div class="wcscw-empty"><b>هنوز پیامکی در صف قرار نگرفته است.</b></div></td></tr>';
		}
		echo '</tbody></table></div></section></div>';
	}

	private function sms_event_label( string $event ): string {
		return array(
			'cashback_member'     => 'واریز کیف پول',
			'guest_coupon'       => 'کوپن مهمان',
			'cashback_reversed'  => 'برگشت کش‌بک',
			'wallet_usage'       => 'مصرف کیف پول',
			'guest_transferred'  => 'انتقال اعتبار مهمان',
			'manual_adjustment'  => 'تعدیل دستی',
			'coupon_expiring'    => 'یادآوری انقضا',
			'coupon_failure_admin' => 'خطای صدور کوپن',
			'manual_test'         => 'آزمون دستی',
		)[ $event ] ?? $event;
	}

	private function admin_sms_phone( object $row ): string {
		$fallback = Customer_Phone::display( $row->mobile_masked ?? '' ) ?: '—';
		$event = (string) ( $row->event ?? '' );

		if ( 'coupon_failure_admin' === $event ) {
			return $this->matching_sms_phone( $row, Settings::get( 'sms_admin_phone', '' ) ) ?: $fallback;
		}

		if ( 'manual_adjustment' === $event ) {
			$user_phone = ! empty( $row->user_id ) ? get_user_meta( (int) $row->user_id, 'billing_phone', true ) : '';
			return $this->matching_sms_phone( $row, $user_phone ) ?: $fallback;
		}

		$profile_phone = $this->matching_sms_phone( $row, $row->normalized_phone ?? '' );
		if ( $profile_phone ) {
			return $profile_phone;
		}

		$order = ! empty( $row->order_id ) ? wc_get_order( (int) $row->order_id ) : null;
		$order_phone = $order ? $this->matching_sms_phone( $row, $order->get_billing_phone() ) : '';

		return $order_phone ?: $fallback;
	}

	private function matching_sms_phone( object $row, mixed $phone ): string {
		$phone = Customer_Phone::display( $phone );
		$stored_hash = (string) ( $row->mobile_hash ?? '' );

		return $phone && $stored_hash && hash_equals( $stored_hash, Phone_Normalizer::hash( $phone ) ) ? $phone : '';
	}

	public function sms_test(): void {
		check_admin_referer( 'wcscw_sms_test' );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی شما برای این آزمون کافی نیست.' );
		}
		$rate_key = 'wcscw_sms_test_' . get_current_user_id();
		if ( get_transient( $rate_key ) ) {
			wp_die( 'برای آزمون دوباره، یک دقیقه صبر کنید.' );
		}
		set_transient( $rate_key, '1', 10 );
		$provider = Provider_Factory::make();
		$mode = sanitize_key( $_POST['mode'] ?? 'credit' );
		$phone = Phone_Normalizer::normalize( sanitize_text_field( wp_unslash( $_POST['test_phone'] ?? '' ) ) );
		$text = sanitize_textarea_field( wp_unslash( $_POST['test_message'] ?? '' ) );
		$pattern = sanitize_text_field( wp_unslash( $_POST['test_pattern'] ?? '' ) );
		$result = null;
		if ( 'queue' === $mode ) {
			$log_id = $phone && $text ? ( new Sms_Service( $provider ) )->queue_test( $phone, $text ) : 0;
			$success = $log_id > 0;
			$message = $success ? 'پیامک آزمایشی در صف قرار گرفت. شناسه گزارش: ' . $log_id : 'شماره یا متن معتبر نیست یا صف ایجاد نشد.';
		} elseif ( 'direct_pattern' === $mode ) {
			if ( $phone && $text ) {
				try {
					$parameters = Pattern_Parameter_Parser::parse( $text );
					$result     = $provider->send_pattern( $phone, new Pattern_Request( $pattern, $parameters['positional'], $parameters['named'] ) );
					$success    = $result->success;
					$message    = $success ? 'پترن آزمایشی ارسال شد. شناسه: ' . $result->value : 'ارسال پترن ناموفق: ' . $result->message;
				} catch ( \InvalidArgumentException $exception ) {
					$success = false;
					$message = 'ارسال پترن ناموفق: ' . $exception->getMessage();
				}
			} else {
				$success = false;
				$message = 'ارسال پترن ناموفق: ورودی معتبر نیست.';
			}
		} elseif ( 'direct_text' === $mode ) {
			$result = $phone && $text ? $provider->send_text( $phone, $text ) : null;
			$success = $result?->success ?? false;
			$message = $success ? 'درخواست پیامک پذیرفته شد (تحویل هنوز تأیید نشده است). شناسه: ' . $result->value : 'ارسال ناموفق: ' . ( $result?->message ?: 'شماره یا متن معتبر نیست.' );
		} else {
			$result  = $provider->credit();
			$success = $result->success;
			$message = $success ? 'اتصال موفق بود. اعتبار پنل: ' . $result->value : 'اتصال ناموفق: ' . $result->message . ' (' . $result->code . ')';
		}
		$health = wp_parse_args( get_option( self::SMS_HEALTH_OPTION, array() ), array( 'credit' => '—' ) );
		if ( $result && in_array( $mode, array( 'direct_text', 'direct_pattern' ), true ) ) {
			$test_log_id = $this->record_sms_test( $phone, $mode, $result );
			if ( $result->success && $result->value && $test_log_id ) {
				( new Sms_Service( $provider ) )->schedule_delivery_check( $test_log_id, 120 );
			}
		}
		update_option(
			self::SMS_HEALTH_OPTION,
			array(
				'provider'  => $provider->key(),
				'status'    => $success ? 'ok' : 'error',
				'credit'    => Provider_Health::credit_after_test( $health, $provider->key(), $mode, $result ),
				'tested_at' => current_time( 'mysql', true ),
				'error'     => $success ? '' : sanitize_text_field( $result?->message ?: $message ),
				'last_result' => $result?->safe_context() ?? array( 'request_type' => 'queue' ),
			),
			false
		);
		wp_safe_redirect( add_query_arg( array( 'page' => 'wcscw-settings', 'tab' => 'sms', 'sms_test' => $success ? 'ok' : 'error', 'message' => $message ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private function record_sms_test( string $phone, string $mode, Provider_Result $result ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			Database::table( 'sms_logs' ),
			array(
				'uuid' => wp_generate_uuid4(), 'provider' => $result->provider, 'event' => 'manual_test',
				'mobile_masked' => $phone ? Phone_Normalizer::mask( $phone ) : null,
				'mobile_hash' => $phone ? Phone_Normalizer::hash( $phone ) : null,
				'resolved_message_hash' => hash( 'sha256', 'test|' . microtime( true ) . '|' . $mode ),
				'status' => $result->success ? 'accepted' : 'failed',
				'delivery_status' => $result->success ? 'accepted' : 'failed',
				'attempt_count' => 1,
				'provider_message_id' => $result->value ?: null, 'response_code' => $result->code,
				'response_message' => $result->message, 'accepted_at' => $result->success ? $now : null,
				'created_at' => $now, 'updated_at' => $now,
				'metadata' => wp_json_encode( array( 'provider' => $result->safe_context() ), JSON_UNESCAPED_UNICODE ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	public function wallet_adjust(): void {
		check_admin_referer( 'wcscw_wallet_adjust' );
		if ( ! current_user_can( 'manage_wcscw_wallets' ) ) {
			wp_die( 'دسترسی کافی برای تعدیل موجودی ندارید.' );
		}
		$user_id   = absint( $_POST['user_id'] ?? 0 );
		$direction = sanitize_key( $_POST['direction'] ?? '' );
		$amount    = wc_format_decimal( $this->normalize_number( (string) wp_unslash( $_POST['amount'] ?? '' ) ), wc_get_price_decimals() );
		$note      = sanitize_text_field( wp_unslash( $_POST['description'] ?? '' ) );
		if ( ! get_userdata( $user_id ) || ! in_array( $direction, array( 'credit', 'debit' ), true ) || ! $note || (float) $amount <= 0 ) {
			wp_die( 'اطلاعات تعدیل موجودی معتبر نیست.' );
		}
		$reference = 'manual-wallet-' . wp_generate_uuid4();
		$data = array( 'type' => 'manual_adjustment', 'source' => 'admin', 'description' => $note, 'metadata' => array( 'admin_user_id' => get_current_user_id(), 'direction' => $direction ) );
		try {
			$transaction_id = 'credit' === $direction
				? ( new Balance_Service() )->credit( $user_id, $amount, $reference, $data )
				: ( new Balance_Service() )->debit( $user_id, $amount, $reference, $data );
		} catch ( \Throwable $error ) {
			wp_die( esc_html( $error->getMessage() ) );
		}
		do_action( 'wcscw_wallet_manually_adjusted', $transaction_id, $user_id, $amount, $direction );
		wp_safe_redirect( admin_url( 'admin.php?page=wcscw-wallets&adjusted=1' ) );
		exit;
	}

	public function sms_resend(): void {
		$id = absint( $_GET['id'] ?? 0 );
		check_admin_referer( 'wcscw_sms_resend_' . $id );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی کافی نیست.' );
		}
		$rate_key = 'wcscw_sms_resend_' . get_current_user_id() . '_' . $id;
		if ( get_transient( $rate_key ) ) {
			wp_die( 'این درخواست به‌تازگی ثبت شده است.' );
		}
		set_transient( $rate_key, '1', MINUTE_IN_SECONDS );
		global $wpdb;
		$table = Database::table( 'sms_logs' );
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $table WHERE id=%d", $id ) );
		if ( 'failed' !== $status ) {
			wp_die( 'فقط پیامک ناموفق را می‌توان دوباره ارسال کرد.' );
		}
		$wpdb->update( $table, array( 'status' => 'queued', 'attempt_count' => 0, 'response_code' => null, 'response_message' => null, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $id ) );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			$action = (int) as_enqueue_async_action( 'wcscw_send_sms', array( $id ), 'wcscw-sms', true );
		} else {
			$timestamp = time() + 5;
			$action = wp_schedule_single_event( $timestamp, 'wcscw_send_sms', array( $id ) ) ? $timestamp : 0;
		}
		if ( $action ) {
			$wpdb->update( $table, array( 'scheduled_action_id' => $action ), array( 'id' => $id ) );
		} else {
			$wpdb->update(
				$table,
				array(
					'status' => 'failed',
					'response_code' => 'queue_unavailable',
					'response_message' => 'صف پیامک غیرفعال است یا زمان‌بندی انجام نشد.',
					'updated_at' => current_time( 'mysql', true ),
				),
				array( 'id' => $id )
			);
		}
		wp_safe_redirect( admin_url( 'admin.php?page=wcscw-sms-logs&resent=1' ) );
		exit;
	}

	public function sms_cancel(): void {
		$id = absint( $_GET['id'] ?? 0 );
		check_admin_referer( 'wcscw_sms_cancel_' . $id );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی کافی نیست.' );
		}
		global $wpdb;
		$table = Database::table( 'sms_logs' );
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $table WHERE id=%d", $id ) );
		if ( ! in_array( $status, array( 'queued', 'retrying' ), true ) ) {
			wp_die( 'فقط پیامک در صف یا منتظر تلاش مجدد قابل لغو است.' );
		}
		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action( 'wcscw_send_sms', array( $id ), 'wcscw-sms' );
		}
		$wpdb->update(
			$table,
			array(
				'status'           => 'cancelled',
				'response_code'    => 'cancelled_by_admin',
				'response_message' => 'ارسال توسط مدیر لغو شد.',
				'updated_at'       => current_time( 'mysql', true ),
			),
			array( 'id' => $id )
		);
		wp_safe_redirect( admin_url( 'admin.php?page=wcscw-sms-logs&cancelled=1' ) );
		exit;
	}

	public function sms_delivery_check(): void {
		$id = absint( $_GET['id'] ?? 0 );
		check_admin_referer( 'wcscw_sms_delivery_check_' . $id );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی کافی نیست.' );
		}
		( new Sms_Service( Provider_Factory::make() ) )->check_delivery( $id );
		wp_safe_redirect( admin_url( 'admin.php?page=wcscw-sms-logs&delivery_checked=1' ) );
		exit;
	}

	private function transaction_label( string $type ): string {
		return array(
			'cashback_credit' => 'واریز کش‌بک',
			'wallet_debit' => 'برداشت کیف پول',
			'refund_reversal' => 'برگشت کش‌بک',
			'order_payment' => 'پرداخت سفارش',
			'refund_credit' => 'بازگشت وجه',
		)[ $type ] ?? 'اصلاح موجودی';
	}

	public function status(): void {
		$health = Database::health();
		$this->header( 'وضعیت سیستم', 'اطلاعات فنی موردنیاز برای پشتیبانی' );
		$is_healthy = ! in_array( false, $health, true );
		echo '<section class="wcscw-panel wcscw-system-overview"><div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">عیب‌یابی سریع</span><h2>محیط اجرای افزونه</h2><p>این اطلاعات را هنگام درخواست پشتیبانی همراه گزارش خطا ارسال کنید.</p></div><span class="wcscw-status-pill ' . ( $is_healthy ? 'wcscw-status-pill--ok' : 'wcscw-status-pill--error' ) . '">' . ( $is_healthy ? 'سیستم آماده است' : 'نیازمند بررسی' ) . '</span></div><div class="wcscw-health-grid">';
		$items = array( 'وردپرس' => get_bloginfo( 'version' ), 'ووکامرس' => WC_VERSION, 'PHP' => PHP_VERSION, 'افزونه' => WCSCW_VERSION, 'منطقه زمانی' => wp_timezone_string(), 'واحد پول' => get_woocommerce_currency(), 'محدودیت حافظه' => ini_get( 'memory_limit' ), 'جداول دیتابیس' => ! in_array( false, $health, true ) ? 'سالم' : 'نیازمند بررسی' );
		foreach ( $items as $label => $value ) {
			echo '<div><span>' . esc_html( $label ) . '</span><b>' . esc_html( (string) $value ) . '</b></div>';
		}
		echo '</div><div class="wcscw-support-note"><span class="dashicons dashicons-info-outline" aria-hidden="true"></span><div><b>پیش از ارسال گزارش</b><p>اطلاعات حساس مانند رمز عبور، کلید API و شماره کامل مشتری را در گزارش پشتیبانی قرار ندهید.</p></div></div></section></div>';
	}

	public function rebuild(): void {
		$this->header( 'بازسازی اطلاعات کش‌بک سفارش‌های قدیمی', 'عملیات دسته‌ای و کنترل‌شده؛ هیچ پیامکی خودکار ارسال نمی‌شود.' );
		echo '<div class="wcscw-rebuild-layout"><section class="wcscw-panel wcscw-action-card"><div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">ابزار مهاجرت</span><h2>اجرای دسته کنترل‌شده</h2><p>ابتدا حالت شناسایی را اجرا کنید و پس از بررسی نتیجه، عملیات اصلاحی را انتخاب کنید.</p></div><span class="wcscw-status-pill wcscw-status-pill--warning">بدون ارسال پیامک</span></div><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wcscw-action-form">';
		wp_nonce_field( 'wcscw_rebuild_legacy' );
		echo '<input type="hidden" name="action" value="wcscw_rebuild_legacy"><div class="wcscw-fields">';
		$this->field( array( 'mode', 'نوع عملیات', 'select', 'ابتدا فقط شناسایی را اجرا کنید.', array( 'scan' => 'فقط شناسایی', 'profiles' => 'ساخت/اتصال پروفایل مهمان', 'coupons' => 'ایجاد کوپن‌های مفقود (بدون پیامک)' ) ), array( 'mode' => 'scan' ) );
		$this->field( array( 'date_from', 'از تاریخ', 'date', 'اختیاری؛ با تقویم شمسی انتخاب کنید.' ), array( 'date_from' => '' ) );
		$this->field( array( 'date_to', 'تا تاریخ', 'date', 'اختیاری؛ با تقویم شمسی انتخاب کنید.' ), array( 'date_to' => '' ) );
		$this->field( array( 'batch_size', 'اندازه هر دسته', 'number', 'بین ۱۰ تا ۱۰۰ سفارش.' ), array( 'batch_size' => '25' ) );
		echo '</div><div class="wcscw-form-actions"><button class="button button-primary">اجرای دسته بعدی</button><span>هر اجرا حداکثر ۱۰۰ سفارش را پردازش می‌کند.</span></div></form>';
		if ( isset( $_GET['found'] ) ) {
			echo '<div class="wcscw-toast wcscw-toast--success">بررسی کامل شد؛ ' . esc_html( absint( $_GET['found'] ) ) . ' رکورد شناسایی و ' . esc_html( absint( $_GET['changed'] ?? 0 ) ) . ' رکورد اصلاح شد.</div>';
		}
		echo '</section><aside class="wcscw-panel wcscw-safety-card"><span class="dashicons dashicons-shield-alt" aria-hidden="true"></span><h2>ترتیب پیشنهادی</h2><ol><li><b>تهیه نسخه پشتیبان</b><span>از پایگاه‌داده فروشگاه نسخه پشتیبان بگیرید.</span></li><li><b>فقط شناسایی</b><span>تعداد رکوردهای قابل بازسازی را بررسی کنید.</span></li><li><b>اجرای عملیات اصلاحی</b><span>پروفایل یا کوپن مفقود را در دسته‌های کوچک بسازید.</span></li></ol></aside></div></div>';
	}

	public function rebuild_legacy(): void {
		check_admin_referer( 'wcscw_rebuild_legacy' );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی کافی نیست.' );
		}
		$mode = in_array( $_POST['mode'] ?? '', array( 'scan', 'profiles', 'coupons' ), true ) ? $_POST['mode'] : 'scan';
		$limit = max( 10, min( 100, absint( $_POST['batch_size'] ?? 25 ) ) );
		$args = array( 'type' => 'shop_order', 'customer_id' => 0, 'limit' => $limit, 'orderby' => 'date', 'order' => 'ASC', 'return' => 'objects' );
		$from = sanitize_text_field( wp_unslash( $_POST['date_from'] ?? '' ) );
		$to   = sanitize_text_field( wp_unslash( $_POST['date_to'] ?? '' ) );
		if ( $from || $to ) {
			$args['date_created'] = ( $from ?: '1970-01-01' ) . '...' . ( $to ?: wp_date( 'Y-m-d' ) );
		}
		$orders = wc_get_orders( $args );
		$found = 0;
		$changed = 0;
		$profiles = new \SaeedGholami\WCSmartCashback\Identity\Guest_Profile();
		$coupons = new \SaeedGholami\WCSmartCashback\Coupon\Guest_Coupon();
		global $wpdb;
		foreach ( $orders as $order ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'order_cashbacks' ) . ' WHERE order_id=%d', $order->get_id() ) );
			if ( ! $row ) {
				continue;
			}
			++$found;
			if ( 'profiles' === $mode && ! $row->guest_profile_id ) {
				$id = $profiles->upsert_from_order( $order );
				if ( $id ) {
					$wpdb->update( Database::table( 'order_cashbacks' ), array( 'guest_profile_id' => $id, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $row->id ) );
					++$changed;
				}
			}
			if ( 'coupons' === $mode && ! $row->coupon_id && in_array( $row->status, array( 'pending', 'failed', 'coupon_created' ), true ) ) {
				$coupon = $coupons->create( $order, (string) $row->cashback_amount, (int) $row->id );
				$wpdb->update( Database::table( 'order_cashbacks' ), array( 'coupon_id' => $coupon->get_id(), 'coupon_code' => $coupon->get_code(), 'coupon_status' => 'active', 'status' => 'coupon_created', 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $row->id ) );
				++$changed;
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'wcscw-rebuild', 'found' => $found, 'changed' => $changed ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function help(): void {
		$this->header( 'راهنما', 'راهنمای کوتاه راه‌اندازی و عیب‌یابی' );
		$contact = sanitize_key( wp_unslash( $_GET['contact'] ?? '' ) );
		if ( 'sent' === $contact ) {
			echo '<div class="wcscw-toast wcscw-toast--success" role="status">درخواست ارسال پیام با موفقیت به سیستم ایمیل وردپرس تحویل شد. اگر ایمیل دریافت نشد، پوشه اسپم و تنظیمات SMTP سایت را بررسی کنید.</div>';
		} elseif ( 'failed' === $contact ) {
			$error_token = sanitize_key( wp_unslash( $_GET['mail_error'] ?? '' ) );
			$error_key = self::SUPPORT_ERROR_TRANSIENT_PREFIX . get_current_user_id() . '_' . $error_token;
			$mail_error = '' !== $error_token ? sanitize_text_field( (string) get_transient( $error_key ) ) : '';
			if ( '' !== $error_token ) {
				delete_transient( $error_key );
			}
			echo '<div class="wcscw-toast wcscw-toast--error" role="alert">ارسال پیام انجام نشد. تنظیمات SMTP یا سرویس ایمیل وردپرس را بررسی کنید.';
			if ( '' !== $mail_error ) {
				echo '<br><strong>خطای سرویس ایمیل:</strong> <code dir="ltr">' . esc_html( $mail_error ) . '</code>';
			}
			echo '</div>';
		} elseif ( 'invalid' === $contact ) {
			echo '<div class="wcscw-toast wcscw-toast--error" role="alert">ارسال پیام انجام نشد. موضوع و متن پیام را بررسی و دوباره تلاش کنید.</div>';
		}
		echo '<section class="wcscw-help-grid"><article class="wcscw-panel wcscw-help-card"><span class="wcscw-help-card__icon dashicons dashicons-admin-settings" aria-hidden="true"></span><span class="wcscw-section-kicker">شروع کار</span><h2>راه‌اندازی اولیه</h2><p>ابتدا تنظیمات عمومی را ذخیره کنید، سپس در صفحه ویرایش محصول تب «کش‌بک» را تکمیل کنید. کش‌بک پس از رسیدن سفارش به وضعیت انتخاب‌شده ثبت می‌شود.</p><a href="' . esc_url( admin_url( 'admin.php?page=wcscw-settings' ) ) . '">رفتن به تنظیمات ←</a></article><article class="wcscw-panel wcscw-help-card"><span class="wcscw-help-card__icon dashicons dashicons-admin-appearance" aria-hidden="true"></span><span class="wcscw-section-kicker">رفع تداخل ظاهری</span><h2>اگر ظاهر قالب تغییر کرد</h2><p>فایل‌های نمایشی افزونه فقط در صفحات لازم بارگذاری می‌شوند. کش مرورگر و افزونه‌های بهینه‌ساز CSS و JavaScript را پاک کنید.</p><a href="' . esc_url( admin_url( 'admin.php?page=wcscw-status' ) ) . '">مشاهده وضعیت سیستم ←</a></article><article class="wcscw-panel wcscw-help-card"><span class="wcscw-help-card__icon dashicons dashicons-lock" aria-hidden="true"></span><span class="wcscw-section-kicker">اصل حسابداری</span><h2>اصلاحات مالی</h2><p>تراکنش‌های ثبت‌شده ویرایش نمی‌شوند؛ هر اصلاح باید با یک تراکنش جبرانی و توضیح روشن انجام شود.</p><a href="' . esc_url( admin_url( 'admin.php?page=wcscw-wallets' ) ) . '">مدیریت کیف پول‌ها ←</a></article></section>';
		$this->render_help_support();
		echo '</div>';
	}

	private function render_help_support(): void {
		echo '<section class="wcscw-help-support"><article class="wcscw-panel wcscw-developer-card"><span class="wcscw-help-card__icon dashicons dashicons-businessperson" aria-hidden="true"></span><span class="wcscw-section-kicker">سازنده افزونه</span><h2>سعید غلامی</h2><p>توسعه‌دهنده محصولات وردپرس و ووکامرس با تمرکز بر تجربه کاربری فارسی، معماری مالی قابل اتکا و سازگاری با فروشگاه‌های حرفه‌ای.</p><dl><div><dt>وب‌سایت</dt><dd><a href="https://saeedgholami.ir" target="_blank" rel="noopener noreferrer">saeedgholami.ir</a></dd></div><div><dt>صفحه افزونه</dt><dd><a href="https://saeedgholami.ir/product/wordpress/plugin/wc-smart-cashback-wallet/" target="_blank" rel="noopener noreferrer">مشاهده معرفی و به‌روزرسانی‌ها</a></dd></div><div><dt>ایمیل پشتیبانی</dt><dd><a href="mailto:' . esc_attr( self::SUPPORT_EMAIL ) . '">' . esc_html( self::SUPPORT_EMAIL ) . '</a></dd></div></dl></article>';
		echo '<article class="wcscw-panel wcscw-support-card"><span class="wcscw-section-kicker">ارتباط مستقیم</span><h2>ارسال پیام به سازنده</h2><p>برای پیشنهاد قابلیت، گزارش باگ یا ارتباط عمومی از فرم زیر استفاده کنید.</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::SUPPORT_ACTION );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::SUPPORT_ACTION ) . '"><label for="wcscw-support-subject"><span>موضوع</span><select id="wcscw-support-subject" name="support_subject" required>';
		foreach ( self::SUPPORT_SUBJECTS as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></label><label for="wcscw-support-message"><span>پیام</span><textarea id="wcscw-support-message" name="support_message" rows="7" maxlength="' . esc_attr( (string) self::SUPPORT_MESSAGE_MAX_LENGTH ) . '" required placeholder="پیام خود را با جزئیات کافی بنویسید…"></textarea></label><div class="wcscw-form-actions"><button type="submit" class="button button-primary button-hero">ارسال پیام</button><small>نام و ایمیل حساب مدیر برای امکان پاسخ‌گویی همراه پیام ارسال می‌شود.</small></div></form></article></section>';
	}

	public function send_support_message(): void {
		check_admin_referer( self::SUPPORT_ACTION );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی غیرمجاز.' );
		}
		$subject_key = sanitize_key( wp_unslash( $_POST['support_subject'] ?? '' ) );
		$message = sanitize_textarea_field( wp_unslash( $_POST['support_message'] ?? '' ) );
		if ( function_exists( 'mb_substr' ) ) {
			$message = mb_substr( $message, 0, self::SUPPORT_MESSAGE_MAX_LENGTH );
		} else {
			$message = substr( $message, 0, self::SUPPORT_MESSAGE_MAX_LENGTH );
		}
		$status = 'invalid';
		$error_token = '';
		if ( isset( self::SUPPORT_SUBJECTS[ $subject_key ] ) && '' !== $message ) {
			$user = wp_get_current_user();
			$name = str_replace( array( "\r", "\n", '<', '>' ), '', sanitize_text_field( (string) ( $user->display_name ?? '' ) ) );
			$email = sanitize_email( (string) ( $user->user_email ?? '' ) );
			$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
			if ( is_email( $email ) ) {
				$headers[] = 'Reply-To: ' . $email;
			}
			$body = implode(
				"\n",
				array(
					'افزونه: ' . self::SUPPORT_PLUGIN_NAME,
					'موضوع: ' . self::SUPPORT_SUBJECTS[ $subject_key ],
					'فرستنده: ' . ( $name ?: 'مدیر فروشگاه' ),
					'ایمیل پاسخ: ' . ( $email ?: 'ثبت نشده' ),
					'',
					'پیام:',
					$message,
				)
			);
			$mail_error = '';
			$failure_listener = static function ( \WP_Error $error ) use ( &$mail_error ): void {
				$mail_error = sanitize_text_field( $error->get_error_message() );
			};
			add_action( 'wp_mail_failed', $failure_listener, 10, 1 );
			try {
				$mail_accepted = wp_mail(
					self::SUPPORT_EMAIL,
					self::SUPPORT_PLUGIN_NAME . ' - ' . self::SUPPORT_SUBJECTS[ $subject_key ],
					$body,
					$headers
				);
			} finally {
				remove_action( 'wp_mail_failed', $failure_listener, 10 );
			}
			$status = $mail_accepted ? 'sent' : 'failed';
			if ( ! $mail_accepted ) {
				$error_token = wp_generate_uuid4();
				set_transient(
					self::SUPPORT_ERROR_TRANSIENT_PREFIX . get_current_user_id() . '_' . $error_token,
					$mail_error ?: 'wp_mail درخواست ارسال را رد کرد و جزئیات بیشتری ارائه نشد.',
					self::SUPPORT_ERROR_TTL
				);
			}
		}
		$redirect_args = array( 'page' => 'wcscw-help', 'contact' => $status );
		if ( '' !== $error_token ) {
			$redirect_args['mail_error'] = $error_token;
		}
		wp_safe_redirect( add_query_arg( $redirect_args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function order_box(): void {
		$screen = class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
			? wc_get_page_screen_id( 'shop-order' )
			: 'shop_order';
		add_meta_box( 'wcscw-order-cashback', 'جزئیات کش‌بک', array( $this, 'render_order_box' ), $screen, 'side' );
	}

	public function render_order_box( object $object ): void {
		$order  = $object instanceof \WC_Order ? $object : wc_get_order( $object->ID );
		if ( $order && $order->has_status( array( 'on-hold', 'processing', 'completed' ) ) ) {
			$processor = Plugin::instance()->processor();
			if ( $processor ) {
				$processor->prepare( $order );
			}
		}
		$amount = $order ? $order->get_meta( '_wcscw_cashback_amount' ) : '';
		echo '<div class="wcscw-order-box" dir="rtl">';
		if ( isset( $_GET['wcscw_result'], $_GET['wcscw_message'] ) ) {
			echo '<div class="notice inline notice-' . ( 'success' === $_GET['wcscw_result'] ? 'success' : 'error' ) . '"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['wcscw_message'] ) ) ) . '</p></div>';
		}
		if ( ! $amount ) {
			echo '<p>برای این سفارش کش‌بکی ثبت نشده است.</p>';
			$prepare_error = $order ? (string) $order->get_meta( '_wcscw_cashback_prepare_error' ) : '';
			$prepare_state = $order ? (string) $order->get_meta( '_wcscw_cashback_prepare_state' ) : '';
			if ( $prepare_error ) {
				echo '<div class="notice inline notice-error"><p>محاسبه کش‌بک با خطا روبه‌رو شد: <code dir="ltr">' . esc_html( $prepare_error ) . '</code></p></div>';
			} elseif ( 'not_eligible' === $prepare_state ) {
				echo '<p>طبق قوانین فعال و اطلاعات فعلی سفارش، مبلغ کش‌بک قابل پرداخت صفر محاسبه شد.</p>';
			}
			if ( $order && $order->get_user_id() ) {
				echo '<p>می‌توانید محاسبه این سفارش را با قوانین فعلی دوباره اجرا کنید.</p>';
				echo $this->order_action_button( $order->get_id(), 'recalculate', 'محاسبه و واریز کش‌بک', 'کش‌بک این سفارش با قوانین فعلی محاسبه و در صورت واجد شرایط بودن به کیف پول واریز شود؟' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</div>';
			return;
		}
		global $wpdb;
		$cashback = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'order_cashbacks' ) . ' WHERE order_id=%d', $order->get_id() ) );
		$transaction = $cashback && $cashback->wallet_transaction_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'transactions' ) . ' WHERE id=%d', $cashback->wallet_transaction_id ) ) : null;
		$calculation = $cashback ? json_decode( (string) $cashback->calculation_details, true ) : array();
		$expiry = $cashback
			? \SaeedGholami\WCSmartCashback\Cashback\Expiry_Presentation::resolve( (array) $cashback, is_array( $calculation ) ? $calculation : array(), $transaction ? (array) $transaction : null )
			: array( 'label' => '' );
		$sms = $wpdb->get_results( $wpdb->prepare( 'SELECT id,status,provider_message_id,created_at FROM ' . Database::table( 'sms_logs' ) . ' WHERE order_id=%d ORDER BY id DESC LIMIT 5', $order->get_id() ) );
		echo '<section class="wcscw-order-summary"><span>مبلغ کش‌بک این سفارش</span><strong>' . wp_kses_post( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) . '</strong></section><section class="wcscw-order-section"><h4>وضعیت و جزئیات مالی</h4><dl class="wcscw-order-details">';
		if ( $cashback ) {
			$statuses = array( 'credited' => 'واریزشده', 'coupon_created' => 'کوپن ساخته‌شده', 'pending' => 'در انتظار', 'failed' => 'ناموفق', 'reversed' => 'برگشت کامل', 'partially_reversed' => 'برگشت جزئی' );
			echo '<dt>وضعیت</dt><dd>' . esc_html( $statuses[ $cashback->status ] ?? $cashback->status ) . '</dd><dt>اعتبار کش‌بک</dt><dd>' . esc_html( $expiry['label'] ) . '</dd><dt>درگاه پرداخت</dt><dd>' . esc_html( $order->get_payment_method_title() ?: '—' ) . '</dd>';
		}
		if ( $transaction ) {
			echo '<dt>شناسه تراکنش</dt><dd>#' . esc_html( $transaction->id ) . '</dd><dt>موجودی قبل</dt><dd>' . wp_kses_post( wc_price( $transaction->balance_before, array( 'currency' => $transaction->currency ) ) ) . '</dd><dt>موجودی بعد</dt><dd>' . wp_kses_post( wc_price( $transaction->balance_after, array( 'currency' => $transaction->currency ) ) ) . '</dd><dt>تاریخ واریز</dt><dd>' . esc_html( Persian_Date::from_gmt( (string) $transaction->created_at ) ) . '</dd>';
		}
		$wallet_amount = (string) $order->get_meta( '_wcscw_wallet_payment_amount' );
		if ( $wallet_amount ) {
			echo '<dt>پرداخت از کیف پول</dt><dd>' . wp_kses_post( wc_price( $wallet_amount, array( 'currency' => $order->get_currency() ) ) ) . '</dd><dt>پرداخت درگاه</dt><dd>' . wp_kses_post( wc_price( $order->get_meta( '_wcscw_gateway_amount' ) ?: $order->get_total(), array( 'currency' => $order->get_currency() ) ) ) . '</dd>';
		}
		$coupon_code = (string) $order->get_meta( '_wcscw_guest_coupon_code' );
		if ( $coupon_code ) {
			$coupon = new \WC_Coupon( $coupon_code );
			echo '<dt>شناسه کوپن</dt><dd>#' . esc_html( $coupon->get_id() ) . '</dd><dt>موبایل مشتری</dt><dd dir="ltr">' . esc_html( Customer_Phone::display( $order->get_billing_phone() ) ?: '—' ) . '</dd><dt>ایمیل محدودشده</dt><dd>' . esc_html( $order->get_billing_email() ) . '</dd><dt>دفعات مصرف</dt><dd>' . esc_html( $coupon->get_usage_count() ) . '</dd>';
		}
		if ( $cashback && $cashback->rule_snapshot ) {
			echo '<dt>قوانین اعمال‌شده</dt><dd><small>' . esc_html( wp_trim_words( wp_json_encode( json_decode( $cashback->rule_snapshot, true ), JSON_UNESCAPED_UNICODE ), 20 ) ) . '</small></dd>';
		}
		echo '<dt>پیامک‌ها</dt><dd>' . ( $sms ? esc_html( implode( '، ', array_map( static fn( $row ): string => $row->status, $sms ) ) ) : 'ثبت نشده' ) . '</dd></dl></section>';
		if ( $coupon_code ) {
			echo '<section class="wcscw-order-section wcscw-order-coupon"><span>کد کوپن مهمان</span><code class="wcscw-coupon-code" id="wcscw-order-coupon">' . esc_html( $coupon_code ) . '</code><button type="button" class="button" onclick="navigator.clipboard.writeText(document.getElementById(\'wcscw-order-coupon\').textContent)">کپی کد کوپن</button></section>';
		}
		echo '<details class="wcscw-order-sensitive"><summary>عملیات مدیریتی و حساس</summary><p>این عملیات ممکن است کوپن یا مانده مالی مشتری را تغییر دهد.</p><div class="wcscw-order-actions">';
		if ( $cashback && 'guest' === $cashback->customer_type && ! $cashback->coupon_id ) {
			echo $this->order_action_button( $order->get_id(), 'create_coupon', 'ایجاد کوپن مفقود' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( $cashback && $cashback->coupon_id && 'active' === $cashback->coupon_status ) {
			echo $this->order_action_button( $order->get_id(), 'extend_coupon', 'تمدید کوپن' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $this->order_action_button( $order->get_id(), 'repair_coupon', 'تعمیر اتصال' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $this->order_action_button( $order->get_id(), 'resend_email', 'ارسال مجدد ایمیل' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo $this->order_action_button( $order->get_id(), 'invalidate_coupon', 'باطل‌کردن کوپن', 'کوپن باطل شود؟' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( $cashback && 'voided' === $cashback->coupon_status ) {
			echo $this->order_action_button( $order->get_id(), 'regenerate_coupon', 'ایجاد مجدد کوپن', 'کوپن تازه‌ای جایگزین کوپن باطل‌شده شود؟' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( $cashback && in_array( $cashback->status, array( 'pending', 'pending_order_status', 'pending_processing', 'failed', 'cancelled' ), true ) && ! $cashback->wallet_transaction_id && ! $cashback->coupon_id ) {
			echo $this->order_action_button( $order->get_id(), 'recalculate', 'محاسبه مجدد', 'محاسبه با قوانین فعلی جایگزین snapshot قبلی شود؟' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( $cashback && in_array( $cashback->status, array( 'credited', 'coupon_created', 'partially_reversed' ), true ) ) {
			echo $this->order_action_button( $order->get_id(), 'cancel', 'لغو کش‌بک', 'کش‌بک با تراکنش جبرانی لغو شود؟' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo '</div></details>';
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=wcscw_print_card&order_id=' . $order->get_id() ), 'wcscw_print_' . $order->get_id() );
		echo '<p class="wcscw-order-print"><a class="button button-primary" target="_blank" href="' . esc_url( $url ) . '">پیش‌نمایش و چاپ کارت کش‌بک</a></p></div>';
	}

	private function order_action_button( int $order_id, string $operation, string $label, string $confirm = '' ): string {
		$key = $order_id . ':' . $operation;
		$this->order_action_forms[ $key ] = Order_Actions::form( $order_id, $operation );
		return Order_Actions::button( $order_id, $operation, $label, $confirm );
	}

	public function render_order_action_forms(): void {
		foreach ( $this->order_action_forms as $form ) {
			echo $form; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated and escaped by Order_Actions::form().
		}
	}

	public function print_card(): void {
		$order_id = absint( $_GET['order_id'] ?? 0 );
		check_admin_referer( 'wcscw_print_' . $order_id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'دسترسی شما برای چاپ این کارت کافی نیست.' );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_meta( '_wcscw_cashback_amount' ) ) {
			wp_die( 'اطلاعات کش‌بک سفارش پیدا نشد.', 404 );
		}
		global $wpdb;
		$cashback = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'order_cashbacks' ) . ' WHERE order_id=%d', $order->get_id() ), ARRAY_A );
		$transaction = ! empty( $cashback['wallet_transaction_id'] ) ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'transactions' ) . ' WHERE id=%d', (int) $cashback['wallet_transaction_id'] ), ARRAY_A ) : null;
		$calculation = json_decode( (string) ( $cashback['calculation_details'] ?? '{}' ), true );
		$expiry = \SaeedGholami\WCSmartCashback\Cashback\Expiry_Presentation::resolve( is_array( $cashback ) ? $cashback : array( 'customer_type' => $order->get_user_id() ? 'member' : 'guest' ), is_array( $calculation ) ? $calculation : array(), is_array( $transaction ) ? $transaction : null );
		$data = apply_filters(
			'wcscw_print_card_data',
			array(
				'order_number' => $order->get_order_number(),
				'customer' => $order->get_formatted_billing_full_name(),
				'phone' => \SaeedGholami\WCSmartCashback\Identity\Phone_Normalizer::mask( \SaeedGholami\WCSmartCashback\Identity\Phone_Normalizer::normalize( $order->get_billing_phone() ) ),
				'date' => wc_format_datetime( $order->get_date_created() ),
				'order_total' => wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ),
				'amount' => wc_price( $order->get_meta( '_wcscw_cashback_amount' ), array( 'currency' => $order->get_currency() ) ),
				'coupon_code' => (string) $order->get_meta( '_wcscw_guest_coupon_code' ),
				'cashback_type' => \SaeedGholami\WCSmartCashback\Message_Registry::get( $order->get_meta( '_wcscw_guest_coupon_id' ) ? 'print_type_guest' : 'print_type_member' ),
				'expiry' => $expiry,
				'qr_url' => '',
				'site_url' => home_url( '/' ),
			),
			$order
		);
		$coupon_id = absint( $order->get_meta( '_wcscw_guest_coupon_id' ) );
		if ( $coupon_id ) {
			$coupon = new \WC_Coupon( $coupon_id );
			if ( $coupon->get_id() ) {
				$data['qr_url'] = ( new \SaeedGholami\WCSmartCashback\Coupon\Guest_Coupon_Link() )->signed_url( $coupon );
			}
		}
		$template = WCSCW_PATH . 'templates/admin/print-card.php';
		$body_template = WCSCW_PATH . 'templates/admin/print-card-body.php';
		foreach ( array( $template, $body_template ) as $required_template ) {
			if ( ! is_readable( $required_template ) && file_exists( $required_template ) ) {
				@chmod( $required_template, 0644 );
				clearstatcache( true, $required_template );
			}
			if ( ! is_readable( $required_template ) ) {
				wp_die( 'فایل قالب چاپ روی سرور قابل خواندن نیست. افزونه را با بسته رسمی دوباره نصب کنید یا مجوز فایل‌های پوشه templates/admin را روی 0644 قرار دهید.', 'خطای دسترسی قالب چاپ', array( 'response' => 500 ) );
			}
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		}
		include $template;
		exit;
	}
}
