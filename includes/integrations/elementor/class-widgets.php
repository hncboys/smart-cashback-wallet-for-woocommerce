<?php
declare(strict_types=1);

namespace SaeedGholami\WCSCWElementor;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Box_Shadow;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Typography;
use Elementor\Widget_Base;
use SaeedGholami\WCSmartCashback\Message_Registry;

abstract class Base_Widget extends Widget_Base {
	protected function message( string $key ): string { return Message_Registry::get( $key ); }
	public function is_dynamic_content(): bool {
		return true;
	}

	public function get_categories(): array {
		return array( 'wcscw' );
	}

	public function get_style_depends(): array {
		return array( 'wcscw-frontend', 'wcscwe-widgets' );
	}

	public function get_script_depends(): array {
		return array( 'wcscw-frontend', 'wcscwe-widgets' );
	}

	protected function common_content_controls( string $default_title ): void {
		$this->start_controls_section( 'content', array( 'label' => 'محتوا' ) );
		$this->add_control( 'title', array( 'label' => 'عنوان', 'type' => Controls_Manager::TEXT, 'default' => $default_title ) );
		$this->add_control( 'empty_text', array( 'label' => 'پیام حالت خالی', 'type' => Controls_Manager::TEXT, 'default' => 'اطلاعاتی برای نمایش وجود ندارد.' ) );
		$this->end_controls_section();
		$this->start_controls_section( 'advanced_integration', array( 'label' => 'یکپارچه‌سازی پیشرفته' ) );
		$this->add_responsive_control( 'align', array( 'label' => 'چیدمان', 'type' => Controls_Manager::CHOOSE, 'options' => array( 'right' => array( 'title' => 'راست', 'icon' => 'eicon-text-align-right' ), 'center' => array( 'title' => 'وسط', 'icon' => 'eicon-text-align-center' ), 'left' => array( 'title' => 'چپ', 'icon' => 'eicon-text-align-left' ) ), 'default' => 'right', 'selectors' => array( '{{WRAPPER}} .wcscwe-card' => 'text-align: {{VALUE}};' ) ) );
		$this->end_controls_section();
	}

