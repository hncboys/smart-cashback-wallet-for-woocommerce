<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Admin;

use SaeedGholami\WCSmartCashback\Message_Registry;

final class Message_Admin {
	private const PAGE = 'wcscw-messages';

	public function register(): void {
		add_action( 'admin_post_wcscw_save_messages', array( $this, 'save' ) );
		add_action( 'admin_post_wcscw_export_messages', array( $this, 'export' ) );
		add_action( 'admin_post_wcscw_import_messages', array( $this, 'import' ) );
		add_action( 'admin_post_wcscw_reset_messages', array( $this, 'reset' ) );
	}

	public function page(): void {
		$this->authorize();
		$definitions = Message_Registry::admin_definitions();
		$saved = get_option( Message_Registry::OPTION, array() );
		$sections = array(
			'product' => 'صفحه محصول',
			'cart' => 'سبد خرید',
			'checkout' => 'تسویه‌حساب',
			'thankyou' => 'نتیجه سفارش',
			'account' => 'حساب کاربری',
			'wallet' => 'کیف پول',
			'print' => 'کارت چاپی',
			'sms' => 'پیامک',
			'coupon' => 'کوپن',
			'errors' => 'خطاهای عمومی',
		);
		?>
		<div class="wrap wcscw-admin" dir="rtl">
			<header class="wcscw-admin__header">
				<div class="wcscw-admin__header-main">
					<span class="wcscw-admin__header-icon dashicons dashicons-editor-quote" aria-hidden="true"></span>
					<div>
						<span class="wcscw-admin__eyebrow">مرکز محتوای افزونه</span>
						<h1>پیام‌ها و متن‌ها</h1>
						<p>متن‌های کاربرپسند را بدون ویرایش کد تغییر دهید و متغیرهای هر پیام را همان‌جا ببینید.</p>
					</div>
				</div>
				<span class="wcscw-admin__version"><?php echo esc_html( number_format_i18n( count( $definitions ) ) ); ?> پیام</span>
			</header>
			<?php if ( isset( $_GET['updated'] ) ) : ?><div class="wcscw-toast wcscw-toast--success" role="status">پیام‌ها با موفقیت ذخیره شدند.</div><?php endif; ?>
			<div class="wcscw-message-layout">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wcscw-message-editor">
				<input type="hidden" name="action" value="wcscw_save_messages">
				<?php wp_nonce_field( 'wcscw_save_messages' ); ?>
				<div class="wcscw-message-search"><label for="wcscw-message-search"><span>جست‌وجوی پیام‌ها</span><input id="wcscw-message-search" type="search" data-wcscw-message-search placeholder="بخشی از متن یا کلید پیام را بنویسید…" autocomplete="off"></label><small data-wcscw-message-search-result>همه متن‌های قابل‌نمایش فهرست شده‌اند.</small></div>
				<?php foreach ( $sections as $section => $title ) : ?>
					<section class="wcscw-panel wcscw-message-section">
						<div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">گروه پیام</span><h2><?php echo esc_html( $title ); ?></h2><p>فعال‌سازی و متن هر پیام را به‌صورت مستقل مدیریت کنید.</p></div></div>
						<?php foreach ( $definitions as $key => $definition ) :
							if ( $definition['section'] !== $section ) {
								continue;
							}
							$value = isset( $saved[ $key ]['value'] ) ? (string) $saved[ $key ]['value'] : (string) $definition['default'];
							$enabled = ! $definition['can_disable'] || ! isset( $saved[ $key ] ) || ! array_key_exists( 'enabled', $saved[ $key ] ) || ! empty( $saved[ $key ]['enabled'] );
							?>
							<div class="wcscw-message-field">
								<div class="wcscw-message-field__head"><div><strong><?php echo esc_html( $definition['label'] ); ?></strong><code><?php echo esc_html( $key ); ?></code></div><label class="wcscw-switch"><?php if ( ! $definition['can_disable'] ) : ?><input type="hidden" name="messages[<?php echo esc_attr( $key ); ?>][enabled]" value="1"><?php endif; ?><input type="checkbox" name="messages[<?php echo esc_attr( $key ); ?>][enabled]" value="1" <?php checked( $enabled ); ?> <?php disabled( ! $definition['can_disable'] ); ?>><span aria-hidden="true"></span><b><?php echo esc_html( $definition['can_disable'] ? 'فعال' : 'متن ضروری' ); ?></b></label></div>
								<textarea name="messages[<?php echo esc_attr( $key ); ?>][value]" rows="3"><?php echo esc_textarea( $value ); ?></textarea>
								<small>متغیرهای مجاز: <?php echo esc_html( $definition['placeholders'] ? implode( '، ', array_map( static fn( string $item ): string => '{' . $item . '}', $definition['placeholders'] ) ) : 'ندارد' ); ?></small>
								<?php if ( $definition['allowed_html'] ) : ?><small>قالب‌بندی امن: &lt;p&gt;، &lt;br&gt;، &lt;bold&gt;، &lt;italic&gt; و &lt;color value=&quot;#RRGGBB&quot;&gt;</small><?php endif; ?>
								<details><summary>پیش‌نمایش متن</summary><div><?php echo $definition['allowed_html'] ? \SaeedGholami\WCSmartCashback\Safe_Message_Html::sanitize( $value ) : esc_html( $value ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe formatter or escaped plain text. ?></div></details>
							</div>
						<?php endforeach; ?>
					</section>
				<?php endforeach; ?>
				<div class="wcscw-form-actions wcscw-sticky-actions"><button class="button button-primary button-hero">ذخیره همه پیام‌ها</button><span>متن‌های غیرفعال در سایت و پیامک نمایش داده نمی‌شوند.</span></div>
			</form>
			<aside class="wcscw-panel wcscw-message-tools">
				<div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">پشتیبان‌گیری و انتقال</span><h2>ابزارهای پیام</h2><p>متن‌ها را میان سایت‌ها جابه‌جا یا به حالت اولیه بازگردانید.</p></div></div>
				<div class="wcscw-message-tool"><b>خروجی تنظیمات</b><p>یک فایل JSON از تمام پیام‌های فعلی دریافت کنید.</p><a class="button wcscw-secondary-button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wcscw_export_messages' ), 'wcscw_export_messages' ) ); ?>">دریافت فایل JSON</a></div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wcscw_import_messages"><?php wp_nonce_field( 'wcscw_import_messages' ); ?>
					<label class="wcscw-filter-field"><span>درون‌ریزی JSON</span><textarea name="json" rows="7" required placeholder="محتوای فایل JSON را اینجا وارد کنید"></textarea><small>ساختار فایل پیش از ذخیره اعتبارسنجی می‌شود.</small></label>
					<p><button class="button">اعتبارسنجی و درون‌ریزی</button></p>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('همه پیام‌ها به متن پیش‌فرض برگردند؟')">
					<input type="hidden" name="action" value="wcscw_reset_messages"><?php wp_nonce_field( 'wcscw_reset_messages' ); ?>
					<button class="button button-link-delete">بازنشانی همه پیام‌ها</button>
				</form>
			</aside>
			</div>
		</div>
		<?php
	}

	public function save(): void {
		$this->authorize();
		check_admin_referer( 'wcscw_save_messages' );
		$input = is_array( $_POST['messages'] ?? null ) ? wp_unslash( $_POST['messages'] ) : array();
		$stored = get_option( Message_Registry::OPTION, array() );
		$messages = is_array( $stored ) ? $stored : array();
		foreach ( Message_Registry::admin_definitions() as $key => $definition ) {
			$entry = is_array( $input[ $key ] ?? null ) ? $input[ $key ] : array();
			$messages[ $key ] = array(
				'enabled' => $definition['can_disable'] ? ! empty( $entry['enabled'] ) : true,
				'value' => $definition['allowed_html']
					? \SaeedGholami\WCSmartCashback\Safe_Message_Html::sanitize( (string) ( $entry['value'] ?? '' ) )
					: sanitize_textarea_field( (string) ( $entry['value'] ?? '' ) ),
			);
		}
		Message_Registry::import( (string) wp_json_encode( array( 'schema_version' => Message_Registry::SCHEMA_VERSION, 'messages' => $messages ) ) );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&updated=1' ) );
		exit;
	}

	public function export(): void {
		$this->authorize();
		check_admin_referer( 'wcscw_export_messages' );
		nocache_headers();
		header( 'Content-Type: application/json; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="wcscw-messages-' . gmdate( 'Y-m-d' ) . '.json"' );
		echo Message_Registry::export(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
		exit;
	}

	public function import(): void {
		$this->authorize();
		check_admin_referer( 'wcscw_import_messages' );
		$json = (string) wp_unslash( $_POST['json'] ?? '' );
		if ( strlen( $json ) > 1048576 ) {
			wp_die( 'فایل پیام بزرگ‌تر از حد مجاز است.', 400 );
		}
		try {
			Message_Registry::import( $json );
		} catch ( \Throwable $error ) {
			wp_die( 'ساختار JSON پیام‌ها معتبر نیست: ' . esc_html( $error->getMessage() ), 400 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&updated=1' ) );
		exit;
	}

	public function reset(): void {
		$this->authorize();
		check_admin_referer( 'wcscw_reset_messages' );
		delete_option( Message_Registry::OPTION );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&updated=1' ) );
		exit;
	}

	private function authorize(): void {
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی کافی برای مدیریت پیام‌ها ندارید.', 403 );
		}
	}
}
