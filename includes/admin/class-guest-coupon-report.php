<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Admin;

use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Persian_Date;

final class Guest_Coupon_Report {
	private const PAGE = 'wcscw-guest-coupons';

	public function register(): void {
		add_action( 'admin_post_wcscw_export_guest_coupons', array( $this, 'export' ) );
	}

	public function page(): void {
		$this->authorize();
		$filters = $this->filters();
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$per_page = 30;
		[ $where, $params ] = $this->where( $filters );
		global $wpdb;
		$cashbacks = Database::table( 'order_cashbacks' );
		$profiles = Database::table( 'guest_profiles' );
		$total = (int) $wpdb->get_var( $this->prepare_sql( "SELECT COUNT(*) FROM $cashbacks c LEFT JOIN $profiles g ON g.id=c.guest_profile_id $where", $params ) );
		$rows = $wpdb->get_results(
			$this->prepare_sql(
				"SELECT c.*,g.normalized_phone,g.normalized_email,g.first_name,g.last_name,g.linked_user_id,g.status guest_profile_status FROM $cashbacks c LEFT JOIN $profiles g ON g.id=c.guest_profile_id $where ORDER BY c.id DESC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			)
		);
		$summary = $wpdb->get_row(
			$this->prepare_sql(
				"SELECT COUNT(*) total,COALESCE(SUM(c.cashback_amount),0) amount,SUM(c.coupon_status='used') used_count,SUM(c.coupon_status='active') active_count FROM $cashbacks c LEFT JOIN $profiles g ON g.id=c.guest_profile_id $where",
				$params
			)
		);
		$reset_url = admin_url( 'admin.php?page=' . self::PAGE );
		?>
		<div class="wrap wcscw-admin" dir="rtl">
			<header class="wcscw-admin__header">
				<div class="wcscw-admin__header-main">
					<span class="wcscw-admin__header-icon dashicons dashicons-tickets-alt" aria-hidden="true"></span>
					<div>
						<span class="wcscw-admin__eyebrow">گزارش‌های عملیاتی کش‌بک</span>
						<h1>کوپن‌های کش‌بک مهمان</h1>
						<p>چرخه کامل صدور، اعتبار، مصرف و اتصال کوپن‌های مهمان را بررسی کنید.</p>
					</div>
				</div>
				<span class="wcscw-admin__version"><?php echo esc_html( Persian_Date::digits( (string) ( $summary->total ?? 0 ) ) ); ?> نتیجه</span>
			</header>
			<div class="wcscw-stat-grid wcscw-report-stats">
				<div class="wcscw-stat-card"><span>کل نتایج</span><strong><?php echo esc_html( Persian_Date::digits( (string) ( $summary->total ?? 0 ) ) ); ?></strong><small>کوپن مطابق فیلتر فعلی</small></div>
				<div class="wcscw-stat-card"><span>مجموع اعتبار</span><strong><?php echo wp_kses_post( wc_price( $summary->amount ?? 0 ) ); ?></strong><small>ارزش اولیه کش‌بک‌ها</small></div>
				<div class="wcscw-stat-card wcscw-stat-card--success"><span>کوپن فعال</span><strong><?php echo esc_html( Persian_Date::digits( (string) ( $summary->active_count ?? 0 ) ) ); ?></strong><small>آماده استفاده مشتری</small></div>
				<div class="wcscw-stat-card wcscw-stat-card--muted"><span>مصرف‌شده</span><strong><?php echo esc_html( Persian_Date::digits( (string) ( $summary->used_count ?? 0 ) ) ); ?></strong><small>استفاده‌شده در خرید بعدی</small></div>
			</div>
			<section class="wcscw-panel wcscw-report-filters">
				<div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">جست‌وجوی دقیق</span><h2>فیلتر گزارش</h2><p>نتایج را بر اساس سفارش، وضعیت، تاریخ شمسی و مبلغ محدود کنید.</p></div><a class="button button-secondary" href="<?php echo esc_url( $reset_url ); ?>">پاک‌کردن فیلترها</a></div>
				<form method="get" class="wcscw-filter-form">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
					<div class="wcscw-filter-grid">
						<label class="wcscw-filter-field wcscw-filter-field--search"><span>جست‌وجو</span><input name="s" value="<?php echo esc_attr( $filters['search'] ); ?>" placeholder="شماره سفارش، کد کوپن، نام یا موبایل"><small>جست‌وجو در اطلاعات قابل ردیابی مهمان</small></label>
						<label class="wcscw-filter-field"><span>وضعیت پردازش</span><select name="status"><?php echo $this->options( $filters['status'], array( '' => 'همه وضعیت‌ها', 'pending_order_status' => 'در انتظار وضعیت سفارش', 'pending_processing' => 'در حال پردازش', 'coupon_created' => 'کوپن صادرشده', 'failed' => 'ناموفق', 'reversed' => 'برگشت‌شده' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></select><small>مرحله ثبت کش‌بک</small></label>
						<label class="wcscw-filter-field"><span>وضعیت کوپن</span><select name="coupon_status"><?php echo $this->options( $filters['coupon_status'], array( '' => 'همه وضعیت‌ها', 'active' => 'فعال', 'used' => 'مصرف‌شده', 'expired' => 'منقضی', 'voided' => 'باطل‌شده' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></select><small>وضعیت اعتبار مهمان</small></label>
						<label class="wcscw-filter-field"><span>ثبت سفارش از</span><input type="date" name="date_from" value="<?php echo esc_attr( $filters['date_from'] ); ?>" data-wcscw-jalali-source data-wcscw-date-label="تاریخ شروع ثبت سفارش"><small>تاریخ شمسی</small></label>
						<label class="wcscw-filter-field"><span>ثبت سفارش تا</span><input type="date" name="date_to" value="<?php echo esc_attr( $filters['date_to'] ); ?>" data-wcscw-jalali-source data-wcscw-date-label="تاریخ پایان ثبت سفارش"><small>تاریخ شمسی</small></label>
						<label class="wcscw-filter-field"><span>انقضای کوپن از</span><input type="date" name="expiry_from" value="<?php echo esc_attr( $filters['expiry_from'] ); ?>" data-wcscw-jalali-source data-wcscw-date-label="شروع بازه انقضای کوپن"><small>تاریخ شمسی</small></label>
						<label class="wcscw-filter-field"><span>انقضای کوپن تا</span><input type="date" name="expiry_to" value="<?php echo esc_attr( $filters['expiry_to'] ); ?>" data-wcscw-jalali-source data-wcscw-date-label="پایان بازه انقضای کوپن"><small>تاریخ شمسی</small></label>
						<label class="wcscw-filter-field"><span>حداقل مبلغ</span><input type="number" min="0" step="1" name="min_amount" value="<?php echo esc_attr( $filters['min_amount'] ); ?>" placeholder="بدون محدودیت"><small>مبلغ کش‌بک به واحد فروشگاه</small></label>
						<label class="wcscw-filter-field"><span>حداکثر مبلغ</span><input type="number" min="0" step="1" name="max_amount" value="<?php echo esc_attr( $filters['max_amount'] ); ?>" placeholder="بدون محدودیت"><small>مبلغ کش‌بک به واحد فروشگاه</small></label>
						<label class="wcscw-filter-field"><span>اتصال به حساب</span><select name="linked"><?php echo $this->options( $filters['linked'], array( '' => 'همه مهمان‌ها', 'yes' => 'متصل‌شده', 'no' => 'مهمان باقی‌مانده' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></select><small>وضعیت عضویت مشتری</small></label>
					</div>
					<footer class="wcscw-filter-actions"><button class="button button-primary button-hero">اعمال فیلترها</button><span>تاریخ‌ها در تقویم شمسی انتخاب و برای جست‌وجوی امن تبدیل می‌شوند.</span></footer>
				</form>
			</section>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wcscw_export_guest_coupons">
				<?php wp_nonce_field( 'wcscw_export_guest_coupons' ); ?>
				<?php foreach ( $filters as $key => $value ) : ?><input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>"><?php endforeach; ?>
				<div class="wcscw-report-toolbar"><div><h2>نتایج گزارش</h2><p>ردیف‌های موردنظر را برای خروجی انتخاب کنید.</p></div><button class="button button-secondary">دریافت خروجی CSV</button></div>
				<div class="wcscw-table-wrap"><table class="widefat striped wcscw-report-table"><thead><tr><th><input type="checkbox" data-wcscw-check-all aria-label="انتخاب همه"></th><th>سفارش مبدا</th><th>مشتری</th><th>موبایل</th><th>ایمیل</th><th>مبلغ اولیه</th><th>مبلغ فعلی</th><th>کد کوپن</th><th>وضعیت</th><th>مصرف</th><th>Guest Profile</th><th>اتصال حساب</th><th>انقضا</th><th>تاریخ تولید</th><th>عملیات</th></tr></thead><tbody>
				<?php foreach ( $rows as $row ) :
					$order = $this->resolve_order( (int) $row->order_id );
					$name = trim( (string) $row->first_name . ' ' . (string) $row->last_name ) ?: ( $order ? $order->get_formatted_billing_full_name() : '—' );
					$phone = Customer_Phone::display( (string) ( $row->normalized_phone ?: $order?->get_billing_phone() ) );
					$coupon = $row->coupon_id ? new \WC_Coupon( (int) $row->coupon_id ) : null;
					$coupon_exists = $coupon && $coupon->get_id();
					$effective_status = $row->coupon_id && ! $coupon_exists ? 'missing' : $this->status_label( (string) $row->status, (string) $row->coupon_status );
					$print_url = $order
						? wp_nonce_url( add_query_arg( array( 'action' => 'wcscw_print_card', 'order_id' => (int) $row->order_id ), admin_url( 'admin-post.php' ) ), 'wcscw_print_' . (int) $row->order_id )
						: '';
					?>
					<tr>
						<td><input type="checkbox" name="ids[]" value="<?php echo esc_attr( (string) $row->id ); ?>"></td>
						<td>
							<?php if ( $order ) : ?>
								<a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>">#<?php echo esc_html( (string) $row->order_id ); ?></a>
							<?php else : ?>
								<span>#<?php echo esc_html( (string) $row->order_id ); ?><br><small>سفارش حذف شده</small></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $name ); ?></td>
						<td><code dir="ltr"><?php echo esc_html( $phone ?: '—' ); ?></code></td>
						<td><code dir="ltr"><?php echo esc_html( $this->mask_email( (string) ( $row->normalized_email ?: $order?->get_billing_email() ) ) ); ?></code></td>
						<td><?php echo wp_kses_post( wc_price( $row->cashback_amount, array( 'currency' => $row->currency ) ) ); ?></td>
						<td><?php echo wp_kses_post( wc_price( $coupon_exists ? $coupon->get_amount() : 0, array( 'currency' => $row->currency ) ) ); ?></td>
						<td><code><?php echo esc_html( $row->coupon_code ?: 'هنوز صادر نشده' ); ?></code></td>
						<td><span class="wcscw-badge">● <?php echo esc_html( 'missing' === $effective_status ? 'مفقود در ووکامرس' : $effective_status ); ?></span></td>
						<td><?php echo esc_html( $coupon_exists ? (string) $coupon->get_usage_count() : '۰' ); ?> بار</td>
						<td>#<?php echo esc_html( (string) ( $row->guest_profile_id ?: '—' ) ); ?><br><small><?php echo esc_html( (string) ( $row->guest_profile_status ?: '—' ) ); ?></small></td>
						<td><?php echo $row->linked_user_id ? '<a href="' . esc_url( get_edit_user_link( (int) $row->linked_user_id ) ?: '#' ) . '">کاربر #' . esc_html( (string) $row->linked_user_id ) . '</a>' : 'متصل نشده'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
						<td><?php echo esc_html( $row->coupon_expires_at ? Persian_Date::from_gmt( (string) $row->coupon_expires_at ) : '—' ); ?></td>
						<td><?php echo esc_html( Persian_Date::from_gmt( (string) $row->created_at ) ); ?></td>
						<td><details><summary>جزئیات</summary><small>شناسه گزارش: <?php echo esc_html( (string) $row->id ); ?><br>شناسه کوپن: <?php echo esc_html( (string) ( $row->coupon_id ?: '—' ) ); ?><br>وضعیت لازم: <?php echo esc_html( wc_get_order_status_name( (string) $row->required_status ) ); ?><br>آخرین تغییر: <?php echo esc_html( Persian_Date::from_gmt( (string) $row->updated_at ) ); ?></small><?php if ( $print_url ) : ?><p><a href="<?php echo esc_url( $print_url ); ?>">چاپ کارت</a></p><?php endif; ?></details></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( ! $rows ) : ?><tr><td colspan="15">نتیجه‌ای با این فیلترها پیدا نشد.</td></tr><?php endif; ?>
				</tbody></table></div>
			</form>
			<?php
			$pagination = paginate_links(
				array(
					'base' => add_query_arg( array_merge( $filters, array( 'paged' => '%#%' ) ), admin_url( 'admin.php?page=' . self::PAGE ) ),
					'current' => $page,
					'total' => max( 1, (int) ceil( $total / $per_page ) ),
				)
			);
			echo is_string( $pagination ) ? wp_kses_post( $pagination ) : '';
			?>
		</div>
		<?php
	}

	public function export(): void {
		$this->authorize();
		check_admin_referer( 'wcscw_export_guest_coupons' );
		$filters = $this->filters( $_POST );
		[ $where, $params ] = $this->where( $filters );
		$ids = array_values( array_filter( array_map( 'absint', (array) ( $_POST['ids'] ?? array() ) ) ) );
		if ( $ids ) {
			$where .= ' AND c.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$params = array_merge( $params, $ids );
		}
		global $wpdb;
		$cashbacks = Database::table( 'order_cashbacks' );
		$profiles = Database::table( 'guest_profiles' );
		$rows = $wpdb->get_results(
			$this->prepare_sql( "SELECT c.*,g.normalized_phone,g.normalized_email,g.first_name,g.last_name,g.linked_user_id FROM $cashbacks c LEFT JOIN $profiles g ON g.id=c.guest_profile_id $where ORDER BY c.id DESC", $params ),
			ARRAY_A
		);
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="guest-cashback-coupons-' . gmdate( 'Y-m-d-His' ) . '.csv"' );
		$output = fopen( 'php://output', 'wb' );
		fwrite( $output, "\xEF\xBB\xBF" );
		fputcsv( $output, array( 'شناسه', 'سفارش مبدا', 'نام', 'موبایل مشتری', 'ایمیل محدودشده', 'مبلغ کش‌بک', 'ارز', 'کد کوپن', 'وضعیت پردازش', 'وضعیت کوپن', 'انقضا', 'تاریخ ثبت', 'کاربر متصل' ) );
		foreach ( $rows as $row ) {
			$order = empty( $row['normalized_phone'] ) ? $this->resolve_order( (int) $row['order_id'] ) : null;
			$phone = Customer_Phone::display( (string) ( $row['normalized_phone'] ?: $order?->get_billing_phone() ) );
			$csv_row = array(
					$row['id'], $row['order_id'], trim( $row['first_name'] . ' ' . $row['last_name'] ),
					$phone, $this->mask_email( (string) $row['normalized_email'] ),
					$row['cashback_amount'], $row['currency'], $row['coupon_code'], $row['status'], $row['coupon_status'],
					$row['coupon_expires_at'], $row['created_at'], $row['linked_user_id'],
				);
			fputcsv( $output, array_map( array( $this, 'csv_cell' ), $csv_row ) );
		}
		fclose( $output );
		exit;
	}

	private function filters( ?array $source = null ): array {
		$source ??= $_GET;
		$date = static fn( mixed $value ): string => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $value ) ? (string) $value : '';
		return array(
			'search' => sanitize_text_field( wp_unslash( $source['search'] ?? $source['s'] ?? '' ) ),
			'status' => sanitize_key( $source['status'] ?? '' ),
			'coupon_status' => sanitize_key( $source['coupon_status'] ?? '' ),
			'date_from' => $date( $source['date_from'] ?? '' ),
			'date_to' => $date( $source['date_to'] ?? '' ),
			'expiry_from' => $date( $source['expiry_from'] ?? '' ),
			'expiry_to' => $date( $source['expiry_to'] ?? '' ),
			'min_amount' => wc_format_decimal( $source['min_amount'] ?? '' ),
			'max_amount' => wc_format_decimal( $source['max_amount'] ?? '' ),
			'linked' => in_array( (string) ( $source['linked'] ?? '' ), array( 'yes', 'no' ), true ) ? (string) $source['linked'] : '',
		);
	}

	private function where( array $filters ): array {
		global $wpdb;
		$where = "WHERE c.customer_type='guest'";
		$params = array();
		if ( $filters['status'] ) {
			$where .= ' AND c.status=%s';
			$params[] = $filters['status'];
		}
		if ( $filters['coupon_status'] ) {
			$where .= ' AND c.coupon_status=%s';
			$params[] = $filters['coupon_status'];
		}
		if ( $filters['date_from'] ) {
			$where .= ' AND c.created_at >= %s';
			$params[] = Persian_Date::local_day_boundary_to_gmt( $filters['date_from'] );
		}
		if ( $filters['date_to'] ) {
			$where .= ' AND c.created_at <= %s';
			$params[] = Persian_Date::local_day_boundary_to_gmt( $filters['date_to'], true );
		}
		if ( $filters['expiry_from'] ) {
			$where .= ' AND c.coupon_expires_at >= %s';
			$params[] = Persian_Date::local_day_boundary_to_gmt( $filters['expiry_from'] );
		}
		if ( $filters['expiry_to'] ) {
			$where .= ' AND c.coupon_expires_at <= %s';
			$params[] = Persian_Date::local_day_boundary_to_gmt( $filters['expiry_to'], true );
		}
		if ( '' !== $filters['min_amount'] ) {
			$where .= ' AND c.cashback_amount >= %s';
			$params[] = $filters['min_amount'];
		}
		if ( '' !== $filters['max_amount'] ) {
			$where .= ' AND c.cashback_amount <= %s';
			$params[] = $filters['max_amount'];
		}
		if ( 'yes' === $filters['linked'] ) {
			$where .= ' AND g.linked_user_id IS NOT NULL';
		} elseif ( 'no' === $filters['linked'] ) {
			$where .= ' AND g.linked_user_id IS NULL';
		}
		if ( $filters['search'] ) {
			$like = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$phone = Phone_Normalizer::normalize( $filters['search'] );
			$where .= ' AND (CAST(c.order_id AS CHAR) LIKE %s OR c.coupon_code LIKE %s OR g.first_name LIKE %s OR g.last_name LIKE %s OR g.normalized_email LIKE %s';
			$params = array_merge( $params, array( $like, $like, $like, $like, $like ) );
			if ( $phone ) {
				$where .= ' OR g.phone_hash=%s';
				$params[] = Phone_Normalizer::hash( $phone );
			}
			$where .= ')';
		}
		return array( $where, $params );
	}

	private function status_label( string $status, string $coupon_status ): string {
		if ( 'coupon_created' === $status && $coupon_status ) {
			return array( 'active' => 'فعال', 'used' => 'مصرف‌شده', 'expired' => 'منقضی', 'voided' => 'باطل‌شده' )[ $coupon_status ] ?? $coupon_status;
		}
		return array( 'pending_order_status' => 'در انتظار وضعیت سفارش', 'pending_processing' => 'در حال پردازش', 'failed' => 'ناموفق', 'reversed' => 'برگشت‌شده' )[ $status ] ?? $status;
	}

	private function options( string $selected, array $options ): string {
		$html = '';
		foreach ( $options as $value => $label ) {
			$html .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $selected, $value, false ), esc_html( $label ) );
		}
		return $html;
	}

	private function mask_email( string $email ): string {
		$email = sanitize_email( $email );
		if ( ! $email || ! str_contains( $email, '@' ) ) {
			return '—';
		}
		[ $name, $domain ] = explode( '@', $email, 2 );
		return substr( $name, 0, 1 ) . str_repeat( '*', max( 3, strlen( $name ) - 1 ) ) . '@' . $domain;
	}

	private function csv_cell( mixed $value ): string {
		$value = (string) $value;
		return preg_match( '/^[=+\-@]/', ltrim( $value ) ) ? "'" . $value : $value;
	}

	private function resolve_order( int $order_id ): ?\WC_Order {
		$order = wc_get_order( $order_id );
		return $order instanceof \WC_Order ? $order : null;
	}

	private function authorize(): void {
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( 'دسترسی کافی برای مشاهده این گزارش ندارید.', 403 );
		}
	}

	private function prepare_sql( string $sql, array $params ): string {
		global $wpdb;
		return $params ? $wpdb->prepare( $sql, ...$params ) : $sql;
	}
}
