<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Wallet;

use WC_Payment_Gateway;
use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Message_Registry;

final class Payment_Gateway extends WC_Payment_Gateway {
	private Balance_Service $wallet;

	public function __construct() {
		$this->id                 = 'wcscw_wallet';
		$this->method_title       = __( 'اعتبار کیف پول', 'wc-smart-cashback-wallet' );
		$this->method_description = __( 'پرداخت کامل مبلغ سفارش با موجودی قابل استفاده کیف پول.', 'wc-smart-cashback-wallet' );
		$this->has_fields         = false;
		$this->supports           = array( 'products', 'refunds' );
		$this->init_form_fields();
		$this->init_settings();
		$this->title       = $this->get_option( 'title', __( 'پرداخت با اعتبار کیف پول', 'wc-smart-cashback-wallet' ) );
		$this->enabled     = $this->get_option( 'enabled', 'yes' );
		$this->wallet      = new Balance_Service();
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled' => array( 'title' => __( 'فعال‌سازی', 'wc-smart-cashback-wallet' ), 'type' => 'checkbox', 'default' => 'yes' ),
			'title' => array( 'title' => __( 'عنوان روش پرداخت', 'wc-smart-cashback-wallet' ), 'type' => 'text', 'default' => __( 'پرداخت با اعتبار کیف پول', 'wc-smart-cashback-wallet' ) ),
		);
	}

	public function is_available(): bool {
		if ( 'yes' === Settings::get( 'allow_partial_payment' ) || 'yes' !== Settings::get( 'wallet_enabled' ) || ! parent::is_available() || ! is_user_logged_in() || ! WC()->cart ) {
			return false;
		}
		if ( 'yes' !== Settings::get( 'wallet_allow_coupons' ) && WC()->cart->get_applied_coupons() ) {
			return false;
		}
		if ( 'yes' !== Settings::get( 'wallet_include_shipping' ) && Money::units( Money::add( WC()->cart->get_shipping_total(), WC()->cart->get_shipping_tax() ) ) > 0 ) {
			return false;
		}
		if ( 'yes' !== Settings::get( 'wallet_include_tax' ) && Money::units( WC()->cart->get_total_tax() ) > 0 ) {
			return false;
		}
		$balance         = Money::units( $this->wallet->balance( get_current_user_id() ) );
		$total           = Money::units( WC()->cart->get_total( 'edit' ) );
		$minimum         = Money::units( Settings::get( 'wallet_minimum_spend', '0' ) );
		$maximum_percent = max( 0, min( 100, (int) Settings::get( 'wallet_maximum_percent', 100 ) ) );
		return $balance >= max( $total, $minimum ) && 100 === $maximum_percent;
	}

	public function payment_fields(): void {
		echo '<div class="wcscw-ui wcscw-payment-balance" dir="rtl"><span>' . esc_html( Message_Registry::get( 'wallet_gateway_balance_label' ) ) . '</span><strong>' . wp_kses_post( wc_price( $this->wallet->balance( get_current_user_id() ) ) ) . '</strong></div>';
	}

	public function process_payment( $order_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order || (int) $order->get_user_id() !== get_current_user_id() ) {
			wc_add_notice( Message_Registry::get( 'wallet_gateway_invalid_request' ), 'error' );
			return array( 'result' => 'failure' );
		}
		try {
			$transaction = $this->wallet->debit( get_current_user_id(), (string) $order->get_total(), 'wallet:payment:order:' . $order_id, array( 'order_id' => $order_id, 'type' => 'order_payment', 'currency' => $order->get_currency() ) );
			$order->update_meta_data( '_wcscw_wallet_payment_amount', $order->get_total() );
			$order->update_meta_data( '_wcscw_wallet_transaction_id', $transaction );
			$order->payment_complete( (string) $transaction );
			$order->save();
			WC()->cart->empty_cart();
			return array( 'result' => 'success', 'redirect' => $this->get_return_url( $order ) );
		} catch ( \Throwable $error ) {
			wc_add_notice( Message_Registry::get( 'wallet_gateway_failed' ), 'error' );
			return array( 'result' => 'failure' );
		}
	}

	public function process_refund( $order_id, $amount = null, $reason = '' ): bool|\WP_Error {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_user_id() || ! $amount ) {
			return new \WP_Error( 'wcscw_invalid_refund', Message_Registry::get( 'wallet_gateway_refund_invalid' ) );
		}
		try {
			$this->wallet->credit( (int) $order->get_user_id(), (string) $amount, 'wallet:refund:order:' . $order_id . ':' . md5( (string) $amount . $reason ), array( 'order_id' => $order_id, 'type' => 'refund_credit', 'description' => $reason ) );
			return true;
		} catch ( \Throwable $error ) {
			return new \WP_Error( 'wcscw_refund_failed', $error->getMessage() );
		}
	}
}
