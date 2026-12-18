<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Admin;

use SaeedGholami\WCSmartCashback\Database;

final class Rules_Admin {
	private array $form_values = array();

	public function register(): void {
		add_action( 'admin_post_wcscw_save_rule', array( $this, 'save' ) );
		add_action( 'admin_post_wcscw_toggle_rule', array( $this, 'toggle' ) );
		add_action( 'admin_post_wcscw_delete_rule', array( $this, 'delete' ) );
	}

	public function page(): void {
		global $wpdb;
		$table     = Database::table( 'rules' );
		$rows      = $wpdb->get_results( "SELECT * FROM $table ORDER BY priority DESC,id DESC" );
		$edit_id   = absint( $_GET['edit_rule'] ?? 0 );
		$editing   = $edit_id > 0 ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $edit_id ) ) : null;
		$is_editing = is_object( $editing );
		$this->form_values = $this->rule_form_values( $editing );
		echo '<div class="wrap wcscw-admin" dir="rtl"><header class="wcscw-admin__header"><div class="wcscw-admin__header-main"><span class="wcscw-admin__header-icon dashicons dashicons-filter" aria-hidden="true"></span><div><span class="wcscw-admin__eyebrow">موتور قوانین</span><h1>قوانین کش‌بک</h1><p>قوانین دسته و سبد روی اطلاعات نهایی سفارش و درگاه انتخاب‌شده ارزیابی می‌شوند.</p></div></div><span class="wcscw-admin__version">' . esc_html( number_format_i18n( count( $rows ) ) ) . ' قانون</span></header>';
		$status_changed = sanitize_key( wp_unslash( $_GET['status_changed'] ?? '' ) );
		if ( in_array( $status_changed, array( 'active', 'inactive' ), true ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( 'active' === $status_changed ? 'قانون با موفقیت فعال شد.' : 'قانون با موفقیت غیرفعال شد.' ) . '</p></div>';
		}
		echo '<div class="wcscw-rule-layout"><section class="wcscw-panel wcscw-action-card"><div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">' . esc_html( $is_editing ? 'ویرایش قانون' : 'ساخت قانون' ) . '</span><h2>' . esc_html( $is_editing ? 'ویرایش «' . (string) $editing->title . '»' : 'قانون جدید' ) . '</h2><p>' . esc_html( $is_editing ? 'مقادیر فعلی قانون بارگذاری شده‌اند؛ پس از بررسی، تغییرات را ذخیره کنید.' : 'تنظیمات پیشرفته در چهار بخش مرتب شده‌اند؛ فقط فیلدهای لازم را تکمیل کنید.' ) . '</p></div><span class="wcscw-status-pill">' . esc_html( $is_editing ? 'در حال ویرایش' : 'قابل ترکیب' ) . '</span></div><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wcscw-rule-form">';
		wp_nonce_field( 'wcscw_save_rule' );
		echo '<input type="hidden" name="action" value="wcscw_save_rule"><input type="hidden" name="rule_id" value="' . esc_attr( (string) $this->form_value( 'rule_id', 0 ) ) . '"><div class="wcscw-rule-sections"><fieldset class="wcscw-form-section"><legend><span>۱</span><b>مبنای قانون</b><small>عنوان، دامنه و روش محاسبه</small></legend><div class="wcscw-fields">';
		$this->input( 'title', 'عنوان قانون', 'text', true );
		$this->select( 'type', 'دامنه قانون', array( 'cart' => 'کل سبد', 'category' => 'دسته‌بندی' ) );
		$this->select( 'relation', 'رابطه شرط‌ها', array( 'and' => 'همه شرط‌ها (AND)', 'or' => 'حداقل یک شرط (OR)' ) );
		$this->select( 'value_type', 'نوع مقدار', array( 'fixed' => 'مبلغ ثابت سفارش', 'cart_percentage' => 'درصد مبلغ واجد شرایط', 'fixed_per_unit' => 'ثابت به‌ازای هر قلم', 'per_quantity' => 'مبلغ به‌ازای هر چند قلم', 'tiered' => 'پلکانی بر اساس مبلغ' ) );
		$this->input( 'amount', 'مقدار', 'number', true );
		$this->input( 'cap', 'سقف خروجی قانون', 'number' );
		$this->input( 'quantity_step', 'گام تعداد', 'number', false, '1', 'مثلاً برای هر ۳ قلم یک‌بار مبلغ اعمال شود.' );
		$this->textarea( 'tiers', 'پله‌های مبلغ', 'برای حالت پلکانی، JSON مانند [{"min":"0","max":"1000000","type":"fixed","value":"50000"}]' );
		$this->input( 'priority', 'اولویت', 'number', true, '10' );
		$this->input( 'starts_at', 'شروع قانون', 'datetime-local' );
		$this->input( 'ends_at', 'پایان قانون', 'datetime-local' );
		echo '</div></fieldset><fieldset class="wcscw-form-section"><legend><span>۲</span><b>شرط‌های سبد و محصول</b><small>مبلغ، تعداد و دامنه کالاها</small></legend><div class="wcscw-fields">';
		$this->input( 'min_total', 'حداقل مبلغ سفارش', 'number' );
		$this->input( 'max_total', 'حداکثر مبلغ سفارش', 'number' );
		$this->input( 'min_items', 'حداقل تعداد اقلام', 'number' );
		$this->input( 'max_items', 'حداکثر تعداد اقلام', 'number' );
		$this->input( 'min_unique_items', 'حداقل محصولات یکتا', 'number' );
		$this->input( 'max_unique_items', 'حداکثر محصولات یکتا', 'number' );
		$this->selector( 'category_ids', 'شناسه دسته‌ها', Entity_Selector::categories( 'category_ids', 'نام دسته را جست‌وجو و اضافه کنید…', true, $this->selected_categories( (array) $this->form_value( 'category_ids', array() ) ) ), 'برای قانون دسته حداقل یک دسته انتخاب کنید.' );
		$this->selector( 'excluded_category_ids', 'دسته‌های ناموجود/ممنوع', Entity_Selector::categories( 'excluded_category_ids', 'دسته ممنوع را جست‌وجو و اضافه کنید…', true, $this->selected_categories( (array) $this->form_value( 'excluded_category_ids', array() ) ) ), 'اگر هرکدام در سفارش باشد قانون رد می‌شود.' );
		$this->selector( 'product_ids', 'شناسه محصولات', Entity_Selector::products( 'product_ids', 'نام یا شناسه محصول را جست‌وجو و اضافه کنید…', true, $this->selected_products( (array) $this->form_value( 'product_ids', array() ) ) ), 'خالی یعنی همه محصولات.' );
		$this->selector( 'excluded_product_ids', 'محصولات ناموجود/ممنوع', Entity_Selector::products( 'excluded_product_ids', 'محصول ممنوع را جست‌وجو و اضافه کنید…', true, $this->selected_products( (array) $this->form_value( 'excluded_product_ids', array() ) ) ), 'اگر هرکدام در سفارش باشد قانون رد می‌شود.' );
		$this->selector( 'min_product_quantity_id', 'شناسه محصول برای شرط تعداد', Entity_Selector::products( 'min_product_quantity_id', 'محصول شرط تعداد را جست‌وجو کنید…', false, $this->selected_products( array_filter( array( $this->form_value( 'min_product_quantity_id', 0 ) ) ) ) ), 'برای این شرط فقط یک محصول انتخاب می‌شود.' );
		$this->input( 'min_product_quantity', 'حداقل تعداد محصول مشخص', 'number' );
		echo '</div></fieldset><fieldset class="wcscw-form-section"><legend><span>۳</span><b>مشتری و روش سفارش</b><small>درگاه، ارسال و ویژگی‌های مشتری</small></legend><div class="wcscw-fields">';
		$this->selector( 'payment_methods', 'شناسه درگاه‌ها', Entity_Selector::choices( 'payment_methods', 'درگاه پرداخت را جست‌وجو و اضافه کنید…', $this->payment_methods(), true, false, (array) $this->form_value( 'payment_methods', array() ) ), 'خالی یعنی همه درگاه‌ها.' );
		$this->selector( 'shipping_methods', 'روش‌های ارسال', Entity_Selector::choices( 'shipping_methods', 'روش ارسال را جست‌وجو و اضافه کنید…', $this->shipping_methods(), true, false, (array) $this->form_value( 'shipping_methods', array() ) ), 'خالی یعنی همه روش‌های ارسال.' );
		$this->selector( 'user_roles', 'نقش‌های کاربری', Entity_Selector::choices( 'user_roles', 'نقش کاربری را جست‌وجو و اضافه کنید…', $this->user_roles(), true, false, (array) $this->form_value( 'user_roles', array() ) ), 'خالی یعنی همه نقش‌ها.' );
		$this->select( 'customer_type', 'نوع مشتری', array( 'any' => 'عضو یا مهمان', 'member' => 'فقط عضو', 'guest' => 'فقط مهمان' ) );
		$this->select( 'first_order', 'اولین سفارش', array( 'any' => 'بدون محدودیت', 'yes' => 'فقط اولین سفارش', 'no' => 'به‌جز اولین سفارش' ) );
		$this->input( 'min_previous_orders', 'حداقل سفارش قبلی', 'number' );
		$this->input( 'max_previous_orders', 'حداکثر سفارش قبلی', 'number' );
		$this->input( 'min_lifetime_spend', 'حداقل مجموع خرید قبلی', 'number' );
		$this->input( 'max_lifetime_spend', 'حداکثر مجموع خرید قبلی', 'number' );
		$this->selector( 'countries', 'کشورها', Entity_Selector::choices( 'countries', 'کشور را جست‌وجو و اضافه کنید…', $this->countries(), true, false, (array) $this->form_value( 'countries', array() ) ), 'خالی یعنی همه کشورها.' );
		$this->selector( 'states', 'استان‌ها', Entity_Selector::states( 'states', 'ابتدا کشور را انتخاب کنید…', Entity_Selector::id( 'countries' ), $this->selected_states( (array) $this->form_value( 'countries', array() ), (array) $this->form_value( 'states', array() ) ) ), 'فقط استان‌های کشورهای انتخاب‌شده نمایش داده می‌شوند.' );
		echo '</div></fieldset><fieldset class="wcscw-form-section"><legend><span>۴</span><b>زمان‌بندی و کنترل اجرا</b><small>بازه زمانی، کوپن و توقف پردازش</small></legend><div class="wcscw-fields">';
		$this->select( 'has_sale_product', 'محصول حراجی', array( 'any' => 'بدون محدودیت', 'yes' => 'حداقل یک حراجی', 'no' => 'بدون محصول حراجی' ) );
		$this->weekdays();
		$this->input( 'hour_from', 'ساعت شروع', 'number' );
		$this->input( 'hour_to', 'ساعت پایان', 'number' );
		$this->input( 'email_domain', 'دامنه ایمیل', 'text', false, '', 'مثلاً example.com؛ اختیاری.' );
		$this->input( 'phone_prefix', 'پیش‌شماره موبایل', 'text', false, '', 'فقط در کمپین‌های ضروری.' );
		$this->select( 'coupon_mode', 'شرط کوپن', array( 'any' => 'بدون محدودیت', 'with' => 'فقط سفارش دارای کوپن', 'without' => 'فقط سفارش بدون کوپن' ) );
		$this->input( 'expiry_days', 'مدت اعتبار کش‌بک (روز)', 'number', false, '0', 'صفر یا خالی یعنی استفاده از تنظیمات عمومی کوپن مهمان یا کیف پول عضو.' );
		echo '<div class="wcscw-rule-toggles"><label><input type="checkbox" name="combinable" value="1" ' . checked( 1, (int) $this->form_value( 'combinable', 1 ), false ) . '><span><b>ترکیب با کش‌بک محصول و دسته</b><small>خروجی این قانون همراه سایر منابع کش‌بک محاسبه شود.</small></span></label><label><input type="checkbox" name="stop_processing" value="1" ' . checked( 1, (int) $this->form_value( 'stop_processing', 0 ), false ) . '><span><b>توقف پس از تطبیق</b><small>اگر این قانون برقرار بود، قوانین بعدی بررسی نشوند.</small></span></label></div></div></fieldset></div><div class="wcscw-form-actions wcscw-sticky-actions"><button class="button button-primary">' . esc_html( $is_editing ? 'ذخیره تغییرات' : 'ذخیره قانون' ) . '</button>' . ( $is_editing ? '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=wcscw-rules' ) ) . '">انصراف از ویرایش</a>' : '' ) . '<span>پس از ذخیره، قانون بلافاصله در محاسبات جدید فعال می‌شود.</span></div></form></section></div>';
		echo '<section class="wcscw-data-section"><div class="wcscw-page-toolbar"><div><span class="wcscw-section-kicker">قوانین فعال</span><h2>فهرست قوانین کش‌بک</h2><p>اولویت بالاتر زودتر ارزیابی می‌شود.</p></div><span class="wcscw-status-pill wcscw-status-pill--ok">' . esc_html( number_format_i18n( count( $rows ) ) ) . ' قانون</span></div><div class="wcscw-table-wrap"><table class="widefat striped wcscw-report-table"><thead><tr><th>عنوان</th><th>دامنه</th><th>مقدار</th><th>اعتبار</th><th>اولویت</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$row_conditions = json_decode( (string) ( $row->conditions ?? '{}' ), true );
			$row_expiry_days = min( 3650, absint( is_array( $row_conditions ) ? ( $row_conditions['expiry_days'] ?? 0 ) : 0 ) );
			$row_expiry_label = $row_expiry_days > 0 ? number_format_i18n( $row_expiry_days ) . ' روز' : 'تنظیمات عمومی';
			$delete_url = wp_nonce_url( admin_url( 'admin-post.php?action=wcscw_delete_rule&id=' . $row->id ), 'wcscw_delete_rule_' . $row->id );
			$edit_url   = add_query_arg( 'edit_rule', (int) $row->id, admin_url( 'admin.php?page=wcscw-rules' ) );
			$is_active    = 'active' === (string) $row->status;
			$status_label = 'inactive' === (string) $row->status ? 'غیرفعال' : 'فعال';
			$toggle_label = $is_active ? 'غیرفعال‌سازی' : 'فعال‌سازی';
			$toggle_nonce = wp_create_nonce( 'wcscw_toggle_rule_' . (int) $row->id );
			echo '<tr><td><b>' . esc_html( $row->title ) . '</b></td><td>' . esc_html( 'category' === $row->type ? 'دسته‌بندی' : 'سبد' ) . '</td><td>' . esc_html( $row->amount ) . '</td><td>' . esc_html( $row_expiry_label ) . '</td><td>' . esc_html( $row->priority ) . '</td><td><span class="wcscw-badge' . ( $is_active ? '' : ' wcscw-badge--inactive' ) . '">' . esc_html( $status_label ) . '</span></td><td><div class="wcscw-row-actions"><a class="button button-primary" href="' . esc_url( $edit_url ) . '">ویرایش</a><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wcscw-rule-status-form"><input type="hidden" name="action" value="wcscw_toggle_rule"><input type="hidden" name="id" value="' . esc_attr( (string) $row->id ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( $toggle_nonce ) . '"><button class="button wcscw-rule-status-toggle' . ( $is_active ? ' is-active' : '' ) . '" aria-label="' . esc_attr( $toggle_label . ' قانون ' . (string) $row->title ) . '">' . esc_html( $toggle_label ) . '</button></form><a class="button" href="' . esc_url( $delete_url ) . '" onclick="return confirm(\'این قانون حذف شود؟\')">حذف</a></div></td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="7"><div class="wcscw-empty"><b>هنوز قانون سبد یا دسته ثبت نشده است.</b></div></td></tr>';
		}
		echo '</tbody></table></div></section></div>';
	}

	public function save(): void {
		check_admin_referer( 'wcscw_save_rule' );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی کافی نیست.' );
		}
		$rule_id = absint( $_POST['rule_id'] ?? 0 );
		$type = in_array( $_POST['type'] ?? '', array( 'cart', 'category' ), true ) ? $_POST['type'] : 'cart';
		$value_type = in_array( $_POST['value_type'] ?? '', array( 'fixed', 'cart_percentage', 'fixed_per_unit', 'per_quantity', 'tiered' ), true ) ? $_POST['value_type'] : 'fixed';
		$tiers = json_decode( wp_unslash( $_POST['tiers'] ?? '[]' ), true );
		$tiers = is_array( $tiers ) ? array_values( array_filter( array_map( array( $this, 'sanitize_tier' ), $tiers ) ) ) : array();
		$countries  = array_map( 'strtoupper', $this->keys( $_POST['countries'] ?? array() ) );
		$states     = array_map( 'strtoupper', $this->keys( $_POST['states'] ?? array() ) );
		$states     = array_values( array_intersect( $states, $this->state_codes( $countries ) ) );
		$conditions = array(
			'value_type' => $value_type,
			'relation' => 'or' === ( $_POST['relation'] ?? '' ) ? 'or' : 'and',
			'cap' => wc_format_decimal( wp_unslash( $_POST['cap'] ?? '' ) ),
			'quantity_step' => max( 1, absint( $_POST['quantity_step'] ?? 1 ) ),
			'tiers' => $tiers,
			'min_total' => wc_format_decimal( wp_unslash( $_POST['min_total'] ?? '' ) ),
			'max_total' => wc_format_decimal( wp_unslash( $_POST['max_total'] ?? '' ) ),
			'min_items' => absint( $_POST['min_items'] ?? 0 ) ?: '',
			'max_items' => absint( $_POST['max_items'] ?? 0 ) ?: '',
			'min_unique_items' => absint( $_POST['min_unique_items'] ?? 0 ) ?: '',
			'max_unique_items' => absint( $_POST['max_unique_items'] ?? 0 ) ?: '',
			'category_ids' => $this->ids( $_POST['category_ids'] ?? '' ),
			'excluded_category_ids' => $this->ids( $_POST['excluded_category_ids'] ?? '' ),
			'product_ids' => $this->ids( $_POST['product_ids'] ?? '' ),
			'excluded_product_ids' => $this->ids( $_POST['excluded_product_ids'] ?? '' ),
			'min_product_quantity_id' => absint( $_POST['min_product_quantity_id'] ?? 0 ),
			'min_product_quantity' => absint( $_POST['min_product_quantity'] ?? 0 ),
			'payment_methods' => $this->keys( $_POST['payment_methods'] ?? array() ),
			'shipping_methods' => $this->keys( $_POST['shipping_methods'] ?? '' ),
			'user_roles' => $this->keys( $_POST['user_roles'] ?? '' ),
			'customer_type' => in_array( $_POST['customer_type'] ?? '', array( 'member', 'guest' ), true ) ? $_POST['customer_type'] : 'any',
			'first_order' => in_array( $_POST['first_order'] ?? '', array( 'yes', 'no' ), true ) ? $_POST['first_order'] : 'any',
			'min_previous_orders' => absint( $_POST['min_previous_orders'] ?? 0 ) ?: '',
			'max_previous_orders' => absint( $_POST['max_previous_orders'] ?? 0 ) ?: '',
			'min_lifetime_spend' => wc_format_decimal( wp_unslash( $_POST['min_lifetime_spend'] ?? '' ) ),
			'max_lifetime_spend' => wc_format_decimal( wp_unslash( $_POST['max_lifetime_spend'] ?? '' ) ),
			'countries' => $countries,
			'states' => $states,
			'has_sale_product' => in_array( $_POST['has_sale_product'] ?? '', array( 'yes', 'no' ), true ) ? $_POST['has_sale_product'] : 'any',
			'weekdays' => array_values( array_intersect( array_keys( $this->weekday_options() ), $this->keys( $_POST['weekdays'] ?? array() ) ) ),
			'hour_from' => '' === ( $_POST['hour_from'] ?? '' ) ? '' : max( 0, min( 23, absint( $_POST['hour_from'] ) ) ),
			'hour_to' => '' === ( $_POST['hour_to'] ?? '' ) ? '' : max( 0, min( 23, absint( $_POST['hour_to'] ) ) ),
			'email_domain' => sanitize_text_field( wp_unslash( $_POST['email_domain'] ?? '' ) ),
			'phone_prefix' => preg_replace( '/\D+/', '', wp_unslash( $_POST['phone_prefix'] ?? '' ) ),
			'coupon_mode' => in_array( $_POST['coupon_mode'] ?? '', array( 'any', 'with', 'without' ), true ) ? $_POST['coupon_mode'] : 'any',
			'expiry_days' => min( 3650, absint( $_POST['expiry_days'] ?? 0 ) ),
		);
		$starts = $this->datetime( $_POST['starts_at'] ?? '' );
		$ends   = $this->datetime( $_POST['ends_at'] ?? '' );
		global $wpdb;
		$table = Database::table( 'rules' );
		$now   = current_time( 'mysql', true );
		$data  = array( 'title' => sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ), 'type' => $type, 'amount' => wc_format_decimal( wp_unslash( $_POST['amount'] ?? '0' ) ), 'priority' => (int) ( $_POST['priority'] ?? 10 ), 'stop_processing' => isset( $_POST['stop_processing'] ) ? 1 : 0, 'combinable' => isset( $_POST['combinable'] ) ? 1 : 0, 'conditions' => wp_json_encode( $conditions, JSON_UNESCAPED_UNICODE ), 'starts_at' => $starts, 'ends_at' => $ends, 'updated_at' => $now );
		$this->persist_rule( $table, $rule_id, $data, $now );
		wp_safe_redirect( admin_url( 'admin.php?page=wcscw-rules&updated=1' ) );
		exit;
	}

	private function persist_rule( string $table, int $rule_id, array $data, string $now ): void {
		global $wpdb;
		if ( $rule_id > 0 ) {
			$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE id = %d", $rule_id ) );
			if ( $exists !== $rule_id ) {
				wp_die( 'قانون موردنظر پیدا نشد.' );
			}
			$wpdb->update( $table, $data, array( 'id' => $rule_id ) );
		} else {
			$data['status']     = 'active';
			$data['created_at'] = $now;
			$wpdb->insert( $table, $data );
		}
	}

	public function toggle(): void {
		$rule_id = absint( $_POST['id'] ?? 0 );
		check_admin_referer( 'wcscw_toggle_rule_' . $rule_id );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی کافی نیست.' );
		}
		$status = $this->toggle_rule_status( Database::table( 'rules' ), $rule_id );
		wp_safe_redirect( add_query_arg( 'status_changed', $status, admin_url( 'admin.php?page=wcscw-rules' ) ) );
		exit;
	}

	private function toggle_rule_status( string $table, int $rule_id ): string {
		global $wpdb;
		$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM $table WHERE id = %d", $rule_id ) );
		if ( ! in_array( $current, array( 'active', 'inactive' ), true ) ) {
			wp_die( 'قانون موردنظر پیدا نشد.' );
		}
		$status = 'active' === $current ? 'inactive' : 'active';
		$updated = $wpdb->update(
			$table,
			array( 'status' => $status, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $rule_id )
		);
		if ( false === $updated ) {
			wp_die( 'تغییر وضعیت قانون انجام نشد.' );
		}
		return $status;
	}

	public function delete(): void {
		$id = absint( $_GET['id'] ?? 0 );
		check_admin_referer( 'wcscw_delete_rule_' . $id );
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی کافی نیست.' );
		}
		global $wpdb;
		$wpdb->delete( Database::table( 'rules' ), array( 'id' => $id ), array( '%d' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=wcscw-rules' ) );
		exit;
	}

	private function input( string $name, string $label, string $type, bool $required = false, string $value = '', string $help = '' ): void {
		$value = (string) $this->form_value( $name, $value );
		$date_attributes = in_array( $type, array( 'date', 'datetime-local' ), true )
			? ' data-wcscw-jalali-source data-wcscw-date-label="' . esc_attr( $label ) . '"'
			: '';
		echo '<div class="wcscw-field"><div class="wcscw-field__label"><label for="rule-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label>' . ( $help ? '<p>' . esc_html( $help ) . '</p>' : '' ) . '</div><div class="wcscw-field__control"><input id="rule-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '"' . $date_attributes . ( $required ? ' required' : '' ) . ( 'number' === $type ? ' min="0" step="any"' : '' ) . '></div></div>';
	}

	private function select( string $name, string $label, array $options ): void {
		$current = (string) $this->form_value( $name, '' );
		echo '<div class="wcscw-field"><div class="wcscw-field__label"><label for="rule-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label></div><div class="wcscw-field__control"><select id="rule-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( (string) $value, $current, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></div></div>';
	}

	private function selector( string $name, string $label, string $control, string $help = '' ): void {
		echo '<div class="wcscw-field wcscw-field--selector"><div class="wcscw-field__label"><label for="' . esc_attr( Entity_Selector::id( $name ) ) . '">' . esc_html( $label ) . '</label>' . ( $help ? '<p>' . esc_html( $help ) . '</p>' : '' ) . '</div><div class="wcscw-field__control">' . $control . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private function weekdays(): void {
		$selected_days = (array) $this->form_value( 'weekdays', array() );
		echo '<div class="wcscw-field wcscw-field--weekdays"><div class="wcscw-field__label"><span>روزهای هفته</span><p>خالی یعنی قانون در تمام روزها فعال است.</p></div><div class="wcscw-field__control"><div class="wcscw-weekday-options">';
		foreach ( $this->weekday_options() as $value => $label ) {
			echo '<label><input type="checkbox" name="weekdays[]" value="' . esc_attr( $value ) . '" ' . checked( in_array( $value, $selected_days, true ), true, false ) . '><span>' . esc_html( $label ) . '</span></label>';
		}
		echo '</div></div></div>';
	}

	private function weekday_options(): array {
		return array(
			'sat' => 'شنبه',
			'sun' => 'یکشنبه',
			'mon' => 'دوشنبه',
			'tue' => 'سه‌شنبه',
			'wed' => 'چهارشنبه',
			'thu' => 'پنجشنبه',
			'fri' => 'جمعه',
		);
	}

	private function payment_methods(): array {
		$options = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			$options[ (string) $id ] = wp_strip_all_tags( $gateway->get_title() ?: $gateway->get_method_title() );
		}
		return $options;
	}

	private function shipping_methods(): array {
		$options = array();
		foreach ( WC()->shipping()->get_shipping_methods() as $id => $method ) {
			$options[ (string) $id ] = wp_strip_all_tags( $method->get_method_title() );
		}
		return $options;
	}

	private function user_roles(): array {
		$options = array();
		foreach ( wp_roles()->roles as $id => $role ) {
			$options[ (string) $id ] = translate_user_role( (string) ( $role['name'] ?? $id ) );
		}
		return $options;
	}

	private function countries(): array {
		return WC()->countries->get_countries();
	}

	private function state_codes( array $countries ): array {
		$codes = array();
		foreach ( $countries as $country_code ) {
			$codes = array_merge( $codes, array_keys( (array) WC()->countries->get_states( $country_code ) ) );
		}
		return array_values( array_unique( array_map( 'strtoupper', $codes ) ) );
	}

	private function textarea( string $name, string $label, string $help ): void {
		$value = (string) $this->form_value( $name, '' );
		echo '<div class="wcscw-field"><div class="wcscw-field__label"><label for="rule-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label><p>' . esc_html( $help ) . '</p></div><div class="wcscw-field__control"><textarea id="rule-' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" rows="4">' . esc_textarea( $value ) . '</textarea></div></div>';
	}

	private function form_value( string $name, mixed $default = '' ): mixed {
		return array_key_exists( $name, $this->form_values ) ? $this->form_values[ $name ] : $default;
	}

	private function rule_form_values( ?object $rule ): array {
		if ( ! $rule ) {
			return array();
		}
		$conditions = json_decode( (string) ( $rule->conditions ?? '{}' ), true );
		$conditions = is_array( $conditions ) ? $conditions : array();
		if ( is_array( $conditions['tiers'] ?? null ) ) {
			$conditions['tiers'] = (string) wp_json_encode( $conditions['tiers'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		}
		return array_merge(
			$conditions,
			array(
				'rule_id' => (int) $rule->id,
				'title' => (string) $rule->title,
				'type' => (string) $rule->type,
				'amount' => (string) $rule->amount,
				'priority' => (string) $rule->priority,
				'stop_processing' => (int) $rule->stop_processing,
				'combinable' => (int) $rule->combinable,
				'starts_at' => $this->local_datetime( $rule->starts_at ?? null ),
				'ends_at' => $this->local_datetime( $rule->ends_at ?? null ),
			)
		);
	}

	private function local_datetime( mixed $value ): string {
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}
		$date = date_create_immutable_from_format( 'Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		return $date ? $date->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i' ) : '';
	}

	private function selected_products( array $ids ): array {
		$selected = array();
		foreach ( array_filter( array_map( 'absint', $ids ) ) as $id ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				$selected[ $id ] = wp_strip_all_tags( $product->get_formatted_name() );
			} else {
				$selected[ $id ] = 'محصول ناموجود (#' . $id . ')';
			}
		}
		return $selected;
	}

	private function selected_categories( array $ids ): array {
		$selected = array();
		foreach ( array_filter( array_map( 'absint', $ids ) ) as $id ) {
			$term = get_term( $id, 'product_cat' );
			if ( $term && ! is_wp_error( $term ) ) {
				$selected[ $id ] = (string) $term->name . ' (#' . $id . ')';
			} else {
				$selected[ $id ] = 'دسته ناموجود (#' . $id . ')';
			}
		}
		return $selected;
	}

	private function selected_states( array $countries, array $states ): array {
		$selected = array();
		$wanted   = array_map( 'strtoupper', $states );
		foreach ( $countries as $country ) {
			foreach ( (array) WC()->countries->get_states( (string) $country ) as $code => $label ) {
				$normalized_code = strtoupper( (string) $code );
				if ( in_array( $normalized_code, $wanted, true ) ) {
					$selected[ $normalized_code ] = (string) $label;
				}
			}
		}
		foreach ( $wanted as $state ) {
			if ( ! array_key_exists( $state, $selected ) ) {
				$selected[ $state ] = 'استان ناموجود (' . $state . ')';
			}
		}
		return $selected;
	}

	private function ids( mixed $value ): array {
		$values = is_array( $value ) ? $value : explode( ',', is_scalar( $value ) ? (string) $value : '' );
		return array_values( array_filter( array_map( 'absint', wp_unslash( $values ) ) ) );
	}

	private function keys( mixed $value ): array {
		$values = is_array( $value ) ? $value : explode( ',', is_scalar( $value ) ? (string) $value : '' );
		return array_values( array_filter( array_map( 'sanitize_key', wp_unslash( $values ) ) ) );
	}

	private function datetime( mixed $value ): ?string {
		$value = is_scalar( $value ) ? (string) $value : '';
		$value = sanitize_text_field( wp_unslash( $value ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value ) ) {
			return null;
		}
		$date = date_create_immutable_from_format( 'Y-m-d\TH:i', $value, wp_timezone() );
		return $date ? $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) : null;
	}

	private function sanitize_tier( mixed $tier ): ?array {
		if ( ! is_array( $tier ) || ! isset( $tier['min'], $tier['value'] ) ) {
			return null;
		}
		return array(
			'min' => wc_format_decimal( $tier['min'] ),
			'max' => isset( $tier['max'] ) && '' !== $tier['max'] ? wc_format_decimal( $tier['max'] ) : '',
			'type' => 'cart_percentage' === ( $tier['type'] ?? '' ) ? 'cart_percentage' : 'fixed',
			'value' => wc_format_decimal( $tier['value'] ),
		);
	}
}
