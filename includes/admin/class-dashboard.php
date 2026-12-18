<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Admin;

use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Persian_Date;

/**
 * Operational overview for cashback, wallet, coupon and expiry activity.
 */
final class Dashboard {
	private const PROCESSED_STATUSES = "'credited','coupon_created','partially_reversed','reversed','expired'";
	private const WIDGET_CACHE_KEY = 'wcscw_dashboard_widget_summary_v1';
	private const WIDGET_CACHE_TTL = 300;

	public function register(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'register_widget' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'widget_assets' ) );
	}

	public function register_widget(): void {
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			'wcscw_overview',
			'وضعیت کش‌بک و کیف پول',
			array( $this, 'widget' )
		);
	}

	public function widget_assets( string $hook ): void {
		if ( 'index.php' !== $hook || ! current_user_can( 'manage_wcscw' ) ) {
			return;
		}
		wp_enqueue_style( 'wcscw-admin', WCSCW_URL . 'assets/css/admin.css', array(), WCSCW_VERSION );
	}

	public function widget(): void {
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			return;
		}
		$summary = $this->widget_summary();
		$cards = array(
			array( 'label' => 'بدهی جاری کیف پول', 'value' => $summary['liability'], 'format' => 'money', 'class' => 'is-wallet' ),
			array( 'label' => 'کش‌بک در انتظار', 'value' => $summary['pending'], 'format' => 'money', 'class' => 'is-pending' ),
			array( 'label' => 'کوپن مهمان فعال', 'value' => $summary['active_coupons'], 'format' => 'number', 'class' => 'is-coupon' ),
			array( 'label' => 'انقضا در ۷ روز آینده', 'value' => $summary['expiring'], 'format' => 'money', 'class' => 'is-expiry' ),
		);
		?>
		<div class="wcscw-dashboard-widget" dir="rtl">
			<p class="wcscw-dashboard-widget__intro">خلاصه وضعیت مالی و عملیاتی برنامه وفاداری فروشگاه</p>
			<div class="wcscw-dashboard-widget__grid">
				<?php foreach ( $cards as $card ) : ?>
					<article class="wcscw-dashboard-widget__metric <?php echo esc_attr( $card['class'] ); ?>">
						<span><?php echo esc_html( $card['label'] ); ?></span>
						<strong><?php echo 'money' === $card['format'] ? wp_kses_post( wc_price( $card['value'] ) ) : esc_html( Persian_Date::digits( number_format_i18n( (int) $card['value'] ) ) ); ?></strong>
					</article>
				<?php endforeach; ?>
			</div>
			<?php if ( (int) $summary['sms_issues'] > 0 ) : ?>
				<p class="wcscw-dashboard-widget__notice is-warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span><strong><?php echo esc_html( Persian_Date::digits( number_format_i18n( (int) $summary['sms_issues'] ) ) ); ?> پیامک نیازمند بررسی</strong><a href="<?php echo esc_url( admin_url( 'admin.php?page=wcscw-sms-logs' ) ); ?>">مشاهده گزارش</a></p>
			<?php else : ?>
				<p class="wcscw-dashboard-widget__notice is-success"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><strong>خطای پیامکی جدیدی ثبت نشده است.</strong></p>
			<?php endif; ?>
			<nav class="wcscw-dashboard-widget__links" aria-label="دسترسی سریع کش‌بک و کیف پول">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wcscw' ) ); ?>">داشبورد کامل</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wcscw-reports' ) ); ?>">گزارش‌ها</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wcscw-wallets' ) ); ?>">کیف پول‌ها</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wcscw-rules' ) ); ?>">قوانین</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=wcscw-settings' ) ); ?>">تنظیمات</a>
			</nav>
		</div>
		<?php
	}

	/** @return array{liability:string,pending:string,active_coupons:int,expiring:string,sms_issues:int} */
	private function widget_summary(): array {
		$cached = get_transient( self::WIDGET_CACHE_KEY );
		if ( is_array( $cached ) && isset( $cached['liability'], $cached['pending'], $cached['active_coupons'], $cached['expiring'], $cached['sms_issues'] ) ) {
			return $cached;
		}
		global $wpdb;
		$cashbacks    = Database::table( 'order_cashbacks' );
		$wallets      = Database::table( 'wallets' );
		$transactions = Database::table( 'transactions' );
		$sms_logs     = Database::table( 'sms_logs' );
		$now          = current_time( 'mysql', true );
		$week_end     = gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS );
		$week_start   = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$cashback = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COALESCE(SUM(CASE WHEN status IN ('pending','pending_order_status','pending_holding_period','pending_processing') THEN cashback_amount ELSE 0 END),0) pending,
					COALESCE(SUM(CASE WHEN customer_type='guest' AND status='coupon_created' AND coupon_status='active' AND (coupon_expires_at IS NULL OR coupon_expires_at>%s) THEN 1 ELSE 0 END),0) active_coupons
				FROM $cashbacks",
				$now
			),
			ARRAY_A
		) ?: array();
		$wallet = $wpdb->get_row(
			"SELECT COALESCE(SUM(CASE WHEN status='active' THEN balance ELSE 0 END),0) liability FROM $wallets",
			ARRAY_A
		) ?: array();
		$expiry = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(remaining_amount),0) expiring FROM $transactions
				WHERE direction='credit' AND expiration_status='active' AND remaining_amount>0 AND expires_at>%s AND expires_at<=%s",
				$now,
				$week_end
			),
			ARRAY_A
		) ?: array();
		$sms = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(CASE WHEN status IN ('failed','rejected','undelivered') THEN 1 ELSE 0 END),0) issues FROM $sms_logs WHERE created_at>=%s",
				$week_start
			),
			ARRAY_A
		) ?: array();
		$summary = array(
			'liability'      => (string) ( $wallet['liability'] ?? '0' ),
			'pending'        => (string) ( $cashback['pending'] ?? '0' ),
			'active_coupons' => (int) ( $cashback['active_coupons'] ?? 0 ),
			'expiring'       => (string) ( $expiry['expiring'] ?? '0' ),
			'sms_issues'     => (int) ( $sms['issues'] ?? 0 ),
		);
		set_transient( self::WIDGET_CACHE_KEY, $summary, self::WIDGET_CACHE_TTL );
		return $summary;
	}

	public function page(): void {
		if ( ! current_user_can( 'manage_wcscw' ) ) {
			wp_die( esc_html__( 'شما اجازه دسترسی به این صفحه را ندارید.', 'wc-smart-cashback-wallet' ) );
		}
		$summary      = $this->summary();
		$trend        = $this->trend();
		$statuses     = $this->status_distribution();
		$cashbacks    = $this->recent_cashbacks();
		$transactions = $this->recent_transactions();
		$expiring     = $this->expiring_credits();
		?>
		<div class="wrap wcscw-admin wcscw-dashboard" dir="rtl">
			<header class="wcscw-admin__header">
				<div class="wcscw-admin__header-main">
					<span class="wcscw-admin__header-icon dashicons dashicons-chart-area" aria-hidden="true"></span>
					<div>
						<span class="wcscw-admin__eyebrow">مرکز پایش برنامه وفاداری</span>
						<h1>داشبورد عملکرد</h1>
						<p>نمای یکپارچه کش‌بک، کیف پول، کوپن مهمان و اعتبارهای در آستانه انقضا</p>
					</div>
				</div>
				<span class="wcscw-admin__version">نسخه <?php echo esc_html( WCSCW_VERSION ); ?></span>
			</header>

			<section class="wcscw-stat-grid wcscw-dashboard-kpis" aria-label="شاخص‌های کلیدی">
				<?php foreach ( $summary as $card ) : ?>
					<article class="wcscw-stat-card <?php echo esc_attr( $card['class'] ); ?>">
						<span><?php echo esc_html( $card['label'] ); ?></span>
						<strong><?php echo 'money' === $card['format'] ? wp_kses_post( wc_price( $card['value'] ) ) : esc_html( Persian_Date::digits( number_format_i18n( (int) $card['value'] ) ) ); ?></strong>
						<small><?php echo esc_html( $card['note'] ); ?></small>
					</article>
				<?php endforeach; ?>
			</section>

			<div class="wcscw-dashboard-grid">
				<section class="wcscw-panel wcscw-dashboard-chart-panel">
					<div class="wcscw-panel__head">
						<div>
							<span class="wcscw-section-kicker">روند مالی</span>
							<h2>عملکرد ۱۴ روز اخیر</h2>
							<p>مقایسه کش‌بک پردازش‌شده با اعتبار مصرف‌شده در کیف پول</p>
						</div>
						<div class="wcscw-chart-legend" aria-label="راهنمای نمودار">
							<span><i class="is-issued"></i>کش‌بک صادرشده</span>
							<span><i class="is-spent"></i>اعتبار مصرف‌شده</span>
						</div>
					</div>
					<?php $this->render_trend( $trend ); ?>
				</section>

				<section class="wcscw-panel wcscw-dashboard-status-panel">
					<div class="wcscw-panel__head">
						<div>
							<span class="wcscw-section-kicker">چرخه سفارش</span>
							<h2>توزیع وضعیت کش‌بک‌ها</h2>
							<p>سهم هر وضعیت از تمام رکوردهای کش‌بک</p>
						</div>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=wcscw-reports' ) ); ?>">گزارش کامل ←</a>
					</div>
					<?php $this->render_statuses( $statuses ); ?>
				</section>
			</div>

			<div class="wcscw-dashboard-grid wcscw-dashboard-grid--lists">
				<?php $this->render_cashback_list( $cashbacks ); ?>
				<?php $this->render_transaction_list( $transactions ); ?>
			</div>

			<?php $this->render_expiring_list( $expiring ); ?>
		</div>
		<?php
	}

	private function summary(): array {
		global $wpdb;
		$cashbacks    = Database::table( 'order_cashbacks' );
		$wallets      = Database::table( 'wallets' );
		$transactions = Database::table( 'transactions' );
		$rules        = Database::table( 'rules' );
		$sms_logs     = Database::table( 'sms_logs' );
		$now          = current_time( 'mysql', true );
		$month_start  = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$week_start   = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$notice_end   = gmdate( 'Y-m-d H:i:s', time() + 7 * DAY_IN_SECONDS );
		$cashback     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COALESCE(SUM(CASE WHEN status IN (" . self::PROCESSED_STATUSES . ") THEN GREATEST(cashback_amount-reversed_amount,0) ELSE 0 END),0) issued,
					COALESCE(SUM(CASE WHEN status IN ('pending','pending_order_status','pending_holding_period','pending_processing') THEN cashback_amount ELSE 0 END),0) pending,
					COALESCE(SUM(CASE WHEN customer_type='guest' AND status='coupon_created' AND coupon_status='active'
						AND (coupon_expires_at IS NULL OR coupon_expires_at>%s) THEN 1 ELSE 0 END),0) active_coupons
				FROM $cashbacks",
				$now
			),
			ARRAY_A
		);
		$wallet = $wpdb->get_row(
			"SELECT COALESCE(SUM(CASE WHEN status='active' THEN balance ELSE 0 END),0) liability,
				COALESCE(SUM(CASE WHEN status='active' THEN 1 ELSE 0 END),0) active_count
			FROM $wallets",
			ARRAY_A
		);
		$spent = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(amount),0) FROM $transactions
				WHERE direction='debit' AND status='completed' AND type='order_payment' AND created_at>=%s",
				$month_start
			)
		);
		$expiring = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(remaining_amount),0) FROM $transactions
				WHERE direction='credit' AND expiration_status='active' AND remaining_amount>0
				AND expires_at>%s AND expires_at<=%s",
				$now,
				$notice_end
			)
		);
		$active_rules = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $rules
				WHERE status='active' AND (starts_at IS NULL OR starts_at<=%s) AND (ends_at IS NULL OR ends_at>=%s)",
				$now,
				$now
			)
		);
		$sms_health = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COALESCE(SUM(CASE WHEN status IN ('failed','rejected','undelivered') THEN 1 ELSE 0 END),0) issues,
					COALESCE(SUM(CASE WHEN status IN ('queued','retrying','sending') THEN 1 ELSE 0 END),0) pending
				FROM $sms_logs WHERE created_at>=%s",
				$week_start
			),
			ARRAY_A
		);
		return array(
			array( 'label' => 'خالص کش‌بک صادرشده', 'value' => $cashback['issued'] ?? 0, 'format' => 'money', 'note' => 'پس از کسر مبالغ برگشتی', 'class' => 'wcscw-stat-card--success' ),
			array( 'label' => 'بدهی جاری کیف پول', 'value' => $wallet['liability'] ?? 0, 'format' => 'money', 'note' => Persian_Date::digits( (string) (int) ( $wallet['active_count'] ?? 0 ) ) . ' کیف پول فعال', 'class' => 'wcscw-stat-card--wallet' ),
			array( 'label' => 'مصرف کیف پول در ۳۰ روز', 'value' => $spent ?? 0, 'format' => 'money', 'note' => 'فقط پرداخت واقعی سفارش‌ها', 'class' => 'wcscw-stat-card--spent' ),
			array( 'label' => 'کش‌بک در انتظار', 'value' => $cashback['pending'] ?? 0, 'format' => 'money', 'note' => 'منتظر وضعیت سفارش یا دوره نگهداری', 'class' => 'wcscw-stat-card--warning' ),
			array( 'label' => 'کوپن مهمان فعال', 'value' => $cashback['active_coupons'] ?? 0, 'format' => 'number', 'note' => 'صادرشده، معتبر و هنوز مصرف‌نشده', 'class' => 'wcscw-stat-card--coupon' ),
			array( 'label' => 'انقضا در ۷ روز آینده', 'value' => $expiring ?? 0, 'format' => 'money', 'note' => 'مانده اعتبارهای فعال', 'class' => 'wcscw-stat-card--expiry' ),
			array( 'label' => 'قوانین فعال', 'value' => $active_rules ?? 0, 'format' => 'number', 'note' => 'قوانین فعال در بازه زمانی جاری', 'class' => 'wcscw-stat-card--rules' ),
			array( 'label' => 'پیامک نیازمند بررسی', 'value' => $sms_health['issues'] ?? 0, 'format' => 'number', 'note' => Persian_Date::digits( (string) (int) ( $sms_health['pending'] ?? 0 ) ) . ' پیام در صف یا در حال ارسال', 'class' => 'wcscw-stat-card--sms' ),
		);
	}

	private function trend(): array {
		global $wpdb;
		$cashbacks    = Database::table( 'order_cashbacks' );
		$transactions = Database::table( 'transactions' );
		$local_start  = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->modify( '-13 days' );
		$days          = array();
		$issued_cases  = array();
		$issued_params = array();
		$spent_cases   = array();
		$spent_params  = array();
		for ( $offset = 0; $offset < 14; ++$offset ) {
			$local_day = $local_start->modify( '+' . $offset . ' days' );
			[ $start, $end ] = $this->local_day_window( $local_day );
			$key             = 'day_' . $offset;
			$issued_cases[]  = "COALESCE(SUM(CASE WHEN COALESCE(processed_at,created_at)>=%s AND COALESCE(processed_at,created_at)<%s THEN GREATEST(cashback_amount-reversed_amount,0) ELSE 0 END),0) $key";
			$issued_params[] = $start;
			$issued_params[] = $end;
			$spent_cases[]   = "COALESCE(SUM(CASE WHEN created_at>=%s AND created_at<%s THEN amount ELSE 0 END),0) $key";
			$spent_params[]  = $start;
			$spent_params[]  = $end;
			$days[]          = array( 'day' => $local_day->format( 'Y-m-d' ), 'issued' => 0.0, 'spent' => 0.0 );
		}
		[ $overall_start, ] = $this->local_day_window( $local_start );
		[ , $overall_end ]  = $this->local_day_window( $local_start->modify( '+13 days' ) );
		$issued_params[]    = $overall_start;
		$issued_params[]    = $overall_end;
		$spent_params[]     = $overall_start;
		$spent_params[]     = $overall_end;
		$issued = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT ' . implode( ',', $issued_cases ) . " FROM $cashbacks
				WHERE status IN (" . self::PROCESSED_STATUSES . ')
				AND COALESCE(processed_at,created_at)>=%s AND COALESCE(processed_at,created_at)<%s',
				...$issued_params
			),
			ARRAY_A
		) ?: array();
		$spent = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT ' . implode( ',', $spent_cases ) . " FROM $transactions
				WHERE direction='debit' AND status='completed' AND type='order_payment'
				AND created_at>=%s AND created_at<%s",
				...$spent_params
			),
			ARRAY_A
		) ?: array();
		foreach ( $days as $offset => &$day ) {
			$key           = 'day_' . $offset;
			$day['issued'] = (float) ( $issued[ $key ] ?? 0 );
			$day['spent']  = (float) ( $spent[ $key ] ?? 0 );
		}
		unset( $day );
		return $days;
	}

	private function local_day_window( \DateTimeImmutable $local_day ): array {
		$utc   = new \DateTimeZone( 'UTC' );
		$start = $local_day->setTime( 0, 0 )->setTimezone( $utc );
		$end   = $local_day->modify( '+1 day' )->setTime( 0, 0 )->setTimezone( $utc );
		return array( $start->format( 'Y-m-d H:i:s' ), $end->format( 'Y-m-d H:i:s' ) );
	}

	private function status_distribution(): array {
		global $wpdb;
		$table = Database::table( 'order_cashbacks' );
		return $wpdb->get_results( "SELECT status,COUNT(*) total FROM $table GROUP BY status ORDER BY total DESC", ARRAY_A );
	}

	private function recent_cashbacks(): array {
		global $wpdb;
		$table = Database::table( 'order_cashbacks' );
		return $wpdb->get_results(
			"SELECT order_id,user_id,customer_type,cashback_amount,status,created_at
			FROM $table ORDER BY id DESC LIMIT 6",
			ARRAY_A
		);
	}

	private function recent_transactions(): array {
		global $wpdb;
		$table = Database::table( 'transactions' );
		return $wpdb->get_results(
			"SELECT id,user_id,type,direction,amount,created_at
			FROM $table WHERE status='completed' ORDER BY id DESC LIMIT 6",
			ARRAY_A
		);
	}

	private function expiring_credits(): array {
		global $wpdb;
		$table = Database::table( 'transactions' );
		$now   = current_time( 'mysql', true );
		$end   = gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,user_id,remaining_amount,expires_at
				FROM $table
				WHERE direction='credit' AND expiration_status='active' AND remaining_amount>0
				AND expires_at>%s AND expires_at<=%s
				ORDER BY expires_at ASC LIMIT 8",
				$now,
				$end
			),
			ARRAY_A
		);
	}

	private function render_trend( array $trend ): void {
		$maximum = 0.0;
		foreach ( $trend as $day ) {
			$maximum = max( $maximum, (float) $day['issued'], (float) $day['spent'] );
		}
		if ( $maximum <= 0 ) {
			$this->empty_state( 'در ۱۴ روز اخیر فعالیت مالی ثبت نشده است.' );
			return;
		}
		echo '<div class="wcscw-dashboard-chart" aria-label="نمودار عملکرد چهارده روز اخیر">';
		foreach ( $trend as $day ) {
			$issued_height = $maximum > 0 ? (int) round( (float) $day['issued'] / $maximum * 100 ) : 0;
			$spent_height  = $maximum > 0 ? (int) round( (float) $day['spent'] / $maximum * 100 ) : 0;
			$date          = Persian_Date::format_local( $day['day'], false );
			$date_parts    = explode( '/', $date );
			$short_date    = implode( '/', array_slice( $date_parts, -2 ) );
			$tooltip       = sprintf(
				'%s — کش‌بک: %s، مصرف: %s',
				$date,
				wp_strip_all_tags( wc_price( $day['issued'] ) ),
				wp_strip_all_tags( wc_price( $day['spent'] ) )
			);
			echo '<div class="wcscw-chart-day" title="' . esc_attr( $tooltip ) . '"><div class="wcscw-chart-bars"><i class="wcscw-chart-bar is-issued" style="height:' . esc_attr( (string) $issued_height ) . '%"></i><i class="wcscw-chart-bar is-spent" style="height:' . esc_attr( (string) $spent_height ) . '%"></i></div><small>' . esc_html( $short_date ) . '</small></div>';
		}
		echo '</div>';
	}

	private function render_statuses( array $statuses ): void {
		$total = array_sum( array_map( static fn( array $row ): int => (int) $row['total'], $statuses ) );
		if ( 0 === $total ) {
			$this->empty_state( 'هنوز رکورد کش‌بکی ثبت نشده است.' );
			return;
		}
		echo '<div class="wcscw-status-chart">';
		foreach ( $statuses as $row ) {
			$count   = (int) $row['total'];
			$percent = (int) round( $count / $total * 100 );
			echo '<div class="wcscw-status-chart__row"><div><span>' . esc_html( $this->cashback_status_label( (string) $row['status'] ) ) . '</span><strong>' . esc_html( Persian_Date::digits( number_format_i18n( $count ) ) ) . '</strong></div><span class="wcscw-status-chart__track"><i style="width:' . esc_attr( (string) $percent ) . '%"></i></span><small>' . esc_html( Persian_Date::digits( (string) $percent ) ) . '٪</small></div>';
		}
		echo '</div>';
	}

	private function render_cashback_list( array $rows ): void {
		echo '<section class="wcscw-panel wcscw-dashboard-list"><div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">فعالیت سفارش</span><h2>آخرین کش‌بک‌ها</h2><p>جدیدترین محاسبه‌های ثبت‌شده برای سفارش‌ها</p></div><a href="' . esc_url( admin_url( 'admin.php?page=wcscw-reports' ) ) . '">مرکز گزارش‌ها ←</a></div>';
		if ( ! $rows ) {
			$this->empty_state( 'هنوز کش‌بکی ثبت نشده است.' );
			echo '</section>';
			return;
		}
		echo '<div class="wcscw-table-wrap"><table class="widefat striped wcscw-table"><thead><tr><th>سفارش</th><th>مشتری</th><th>مبلغ</th><th>وضعیت</th><th>تاریخ</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$order      = wc_get_order( (int) $row['order_id'] );
			$order_link = $order ? $order->get_edit_order_url() : '';
			$user       = ! empty( $row['user_id'] ) ? get_userdata( (int) $row['user_id'] ) : false;
			$customer   = $user ? $user->display_name : ( 'guest' === $row['customer_type'] ? 'مشتری مهمان' : 'کاربر حذف‌شده' );
			echo '<tr><td>' . ( $order_link ? '<a href="' . esc_url( $order_link ) . '">#' . esc_html( (string) $row['order_id'] ) . '</a>' : '#' . esc_html( (string) $row['order_id'] ) ) . '</td><td>' . esc_html( $customer ) . '</td><td class="is-credit">' . wp_kses_post( wc_price( $row['cashback_amount'] ) ) . '</td><td><span class="wcscw-status-pill">' . esc_html( $this->cashback_status_label( (string) $row['status'] ) ) . '</span></td><td><small>' . esc_html( Persian_Date::from_gmt( (string) $row['created_at'] ) ) . '</small></td></tr>';
		}
		echo '</tbody></table></div></section>';
	}

	private function render_transaction_list( array $rows ): void {
		echo '<section class="wcscw-panel wcscw-dashboard-list"><div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">دفترکل کیف پول</span><h2>آخرین تراکنش‌های کیف پول</h2><p>آخرین واریزها و برداشت‌های ثبت‌شده</p></div><a href="' . esc_url( admin_url( 'admin.php?page=wcscw-transactions' ) ) . '">مشاهده همه ←</a></div>';
		if ( ! $rows ) {
			$this->empty_state( 'هنوز تراکنشی ثبت نشده است.' );
			echo '</section>';
			return;
		}
		echo '<div class="wcscw-table-wrap"><table class="widefat striped wcscw-table"><thead><tr><th>کاربر</th><th>رویداد</th><th>مبلغ</th><th>تاریخ</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$user      = get_userdata( (int) $row['user_id'] );
			$user_name = $user ? $user->display_name : 'کاربر حذف‌شده';
			$class     = 'credit' === $row['direction'] ? 'is-credit' : 'is-debit';
			$sign      = 'credit' === $row['direction'] ? '+' : '−';
			echo '<tr><td><a href="' . esc_url( admin_url( 'user-edit.php?user_id=' . (int) $row['user_id'] ) ) . '">' . esc_html( $user_name ) . '</a></td><td>' . esc_html( $this->transaction_type_label( (string) $row['type'] ) ) . '</td><td class="' . esc_attr( $class ) . '">' . esc_html( $sign ) . ' ' . wp_kses_post( wc_price( $row['amount'] ) ) . '</td><td><small>' . esc_html( Persian_Date::from_gmt( (string) $row['created_at'] ) ) . '</small></td></tr>';
		}
		echo '</tbody></table></div></section>';
	}

	private function render_expiring_list( array $rows ): void {
		echo '<section class="wcscw-panel wcscw-dashboard-list wcscw-dashboard-expiring"><div class="wcscw-panel__head"><div><span class="wcscw-section-kicker">اقدام پیشنهادی</span><h2>اعتبارهای نزدیک به انقضا</h2><p>اعتبارهای دارای مانده که حداکثر تا ۳۰ روز آینده منقضی می‌شوند</p></div><a href="' . esc_url( admin_url( 'admin.php?page=wcscw-wallet-expiry' ) ) . '">گزارش انقضا ←</a></div>';
		if ( ! $rows ) {
			$this->empty_state( 'در ۳۰ روز آینده اعتبار فعالی منقضی نمی‌شود.' );
			echo '</section>';
			return;
		}
		echo '<div class="wcscw-expiry-list">';
		foreach ( $rows as $row ) {
			$user      = get_userdata( (int) $row['user_id'] );
			$user_name = $user ? $user->display_name : 'کاربر حذف‌شده';
			echo '<article><span class="dashicons dashicons-clock" aria-hidden="true"></span><div><strong>' . esc_html( $user_name ) . '</strong><small>تراکنش #' . esc_html( Persian_Date::digits( (string) $row['id'] ) ) . ' · انقضا ' . esc_html( Persian_Date::from_gmt( (string) $row['expires_at'] ) ) . '</small></div><b>' . wp_kses_post( wc_price( $row['remaining_amount'] ) ) . '</b></article>';
		}
		echo '</div></section>';
	}

	private function cashback_status_label( string $status ): string {
		return array(
			'pending'                => 'در انتظار',
			'pending_order_status'   => 'منتظر وضعیت سفارش',
			'pending_holding_period' => 'در دوره نگهداری',
			'pending_processing'     => 'در حال پردازش',
			'credited'               => 'واریز به کیف پول',
			'coupon_created'         => 'کوپن مهمان صادرشده',
			'partially_reversed'     => 'برگشت جزئی',
			'reversed'               => 'برگشت کامل',
			'expired'                => 'منقضی‌شده',
			'cancelled'              => 'لغوشده',
			'failed'                 => 'ناموفق',
		)[ $status ] ?? $status;
	}

	private function transaction_type_label( string $type ): string {
		return array(
			'cashback_credit'  => 'واریز کش‌بک',
			'wallet_debit'     => 'برداشت کیف پول',
			'order_payment'    => 'پرداخت سفارش',
			'refund_credit'    => 'بازگشت وجه',
			'refund_reversal'  => 'اصلاح بازگشت',
			'expiration'       => 'انقضای اعتبار',
			'manual_credit'    => 'افزایش دستی',
			'manual_debit'     => 'کاهش دستی',
		)[ $type ] ?? $type;
	}

	private function empty_state( string $message ): void {
		echo '<div class="wcscw-dashboard-empty"><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span><p>' . esc_html( $message ) . '</p></div>';
	}
}
