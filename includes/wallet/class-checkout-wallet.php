<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Wallet;

use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Logger;
use SaeedGholami\WCSmartCashback\Coupon\Guest_Coupon_Link;
use SaeedGholami\WCSmartCashback\Message_Registry;

/**
 * Classic cart/checkout wallet adjustment and reservation orchestration.
 */
final class Checkout_Wallet {
	private const SESSION_KEY = 'wcscw_wallet_usage';
	private const SESSION_SOURCE_KEY = 'wcscw_wallet_usage_source';
	private const SESSION_MAXIMUM_KEY = 'wcscw_wallet_usage_maximum';
	private const SOURCE_AUTOMATIC = 'automatic';
	private const SOURCE_CUSTOM = 'custom';
	private const SCHEDULE_CHECK_TRANSIENT = 'wcscw_schedule_check_wallet_reservations';
	private bool $blocks_registered = false;
	/** @var array<int,string> */
	private array $available_balance_cache = array();

	public function __construct( private readonly Reservation_Service $reservations ) {}

	public function register(): void {
		add_filter( 'woocommerce_update_order_review_fragments', array( $this, 'refresh_payable' ) );
		add_action( 'woocommerce_review_order_before_payment', array( $this, 'render' ) );
		add_action( 'woocommerce_cart_calculate_fees', array( $this, 'apply_adjustment' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'wp_ajax_wcscw_wallet_usage', array( $this, 'ajax_update' ) );
		add_action( 'woocommerce_checkout_order_created', array( $this, 'create_reservation' ) );
		add_action( 'woocommerce_checkout_create_order_fee_item', array( $this, 'mark_wallet_fee' ), 10, 4 );
		add_action( 'woocommerce_payment_complete', array( $this, 'capture' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'capture' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'capture' ) );
		add_action( 'woocommerce_order_status_failed', array( $this, 'release' ) );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'release' ) );
		add_action( 'woocommerce_order_refunded', array( $this, 'refund' ), 30, 2 );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'order_usage' ) );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'email_usage' ), 10, 4 );
		add_action( 'woocommerce_blocks_loaded', array( $this, 'register_blocks_update' ) );
		$this->register_blocks_update();
		add_action( 'wcscw_release_expired_wallet_reservations', array( $this->reservations, 'release_expired' ) );
		add_action( 'action_scheduler_init', array( $this, 'schedule_reservation_cleanup' ) );
		add_action( 'init', array( $this, 'schedule_reservation_cleanup_fallback' ), 20 );
	}

	public function schedule_reservation_cleanup(): void {
		if ( get_transient( self::SCHEDULE_CHECK_TRANSIENT ) ) {
			return;
		}
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			$scheduled = (bool) as_has_scheduled_action( 'wcscw_release_expired_wallet_reservations', array(), 'wcscw-wallet' );
			if ( ! $scheduled ) {
				$scheduled = (bool) as_schedule_recurring_action( time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, 'wcscw_release_expired_wallet_reservations', array(), 'wcscw-wallet', true );
			}
			if ( $scheduled ) {
				set_transient( self::SCHEDULE_CHECK_TRANSIENT, 1, HOUR_IN_SECONDS );
			}
		}
	}

	public function schedule_reservation_cleanup_fallback(): void {
		if ( did_action( 'action_scheduler_init' ) || wp_next_scheduled( 'wcscw_release_expired_wallet_reservations' ) ) {
			return;
		}
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'wcscw_release_expired_wallet_reservations' );
	}

	public function assets(): void {
		if ( ! is_checkout() ) {
			return;
		}
		$dependencies = array( 'jquery', 'wp-element', 'wp-plugins' );
		$dependencies[] = 'wp-data';
		if ( wp_script_is( 'wc-blocks-checkout', 'registered' ) ) {
			$dependencies[] = 'wc-blocks-checkout';
		}
		if ( wp_script_is( 'wc-blocks-data-store', 'registered' ) ) {
			$dependencies[] = 'wc-blocks-data-store';
		}
		wp_enqueue_script( 'wcscw-checkout', WCSCW_URL . 'assets/js/checkout.js', $dependencies, WCSCW_VERSION, true );
		wp_localize_script(
			'wcscw-checkout',
			'wcscwCheckout',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'wcscw_wallet_usage' ),
				'error' => Message_Registry::get( 'wallet_checkout_error' ),
				'messages' => $this->checkout_messages(),
				'block' => $this->block_data(),
			)
		);
	}

	public function render(): void {
		if ( ! $this->can_show() ) {
			return;
		}
		echo $this->markup(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup escapes each dynamic value.
	}

	// WooCommerce has already deducted credit. Wallet eligibility can exclude shipping.
	private function amount_due(): string {
		return Money::decimal( max( 0, Money::units( WC()->cart->get_total( 'edit' ) ) ) );
	}

	public function refresh_payable( array $fragments ): array {
		if ( is_user_logged_in() && WC()->cart ) {
			$price = wp_kses_post( wc_price( $this->amount_due() ) );
			$fragments['[data-wcscw-payable] > strong'] = '<strong>' . $price . '</strong>';
			$fragments['[data-wcscw-remaining]'] = '<strong data-wcscw-remaining>' . $price . '</strong>';
		}
		return $fragments;
	}

	private function markup(): string {
		$available = $this->available_balance( get_current_user_id() );
		$maximum   = $this->maximum_allowed();
		$selected  = $this->selected();
		$payable   = $this->payable_base();
		$remaining = $this->amount_due();
		$mode       = (string) Settings::get( 'wallet_usage_mode', 'automatic' );
		$visibility = $this->checkout_visibility();
		$custom            = 'custom' === $mode;
		$full_only         = 'full_only' === $mode;
		$can_use_for_order = Money::units( $maximum ) > 0;
		$step              = $this->step_amount( $maximum );
		$disabled          = $full_only ? ' disabled' : '';
		if ( ! $can_use_for_order ) {
			$disabled = ' disabled';
		}
		$action_disabled   = $can_use_for_order ? '' : ' disabled aria-disabled="true"';
		$amount            = Money::units( $selected ) > 0 ? $selected : $maximum;
		$messages          = $this->checkout_messages();
		$stepper           = '<div class="wcscw-wallet-stepper" data-wcscw-stepper><button type="button" data-wcscw-minus aria-label="' . esc_attr( $messages['decrease'] ) . '"' . $disabled . '>−</button><input type="text" inputmode="numeric" min="0" max="' . esc_attr( $maximum ) . '" data-step="' . esc_attr( $step ) . '" value="' . esc_attr( $amount ) . '" aria-label="' . esc_attr( $messages['amount'] ) . '" data-wcscw-amount' . $disabled . '><button type="button" data-wcscw-plus aria-label="' . esc_attr( $messages['increase'] ) . '"' . $disabled . '>+</button></div>';
		$helper_text = $full_only
			? $messages['helperFull']
			: ( $custom
			? $messages['helperCustom']
			: $messages['helperAutomatic'] );

		$available_markup = $visibility['showAvailable'] ? '<small>' . esc_html( $messages['available'] ) . ' ' . wp_kses_post( wc_price( $available ) ) . '</small>' : '';
		$facts = '';
		$facts .= $visibility['showOrderTotal'] ? '<span>' . esc_html( $messages['orderTotal'] ) . ' <strong>' . wp_kses_post( wc_price( $payable ) ) . '</strong></span>' : '';
		$facts .= $visibility['showMaximum'] ? '<span>' . esc_html( $messages['maximum'] ) . ' <strong>' . wp_kses_post( wc_price( $maximum ) ) . '</strong></span>' : '';
		$facts .= $visibility['showSelected'] ? '<span>' . esc_html( $messages['selected'] ) . ' <strong data-wcscw-selected>' . wp_kses_post( wc_price( $selected ) ) . '</strong></span>' : '';
		$facts .= $visibility['showRemaining'] ? '<span>' . esc_html( $messages['remaining'] ) . ' <strong data-wcscw-remaining>' . wp_kses_post( wc_price( $remaining ) ) . '</strong></span>' : '';
		$facts_markup = '' !== $facts ? '<div class="wcscw-wallet-use__facts">' . $facts . '</div>' : '';
		$payable_markup = $visibility['showPayable'] ? '<div class="wcscw-wallet-use__payable" data-wcscw-payable aria-live="polite"><span>' . esc_html( $messages['payable'] ) . '</span><strong>' . wp_kses_post( wc_price( $remaining ) ) . '</strong></div>' : '';

		$amount_control = $visibility['showAmountControls']
			? '<label><span>' . esc_html( $messages['amount'] ) . '</span>' . $stepper . '</label>'
			: '';
		$hidden_amount = $visibility['showAmountControls'] ? '' : '<input type="hidden" max="' . esc_attr( $maximum ) . '" data-step="' . esc_attr( $step ) . '" value="' . esc_attr( $amount ) . '" data-wcscw-amount>';
		$helper = $visibility['showHelper'] ? '<small class="wcscw-wallet-use__hint">' . esc_html( $helper_text ) . '</small>' : '';
		$direct_apply = $visibility['showAmountControls'] ? '' : ' data-wcscw-direct-apply';
		$use_all = ! $full_only && $visibility['showUseAll'] ? '<button type="button" class="button" data-wcscw-max' . $direct_apply . $action_disabled . '>' . esc_html( $messages['useAll'] ) . '</button>' : '';
		$apply = ! $full_only && $visibility['showAmountControls'] ? '<button type="button" class="button button-primary" data-wcscw-apply' . $action_disabled . '>' . esc_html( $messages['apply'] ) . '</button>' : '';
		$remove = $visibility['showRemove'] ? '<button type="button" class="wcscw-wallet-remove" data-wcscw-remove><span class="wcscw-wallet-remove__icon" aria-hidden="true">↺</span><span>' . esc_html( Message_Registry::get( 'wallet_remove_credit_label' ) ) . '</span></button>' : '';
		$actions = '' !== ( $use_all . $apply . $remove ) ? '<div class="wcscw-wallet-use__actions">' . $use_all . $apply . $remove . '</div>' : '';
		$controls = $amount_control . $helper . $actions;
		$controls_markup = '' !== $controls ? '<div class="wcscw-wallet-use__controls">' . $controls . '</div>' : '';
		$body = '' !== ( $facts_markup . $controls_markup . $payable_markup ) ? '<div class="wcscw-wallet-use__body">' . $facts_markup . $controls_markup . $payable_markup . '</div>' : '';

		return '<section class="wcscw-ui wcscw-wallet-use ' . ( Money::units( $selected ) > 0 ? 'is-active' : '' ) . '" dir="rtl" data-wcscw-wallet data-wcscw-mode="' . esc_attr( $mode ) . '" data-wcscw-can-use="' . ( $can_use_for_order ? 'yes' : 'no' ) . '"><header><div><b>' . esc_html( $messages['title'] ) . '</b>' . $available_markup . '</div><label class="wcscw-wallet-use__toggle"><input type="checkbox" data-wcscw-enable ' . checked( Money::units( $selected ) > 0, true, false ) . ( $can_use_for_order ? '' : ' disabled aria-disabled="true"' ) . '><span>' . esc_html( $messages['toggle'] ) . '</span></label></header>' . $hidden_amount . $body . '<p class="wcscw-wallet-use__message" data-wcscw-message aria-live="polite"></p></section>';
	}

	private function checkout_visibility(): array {
		return array(
			'showAvailable'      => 'yes' === Settings::get( 'wallet_checkout_show_available', 'yes' ),
			'showOrderTotal'     => 'yes' === Settings::get( 'wallet_checkout_show_order_total', 'yes' ),
			'showMaximum'        => 'yes' === Settings::get( 'wallet_checkout_show_maximum', 'yes' ),
			'showSelected'       => 'yes' === Settings::get( 'wallet_checkout_show_selected', 'yes' ),
			'showRemaining'      => 'yes' === Settings::get( 'wallet_checkout_show_remaining', 'yes' ),
			'showPayable'        => 'yes' === Settings::get( 'wallet_checkout_show_payable', 'yes' ),
			'showAmountControls' => 'yes' === Settings::get( 'wallet_checkout_show_amount_controls', 'yes' ),
			'showHelper'         => 'yes' === Settings::get( 'wallet_checkout_show_helper', 'yes' ),
			'showUseAll'         => 'yes' === Settings::get( 'wallet_checkout_show_use_all', 'yes' ),
			'showRemove'         => 'yes' === Settings::get( 'wallet_checkout_show_remove', 'yes' ),
		);
	}

	private function checkout_messages(): array {
		return array(
			'title' => Message_Registry::get( 'wallet_checkout_title' ),
			'blockTitle' => Message_Registry::get( 'wallet_checkout_block_title' ),
			'blockNote' => Message_Registry::get( 'wallet_checkout_block_note' ),
			'available' => Message_Registry::get( 'wallet_checkout_available' ),
			'toggle' => Message_Registry::get( 'wallet_checkout_toggle' ),
			'activate' => Message_Registry::get( 'wallet_checkout_activate' ),
			'orderTotal' => Message_Registry::get( 'wallet_checkout_order_total' ),
			'maximum' => Message_Registry::get( 'wallet_checkout_maximum' ),
			'selected' => Message_Registry::get( 'wallet_checkout_selected' ),
			'remaining' => Message_Registry::get( 'wallet_checkout_remaining' ),
			'payable' => Message_Registry::get( 'wallet_checkout_payable' ),
			'amount' => Message_Registry::get( 'wallet_checkout_amount' ),
			'decrease' => Message_Registry::get( 'wallet_checkout_decrease' ),
			'increase' => Message_Registry::get( 'wallet_checkout_increase' ),
			'useAll' => Message_Registry::get( 'wallet_checkout_use_all' ),
			'apply' => Message_Registry::get( 'wallet_checkout_apply' ),
			'helperFull' => Message_Registry::get( 'wallet_checkout_helper_full' ),
			'helperCustom' => Message_Registry::get( 'wallet_checkout_helper_custom' ),
			'helperAutomatic' => Message_Registry::get( 'wallet_checkout_helper_automatic' ),
			'applied' => Message_Registry::get( 'wallet_checkout_applied' ),
			'removed' => Message_Registry::get( 'wallet_checkout_removed' ),
			'guestPhonePrompt' => Message_Registry::get( 'guest_card_phone_prompt' ),
			'guestTitle' => Message_Registry::get( 'guest_card_activation_title' ),
			'guestNote' => Message_Registry::get( 'guest_card_activation_note' ),
			'guestApply' => Message_Registry::get( 'guest_card_apply' ),
			'couponApplied' => Message_Registry::get( 'coupon_applied' ),
		);
	}

	public function register_blocks_update(): void {
		if ( $this->blocks_registered ) {
			return;
		}
		if ( function_exists( 'woocommerce_store_api_register_endpoint_data' ) && class_exists( \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::class ) ) {
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
					'namespace'       => 'wcscw',
					'data_callback'   => fn(): array => $this->block_data(),
					'schema_callback' => static fn(): array => array(
						'properties' => array(
							'enabled'       => array( 'type' => 'boolean' ),
							'pendingCoupon' => array( 'type' => 'boolean' ),
							'maximum'       => array( 'type' => 'string' ),
							'selected'      => array( 'type' => 'string' ),
							'mode'          => array( 'type' => 'string' ),
							'availableHtml' => array( 'type' => 'string' ),
							'maximumHtml'   => array( 'type' => 'string' ),
							'selectedHtml'  => array( 'type' => 'string' ),
							'payableHtml'       => array( 'type' => 'string' ),
							'remainingHtml'     => array( 'type' => 'string' ),
							'step'              => array( 'type' => 'string' ),
							'removeLabel'       => array( 'type' => 'string' ),
							'messages'          => array( 'type' => 'object' ),
							'showAvailable'     => array( 'type' => 'boolean' ),
							'showOrderTotal'    => array( 'type' => 'boolean' ),
							'showMaximum'       => array( 'type' => 'boolean' ),
							'showSelected'      => array( 'type' => 'boolean' ),
							'showRemaining'     => array( 'type' => 'boolean' ),
							'showPayable'       => array( 'type' => 'boolean' ),
							'showAmountControls' => array( 'type' => 'boolean' ),
							'showHelper'        => array( 'type' => 'boolean' ),
							'showUseAll'        => array( 'type' => 'boolean' ),
							'showRemove'        => array( 'type' => 'boolean' ),
						),
					),
					'schema_type'     => ARRAY_A,
				)
			);
		}
		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			$this->blocks_registered = true;
			woocommerce_store_api_register_update_callback(
				array(
					'namespace' => 'wcscw',
					'callback' => function ( array $data ): void {
						if ( ! is_user_logged_in() || ! WC()->session ) {
							throw new \Exception( Message_Registry::get( 'wallet_checkout_wallet_session_invalid' ) );
						}
						try {
							$this->store_selection( $data['amount'] ?? '0', ! empty( $data['enabled'] ) );
						} catch ( \InvalidArgumentException $error ) {
							throw new \Exception( $error->getMessage() );
						}
					},
				)
			);
		}
	}

	private function block_data(): array {
		$can_show  = $this->can_show();
		$maximum   = $can_show ? $this->maximum_allowed() : '0';
		$available = $can_show ? $this->available_balance( get_current_user_id() ) : '0';
		$payable   = $can_show ? $this->payable_base() : '0';
		$selected  = $can_show ? $this->selected() : '0';
		$remaining = $can_show ? $this->amount_due() : '0';
		return array_merge(
			array(
				'enabled'       => $can_show,
				'pendingCoupon' => WC()->session ? (bool) absint( WC()->session->get( Guest_Coupon_Link::SESSION_KEY, 0 ) ) : false,
				'maximum'       => $maximum,
				'canUseForOrder' => Money::units( $maximum ) > 0,
				'selected'      => $selected,
				'mode'          => (string) Settings::get( 'wallet_usage_mode', 'automatic' ),
				'step'          => $this->step_amount( $maximum ),
				'availableHtml' => $can_show ? wp_kses_post( wc_price( $available ) ) : '',
				'maximumHtml'   => $can_show ? wp_kses_post( wc_price( $maximum ) ) : '',
				'selectedHtml'  => $can_show ? wp_kses_post( wc_price( $selected ) ) : '',
				'payableHtml'   => $can_show ? wp_kses_post( wc_price( $payable ) ) : '',
				'remainingHtml' => $can_show ? wp_kses_post( wc_price( $remaining ) ) : '',
				'removeLabel'   => esc_html( Message_Registry::get( 'wallet_remove_credit_label' ) ),
				'messages'      => $this->checkout_messages(),
			),
			$this->checkout_visibility()
		);
	}

	private function step_amount( string $maximum ): string {
		$value = max( 1, (float) Settings::get( 'wallet_step_value', 10000 ) );
		if ( 'percentage' === Settings::get( 'wallet_step_type', 'fixed' ) ) {
			$value = max( 1, (float) $maximum * min( 100, $value ) / 100 );
		}
		return wc_format_decimal( min( (float) $maximum, $value ), wc_get_price_decimals() );
	}

	public function ajax_update(): void {
		check_ajax_referer( 'wcscw_wallet_usage', 'nonce' );
		if ( ! is_user_logged_in() || ! WC()->cart ) {
			wp_send_json_error( array( 'message' => Message_Registry::get( 'wallet_checkout_session_invalid' ) ), 403 );
		}
		$raw = isset( $_POST['amount'] ) ? wp_unslash( $_POST['amount'] ) : '0';
		try {
			$requested = $this->store_selection( $raw, ! empty( $_POST['enabled'] ) );
		} catch ( \InvalidArgumentException $error ) {
			wp_send_json_error( array( 'message' => $error->getMessage() ), 422 );
		}
		$maximum = $this->maximum_allowed();
		Logger::log( 'debug', 'Wallet checkout selection updated.', array( 'requested_amount' => sanitize_text_field( (string) ( $_POST['amount'] ?? '' ) ), 'normalized_amount' => $requested, 'available_balance' => $this->available_balance( get_current_user_id() ), 'maximum_allowed' => $maximum, 'session_value' => WC()->session->get( self::SESSION_KEY, '0' ) ) );
		wp_send_json_success( array( 'amount' => $requested, 'amountHtml' => wp_kses_post( wc_price( $requested ) ), 'maximum' => $maximum, 'message' => Message_Registry::get( Money::units( $requested ) > 0 ? 'wallet_checkout_applied' : 'wallet_checkout_removed' ) ) );
	}

	public function apply_adjustment( \WC_Cart $cart ): void {
		if ( is_admin() && ! wp_doing_ajax() ) {
			return;
		}
		$amount = $this->selected();
		if ( Money::units( $amount ) <= 0 || ! is_user_logged_in() ) {
			return;
		}
		$maximum = $this->maximum_allowed();
		$amount  = Money::decimal( min( Money::units( $amount ), Money::units( $maximum ) ) );
		WC()->session->set( self::SESSION_KEY, $amount );
		$cart->add_fee( 'اعتبار کیف پول', -1 * (float) $amount, false );
		Logger::log( 'debug', 'Wallet adjustment applied to checkout totals.', array( 'selected_amount' => $amount, 'maximum_allowed' => $maximum, 'cart_total_before' => $this->payable_base(), 'cart_total_after' => Money::decimal( max( 0, Money::units( $this->payable_base() ) - Money::units( $amount ) ) ) ) );
	}

	public function create_reservation( \WC_Order $order ): void {
		$amount = $this->selected();
		if ( Money::units( $amount ) <= 0 ) {
			$amount = Order_Payment_Amount::resolve( $order );
		}
		if ( ! $order->get_user_id() || Money::units( $amount ) <= 0 ) {
			return;
		}
		try {
			$id = $this->reservations->reserve( (int) $order->get_user_id(), $order->get_id(), $amount, $order->get_currency() );
		} catch ( \Throwable $error ) {
			Logger::log( 'error', 'Wallet reservation failed: ' . $error->getMessage(), array( 'order_id' => $order->get_id() ) );
			throw new \Exception( Message_Registry::get( 'wallet_checkout_reservation_failed' ) );
		}
		$this->forget_available_balance( (int) $order->get_user_id() );
		$order->update_meta_data( '_wcscw_wallet_reserved_amount', $amount );
		$order->update_meta_data( '_wcscw_wallet_reservation_id', $id );
		$order->update_meta_data( '_wcscw_gateway_amount', $order->get_total() );
		$order->add_order_note( sprintf( 'مبلغ %s از کیف پول برای این سفارش رزرو شد.', wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) ) );
		$order->save();
		Logger::log( 'debug', 'Wallet reservation created.', array( 'reservation_id' => $id, 'order_id' => $order->get_id(), 'amount' => $amount ) );
		WC()->session->set( self::SESSION_KEY, '0' );
		WC()->session->set( self::SESSION_SOURCE_KEY, '' );
		WC()->session->set( self::SESSION_MAXIMUM_KEY, '' );
		if ( Money::units( $order->get_total() ) <= 0 ) {
			$this->capture( $order->get_id() );
			$order->payment_complete();
		}
	}

	public function mark_wallet_fee( \WC_Order_Item_Fee $item, string $fee_key, object $fee, \WC_Order $order ): void {
		if ( 'اعتبار کیف پول' === trim( (string) $item->get_name() ) ) {
			$item->add_meta_data( '_wcscw_wallet_fee', 'yes', true );
		}
	}

	public function capture( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_meta( '_wcscw_wallet_reservation_id' ) ) {
			return;
		}
		try {
			$transaction = $this->reservations->capture( $order_id );
		} catch ( \Throwable $error ) {
			Logger::log( 'error', 'Wallet capture failed: ' . $error->getMessage(), array( 'order_id' => $order_id ) );
			$order->add_order_note( 'نهایی‌سازی برداشت کیف پول ناموفق بود و نیاز به بررسی مدیر دارد.' );
			$order->save();
			return;
		}
		$this->forget_available_balance( (int) $order->get_user_id() );
		$order->update_meta_data( '_wcscw_wallet_payment_amount', $order->get_meta( '_wcscw_wallet_reserved_amount' ) );
		$order->update_meta_data( '_wcscw_wallet_transaction_id', $transaction );
		$order->add_order_note( 'اعتبار رزروشده کیف پول با موفقیت نهایی شد.' );
		$order->save();
		Logger::log( 'debug', 'Wallet reservation captured.', array( 'order_id' => $order_id, 'transaction_id' => $transaction, 'capture_status' => 'captured' ) );
	}

	public function release( int $order_id ): void {
		$this->reservations->release( $order_id );
		$this->forget_available_balance();
	}

	public function refund( int $order_id, int $refund_id ): void {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order || ! $refund ) {
			return;
		}
		$amount = Refund_Calculator::wallet_share(
			(string) $order->get_meta( '_wcscw_wallet_payment_amount' ),
			(string) $order->get_total(),
			(string) $refund->get_amount()
		);
		try {
			$this->reservations->refund( $order_id, $refund_id, $amount );
			$this->forget_available_balance();
		} catch ( \Throwable $error ) {
			Logger::log( 'error', 'Wallet refund failed: ' . $error->getMessage(), array( 'order_id' => $order_id, 'refund_id' => $refund_id ) );
		}
	}

	public function order_usage( \WC_Order $order ): void {
		$amount = $order->get_meta( '_wcscw_wallet_payment_amount' ) ?: $order->get_meta( '_wcscw_wallet_reserved_amount' );
		if ( $amount ) {
			echo '<p class="wcscw-ui"><strong>' . esc_html( Message_Registry::get( 'wallet_checkout_paid_label' ) ) . '</strong> ' . wp_kses_post( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) . '</p>';
		}
	}

	public function email_usage( \WC_Order $order, bool $sent_to_admin, bool $plain_text, \WC_Email $email ): void {
		$amount = $order->get_meta( '_wcscw_wallet_payment_amount' );
		if ( $amount ) {
			$label = Message_Registry::get( 'wallet_checkout_paid_label' );
			echo $plain_text ? "\n" . esc_html( $label ) . ' ' . esc_html( wp_strip_all_tags( wc_price( $amount ) ) ) . "\n" : '<p dir="rtl"><strong>' . esc_html( $label ) . '</strong> ' . wp_kses_post( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ) . '</p>';
		}
	}

	private function can_show(): bool {
		$mode = (string) Settings::get( 'wallet_usage_mode', 'automatic' );
		return 'yes' === Settings::get( 'wallet_enabled' )
			&& 'disabled' !== $mode
			&& ( 'yes' === Settings::get( 'allow_partial_payment' ) || 'full_only' === $mode )
			&& is_user_logged_in()
			&& WC()->cart
			&& Money::units( $this->available_balance( get_current_user_id() ) ) > 0;
	}

	private function selected(): string {
		if ( ! WC()->session ) {
			return '0';
		}

		$selected         = wc_format_decimal( WC()->session->get( self::SESSION_KEY, '0' ), wc_get_price_decimals() );
		$mode             = (string) Settings::get( 'wallet_usage_mode', 'automatic' );
		$source           = (string) WC()->session->get( self::SESSION_SOURCE_KEY, '' );
		$previous_maximum = (string) WC()->session->get( self::SESSION_MAXIMUM_KEY, '' );
		if ( self::can_skip_maximum_lookup( $selected, $mode, $source ) ) {
			return '0'; // No wallet selection: keep external gateway checkout on the cheap path.
		}
		$maximum          = $this->maximum_allowed();
		$reconciled       = self::reconcile_automatic_selection( $selected, $maximum, $mode, $source, $previous_maximum );

		if ( Money::units( $reconciled ) !== Money::units( $selected ) ) {
			WC()->session->set( self::SESSION_KEY, $reconciled );
		}
		if ( Money::units( $reconciled ) > 0 && 'automatic' === $mode && self::SOURCE_CUSTOM !== $source ) {
			WC()->session->set( self::SESSION_SOURCE_KEY, self::SOURCE_AUTOMATIC );
			WC()->session->set( self::SESSION_MAXIMUM_KEY, $maximum );
		}

		return $reconciled;
	}

	private static function can_skip_maximum_lookup( string $selected, string $mode, string $source ): bool {
		return Money::units( $selected ) <= 0 && '' === $source && 'full_only' !== $mode;
	}

	private static function reconcile_automatic_selection( string $selected, string $maximum, string $mode, string $source, string $previous_maximum ): string {
		$selected_units = max( 0, Money::units( $selected ) );
		$maximum_units  = max( 0, Money::units( $maximum ) );
		if ( 0 === $selected_units ) {
			if ( $maximum_units > 0 && self::SOURCE_AUTOMATIC === $source && ( 'automatic' === $mode || 'full_only' === $mode ) ) {
				return Money::decimal( $maximum_units );
			}
			return Money::decimal( 0 );
		}
		if ( 'automatic' !== $mode || self::SOURCE_CUSTOM === $source ) {
			return Money::decimal( min( $selected_units, $maximum_units ) );
		}

		$legacy_session  = '' === $source && '' === $previous_maximum;
		$maximum_changed = Money::units( $previous_maximum ) !== $maximum_units;
		if ( $legacy_session || ( self::SOURCE_AUTOMATIC === $source && $maximum_changed ) ) {
			return Money::decimal( $maximum_units );
		}

		return Money::decimal( min( $selected_units, $maximum_units ) );
	}

	private function store_selection( mixed $raw_amount, bool $enabled ): string {
		$requested = Money::try_normalize_input( $raw_amount );
		if ( null === $requested ) {
			throw new \InvalidArgumentException( Message_Registry::get( 'wallet_checkout_invalid_amount' ) );
		}
		$maximum = $this->maximum_allowed();
		$mode = (string) Settings::get( 'wallet_usage_mode', 'automatic' );
		if ( $enabled && 'full_only' === $mode ) {
			$requested = $maximum;
		}
		if ( Money::units( $requested ) < 0 || Money::units( $requested ) > Money::units( $maximum ) ) {
			throw new \InvalidArgumentException( Message_Registry::get( 'wallet_checkout_exceeds_balance' ) );
		}
		$minimum = (string) Settings::get( 'wallet_minimum_spend', '0' );
		if ( Money::units( $requested ) > 0 && Money::units( $requested ) < Money::units( $minimum ) ) {
			throw new \InvalidArgumentException( Message_Registry::get( 'wallet_checkout_below_minimum' ) );
		}
		WC()->session->set( self::SESSION_KEY, $requested );
		if ( ! $enabled || Money::units( $requested ) <= 0 ) {
			WC()->session->set( self::SESSION_SOURCE_KEY, '' );
			WC()->session->set( self::SESSION_MAXIMUM_KEY, '' );
		} else {
			$automatic = 'full_only' === $mode || ( 'automatic' === $mode && Money::units( $requested ) === Money::units( $maximum ) );
			WC()->session->set( self::SESSION_SOURCE_KEY, $automatic ? self::SOURCE_AUTOMATIC : self::SOURCE_CUSTOM );
			WC()->session->set( self::SESSION_MAXIMUM_KEY, $maximum );
		}
		return $requested;
	}

	private function maximum_allowed(): string {
		if ( ! WC()->cart || ! is_user_logged_in() ) {
			return '0';
		}
		$available = Money::units( $this->available_balance( get_current_user_id() ) );
		$total     = Money::units( $this->payable_base() );
		$percent = max( 0, min( 100, (int) Settings::get( 'wallet_maximum_percent', 100 ) ) );
		$limit   = intdiv( $total * $percent, 100 );
		$amount_limit = Money::units( Settings::get( 'wallet_maximum_amount', '' ) );
		if ( $amount_limit > 0 ) {
			$limit = min( $limit, $amount_limit );
		}
		if ( 'no' === Settings::get( 'wallet_allow_coupons' ) && WC()->cart->get_applied_coupons() ) {
			return '0';
		}
		if ( 'full_only' === Settings::get( 'wallet_usage_mode', 'automatic' ) ) {
			return $available >= $total ? Money::decimal( $total ) : '0';
		}
		return Money::decimal( max( 0, min( $available, $limit ) ) );
	}

	private function available_balance( int $user_id ): string {
		if ( ! array_key_exists( $user_id, $this->available_balance_cache ) ) {
			$this->available_balance_cache[ $user_id ] = $this->reservations->available( $user_id );
		}
		return $this->available_balance_cache[ $user_id ];
	}

	private function forget_available_balance( ?int $user_id = null ): void {
		if ( null === $user_id ) {
			$this->available_balance_cache = array();
			return;
		}
		unset( $this->available_balance_cache[ $user_id ] );
	}

	private function payable_base(): string {
		if ( ! WC()->cart ) {
			return '0';
		}
		$include_tax      = 'yes' === Settings::get( 'wallet_include_tax' );
		$include_shipping = 'yes' === Settings::get( 'wallet_include_shipping' );
		$base             = (string) WC()->cart->get_cart_contents_total();
		if ( $include_tax ) {
			$base = Money::add( $base, WC()->cart->get_cart_contents_tax() );
		}
		foreach ( WC()->cart->get_fees() as $fee ) {
			if ( 'اعتبار کیف پول' !== $fee->name ) {
				$base = Money::add( $base, $fee->amount );
				if ( $include_tax && isset( $fee->tax ) ) {
					$base = Money::add( $base, $fee->tax );
				}
			}
		}
		if ( $include_shipping ) {
			$base = Money::add( $base, WC()->cart->get_shipping_total() );
			if ( $include_tax ) {
				$base = Money::add( $base, WC()->cart->get_shipping_tax() );
			}
		}
		return Money::decimal( max( 0, Money::units( $base ) ) );
	}
}
