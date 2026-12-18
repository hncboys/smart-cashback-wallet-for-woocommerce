<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

use InvalidArgumentException;

final class Message_Registry {
	public const OPTION = 'wcscw_messages';
	public const SCHEMA_VERSION = 1;

	public static function definitions(): array {
		static $cached = null;
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$definitions = array(
			'product_available' => self::item( 'product', 'با خرید این محصول {cashback_amount} اعتبار هدیه دریافت می‌کنید.', array( 'cashback_amount', 'cashback_percent', 'product_name', 'wallet_expiry' ) ),
			'product_pending' => self::item( 'product', 'با خرید این محصول {cashback_amount} اعتبار هدیه دریافت می‌کنید؛ این اعتبار پس از {required_order_status} قابل استفاده خواهد بود.', array( 'cashback_amount', 'product_name', 'required_order_status' ) ),
			'product_estimate' => self::item( 'product', 'با خرید این محصول امکان دریافت اعتبار هدیه وجود دارد. مبلغ نهایی در سبد خرید محاسبه می‌شود.', array( 'product_name' ) ),
			'order_member_pending' => self::item( 'thankyou', 'از این خرید {cashback_amount} کش‌بک به شما تعلق گرفته است که پس از تکمیل سفارش، در سفارش بعدی قابل استفاده خواهد بود و در پنل کاربری شما در دسترس است.', array( 'cashback_amount', 'required_order_status', 'order_number' ) ),
			'order_guest_pending' => self::item( 'thankyou', 'از این خرید {cashback_amount} کش‌بک به شما تعلق گرفته است که پس از تکمیل سفارش، در سفارش بعدی می‌توانید از آن استفاده کنید. کد تخفیف پس از تأیید سفارش در همین بخش نمایش داده می‌شود؛ کد تخفیف خود را ذخیره کنید.', array( 'cashback_amount', 'required_order_status', 'order_number' ) ),
			'order_credited' => self::item( 'thankyou', 'از این خرید {cashback_amount} کش‌بک به شما تعلق گرفته است که در سفارش بعدی قابل استفاده است و در پنل کاربری شما در دسترس است. موجودی فعلی کیف پول: {wallet_balance}', array( 'cashback_amount', 'wallet_balance', 'order_number' ) ),
			'order_coupon_created' => self::item( 'thankyou', 'از این خرید {cashback_amount} کش‌بک به شما تعلق گرفته است که در سفارش بعدی می‌توانید از آن استفاده کنید. کد تخفیف خود را ذخیره کنید: {coupon_code}', array( 'coupon_code', 'cashback_amount', 'coupon_expiry' ) ),
			'order_member_awarded' => self::item( 'thankyou', 'از این خرید {cashback_amount} کش‌بک به شما تعلق گرفته است که پس از رسیدن سفارش به وضعیت «{required_order_status}» قابل استفاده خواهد بود و در پنل کاربری شما در دسترس است.', array( 'cashback_amount', 'required_order_status', 'order_number', 'wallet_balance' ) ),
			'order_guest_awarded_pending' => self::item( 'thankyou', 'از این خرید {cashback_amount} کش‌بک به شما تعلق گرفته است که پس از رسیدن سفارش به وضعیت «{required_order_status}» قابل استفاده خواهد بود. کد تخفیف خود را ذخیره کنید.', array( 'cashback_amount', 'required_order_status', 'order_number' ) ),
			'order_guest_awarded_coupon' => self::item( 'thankyou', 'از این خرید {cashback_amount} کش‌بک به شما تعلق گرفته است که در سفارش بعدی می‌توانید از آن استفاده کنید. کد تخفیف خود را ذخیره کنید: {coupon_code}', array( 'coupon_code', 'cashback_amount', 'coupon_expiry', 'order_number' ) ),
			'wallet_remove_credit_label' => self::item( 'wallet', '× حذف اعتبار اعمال‌شده', array(), false, false ),
			'wallet_applied' => self::item( 'wallet', 'مبلغ {wallet_used} از اعتبار کیف پول اعمال شد.', array( 'wallet_used', 'remaining_total' ) ),
			'wallet_removed' => self::item( 'wallet', 'اعتبار کیف پول از سفارش حذف شد.', array() ),
			'wallet_expiring' => self::item( 'wallet', 'مبلغ {cashback_amount} از اعتبار کیف پول شما در تاریخ {wallet_expiry} منقضی می‌شود.', array( 'cashback_amount', 'wallet_expiry' ) ),
			'wallet_expired' => self::item( 'wallet', 'مبلغ {cashback_amount} از اعتبار کیف پول شما منقضی شد.', array( 'cashback_amount', 'wallet_expiry' ) ),
			'print_title' => self::item( 'print', 'اعتبار هدیه شما', array( 'site_name' ) ),
			'print_subtitle' => self::item( 'print', 'هدیه برای خرید بعدی شما', array() ),
			'print_amount_title' => self::item( 'print', 'اعتبار کیف پول شما در {site_name}:', array( 'site_name' ) ),
			'print_coupon_title' => self::item( 'print', 'کد تخفیف خرید بعدی', array() ),
			'print_expiry_title' => self::item( 'print', 'اعتبار تا:', array() ),
			'print_order_title' => self::item( 'print', 'شماره سفارش', array() ),
			'print_customer_title' => self::item( 'print', 'نام مشتری', array() ),
			'print_phone_title' => self::item( 'print', 'موبایل', array() ),
			'print_date_title' => self::item( 'print', 'تاریخ سفارش', array() ),
			'print_order_total_title' => self::item( 'print', 'مبلغ سفارش', array() ),
			'print_qr_text' => self::item( 'print', 'اسکن و اعمال امن کوپن', array() ),
			'print_thanks' => self::item( 'print', '{customer_name}، از خرید شما سپاسگزاریم.', array( 'customer_name', 'order_number' ) ),
			'print_guide' => self::item( 'print', 'برای استفاده از این اعتبار، کد را در سبد خرید وارد کنید.', array( 'coupon_code', 'coupon_expiry' ) ),
			'print_terms' => self::item( 'print', 'این اعتبار قابل تبدیل به وجه نقد نیست و مطابق شرایط فروشگاه مصرف می‌شود.', array( 'site_name', 'site_url' ) ),
			'print_no_expiry' => self::item( 'print', 'بدون تاریخ انقضا', array() ),
			'print_button' => self::item( 'print', 'چاپ کارت', array(), false, false ),
			'print_type_guest' => self::item( 'print', 'کوپن کش‌بک مهمان', array() ),
			'print_type_member' => self::item( 'print', 'اعتبار کیف پول', array() ),
			'sms_accepted' => self::item( 'sms', 'درخواست پیامک توسط سرویس‌دهنده پذیرفته شد؛ تحویل به گوشی هنوز تأیید نشده است.', array() ),
			'sms_delivered' => self::item( 'sms', 'تحویل پیامک به گوشی تأیید شد.', array() ),
			'sms_undelivered' => self::item( 'sms', 'سرویس‌دهنده عدم تحویل پیامک را گزارش کرد.', array() ),
			'coupon_invalid_phone' => self::item( 'coupon', 'این کد فقط برای شماره موبایل خرید اولیه قابل استفاده است.', array() ),
			'generic_error' => self::item( 'errors', 'عملیات انجام نشد. لطفاً دوباره تلاش کنید.', array() ),
		);

		$definitions['wallet_missed_credit'] = self::item( 'wallet', 'متأسفانه فرصت استفاده از {cashback_amount} اعتبار کیف پولتان را از دست دادید. این مبلغ منقضی شده و از موجودی شما کم شده است. اعتبار بعدی را پیش از انقضا خرج کنید.', array( 'cashback_amount' ) );
		$definitions['wallet_missed_credit']['label'] = 'یادآوری یک‌باره اعتبار منقضی‌شده در سبد خرید';
		$definitions['coupon_missed_credit'] = self::item( 'coupon', 'متأسفانه فرصت استفاده از {cashback_amount} تخفیف را از دست دادید. این کد منقضی شده و روی سبد خرید اعمال نشد. کد بعدی را پیش از انقضا استفاده کنید.', array( 'cashback_amount' ), false, false );
		$definitions['coupon_missed_credit']['label'] = 'ورود کد کش‌بک منقضی‌شده';
		$definitions = $definitions + self::customer_interface_definitions();
		foreach ( $definitions as $key => &$definition ) {
			$definition['label'] = (string) ( $definition['label'] ?? $key );
			$definition['admin_visible'] = true;
		}
		unset( $definition );
		foreach ( array( 'print_title', 'print_thanks', 'print_guide', 'print_terms' ) as $settings_owned_key ) {
			$definitions[ $settings_owned_key ]['admin_visible'] = false;
		}
		$definitions['print_type_guest']['label'] = 'کوپن کش‌بک مهمان';
		$definitions['print_type_member']['label'] = 'اعتبار کیف پول مشتری عضو';
		foreach ( array( 'product_available', 'product_pending', 'product_estimate', 'order_member_pending', 'order_guest_pending', 'order_credited', 'order_coupon_created', 'order_member_awarded', 'order_guest_awarded_pending', 'order_guest_awarded_coupon' ) as $rich_text_key ) {
			$definitions[ $rich_text_key ]['allowed_html'] = true;
		}
		$cached = $definitions;
		return $cached;
	}