	protected function common_style_controls(): void {
		$this->start_controls_section( 'style', array( 'label' => 'استایل', 'tab' => Controls_Manager::TAB_STYLE ) );
		$this->add_control( 'accent', array( 'label' => 'رنگ اصلی', 'type' => Controls_Manager::COLOR, 'default' => '#6d28d9', 'selectors' => array( '{{WRAPPER}} .wcscwe-card' => '--wcscwe-accent: {{VALUE}};' ) ) );
		$this->add_control( 'text_color', array( 'label' => 'رنگ متن', 'type' => Controls_Manager::COLOR, 'selectors' => array( '{{WRAPPER}} .wcscwe-card' => 'color: {{VALUE}};' ) ) );
		$this->add_control( 'background', array( 'label' => 'پس‌زمینه', 'type' => Controls_Manager::COLOR, 'default' => '#ffffff', 'selectors' => array( '{{WRAPPER}} .wcscwe-card' => 'background: {{VALUE}};' ) ) );
		$this->add_group_control( Group_Control_Typography::get_type(), array( 'name' => 'typography', 'selector' => '{{WRAPPER}} .wcscwe-card' ) );
		$this->add_group_control( Group_Control_Border::get_type(), array( 'name' => 'border', 'selector' => '{{WRAPPER}} .wcscwe-card' ) );
		$this->add_group_control( Group_Control_Box_Shadow::get_type(), array( 'name' => 'shadow', 'selector' => '{{WRAPPER}} .wcscwe-card' ) );
		$this->add_responsive_control( 'padding', array( 'label' => 'فاصله داخلی', 'type' => Controls_Manager::DIMENSIONS, 'size_units' => array( 'px', 'em', '%' ), 'selectors' => array( '{{WRAPPER}} .wcscwe-card' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};' ) ) );
		$this->add_control( 'radius', array( 'label' => 'گردی گوشه', 'type' => Controls_Manager::SLIDER, 'range' => array( 'px' => array( 'min' => 0, 'max' => 50 ) ), 'selectors' => array( '{{WRAPPER}} .wcscwe-card' => 'border-radius: {{SIZE}}{{UNIT}};' ) ) );
		$this->end_controls_section();
	}

	protected function editor_preview(): bool {
		return \Elementor\Plugin::$instance->editor->is_edit_mode();
	}

	protected function card_start( string $title ): void {
		echo '<section class="wcscwe-card" dir="rtl"><h3>' . esc_html( $title ) . '</h3>';
	}

	protected function card_end(): void {
		echo '</section>';
	}

	protected function money( string $amount, string $currency = '' ): string {
		return wp_kses_post( wc_price( $amount, $currency ? array( 'currency' => $currency ) : array() ) );
	}

	protected function settings(): array {
		return $this->get_settings_for_display();
	}
}

final class Wallet_Balance_Widget extends Base_Widget {
	public function get_name(): string { return 'wcscw-wallet-balance'; }
	public function get_title(): string { return 'موجودی کیف پول'; }
	public function get_icon(): string { return 'eicon-price-list'; }
	protected function register_controls(): void {
		$this->common_content_controls( 'اعتبار کیف پول' );
		$this->start_controls_section( 'fields', array( 'label' => 'فیلدها' ) );
		foreach ( array( 'show_pending' => 'موجودی در انتظار', 'show_expired' => 'موجودی منقضی', 'show_total' => 'مجموع دریافتی' ) as $key => $label ) {
			$this->add_control( $key, array( 'label' => $label, 'type' => Controls_Manager::SWITCHER, 'default' => 'yes' ) );
		}
		$this->end_controls_section();
		$this->common_style_controls();
	}
	protected function render(): void {
		$s = $this->settings();
		if ( ! is_user_logged_in() && ! $this->editor_preview() ) { $this->card_start( $s['title'] ); echo '<p>' . esc_html( $s['empty_text'] ) . '</p>'; $this->card_end(); return; }
		$v = $this->editor_preview() && ! is_user_logged_in() ? array( 'balance' => '250000', 'pending_balance' => '50000', 'expired_balance' => '0', 'total_earned' => '900000', 'currency' => get_woocommerce_currency() ) : wcscw()->views()->get_user_wallet_summary( get_current_user_id() );
		$this->card_start( $s['title'] ); echo '<strong class="wcscwe-value">' . $this->money( $v['balance'], $v['currency'] ) . '</strong><div class="wcscwe-grid">';
		if ( 'yes' === $s['show_pending'] ) echo '<span>' . esc_html( $this->message( 'account_pending_label' ) ) . ' <b>' . $this->money( $v['pending_balance'], $v['currency'] ) . '</b></span>';
		if ( 'yes' === $s['show_expired'] ) echo '<span>' . esc_html( $this->message( 'account_expired_label' ) ) . ' <b>' . $this->money( $v['expired_balance'], $v['currency'] ) . '</b></span>';
		if ( 'yes' === $s['show_total'] ) echo '<span>' . esc_html( $this->message( 'account_total_earned_label' ) ) . ' <b>' . $this->money( $v['total_earned'], $v['currency'] ) . '</b></span>';
		echo '</div><a class="wcscwe-button" href="' . esc_url( wc_get_account_endpoint_url( 'wallet' ) ) . '">' . esc_html( $this->message( 'order_wallet_link' ) ) . '</a>'; $this->card_end();
	}
}

abstract class Transactions_Base_Widget extends Base_Widget {
	protected function transaction_controls( string $title ): void {
		$this->common_content_controls( $title );
		$this->start_controls_section( 'records', array( 'label' => 'رکوردها' ) );
		$this->add_control( 'limit', array( 'label' => 'تعداد', 'type' => Controls_Manager::NUMBER, 'default' => 10, 'min' => 1, 'max' => 50 ) );
		$this->add_control( 'layout', array( 'label' => 'چیدمان', 'type' => Controls_Manager::SELECT, 'default' => 'table', 'options' => array( 'table' => 'جدول', 'cards' => 'کارت' ) ) );
		$this->end_controls_section();
		$this->common_style_controls();
	}
	protected function render_transactions(): void {
		$s = $this->settings();
		$rows = is_user_logged_in() ? wcscw()->views()->get_user_transactions( get_current_user_id(), array( 'limit' => absint( $s['limit'] ) ) ) : array();
		$this->card_start( $s['title'] );
		if ( ! $rows ) { echo '<p>' . esc_html( $this->editor_preview() ? 'پیش‌نمایش: پس از ثبت تراکنش، سوابق اینجا نمایش داده می‌شود.' : $s['empty_text'] ) . '</p>'; $this->card_end(); return; }
		echo '<div class="wcscwe-transactions is-' . esc_attr( $s['layout'] ) . '">';
		foreach ( $rows as $row ) echo '<article><time>' . esc_html( get_date_from_gmt( $row['created_at'] ) ) . '</time><span>' . esc_html( $row['description'] ?: $row['type'] ) . '</span><strong class="is-' . esc_attr( $row['direction'] ) . '">' . $this->money( $row['amount'], $row['currency'] ) . '</strong><small>' . esc_html( $row['status'] ) . '</small></article>';
		echo '</div>'; $this->card_end();
	}
}

final class Wallet_Transactions_Widget extends Transactions_Base_Widget {
	public function get_name(): string { return 'wcscw-wallet-transactions'; }
	public function get_title(): string { return 'تاریخچه تراکنش‌ها'; }
	public function get_icon(): string { return 'eicon-table'; }
	protected function register_controls(): void { $this->transaction_controls( 'تراکنش‌های کیف پول' ); }
	protected function render(): void { $this->render_transactions(); }
}

final class Cashback_History_Widget extends Transactions_Base_Widget {
	public function get_name(): string { return 'wcscw-cashback-history'; }
	public function get_title(): string { return 'جدول سوابق کش‌بک'; }
	public function get_icon(): string { return 'eicon-history'; }
	protected function register_controls(): void { $this->transaction_controls( 'سوابق کش‌بک' ); }
	protected function render(): void { $this->render_transactions(); }
}

class Order_Cashback_Widget extends Base_Widget {
	public function get_script_depends(): array {
		return array_merge( parent::get_script_depends(), array( 'wcscw-qr' ) );
	}

	public function get_name(): string { return 'wcscw-order-result'; }
	public function get_title(): string { return 'نتیجه کش‌بک سفارش'; }
	public function get_icon(): string { return 'eicon-check-circle'; }
	protected function register_controls(): void { $this->common_content_controls( 'نتیجه کش‌بک سفارش' ); $this->common_style_controls(); }
	protected function render(): void {
		$order_id = absint( get_query_var( 'order-received' ) );
		$key = sanitize_text_field( wp_unslash( $_GET['key'] ?? '' ) );
		if ( ! $order_id && $this->editor_preview() ) { $this->card_start( 'پیش‌نمایش نتیجه کش‌بک' ); echo '<strong class="wcscwe-value">' . $this->money( '250000' ) . '</strong><p>داده واقعی فقط در زمینه امن سفارش نمایش داده می‌شود.</p>'; $this->card_end(); return; }
		echo do_shortcode( '[wcscw_order_cashback order_id="' . esc_attr( (string) $order_id ) . '" order_key="' . esc_attr( $key ) . '"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}

final class Guest_Coupon_Widget extends Order_Cashback_Widget {
	public function get_name(): string { return 'wcscw-guest-coupon'; }
	public function get_title(): string { return 'کوپن کش‌بک مهمان'; }
	public function get_icon(): string { return 'eicon-product-categories'; }
}

final class Product_Cashback_Widget extends Base_Widget {
	public function get_name(): string { return 'wcscw-product-notice'; }
	public function get_title(): string { return 'پیام کش‌بک محصول'; }
	public function get_icon(): string { return 'eicon-product-info'; }
	protected function register_controls(): void {
		$this->common_content_controls( 'اعتبار هدیه این محصول' );
		$this->add_control( 'show_percent', array( 'label' => 'نمایش درصد', 'type' => Controls_Manager::SWITCHER, 'default' => 'yes' ) );
		$this->common_style_controls();
	}
	protected function render(): void {
		$s = $this->settings(); $product = wc_get_product( get_queried_object_id() );
		if ( ! $product && $this->editor_preview() ) { $this->card_start( 'پیش‌نمایش اعتبار هدیه' ); echo '<strong class="wcscwe-value">' . $this->money( '120000' ) . '</strong>'; $this->card_end(); return; }
		if ( ! $product ) return; $v = wcscw()->views()->get_product_cashback_view( $product );
		if ( ! $v['eligible'] ) return; $this->card_start( $s['title'] ); echo '<strong class="wcscwe-value">' . $this->money( $v['amount'] ) . '</strong>'; if ( 'yes' === $s['show_percent'] && (float) $v['percentage'] > 0 ) echo '<span class="wcscwe-badge">' . esc_html( $v['percentage'] ) . '٪</span>'; $this->card_end();
	}
}

final class Cashback_Estimate_Widget extends Base_Widget {
	public function get_name(): string { return 'wcscw-cashback-estimate'; }
	public function get_title(): string { return 'تخمین کش‌بک سبد'; }
	public function get_icon(): string { return 'eicon-cart-medium'; }
	protected function register_controls(): void { $this->common_content_controls( 'کش‌بک تقریبی این خرید' ); $this->common_style_controls(); }
	protected function render(): void { $s=$this->settings(); $v=WC()->cart ? wcscw()->views()->get_cart_cashback_estimate() : array( 'amount'=>'0','currency'=>get_woocommerce_currency() ); $this->card_start($s['title']); echo '<strong class="wcscwe-value">'.$this->money($v['amount'],$v['currency']).'</strong><small>' . esc_html( $this->message( 'cart_estimate_note' ) ) . '</small>'; $this->card_end(); }
}

final class Wallet_Redeem_Widget extends Base_Widget {
	public function get_name(): string { return 'wcscw-wallet-redeem'; }
	public function get_title(): string { return 'کارت استفاده از کیف پول'; }
	public function get_icon(): string { return 'eicon-call-to-action'; }
	protected function register_controls(): void { $this->common_content_controls( 'استفاده از اعتبار کیف پول' ); $this->common_style_controls(); }
	protected function render(): void { $s=$this->settings(); $v=wcscw()->views()->get_user_wallet_summary(get_current_user_id()); $this->card_start($s['title']); echo '<p>' . esc_html( $this->message( 'wallet_checkout_available' ) ) . ' <strong>'.$this->money($v['balance'],$v['currency']).'</strong></p><small>' . esc_html( $this->message( 'elementor_checkout_only_note' ) ) . '</small><a class="wcscwe-button" href="'.esc_url(wc_get_checkout_url()).'">' . esc_html( $this->message( 'elementor_checkout_link' ) ) . '</a>'; $this->card_end(); }
}

final class Wallet_Stats_Widget extends Base_Widget {
	public function get_name(): string { return 'wcscw-wallet-stats'; }
	public function get_title(): string { return 'آمار کیف پول'; }
	public function get_icon(): string { return 'eicon-counter'; }
	protected function register_controls(): void { $this->common_content_controls( 'آمار اعتبار من' ); $this->common_style_controls(); }
	protected function render(): void { $s=$this->settings(); $v=wcscw()->views()->get_user_wallet_summary(get_current_user_id()); $this->card_start($s['title']); echo '<div class="wcscwe-grid"><span>' . esc_html( $this->message( 'account_total_earned_label' ) ) . ' <b>'.$this->money($v['total_earned'],$v['currency']).'</b></span><span>' . esc_html( $this->message( 'account_total_spent_label' ) ) . ' <b>'.$this->money($v['total_spent'],$v['currency']).'</b></span><span>' . esc_html( $this->message( 'elementor_transaction_count' ) ) . ' <b>'.esc_html((string)$v['transaction_count']).'</b></span><span>' . esc_html( $this->message( 'account_pending_label' ) ) . ' <b>'.$this->money($v['pending_balance'],$v['currency']).'</b></span></div>'; $this->card_end(); }
}

final class Wallet_Button_Widget extends Base_Widget {
	public function get_name(): string { return 'wcscw-wallet-button'; }
	public function get_title(): string { return 'دکمه کیف پول'; }
	public function get_icon(): string { return 'eicon-button'; }
	protected function register_controls(): void { $this->common_content_controls( 'کیف پول من' ); $this->common_style_controls(); }
	protected function render(): void { $s=$this->settings(); $v=wcscw()->views()->get_user_wallet_summary(get_current_user_id()); echo '<div class="wcscwe-card wcscwe-button-card" dir="rtl"><a class="wcscwe-button" href="'.esc_url(wc_get_account_endpoint_url('wallet')).'">'.esc_html($s['title']).' <span>'.$this->money($v['balance'],$v['currency']).'</span></a></div>'; }
}
