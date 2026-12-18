<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Admin;

use SaeedGholami\WCSmartCashback\Cashback\Order_Processor;
use SaeedGholami\WCSmartCashback\Coupon\Guest_Coupon;
use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Wallet\Balance_Service;

final class Order_Actions {
	public function __construct(
		private readonly Order_Processor $processor,
		private readonly Balance_Service $wallet,
		private readonly Guest_Coupon $guest_coupon
	) {}

	public function register(): void {
		add_action( 'admin_post_wcscw_order_action', array( $this, 'handle' ) );
	}

	public static function url( int $order_id, string $operation ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=wcscw_order_action&order_id=' . $order_id . '&operation=' . $operation ),
			'wcscw_order_action_' . $order_id . '_' . $operation
		);
	}

	public static function button( int $order_id, string $operation, string $label, string $confirm = '' ): string {
		$form_id = 'wcscw-order-action-' . $order_id . '-' . sanitize_html_class( $operation );
		$confirmation = $confirm ? ' onclick="return confirm(\'' . esc_js( $confirm ) . '\')"' : '';
		return '<button class="button" type="submit" form="' . esc_attr( $form_id ) . '"' . $confirmation . '>' . esc_html( $label ) . '</button>';
	}

	public static function form( int $order_id, string $operation ): string {
		$form_id = 'wcscw-order-action-' . $order_id . '-' . sanitize_html_class( $operation );
		return '<form id="' . esc_attr( $form_id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="wcscw-external-action-form">' .
			'<input type="hidden" name="action" value="wcscw_order_action">' .
			'<input type="hidden" name="order_id" value="' . esc_attr( (string) $order_id ) . '">' .
			'<input type="hidden" name="operation" value="' . esc_attr( $operation ) . '">' .
			'<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'wcscw_order_action_' . $order_id . '_' . $operation ) ) . '">' .
			'</form>';
	}

	public function handle(): void {
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			wp_die( 'روش درخواست معتبر نیست.', 405 );
		}
		$order_id = absint( $_POST['order_id'] ?? 0 );
		$operation = sanitize_key( $_POST['operation'] ?? '' );
		check_admin_referer( 'wcscw_order_action_' . $order_id . '_' . $operation );
		$capability = in_array( $operation, array( 'cancel', 'recalculate' ), true ) ? 'manage_wcscw_wallets' : 'manage_woocommerce';
		if ( ! current_user_can( $capability ) ) {
			wp_die( 'دسترسی کافی نیست.' );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( 'سفارش پیدا نشد.', 404 );
		}
		global $wpdb;
		$lock_name = 'wcscw_order_' . $order_id;
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,10)', $lock_name ) ) ) {
			wp_die( 'عملیات دیگری برای این سفارش در حال اجراست؛ دوباره تلاش کنید.', 409 );
		}
		$status  = 'success';
		$message = 'عملیات با موفقیت انجام شد.';
		try {
			$table = Database::table( 'order_cashbacks' );
			$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE order_id=%d", $order_id ), ARRAY_A );
			if ( ! $row && 'recalculate' !== $operation ) {
				throw new \RuntimeException( 'رکورد کش‌بک سفارش پیدا نشد.' );
			}
			if ( ! $row ) {
				$this->processor->create_pending_snapshot( $order );
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE order_id=%d", $order_id ), ARRAY_A );
				if ( ! $row ) {
					throw new \RuntimeException( 'این سفارش طبق قوانین فعلی واجد کش‌بک نیست یا محاسبه آن ناموفق بود.' );
				}
				if ( 'failed' === $row['status'] ) {
					throw new \RuntimeException( 'محاسبه ثبت شد اما واریز کیف پول ناموفق بود؛ وضعیت دیتابیس را بررسی کنید.' );
				}
			} else {
				match ( $operation ) {
					'create_coupon' => $this->create_coupon( $order, $row ),
					'invalidate_coupon' => $this->invalidate_coupon( $order, $row ),
					'regenerate_coupon' => $this->regenerate_coupon( $order, $row ),
					'extend_coupon' => $this->extend_coupon( $row ),
					'repair_coupon' => $this->repair_coupon( $order, $row ),
					'resend_email' => $this->resend_email( $order, $row ),
					'recalculate' => $this->recalculate( $order ),
					'cancel' => $this->cancel( $order, $row ),
					default => throw new \RuntimeException( 'عملیات انتخاب‌شده معتبر نیست.' ),
				};
			}
			$order->add_order_note( 'عملیات مدیریتی کش‌بک «' . sanitize_text_field( $operation ) . '» توسط مدیر اجرا شد.' );
			$order->save();
		} catch ( \Throwable $error ) {
			$status  = 'error';
			$message = $error->getMessage();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
		$this->redirect( $order_id, $status, $message );
	}

	private function create_coupon( \WC_Order $order, array $row ): void {
		if ( $order->get_user_id() || $row['coupon_id'] ) {
			throw new \RuntimeException( 'این سفارش مهمان نیست یا قبلاً کوپن دارد.' );
		}
		$coupon = $this->guest_coupon->create( $order, (string) $row['cashback_amount'], (int) $row['id'] );
		$this->save_coupon( $row, $coupon );
	}

	private function invalidate_coupon( \WC_Order $order, array $row ): void {
		$coupon = $this->coupon( $row );
		if ( $coupon->get_usage_count() > 0 ) {
			throw new \RuntimeException( 'کوپن مصرف‌شده را نمی‌توان باطل کرد.' );
		}
		$coupon->set_status( 'draft' );
		$coupon->save();
		global $wpdb;
		$wpdb->update( Database::table( 'order_cashbacks' ), array( 'coupon_status' => 'voided', 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $row['id'] ) );
	}

	private function regenerate_coupon( \WC_Order $order, array $row ): void {
		if ( 'voided' !== $row['coupon_status'] ) {
			throw new \RuntimeException( 'ابتدا کوپن قبلی را باطل کنید.' );
		}
		$order->delete_meta_data( '_wcscw_guest_coupon_id' );
		$order->delete_meta_data( '_wcscw_guest_coupon_code' );
		$order->save();
		$coupon = $this->guest_coupon->create( $order, (string) $row['cashback_amount'], (int) $row['id'] );
		$this->save_coupon( $row, $coupon );
	}

	private function extend_coupon( array $row ): void {
		$coupon = $this->coupon( $row );
		if ( $coupon->get_usage_count() > 0 ) {
			throw new \RuntimeException( 'کوپن مصرف‌شده قابل تمدید نیست.' );
		}
		$days = max( 1, absint( Settings::get( 'guest_coupon_expiry_days', 30 ) ) );
		$expires = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) )->modify( '+' . $days . ' days' );
		$coupon->set_date_expires( $expires->getTimestamp() );
		$coupon->save();
		global $wpdb;
		$wpdb->update( Database::table( 'order_cashbacks' ), array( 'coupon_expires_at' => $expires->format( 'Y-m-d H:i:s' ), 'coupon_status' => 'active', 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $row['id'] ) );
	}

	private function repair_coupon( \WC_Order $order, array $row ): void {
		$coupon = $this->coupon( $row );
		if ( absint( $coupon->get_meta( '_wcscw_source_order_id' ) ) !== $order->get_id() ) {
			throw new \RuntimeException( 'مالکیت کوپن با سفارش تطبیق ندارد و تعمیر امن ممکن نیست.' );
		}
		$order->update_meta_data( '_wcscw_guest_coupon_id', $coupon->get_id() );
		$order->update_meta_data( '_wcscw_guest_coupon_code', $coupon->get_code() );
		$order->save();
	}

	private function resend_email( \WC_Order $order, array $row ): void {
		$key = 'wcscw_email_resend_' . get_current_user_id() . '_' . $order->get_id();
		if ( get_transient( $key ) ) {
			throw new \RuntimeException( 'این ایمیل به‌تازگی ارسال شده است.' );
		}
		$code = (string) $row['coupon_code'];
		if ( ! $order->get_billing_email() || ! $code ) {
			throw new \RuntimeException( 'ایمیل یا کد کوپن سفارش موجود نیست.' );
		}
		$subject = 'کد کش‌بک سفارش ' . $order->get_order_number();
		$message = sprintf( "%s عزیز،\nکد تخفیف کش‌بک شما: %s\n%s", $order->get_formatted_billing_full_name(), $code, home_url( '/' ) );
		if ( ! wp_mail( $order->get_billing_email(), $subject, $message ) ) {
			throw new \RuntimeException( 'ارسال ایمیل ناموفق بود.' );
		}
		set_transient( $key, '1', MINUTE_IN_SECONDS );
	}

	private function recalculate( \WC_Order $order ): void {
		if ( ! $this->processor->recalculate( $order ) ) {
			throw new \RuntimeException( 'فقط رکورد پرداخت‌نشده و بدون کوپن قابل محاسبه مجدد است.' );
		}
	}

	private function cancel( \WC_Order $order, array $row ): void {
		if ( in_array( $row['status'], array( 'cancelled', 'reversed' ), true ) ) {
			return;
		}
		$remaining = Money::decimal( max( 0, Money::units( $row['cashback_amount'] ) - Money::units( $row['reversed_amount'] ) ) );
		if ( $row['wallet_transaction_id'] && $row['user_id'] && Money::units( $remaining ) > 0 ) {
			$this->wallet->debit(
				(int) $row['user_id'],
				$remaining,
				'cashback-admin-cancel-' . $row['id'],
				array( 'order_id' => $order->get_id(), 'type' => 'refund_reversal', 'parent_transaction_id' => $row['wallet_transaction_id'], 'source' => 'admin' )
			);
		}
		if ( $row['coupon_id'] ) {
			$coupon = $this->coupon( $row );
			if ( $coupon->get_usage_count() > 0 ) {
				throw new \RuntimeException( 'کوپن قبلاً مصرف شده و لغو خودکار امن نیست.' );
			}
			$coupon->set_status( 'draft' );
			$coupon->save();
		}
		global $wpdb;
		$wpdb->update( Database::table( 'order_cashbacks' ), array( 'status' => 'cancelled', 'coupon_status' => $row['coupon_id'] ? 'voided' : $row['coupon_status'], 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $row['id'] ) );
	}

	private function coupon( array $row ): \WC_Coupon {
		$coupon = $row['coupon_id'] ? new \WC_Coupon( (int) $row['coupon_id'] ) : null;
		if ( ! $coupon || ! $coupon->get_id() || 'yes' !== $coupon->get_meta( '_wcscw_guest_cashback' ) ) {
			throw new \RuntimeException( 'کوپن کش‌بک معتبر پیدا نشد.' );
		}
		return $coupon;
	}

	private function save_coupon( array $row, \WC_Coupon $coupon ): void {
		global $wpdb;
		$expires = $coupon->get_date_expires();
		$wpdb->update(
			Database::table( 'order_cashbacks' ),
			array( 'coupon_id' => $coupon->get_id(), 'coupon_code' => $coupon->get_code(), 'coupon_status' => 'active', 'status' => 'coupon_created', 'coupon_issued_at' => current_time( 'mysql', true ), 'coupon_expires_at' => $expires ? gmdate( 'Y-m-d H:i:s', $expires->getTimestamp() ) : null, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $row['id'] )
		);
	}

	private function redirect( int $order_id, string $status, string $message ): never {
		$order = wc_get_order( $order_id );
		$base = $order && method_exists( $order, 'get_edit_order_url' ) ? $order->get_edit_order_url() : admin_url( 'post.php?post=' . $order_id . '&action=edit' );
		$url = add_query_arg( array( 'wcscw_result' => $status, 'wcscw_message' => $message ), $base );
		wp_safe_redirect( $url );
		exit;
	}
}
