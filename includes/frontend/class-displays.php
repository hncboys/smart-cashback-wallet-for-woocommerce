<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Frontend;

use SaeedGholami\WCSmartCashback\Cashback\Order_Processor;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Logger;
use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Message_Registry;
use SaeedGholami\WCSmartCashback\Wallet\Balance_Service;
use SaeedGholami\WCSmartCashback\Public_Api\View_Service;

final class Displays {
	private bool $checkout_estimate_rendered = false;

	public function __construct(
		private readonly Order_Processor $processor,
		private readonly Balance_Service $wallet,
		private readonly View_Service $views
	) {}

	public function register(): void {
		$priority = max( 1, min( 100, absint( Settings::get( 'product_notice_priority', 25 ) ) ) );
		$hooks = array(
			'before_title' => 'woocommerce_single_product_summary',
			'after_title' => 'woocommerce_single_product_summary',
			'after_price' => 'woocommerce_single_product_summary',
			'before_add_to_cart' => 'woocommerce_before_add_to_cart_form',
			'after_add_to_cart' => 'woocommerce_after_add_to_cart_form',
		);
		$position = (string) Settings::get( 'product_notice_position', 'after_price' );
		add_action( $hooks[ $position ] ?? $hooks['after_price'], array( $this, 'product' ), $priority );
		add_action( 'woocommerce_cart_totals_before_order_total', array( $this, 'cart_row' ) );
		add_action( 'woocommerce_review_order_before_order_total', array( $this, 'cart_row' ) );
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'checkout_estimate_fallback' ), 5 );
		add_action( 'woocommerce_thankyou', array( $this, 'thankyou' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_coupon' ) );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'email_coupon' ), 20, 4 );
		add_shortcode( 'wcscw_cashback_estimate', array( $this, 'estimate_shortcode' ) );
		add_shortcode( 'wcscw_product_cashback', array( $this, 'product_shortcode' ) );
		add_filter( 'woocommerce_available_variation', array( $this, 'variation_data' ), 20, 3 );
		add_action( 'wp_ajax_wcscw_cart_cashback_estimate', array( $this, 'cart_estimate_ajax' ) );
		add_action( 'wp_ajax_nopriv_wcscw_cart_cashback_estimate', array( $this, 'cart_estimate_ajax' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
	}

	public function product(): void {
		global $product;
		if ( 'yes' !== Settings::get( 'display_product_estimate' ) || ! $product || ! $this->should_render_product_notice() ) {
			if ( 'yes' === Settings::get( 'product_notice_debug', 'no' ) ) {
				Logger::log( 'debug', 'Product cashback hook skipped.', array( 'hook' => current_filter(), 'has_product' => (bool) $product ) );
			}
			return;
		}
		$markup = $this->product_markup( $product );
		if ( 'yes' === Settings::get( 'product_notice_debug', 'no' ) ) {
			Logger::log( 'debug', 'Product cashback hook executed.', array( 'hook' => current_filter(), 'product_id' => $product->get_id(), 'renderer_result' => '' !== $markup ) );
		}
		echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public function cart_row(): void {
		$is_checkout = is_checkout();
		$enabled     = $is_checkout ? Settings::get( 'display_checkout_estimate' ) : Settings::get( 'display_cart_estimate' );
		if ( 'yes' !== $enabled ) {
			return;
		}
		if ( $is_checkout ) {
			$this->checkout_estimate_rendered = true;
		}
		$title = Message_Registry::get( 'cart_estimate_title' );
		$note = Message_Registry::get( 'cart_estimate_note' );
		echo '<tr class="wcscw-cart-estimate wcscw-ui" data-wcscw-cart-estimate><th>' . esc_html( $title ) . '</th><td data-title="' . esc_attr( $title ) . '"><strong data-wcscw-cart-amount aria-live="polite">' . wp_kses_post( wc_price( $this->processor->estimate_cart() ) ) . '</strong>' . ( $note ? '<small>' . esc_html( $note ) . '</small>' : '' ) . '</td></tr>';
	}

	public function checkout_estimate_fallback(): void {
		if ( $this->checkout_estimate_rendered || 'yes' !== Settings::get( 'display_checkout_estimate' ) ) {
			return;
		}
		$title = Message_Registry::get( 'cart_estimate_title' );
		$note = Message_Registry::get( 'cart_estimate_note' );
		echo '<section class="wcscw-checkout-estimate wcscw-ui" data-wcscw-cart-estimate dir="rtl"><span>' . esc_html( $title ) . '</span><strong data-wcscw-cart-amount aria-live="polite">' . wp_kses_post( wc_price( $this->processor->estimate_cart() ) ) . '</strong>' . ( $note ? '<small>' . esc_html( $note ) . '</small>' : '' ) . '</section>';
		$this->checkout_estimate_rendered = true;
	}

	public function cart_estimate_ajax(): void {
		check_ajax_referer( 'wcscw_cart_estimate', 'nonce' );
		$amount = WC()->cart ? $this->processor->estimate_cart() : '0';
		wp_send_json_success(
			array(
				'amount' => wc_format_decimal( $amount, wc_get_price_decimals() ),
				'formatted_amount' => wp_kses_post( wc_price( $amount ) ),
			)
		);
	}

	public function thankyou( int $order_id ): void {
		// The secure order-result component renders at priority 30.
	}

	public function order_coupon( \WC_Order $order ): void {
		$this->render_guest_coupon( $order );
	}

	public function email_coupon( \WC_Order $order, bool $sent_to_admin, bool $plain_text, \WC_Email $email ): void {
		$view = $this->views->get_order_cashback_view( $order );
		$code = (string) ( $view['coupon_code'] ?? '' );
		if ( ! $code ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html( Message_Registry::get( 'guest_coupon_email_label' ) ) . ' ' . esc_html( $code ) . "\n";
			return;
		}
		echo '<p dir="rtl"><strong>' . esc_html( Message_Registry::get( 'guest_coupon_email_label' ) ) . '</strong> <code>' . esc_html( $code ) . '</code></p>';
	}

	private function render_guest_coupon( \WC_Order $order ): void {
		$view = $this->views->get_order_cashback_view( $order );
		$code = (string) ( $view['coupon_code'] ?? '' );
		if ( ! $code ) {
			return;
		}
		echo '<aside class="wcscw-ui wcscw-coupon-card" dir="rtl"><span>' . esc_html( Message_Registry::get( 'guest_coupon_card_title' ) ) . '</span><strong>' . esc_html( $code ) . '</strong><small>' . esc_html( Message_Registry::get( 'guest_coupon_card_note' ) ) . '</small></aside>';
	}

	public function estimate_shortcode(): string {
		return WC()->cart ? wp_kses_post( wc_price( $this->processor->estimate_cart() ) ) : '';
	}

	public function product_shortcode( array $attributes = array() ): string {
		$attributes = shortcode_atts( array( 'id' => 0 ), $attributes, 'wcscw_product_cashback' );
		$product = absint( $attributes['id'] ) ? wc_get_product( absint( $attributes['id'] ) ) : wc_get_product();
		return $product ? $this->product_markup( $product ) : '';
	}

	public function variation_data( array $data, \WC_Product_Variable $parent, \WC_Product_Variation $variation ): array {
		if ( ! $this->should_render_product_notice() ) {
			$data['wcscw_cashback_html'] = '';
			return $data;
		}
		$view = $this->views->get_product_cashback_view( $variation );
		$data['wcscw_cashback_html'] = $view['eligible'] ? $this->product_markup( $variation, $view ) : '';
		return $data;
	}

	private function should_render_product_notice(): bool {
		if ( ! $this->is_quick_view_request() ) {
			return true;
		}

		return 'yes' === Settings::get( 'display_product_quick_view', 'no' );
	}

	private function is_quick_view_request(): bool {
		$detected = false;
		if ( wp_doing_ajax() ) {
			$action = isset( $_REQUEST['action'] )
				? sanitize_key( wp_unslash( (string) $_REQUEST['action'] ) )
				: '';
			$detected = in_array(
				$action,
				array( 'woodmart_quick_view', 'woodmart_quick_view_action', 'woodmart_get_product_quick_view' ),
				true
			);
		}

		return (bool) apply_filters( 'wcscw_is_product_quick_view', $detected );
	}

	private function product_markup( \WC_Product $product, ?array $view = null ): string {
		$view ??= $this->views->get_product_cashback_view( $product );
		if ( ! $view['eligible'] ) {
			return '';
		}
		return '<div class="wcscw-ui wcscw-product-message" dir="rtl" aria-live="polite" data-wcscw-product-notice data-product-id="' . esc_attr( (string) $view['product_id'] ) . '"><span class="wcscw-ui__icon" aria-hidden="true">٪</span><p>' . wp_kses_post( $view['message'] ) . '</p></div>';
	}

	public function assets(): void {
		wp_register_style( 'wcscw-frontend', WCSCW_URL . 'assets/css/frontend.css', array(), WCSCW_VERSION );
		wp_register_script( 'wcscw-frontend', WCSCW_URL . 'assets/js/frontend.js', array( 'jquery' ), WCSCW_VERSION, true );
		wp_register_script( 'wcscw-qr', WCSCW_URL . 'assets/js/print-qr.js', array(), WCSCW_VERSION, true );
		wp_localize_script(
			'wcscw-frontend',
			'wcscwFrontend',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'cartNonce' => wp_create_nonce( 'wcscw_cart_estimate' ),
				'copied' => Message_Registry::get( 'interface_copy_success' ),
			)
		);
		global $post;
		$has_order_shortcode = $post instanceof \WP_Post && has_shortcode( $post->post_content, 'wcscw_order_cashback' );
		$has_shortcode = $post instanceof \WP_Post && (
			$has_order_shortcode
			|| has_shortcode( $post->post_content, 'wcscw_product_cashback' )
			|| has_shortcode( $post->post_content, 'wcscw_cashback_estimate' )
		);
		if ( is_product() || is_cart() || is_checkout() || is_account_page() || $has_shortcode ) {
			wp_enqueue_style( 'wcscw-frontend' );
			wp_enqueue_script( 'wcscw-frontend' );
		}
		if ( is_order_received_page() || is_wc_endpoint_url( 'view-order' ) || $has_order_shortcode ) {
			wp_enqueue_script( 'wcscw-qr' );
		}
	}
}
