<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Integrations\Elementor;

if ( ! class_exists( '\Elementor\Core\DynamicTags\Tag' ) ) {
	return;
}

abstract class Cashback_Dynamic_Tag extends \Elementor\Core\DynamicTags\Tag {
	public function get_group(): string {
		return 'wcscw';
	}

	public function get_categories(): array {
		return array( \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY );
	}
}

final class Wallet_Balance_Tag extends Cashback_Dynamic_Tag {
	public function get_name(): string {
		return 'wcscw-wallet-balance';
	}

	public function get_title(): string {
		return __( 'موجودی کیف پول', 'wc-smart-cashback-wallet' );
	}

	public function render(): void {
		if ( is_user_logged_in() ) {
			echo wp_kses_post( wc_price( wcscw()->views()->get_user_wallet_summary( get_current_user_id() )['balance'] ?? '0' ) );
		}
	}
}

final class Product_Cashback_Tag extends Cashback_Dynamic_Tag {
	public function get_name(): string {
		return 'wcscw-product-cashback';
	}

	public function get_title(): string {
		return __( 'کش‌بک محصول', 'wc-smart-cashback-wallet' );
	}

	public function render(): void {
		$product = wc_get_product();
		if ( $product ) {
			$view = wcscw()->views()->get_product_cashback_view( $product );
			echo $view['eligible'] ? wp_kses_post( $view['formatted_amount'] ) : '';
		}
	}
}

final class Order_Cashback_Tag extends Cashback_Dynamic_Tag {
	public function get_name(): string {
		return 'wcscw-order-cashback';
	}

	public function get_title(): string {
		return __( 'کش‌بک سفارش', 'wc-smart-cashback-wallet' );
	}

	public function render(): void {
		$order_id = absint( get_query_var( 'order-received' ) ?: get_query_var( 'view-order' ) );
		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( $order && wcscw()->views()->can_view_order_cashback( $order, array( 'order_key' => sanitize_text_field( wp_unslash( $_GET['key'] ?? '' ) ) ) ) ) {
			$view = wcscw()->views()->get_order_cashback_view( $order );
			echo wp_kses_post( wc_price( $view['amount'] ?? '0', array( 'currency' => $view['currency'] ?? get_woocommerce_currency() ) ) );
		}
	}
}
