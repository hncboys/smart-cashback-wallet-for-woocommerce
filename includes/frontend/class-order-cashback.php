<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Frontend;

use SaeedGholami\WCSmartCashback\Cashback\Order_Processor;
use SaeedGholami\WCSmartCashback\Public_Api\View_Service;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Coupon\Guest_Coupon_Link;
use SaeedGholami\WCSmartCashback\Message_Registry;
use SaeedGholami\WCSmartCashback\Money;

final class Order_Cashback {
	private static bool $rendered = false;

	public function __construct( private readonly View_Service $views, private readonly ?Order_Processor $processor = null ) {}

	public function register(): void {
		add_shortcode( 'wcscw_order_cashback', array( $this, 'shortcode' ) );
		add_action( 'woocommerce_thankyou', array( $this, 'thankyou' ), 30 );
		add_action( 'wp_ajax_wcscw_order_cashback_status', array( $this, 'poll' ) );
		add_action( 'wp_ajax_nopriv_wcscw_order_cashback_status', array( $this, 'poll' ) );
	}

	public function thankyou( int $order_id ): void {
		if ( 'yes' !== Settings::get( 'display_thankyou', 'yes' ) || self::$rendered ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$key = sanitize_text_field( (string) wp_unslash( $_GET['key'] ?? '' ) );
		echo $this->render( $order, $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public function shortcode( array $attributes = array() ): string {
		if ( self::$rendered ) {
			return '';
		}
		$attributes = shortcode_atts( array( 'order_id' => 0, 'order_key' => '' ), $attributes, 'wcscw_order_cashback' );
		$order_id = absint( $attributes['order_id'] );
		$key = sanitize_text_field( (string) $attributes['order_key'] );
		if ( ! $order_id && function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			$order_id = absint( get_query_var( 'order-received' ) );
			$key = sanitize_text_field( (string) wp_unslash( $_GET['key'] ?? $key ) );
		}
		$order = $order_id ? wc_get_order( $order_id ) : false;
		return $order ? $this->render( $order, $key ) : $this->message( Message_Registry::get( 'order_not_found' ), 'error' );
	}

	public function poll(): void {
		$this->private_cache_headers();
		check_ajax_referer( 'wcscw_order_cashback', 'nonce' );
		$order = wc_get_order( absint( $_POST['order_id'] ?? 0 ) );
		$key = sanitize_text_field( wp_unslash( $_POST['order_key'] ?? '' ) );
		if ( ! $order || ! $this->views->can_view_order_cashback( $order, array( 'order_key' => $key ) ) ) {
			wp_send_json_error( array( 'message' => Message_Registry::get( 'order_access_denied' ) ), 403 );
		}
		wp_send_json_success( array( 'html' => $this->render( $order, $key, false ), 'status' => $this->views->get_order_cashback_view( $order )['status'] ) );
	}

	private function render( \WC_Order $order, string $key, bool $mark_rendered = true ): string {
		$this->private_cache_headers();
		if ( ! $this->views->can_view_order_cashback( $order, array( 'order_key' => $key ) ) ) {
			return $this->message( Message_Registry::get( 'order_access_denied' ), 'error' );
		}
		$view = $this->views->get_order_cashback_view( $order );
		if ( 'no_cashback' === $view['status'] && $order->has_status( array( 'on-hold', 'processing', 'completed' ) ) && $this->processor ) {
			$this->processor->prepare( $order );
			$view = $this->views->get_order_cashback_view( $order );
		}
		if ( $mark_rendered ) {
			self::$rendered = true;
		}
		$coupon_id = absint( $order->get_meta( '_wcscw_guest_coupon_id' ) );
		$coupon = $coupon_id ? new \WC_Coupon( $coupon_id ) : null;
		$qr_url = $coupon && $coupon->get_id() ? ( new Guest_Coupon_Link() )->signed_url( $coupon ) : '';
		$pending = in_array( $view['status'], array( 'pending', 'processing', 'pending_order_status', 'pending_processing', 'pending_activation', 'pending_holding_period' ), true );
		$labels = array(
			'credited' => Message_Registry::get( 'order_status_credited' ),
			'coupon_created' => Message_Registry::get( 'order_status_coupon_created' ),
			'used' => Message_Registry::get( 'order_status_used' ),
			'expired' => Message_Registry::get( 'order_status_expired' ),
			'reversed' => Message_Registry::get( 'order_status_reversed' ),
			'failed' => Message_Registry::get( 'order_status_failed' ),
			'no_cashback' => Message_Registry::get( 'order_status_no_cashback' ),
			'pending' => Message_Registry::get( 'order_status_pending' ),
			'processing' => Message_Registry::get( 'order_status_pending' ),
			'pending_order_status' => Message_Registry::get( 'order_status_waiting' ),
			'pending_processing' => Message_Registry::get( 'order_status_finalizing' ),
			'pending_activation' => Message_Registry::get( 'order_status_finalizing' ),
			'pending_holding_period' => Message_Registry::get( 'order_status_holding' ),
		);
		$message_key = '';
		if ( Money::units( $view['amount'] ) > 0 && ! in_array( $view['status'], array( 'failed', 'reversed', 'expired', 'cancelled' ), true ) ) {
			if ( 'member' === $view['customer_type'] ) {
				$message_key = 'credited' === $view['status'] ? 'order_credited' : 'order_member_awarded';
			} else {
				$message_key = 'coupon_created' === $view['status'] ? 'order_coupon_created' : 'order_guest_awarded_pending';
			}
		}
		$order_message = $message_key ? Message_Registry::render(
			$message_key,
			array(
				'cashback_amount' => wp_strip_all_tags( wc_price( $view['amount'], array( 'currency' => $view['currency'] ) ) ),
				'required_order_status' => wc_get_order_status_name( $view['required_status'] ?? '' ),
				'order_number' => $view['order_number'],
				'wallet_balance' => wp_strip_all_tags( wc_price( $view['wallet_balance'] ?? '0', array( 'currency' => $view['currency'] ) ) ),
				'coupon_code' => $view['coupon_code'],
				'coupon_expiry' => $view['coupon_expires_at'],
			),
			true
		) : '';
		ob_start();
		?>
		<section class="wcscw-ui wcscw-order-result <?php echo $pending ? 'is-pending' : ''; ?>" dir="rtl"
			data-wcscw-order-result
			data-order-id="<?php echo esc_attr( (string) $order->get_id() ); ?>"
			data-order-key="<?php echo esc_attr( $key ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( 'wcscw_order_cashback' ) ); ?>"
			data-poll="<?php echo $pending ? '1' : '0'; ?>">
			<header><span aria-hidden="true">✦</span><div><small><?php echo esc_html( Message_Registry::get( 'order_number_label' ) ); ?> #<?php echo esc_html( (string) $view['order_number'] ); ?></small><h2><?php echo esc_html( $labels[ $view['status'] ] ?? Message_Registry::get( 'order_status_default' ) ); ?></h2></div></header>
			<?php if ( $order_message ) : ?><div class="wcscw-order-result__message"><?php echo \SaeedGholami\WCSmartCashback\Safe_Message_Html::sanitize( $order_message ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Restricted formatting allowlist. ?></div><?php endif; ?>
			<?php if ( Money::units( $view['amount'] ) > 0 ) : ?>
				<div class="wcscw-order-result__amount"><span><?php echo esc_html( Message_Registry::get( 'order_amount_label' ) ); ?></span><strong><?php echo wp_kses_post( wc_price( $view['amount'], array( 'currency' => $view['currency'] ) ) ); ?></strong></div>
				<?php if ( ! empty( $view['expiry']['label'] ) ) : ?><p class="wcscw-order-result__expiry"><?php echo esc_html( $view['expiry']['label'] ); ?></p><?php endif; ?>
			<?php endif; ?>
			<?php if ( 'member' === $view['customer_type'] && 'credited' === $view['status'] ) : ?>
				<p><?php echo esc_html( Message_Registry::get( 'order_wallet_balance_label' ) ); ?> <strong><?php echo wp_kses_post( wc_price( $view['wallet_balance'], array( 'currency' => $view['currency'] ) ) ); ?></strong></p>
				<div class="wcscw-order-result__actions"><a class="wcscw-ui__button" href="<?php echo esc_url( wc_get_account_endpoint_url( 'wallet' ) ); ?>"><?php echo esc_html( Message_Registry::get( 'order_wallet_link' ) ); ?></a><a href="<?php echo esc_url( wc_get_account_endpoint_url( 'wallet-transactions' ) ); ?>"><?php echo esc_html( Message_Registry::get( 'order_transactions_link' ) ); ?></a></div>
			<?php endif; ?>
			<?php if ( $view['coupon_code'] && ! in_array( $view['status'], array( 'expired', 'reversed' ), true ) ) : ?>
				<div class="wcscw-order-result__coupon"><span><?php echo esc_html( Message_Registry::get( 'order_coupon_title' ) ); ?></span><code data-wcscw-copy-value><?php echo esc_html( $view['coupon_code'] ); ?></code><button type="button" data-wcscw-copy-coupon><?php echo esc_html( Message_Registry::get( 'order_coupon_copy' ) ); ?></button></div>
				<p class="wcscw-order-result__save-coupon"><?php echo esc_html( Message_Registry::get( 'order_coupon_save' ) ); ?></p>
				<?php if ( $qr_url ) : ?><div class="wcscw-order-result__qr"><canvas width="160" height="160" data-wcscw-qr="<?php echo esc_attr( $qr_url ); ?>" aria-label="<?php echo esc_attr( Message_Registry::get( 'order_coupon_qr_label' ) ); ?>"></canvas><small><?php echo esc_html( Message_Registry::get( 'order_coupon_qr_note' ) ); ?></small></div><?php endif; ?>
				<?php if ( (float) $view['minimum_amount'] > 0 ) : ?><p><?php echo esc_html( Message_Registry::get( 'order_coupon_minimum_label' ) ); ?> <?php echo wp_kses_post( wc_price( $view['minimum_amount'], array( 'currency' => $view['currency'] ) ) ); ?></p><?php endif; ?>
				<p class="wcscw-order-result__privacy"><?php echo esc_html( Message_Registry::get( 'order_coupon_privacy' ) ); ?></p>
			<?php endif; ?>
			<?php if ( $pending ) : ?><p class="wcscw-order-result__status" aria-live="polite"><?php echo esc_html( Message_Registry::get( 'order_polling' ) ); ?></p><?php endif; ?>
			<?php if ( 'pending_order_status' === $view['status'] && ! empty( $view['required_status'] ) ) : ?>
				<p class="wcscw-order-result__hint"><?php echo esc_html( Message_Registry::render( 'order_pending_status_hint', array( 'required_order_status' => wc_get_order_status_name( $view['required_status'] ) ) ) ); ?></p>
			<?php endif; ?>
			<?php if ( 'pending_holding_period' === $view['status'] && ! empty( $view['available_at'] ) ) : ?>
				<p class="wcscw-order-result__hint"><?php echo esc_html( Message_Registry::render( 'order_holding_hint', array( 'available_at' => get_date_from_gmt( $view['available_at'] ) ) ) ); ?></p>
			<?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	private function private_cache_headers(): void {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
		}
	}

	private function message( string $message, string $type ): string {
		return '<div class="wcscw-ui wcscw-order-result is-' . esc_attr( $type ) . '" dir="rtl"><p>' . esc_html( $message ) . '</p></div>';
	}
}
