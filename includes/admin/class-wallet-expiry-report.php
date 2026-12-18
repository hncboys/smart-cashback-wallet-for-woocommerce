<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Admin;

use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Persian_Date;
use SaeedGholami\WCSmartCashback\Wallet\Wallet_Migration;

final class Wallet_Expiry_Report {
	private const PAGE = 'wcscw-wallet-expiry';

	public function register(): void {
		add_action( 'admin_post_wcscw_wallet_expiry_export', array( $this, 'export' ) );
		add_action( 'admin_post_wcscw_wallet_backfill', array( $this, 'backfill' ) );
		add_action( 'admin_post_wcscw_apply_legacy_expiry', array( $this, 'apply_legacy_policy' ) );
	}

	public function page(): void {
		$this->authorize();
		global $wpdb;
		$ledger = Database::table( 'transactions' );
		$now = current_time( 'mysql', true );
		$notice_end = gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS );
		$summary = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COALESCE(SUM(CASE WHEN direction='credit' AND remaining_amount>0 AND expiration_status IN ('active','legacy_no_expiry','no_expiry') AND (expires_at IS NULL OR expires_at>%s) THEN remaining_amount ELSE 0 END),0) liability,
					COALESCE(SUM(CASE WHEN direction='credit' AND remaining_amount>0 AND expiration_status='active' AND expires_at>%s AND expires_at<=%s THEN remaining_amount ELSE 0 END),0) expiring,
					COALESCE(SUM(CASE WHEN direction='debit' AND type='expiration' THEN amount ELSE 0 END),0) expired,
					SUM(CASE WHEN direction='credit' AND expiration_status='legacy_no_expiry' AND remaining_amount>0 THEN 1 ELSE 0 END) legacy_count
				FROM $ledger",
				$now,
				$now,
				$notice_end
			)
		);
		$status = sanitize_key( $_GET['expiry_status'] ?? '' );
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$per_page = 40;
		[ $where, $params ] = $this->where( $status, $now, $notice_end );
		$total = (int) $wpdb->get_var( $this->prepare( "SELECT COUNT(*) FROM $ledger t $where", $params ) );
		$rows = $wpdb->get_results(
			$this->prepare(
				"SELECT t.id,t.user_id,t.order_id,t.amount,t.remaining_amount,t.currency,t.expires_at,t.expired_at,t.expiration_status,t.created_at
				FROM $ledger t $where ORDER BY COALESCE(t.expires_at,'9999-12-31') ASC,t.id ASC LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) )
			)
		);
		$unmigrated = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT user_id) FROM $ledger WHERE direction='credit' AND remaining_amount IS NULL" );
		?>
		<div class="wrap wcscw-admin" dir="rtl">
			<header class="wcscw-admin__header wcscw-expiry-header">
				<div class="wcscw-admin__header-main">
					<span class="wcscw-admin__header-icon dashicons dashicons-clock" aria-hidden="true"></span>
					<div>
						<span class="wcscw-admin__eyebrow"><?php esc_html_e( 'مدیریت چرخه عمر اعتبار', 'wc-smart-cashback-wallet' ); ?></span>
						<h1><?php esc_html_e( 'گزارش انقضای اعتبار کیف پول', 'wc-smart-cashback-wallet' ); ?></h1>
						<p><?php esc_html_e( 'وضعیت بدهی فروشگاه، اعتبارهای نزدیک انقضا و عملیات ایمن روی اعتبارهای قدیمی را یکجا مدیریت کنید.', 'wc-smart-cashback-wallet' ); ?></p>
					</div>
				</div>
				<span class="wcscw-admin__version"><?php echo esc_html( number_format_i18n( $total ) ); ?> <?php esc_html_e( 'ردیف اعتبار', 'wc-smart-cashback-wallet' ); ?></span>
			</header>
			<?php if ( isset( $_GET['wcscw_notice'] ) ) : ?>
				<?php $notice_type = 'error' === sanitize_key( $_GET['wcscw_notice_type'] ?? '' ) ? 'error' : 'success'; ?>
				<div class="wcscw-toast wcscw-toast--<?php echo esc_attr( $notice_type ); ?>" role="<?php echo 'error' === $notice_type ? 'alert' : 'status'; ?>"><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['wcscw_notice'] ) ) ); ?></div>
			<?php endif; ?>
			<div class="wcscw-stat-grid">
				<div class="wcscw-stat-card"><span>بدهی جاری فروشگاه</span><strong><?php echo wp_kses_post( wc_price( $summary->liability ?? 0 ) ); ?></strong><small>مانده قابل استفاده مشتریان</small></div>
				<div class="wcscw-stat-card wcscw-stat-card--warning"><span>در آستانه انقضا</span><strong><?php echo wp_kses_post( wc_price( $summary->expiring ?? 0 ) ); ?></strong><small>قابل انقضا در ۷ روز آینده</small></div>
				<div class="wcscw-stat-card wcscw-stat-card--muted"><span>مجموع منقضی‌شده</span><strong><?php echo wp_kses_post( wc_price( $summary->expired ?? 0 ) ); ?></strong><small>اعتبارهای باطل‌شده تا امروز</small></div>
				<div class="wcscw-stat-card wcscw-stat-card--legacy"><span>اعتبار قدیمی بدون انقضا</span><strong><?php echo esc_html( number_format_i18n( (int) ( $summary->legacy_count ?? 0 ) ) ); ?></strong><small>نیازمند تصمیم مدیر فروشگاه</small></div>
			</div>

			<div class="wcscw-expiry-actions">
				<section class="wcscw-panel wcscw-expiry-action-card">
					<div class="wcscw-panel__head">
						<div>
							<span class="wcscw-section-kicker">مرحله نگهداری</span>
							<h2>بازسازی سوابق اعتبار</h2>
							<p>مانده‌های قدیمی را بدون ساخت تاریخ انقضای جدید، برای محاسبه دقیق آماده می‌کند.</p>
						</div>
						<span class="wcscw-expiry-count"><?php echo esc_html( number_format_i18n( $unmigrated ) ); ?></span>
					</div>
					<div class="wcscw-expiry-action-body">
						<p><strong><?php echo esc_html( number_format_i18n( $unmigrated ) ); ?> کاربر</strong> برای بازسازی مانده‌های مستقل باقی مانده‌اند.</p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="wcscw_wallet_backfill">
							<?php wp_nonce_field( 'wcscw_wallet_backfill' ); ?>
							<button class="button wcscw-secondary-button" type="submit">اجرای دسته بعدی بازسازی</button>
						</form>
					</div>
				</section>

				<section class="wcscw-panel wcscw-expiry-policy-card">
					<div class="wcscw-panel__head">
						<div>
							<span class="wcscw-section-kicker">عملیات حساس</span>
							<h2>اعمال سیاست انقضا به اعتبارهای قدیمی</h2>
							<p>در هر اجرا حداکثر ۱۰۰ اعتبار پردازش می‌شود و بدون عبارت تأیید تغییری انجام نخواهد شد.</p>
						</div>
						<span class="wcscw-status-pill wcscw-status-pill--warning">نیازمند تأیید</span>
					</div>
					<div class="wcscw-expiry-safe-note"><strong>حالت امن فعال است.</strong> تا زمانی که یک سیاست انتخاب و عبارت «APPLY» وارد نشود، اعتبارهای قدیمی بدون انقضا باقی می‌مانند.</div>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wcscw-expiry-policy-form">
						<input type="hidden" name="action" value="wcscw_apply_legacy_expiry">
						<?php wp_nonce_field( 'wcscw_apply_legacy_expiry' ); ?>
						<div class="wcscw-expiry-policy-grid">
							<label class="wcscw-filter-field wcscw-expiry-policy-field">
								<span>سیاست محاسبه</span>
								<select name="policy" required data-wcscw-expiry-policy><option value="">فقط پیش‌نمایش؛ بدون تغییر</option><option value="created">محاسبه از تاریخ ایجاد تراکنش</option><option value="migration">محاسبه از امروز</option><option value="custom">تاریخ ثابت سفارشی</option></select>
								<small>مبنای تعیین تاریخ انقضای اعتبارهای قدیمی</small>
							</label>
							<label class="wcscw-filter-field" data-wcscw-expiry-days>
								<span>مهلت اعتبار</span>
								<input type="number" name="days" min="1" max="3650" value="365">
								<small>تعداد روز؛ از ۱ تا ۳۶۵۰</small>
							</label>
							<label class="wcscw-filter-field" data-wcscw-expiry-custom>
								<span>تاریخ ثابت سفارشی</span>
								<input type="date" name="custom_date" data-wcscw-jalali-source data-wcscw-date-label="تاریخ ثابت انقضای اعتبار">
								<small>فقط برای سیاست «تاریخ ثابت» استفاده می‌شود</small>
							</label>
							<label class="wcscw-filter-field">
								<span>عبارت تأیید</span>
								<input name="confirmation" placeholder="APPLY" autocomplete="off" dir="ltr" required pattern="APPLY">
								<small>برای اجرای تغییر، دقیقاً APPLY وارد کنید</small>
							</label>
						</div>
						<div class="wcscw-form-actions">
							<button class="button button-primary" type="submit">اعمال به دسته بعدی</button>
							<span>این عملیات فقط روی اعتبارهای قدیمی بدون تاریخ انقضا اثر می‌گذارد.</span>
						</div>
					</form>
				</section>
			</div>

			<section class="wcscw-panel wcscw-report-filters wcscw-expiry-filter">
				<div class="wcscw-panel__head">
					<div>
						<span class="wcscw-section-kicker">فیلتر گزارش</span>
						<h2>نمایش اعتبارها بر اساس وضعیت</h2>
						<p>برای تمرکز روی اعتبارهای فعال، نزدیک انقضا یا قدیمی، وضعیت موردنظر را انتخاب کنید.</p>
					</div>
					<?php if ( $status ) : ?><span class="wcscw-status-pill"><?php echo esc_html( $this->label( $status ) ); ?></span><?php endif; ?>
				</div>
				<form method="get" class="wcscw-filter-form">
					<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
					<div class="wcscw-expiry-filter-grid">
						<label class="wcscw-filter-field">
							<span>وضعیت اعتبار</span>
							<select name="expiry_status">
								<?php foreach ( array( '' => 'همه وضعیت‌ها', 'active' => 'فعال', 'expiring' => 'نزدیک انقضا', 'expired' => 'منقضی‌شده', 'legacy' => 'قدیمی بدون انقضا' ) as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status, $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<small>انتخاب «همه وضعیت‌ها» تمام اعتبارهای ثبت‌شده را نشان می‌دهد.</small>
						</label>
					</div>
					<div class="wcscw-filter-actions">
						<button class="button button-primary">اعمال فیلتر</button>
						<?php if ( $status ) : ?><a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) ) ); ?>">پاک‌کردن فیلتر</a><?php endif; ?>
						<span><?php echo esc_html( number_format_i18n( $total ) ); ?> نتیجه با وضعیت فعلی پیدا شد.</span>
					</div>
				</form>
			</section>

			<div class="wcscw-report-toolbar">
				<div>
					<h2>فهرست اعتبارهای کیف پول</h2>
					<p>مانده، تاریخ انقضا و وضعیت هر اعتبار به‌صورت مستقل نمایش داده می‌شود.</p>
				</div>
				<a class="button wcscw-secondary-button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'wcscw_wallet_expiry_export', 'expiry_status' => $status ), admin_url( 'admin-post.php' ) ), 'wcscw_wallet_expiry_export' ) ); ?>">دریافت خروجی CSV</a>
			</div>

			<div class="wcscw-table-wrap"><table class="widefat striped wcscw-report-table"><thead><tr><th>شناسه اعتبار</th><th>کاربر</th><th>سفارش</th><th>مبلغ اولیه</th><th>مانده</th><th>تاریخ انقضا</th><th>وضعیت</th><th>تاریخ ایجاد</th></tr></thead><tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr><td><strong>#<?php echo esc_html( (string) $row->id ); ?></strong></td><td><a href="<?php echo esc_url( get_edit_user_link( (int) $row->user_id ) ?: '#' ); ?>">#<?php echo esc_html( (string) $row->user_id ); ?></a></td><td><?php echo $row->order_id ? '#' . esc_html( (string) $row->order_id ) : '—'; ?></td><td><?php echo wp_kses_post( wc_price( $row->amount, array( 'currency' => $row->currency ) ) ); ?></td><td><strong><?php echo wp_kses_post( wc_price( $row->remaining_amount ?? 0, array( 'currency' => $row->currency ) ) ); ?></strong></td><td><?php echo esc_html( $row->expires_at ? Persian_Date::from_gmt( (string) $row->expires_at ) : 'بدون انقضا' ); ?></td><td><span class="wcscw-expiry-status wcscw-expiry-status--<?php echo esc_attr( sanitize_html_class( (string) $row->expiration_status ) ); ?>"><?php echo esc_html( $this->label( (string) $row->expiration_status ) ); ?></span></td><td><?php echo esc_html( Persian_Date::from_gmt( (string) $row->created_at ) ); ?></td></tr>
			<?php endforeach; ?>
			<?php if ( ! $rows ) : ?><tr><td colspan="8"><div class="wcscw-empty"><b>اعتباری با این وضعیت پیدا نشد.</b><span>فیلتر را تغییر دهید یا همه وضعیت‌ها را انتخاب کنید.</span></div></td></tr><?php endif; ?>
			</tbody></table></div>
			<?php
			$pagination = paginate_links(
				array(
					'base'    => add_query_arg( array( 'page' => self::PAGE, 'expiry_status' => $status, 'paged' => '%#%' ), admin_url( 'admin.php' ) ),
					'current' => $page,
					'total'   => max( 1, (int) ceil( $total / $per_page ) ),
				)
			);
			?>
			<?php if ( is_string( $pagination ) ) : ?><div class="wcscw-pagination"><?php echo wp_kses_post( $pagination ); ?></div><?php endif; ?>
		</div>
		<?php
	}

	public function backfill(): void {
		$this->authorize();
		check_admin_referer( 'wcscw_wallet_backfill' );
		$count = Wallet_Migration::run_batch( 50 );
		$this->redirect( 'بازسازی allocation برای ' . $count . ' کاربر انجام شد.' );
	}

	public function apply_legacy_policy(): void {
		$this->authorize();
		check_admin_referer( 'wcscw_apply_legacy_expiry' );
		$policy = sanitize_key( $_POST['policy'] ?? '' );
		$confirmation = sanitize_text_field( wp_unslash( $_POST['confirmation'] ?? '' ) );
		if ( ! in_array( $policy, array( 'created', 'migration', 'custom' ), true ) || 'APPLY' !== $confirmation ) {
			$this->redirect( 'هیچ تغییری انجام نشد؛ سیاست معتبر و عبارت APPLY لازم است.', 'error' );
		}
		$days = max( 1, min( 3650, absint( $_POST['days'] ?? 365 ) ) );
		$custom = sanitize_text_field( wp_unslash( $_POST['custom_date'] ?? '' ) );
		if ( 'custom' === $policy && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $custom ) ) {
			$this->redirect( 'تاریخ سفارشی معتبر نیست.', 'error' );
		}
		global $wpdb;
		$ledger = Database::table( 'transactions' );
		if ( 'created' === $policy ) {
			$sql = $wpdb->prepare(
				"UPDATE $ledger SET expires_at=DATE_ADD(created_at,INTERVAL %d DAY),expiration_status='active',updated_at=%s WHERE direction='credit' AND expiration_status='legacy_no_expiry' AND remaining_amount>0 AND expires_at IS NULL ORDER BY id ASC LIMIT 100",
				$days,
				current_time( 'mysql', true )
			);
		} else {
			$expires = 'custom' === $policy
				? Persian_Date::local_day_boundary_to_gmt( $custom, true )
				: gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS );
			$sql = $wpdb->prepare(
				"UPDATE $ledger SET expires_at=%s,expiration_status='active',updated_at=%s WHERE direction='credit' AND expiration_status='legacy_no_expiry' AND remaining_amount>0 AND expires_at IS NULL ORDER BY id ASC LIMIT 100",
				$expires,
				current_time( 'mysql', true )
			);
		}
		$changed = (int) $wpdb->query( $sql );
		update_option( 'wcscw_wallet_legacy_policy_progress', array( 'policy' => $policy, 'changed' => $changed, 'updated_at' => current_time( 'mysql', true ) ), false );
		$this->redirect( 'سیاست انقضا روی ' . $changed . ' اعتبار قدیمی اعمال شد.' );
	}

	public function export(): void {
		$this->authorize();
		check_admin_referer( 'wcscw_wallet_expiry_export' );
		global $wpdb;
		$ledger = Database::table( 'transactions' );
		$now = current_time( 'mysql', true );
		$status = sanitize_key( $_GET['expiry_status'] ?? '' );
		[ $where, $params ] = $this->where( $status, $now, gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS ) );
		$rows = $wpdb->get_results( $this->prepare( "SELECT id,user_id,order_id,amount,remaining_amount,currency,expires_at,expired_at,expiration_status,created_at FROM $ledger t $where ORDER BY id ASC", $params ), ARRAY_A );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="wallet-expiry-' . gmdate( 'Y-m-d-His' ) . '.csv"' );
		$out = fopen( 'php://output', 'wb' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'شناسه', 'کاربر', 'سفارش', 'مبلغ اولیه', 'مانده', 'ارز', 'تاریخ انقضا', 'تاریخ انقضای واقعی', 'وضعیت', 'تاریخ ایجاد' ) );
		foreach ( $rows as $row ) {
			fputcsv(
				$out,
				array_map(
					static function ( mixed $value ): string {
						$value = (string) $value;
						return preg_match( '/^[=+\-@]/', ltrim( $value ) ) ? "'" . $value : $value;
					},
					array_values( $row )
				)
			);
		}
		fclose( $out );
		exit;
	}

	private function where( string $status, string $now, string $notice_end ): array {
		$where = "WHERE t.direction='credit'";
		$params = array();
		if ( 'active' === $status ) {
			$where .= " AND t.expiration_status='active' AND t.remaining_amount>0 AND t.expires_at>%s";
			$params[] = $now;
		} elseif ( 'expiring' === $status ) {
			$where .= " AND t.expiration_status='active' AND t.remaining_amount>0 AND t.expires_at>%s AND t.expires_at<=%s";
			$params[] = $now;
			$params[] = $notice_end;
		} elseif ( 'expired' === $status ) {
			$where .= " AND t.expiration_status='expired'";
		} elseif ( 'legacy' === $status ) {
			$where .= " AND t.expiration_status='legacy_no_expiry' AND t.remaining_amount>0";
		}
		return array( $where, $params );
	}

	private function label( string $status ): string {
		return array( 'active' => 'فعال', 'expired' => 'منقضی‌شده', 'consumed' => 'مصرف‌شده', 'no_expiry' => 'بدون انقضا', 'legacy_no_expiry' => 'قدیمی بدون انقضا', 'not_applicable' => 'نامرتبط' )[ $status ] ?? $status;
	}

	private function prepare( string $sql, array $params ): string {
		global $wpdb;
		return $params ? $wpdb->prepare( $sql, ...$params ) : $sql;
	}

	private function authorize(): void {
		if ( ! current_user_can( 'manage_wcscw_wallets' ) ) {
			wp_die( esc_html__( 'دسترسی کافی برای مدیریت انقضای اعتبار ندارید.', 'wc-smart-cashback-wallet' ), 403 );
		}
	}

	private function redirect( string $message, string $type = 'success' ): never {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'              => self::PAGE,
					'wcscw_notice'      => $message,
					'wcscw_notice_type' => 'error' === $type ? 'error' : 'success',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