	/**
	 * Definitions that belong on the merchant-facing message editor.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function admin_definitions(): array {
		return array_filter(
			self::definitions(),
			static fn( array $definition ): bool => ! empty( $definition['admin_visible'] )
		);
	}

	public static function get( string $key ): string {
		$definitions = self::definitions();
		if ( ! isset( $definitions[ $key ] ) ) {
			throw new InvalidArgumentException( 'Unknown message key.' );
		}
		$saved = get_option( self::OPTION, array() );
		if ( $definitions[ $key ]['can_disable'] && isset( $saved[ $key ] ) && array_key_exists( 'enabled', $saved[ $key ] ) && empty( $saved[ $key ]['enabled'] ) ) {
			return '';
		}
		return isset( $saved[ $key ]['value'] ) && '' !== $saved[ $key ]['value']
			? (string) $saved[ $key ]['value']
			: (string) $definitions[ $key ]['default'];
	}

	public static function render( string $key, array $values = array(), bool $allow_html = false ): string {
		$definition = self::definitions()[ $key ] ?? null;
		if ( ! $definition ) {
			throw new InvalidArgumentException( 'Unknown message key.' );
		}
		$message = self::get( $key );
		preg_match_all( '/\{([a-z_]+)\}/', $message, $matches );
		$unknown = array_diff( $matches[1] ?? array(), $definition['placeholders'] );
		if ( $unknown ) {
			$message = (string) $definition['default'];
		}
		$replace = array();
		foreach ( $definition['placeholders'] as $placeholder ) {
			$value = (string) ( $values[ $placeholder ] ?? '' );
			$replace[ '{' . $placeholder . '}' ] = esc_html( $value );
		}
		$output = strtr( $message, $replace );
		return $allow_html && $definition['allowed_html'] ? Safe_Message_Html::sanitize( $output ) : sanitize_textarea_field( wp_strip_all_tags( $output ) );
	}

	public static function export(): string {
		return (string) wp_json_encode(
			array( 'schema_version' => self::SCHEMA_VERSION, 'messages' => get_option( self::OPTION, array() ) ),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
		);
	}

	public static function import( string $json ): array {
		$data = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		if ( self::SCHEMA_VERSION !== (int) ( $data['schema_version'] ?? 0 ) || ! is_array( $data['messages'] ?? null ) ) {
			throw new InvalidArgumentException( 'Invalid message registry schema.' );
		}
		$definitions = self::definitions();
		$clean = array();
		foreach ( $data['messages'] as $key => $entry ) {
			if ( ! isset( $definitions[ $key ] ) || ! is_array( $entry ) ) {
				continue;
			}
			$value = $definitions[ $key ]['allowed_html']
				? Safe_Message_Html::sanitize( (string) ( $entry['value'] ?? '' ) )
				: sanitize_textarea_field( (string) ( $entry['value'] ?? '' ) );
			preg_match_all( '/\{([a-z_]+)\}/', $value, $matches );
			$unknown = array_diff( $matches[1] ?? array(), $definitions[ $key ]['placeholders'] );
			if ( $unknown ) {
				throw new InvalidArgumentException( 'Unknown placeholder in message ' . $key . ': ' . implode( ', ', $unknown ) );
			}
			$clean[ $key ] = array( 'enabled' => $definitions[ $key ]['can_disable'] ? ! empty( $entry['enabled'] ) : true, 'value' => $value );
		}
		update_option( self::OPTION, $clean, false );
		return $clean;
	}

	private static function item( string $section, string $default, array $placeholders, bool $allowed_html = false, bool $can_disable = true ): array {
		return compact( 'section', 'default', 'placeholders', 'allowed_html', 'can_disable' );
	}

	private static function customer_interface_definitions(): array {
		$groups = array(
			'cart' => array(
				'cart_estimate_title' => 'کش‌بک تقریبی',
				'cart_estimate_note' => 'مبلغ نهایی پس از تکمیل سفارش ثبت می‌شود.',
				'guest_coupon_email_label' => 'کد تخفیف کش‌بک مهمان:',
				'guest_coupon_card_title' => 'کد تخفیف اختصاصی خرید بعدی',
				'guest_coupon_card_note' => 'این کد یک‌بار مصرف و فقط برای شماره موبایل همین سفارش است.',
				'interface_copy_success' => 'کپی شد',
			),
			'checkout' => array(
				'wallet_checkout_title' => 'اعتبار کیف پول',
				'wallet_checkout_block_title' => 'استفاده از اعتبار کیف پول',
				'wallet_checkout_block_note' => 'بخشی از مبلغ سفارش را با اعتبار خود پرداخت کنید.',
				'wallet_checkout_available' => 'موجودی قابل استفاده:',
				'wallet_checkout_toggle' => 'استفاده از اعتبار',
				'wallet_checkout_activate' => 'فعال‌سازی',
				'wallet_checkout_order_total' => 'مبلغ سفارش',
				'wallet_checkout_maximum' => 'حداکثر قابل استفاده',
				'wallet_checkout_selected' => 'اعتبار انتخاب‌شده',
				'wallet_checkout_remaining' => 'مانده پرداخت',
				'wallet_checkout_payable' => 'مبلغ قابل پرداخت',
				'wallet_checkout_amount' => 'مبلغ اعتبار مورد استفاده',
				'wallet_checkout_decrease' => 'کاهش مبلغ',
				'wallet_checkout_increase' => 'افزایش مبلغ',
				'wallet_checkout_use_all' => 'استفاده از کل اعتبار',
				'wallet_checkout_apply' => 'اعمال مبلغ',
				'wallet_checkout_helper_full' => 'طبق تنظیمات فروشگاه، کیف پول فقط برای پرداخت کامل سفارش قابل استفاده است.',
				'wallet_checkout_helper_custom' => 'مبلغ دلخواه را با دکمه‌های افزایش و کاهش تنظیم و سپس اعمال کنید.',
				'wallet_checkout_helper_automatic' => 'حداکثر اعتبار به‌صورت پیش‌فرض انتخاب شده است؛ در صورت نیاز می‌توانید مبلغ را تغییر دهید.',
				'wallet_checkout_applied' => 'اعتبار کیف پول اعمال شد.',
				'wallet_checkout_removed' => 'اعتبار کیف پول حذف شد.',
				'wallet_checkout_error' => 'اعمال اعتبار کیف پول انجام نشد.',
				'wallet_checkout_session_invalid' => 'نشست خرید معتبر نیست.',
				'wallet_checkout_paid_label' => 'مبلغ پرداخت‌شده از کیف پول:',
				'wallet_checkout_wallet_session_invalid' => 'نشست کیف پول معتبر نیست.',
				'wallet_checkout_reservation_failed' => 'رزرو اعتبار کیف پول انجام نشد؛ موجودی را بررسی و دوباره تلاش کنید.',
				'wallet_checkout_invalid_amount' => 'مبلغ واردشده معتبر نیست.',
				'wallet_checkout_exceeds_balance' => 'مبلغ انتخاب‌شده بیشتر از اعتبار قابل استفاده است.',
				'wallet_checkout_below_minimum' => 'مبلغ انتخاب‌شده از حداقل مصرف کیف پول کمتر است.',
				'wallet_gateway_balance_label' => 'موجودی قابل استفاده:',
				'wallet_gateway_invalid_request' => 'درخواست پرداخت کیف پول معتبر نیست.',
				'wallet_gateway_failed' => 'پرداخت با کیف پول انجام نشد؛ دوباره تلاش کنید یا روش دیگری را انتخاب کنید.',
				'wallet_gateway_refund_invalid' => 'درخواست بازگشت وجه کیف پول معتبر نیست.',
				'guest_card_phone_prompt' => 'برای استفاده از کد کارت، شماره موبایل خرید اولیه را وارد کنید.',
				'guest_card_activation_title' => 'فعال‌سازی کد کارت کش‌بک',
				'guest_card_activation_note' => 'برای تطبیق امن کارت، شماره موبایل خرید اولیه را وارد کنید.',
				'guest_card_apply' => 'اعمال کد کارت',
			),
			'thankyou' => array(
				'order_not_found' => 'سفارش موردنظر پیدا نشد.',
				'order_access_denied' => 'دسترسی به نتیجه کش‌بک این سفارش مجاز نیست.',
				'order_status_credited' => 'اعتبار به کیف پول شما اضافه شد.',
				'order_status_coupon_created' => 'هدیه خرید شما آماده است.',
				'order_status_used' => 'کد کش‌بک این سفارش استفاده شده است.',
				'order_status_expired' => 'اعتبار این سفارش منقضی شده است.',
				'order_status_reversed' => 'کش‌بک این سفارش برگشت داده شده است.',
				'order_status_failed' => 'پردازش کش‌بک کامل نشد؛ لطفاً با پشتیبانی تماس بگیرید.',
				'order_status_no_cashback' => 'برای این سفارش کش‌بکی ثبت نشده است.',
				'order_status_pending' => 'کش‌بک سفارش شما در حال پردازش است.',
				'order_status_waiting' => 'اعتبار این سفارش محاسبه شد و در انتظار تأیید سفارش است.',
				'order_status_finalizing' => 'سفارش تأیید شده و اعتبار در حال ثبت نهایی است.',
				'order_status_holding' => 'کش‌بک تأیید شده و در دوره انتظار قرار دارد.',
				'order_status_default' => 'وضعیت کش‌بک سفارش',
				'order_number_label' => 'سفارش',
				'order_amount_label' => 'مبلغ اعتبار',
				'order_wallet_balance_label' => 'موجودی فعلی کیف پول:',
				'order_wallet_link' => 'مشاهده کیف پول',
				'order_transactions_link' => 'تراکنش‌ها',
				'order_coupon_title' => 'کد تخفیف خرید بعدی',
				'order_coupon_copy' => 'کپی کد',
				'order_coupon_save' => 'کد تخفیف خود را ذخیره کنید تا در سفارش بعدی از آن استفاده کنید.',
				'order_coupon_qr_label' => 'QR امن اعمال کوپن',
				'order_coupon_qr_note' => 'برای اعمال امن کوپن اسکن کنید.',
				'order_coupon_expiry_label' => 'اعتبار تا:',
				'order_coupon_minimum_label' => 'حداقل خرید:',
				'order_coupon_privacy' => 'این کد فقط با شماره موبایل ثبت‌شده در خرید اولیه قابل استفاده است.',
				'order_polling' => 'در حال بررسی نتیجه…',
			),
			'account' => array(
				'account_wallet_menu' => 'کیف پول و کش‌بک',
				'account_transactions_menu' => 'تراکنش‌های کیف پول',
				'account_wallet_eyebrow' => 'اعتبار وفاداری شما',
				'account_wallet_title' => 'کیف پول و کش‌بک',
				'account_wallet_status' => 'فعال',
				'account_available_label' => 'موجودی قابل استفاده',
				'account_available_note' => 'قابل استفاده در سفارش بعدی',
				'account_pending_label' => 'موجودی در انتظار',
				'account_pending_note' => 'پس از تأیید سفارش قابل استفاده می‌شود',
				'account_reserved_label' => 'موجودی رزرو‌شده',
				'account_reserved_note' => 'برای سفارش در حال پرداخت کنار گذاشته شده است',
				'account_expiring_label' => 'در آستانه انقضا',
				'account_no_expiring' => 'اعتباری در آستانه انقضا نیست',
				'account_expired_label' => 'اعتبار منقضی‌شده',
				'account_expired_note' => 'در موجودی قابل استفاده محاسبه نمی‌شود',
				'account_total_earned_label' => 'مجموع اعتبار دریافتی',
				'account_total_earned_note' => 'تمام واریزهای ثبت‌شده',
				'account_total_spent_label' => 'مجموع اعتبار مصرف‌شده',
				'account_total_spent_note' => 'تمام برداشت‌های ثبت‌شده',
				'account_view_transactions' => 'مشاهده همه تراکنش‌ها',
				'account_guest_history_title' => 'سوابق خرید مهمان متصل‌شده',
				'account_guest_history_note' => 'خریدهایی که پیش از عضویت با موبایل یا ایمیل شما انجام شده‌اند.',
				'account_transactions_title' => 'تراکنش‌های کیف پول',
				'account_transactions_note' => 'تاریخچه واریز، برداشت و انقضای اعتبار شما',
				'account_transactions_empty' => 'هنوز تراکنشی ثبت نشده است.',
				'account_transactions_empty_note' => 'پس از دریافت یا مصرف اعتبار، جزئیات آن اینجا دیده می‌شود.',
				'account_no_expiry' => 'بدون انقضا',
				'account_column_order' => 'سفارش',
				'account_column_cashback' => 'کش‌بک',
				'account_column_coupon' => 'کد کوپن',
				'account_column_status' => 'وضعیت',
				'account_column_date' => 'تاریخ',
				'account_column_description' => 'شرح تراکنش',
				'account_column_initial_amount' => 'مبلغ اولیه',
				'account_column_remaining_amount' => 'مبلغ باقی‌مانده',
				'account_column_expiry' => 'تاریخ انقضا',
				'account_guest_active' => 'قابل استفاده',
				'account_guest_transferred' => 'منتقل‌شده به کیف پول',
				'account_guest_used' => 'مصرف‌شده',
				'account_guest_expired' => 'منقضی‌شده',
				'account_transaction_cashback_credit' => 'واریز کش‌بک',
				'account_transaction_wallet_debit' => 'برداشت از کیف پول',
				'account_transaction_refund_reversal' => 'برگشت کش‌بک',
				'account_transaction_order_payment' => 'پرداخت سفارش',
				'account_transaction_refund_credit' => 'بازگشت وجه',
				'account_transaction_expiration' => 'انقضای اعتبار',
				'account_transaction_adjustment' => 'اصلاح موجودی',
				'account_status_completed' => 'تکمیل‌شده',
				'account_status_pending' => 'در انتظار',
				'account_status_failed' => 'ناموفق',
				'account_status_expired' => 'منقضی‌شده',
				'account_status_reversed' => 'برگشت‌خورده',
				'account_status_cancelled' => 'لغوشده',
				'account_status_unknown' => 'نامشخص',
				'elementor_checkout_only_note' => 'اعمال مالی اعتبار فقط در تسویه‌حساب رسمی انجام می‌شود.',
				'elementor_checkout_link' => 'رفتن به تسویه‌حساب',
				'elementor_transaction_count' => 'تراکنش',
			),
			'coupon' => array(
				'coupon_link_invalid' => 'لینک کارت کش‌بک معتبر نیست یا منقضی شده است.',
				'coupon_session_invalid' => 'نشست کوپن کش‌بک معتبر نیست.',
				'coupon_phone_required' => 'شماره موبایل معتبر کارت را وارد کنید.',
				'coupon_phone_mismatch' => 'شماره موبایل با خرید اولیه این کارت مطابقت ندارد.',
				'coupon_checkout_phone_required' => 'برای فعال‌شدن کد کارت، شماره موبایل خرید اولیه را در تسویه‌حساب وارد کنید.',
				'coupon_applied' => 'کد کش‌بک کارت با موفقیت اعمال شد.',
				'coupon_validation_required' => 'برای استفاده از این اعتبار، شماره موبایل خرید اولیه را در بخش اطلاعات صورتحساب وارد کنید.',
				'coupon_validation_mismatch' => 'این کد تخفیف فقط برای شماره موبایلی که خرید اولیه با آن انجام شده قابل استفاده است.',
				'coupon_validation_deferred' => 'اعتبار این کد در صفحه پرداخت و پس از ورود شماره موبایل بررسی می‌شود.',
			),
		);

		$optional = array(
			'cart_estimate_note', 'guest_coupon_card_note', 'wallet_checkout_block_note',
			'wallet_checkout_helper_full', 'wallet_checkout_helper_custom', 'wallet_checkout_helper_automatic',
			'order_coupon_save', 'order_coupon_qr_note', 'order_coupon_privacy', 'order_polling',
			'account_available_note', 'account_pending_note', 'account_reserved_note', 'account_expired_note',
			'account_total_earned_note', 'account_total_spent_note', 'account_guest_history_note',
			'account_transactions_note', 'account_transactions_empty_note', 'elementor_checkout_only_note',
		);
		$definitions = array();
		foreach ( $groups as $section => $messages ) {
			foreach ( $messages as $key => $default ) {
				$definitions[ $key ] = self::item( $section, $default, array(), false, in_array( $key, $optional, true ) );
			}
		}

		$definitions['order_pending_status_hint'] = self::item( 'thankyou', 'اعتبار پس از رسیدن سفارش به وضعیت «{required_order_status}» قابل استفاده می‌شود.', array( 'required_order_status' ) );
		$definitions['order_holding_hint'] = self::item( 'thankyou', 'زمان تقریبی فعال‌شدن: {available_at}', array( 'available_at' ) );
		$definitions['account_nearest_expiry'] = self::item( 'account', 'نزدیک‌ترین انقضا: {expiry_date}', array( 'expiry_date' ) );

		return $definitions;
	}
}
