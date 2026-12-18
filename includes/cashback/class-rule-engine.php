<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Cashback;

use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Settings;

/**
 * Evaluates persisted cart/category rules against the final WooCommerce order.
 */
final class Rule_Engine {
	/** @var array<int,array<string,mixed>>|null */
	private ?array $preview_rules = null;

	/**
	 * Evaluate persisted rules against the live cart before an order exists.
	 *
	 * @param array<int,array<string,mixed>> $items
	 */
	public function components_for_cart( array $items, string $eligible ): array {
		return $this->preview_components( $items, $eligible, false );
	}

	/**
	 * Return only rules that can be determined from a product page context.
	 */
	public function components_for_product( \WC_Product $product ): array {
		$product_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		$items = array(
			array(
				'data' => $product,
				'quantity' => 1,
				'line_total' => (string) $product->get_price(),
				'product_id' => $product_id,
				'variation_id' => $product->is_type( 'variation' ) ? $product->get_id() : 0,
			),
		);
		return $this->preview_components( $items, (string) $product->get_price(), true );
	}

	public function components_for_order( \WC_Order $order, string $eligible ): array {
		global $wpdb;
		$order_timestamp = $order->get_date_created() ? $order->get_date_created()->getTimestamp() : time();
		$now = gmdate( 'Y-m-d H:i:s', $order_timestamp );
		$rules = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . Database::table( 'rules' ) . " WHERE status='active' AND (starts_at IS NULL OR starts_at<=%s) AND (ends_at IS NULL OR ends_at>=%s) ORDER BY priority DESC,id ASC",
				$now,
				$now
			),
			ARRAY_A
		);
		$context    = $this->context( $order, $order_timestamp );
		$components = $this->category_meta_components( $order, $order_timestamp );
		foreach ( $rules as $rule ) {
			$conditions = json_decode( (string) ( $rule['conditions'] ?? '{}' ), true );
			$conditions = is_array( $conditions ) ? $conditions : array();
			if ( ! $this->matches( $order, $conditions, $context ) ) {
				continue;
			}
			$base = $eligible;
			if ( 'category' === $rule['type'] ) {
				$base = $this->category_base( $order, array_map( 'absint', (array) ( $conditions['category_ids'] ?? array() ) ) );
				if ( Money::units( $base ) <= 0 ) {
					continue;
				}
			}
			$outcome = $this->outcome( $conditions, (string) $rule['amount'], $base, (int) $context['quantity'] );
			if ( ! $outcome ) {
				continue;
			}
			$components[] = array(
				'key'        => ( 'category' === $rule['type'] ? 'category_rule_' : 'cart_' ) . $rule['id'],
				'enabled'    => true,
				'type'       => $outcome['type'],
				'value'      => $outcome['value'],
				'quantity'   => $outcome['quantity'],
				'base'       => $base,
				'cap'        => isset( $conditions['cap'] ) && '' !== $conditions['cap'] ? $conditions['cap'] : null,
				'priority'   => (int) $rule['priority'],
				'rule_id'    => (int) $rule['id'],
				'rule_title' => (string) $rule['title'],
				'combinable' => ! empty( $rule['combinable'] ),
				'expiry_days' => $outcome['expiry_days'],
			);
			if ( ! empty( $rule['stop_processing'] ) ) {
				break;
			}
		}
		return $components;
	}

	/** @return array<int,array<string,mixed>> */
	private function active_preview_rules( string $now, bool $cache ): array {
		if ( $cache && null !== $this->preview_rules ) {
			return $this->preview_rules;
		}
		global $wpdb;
		$rules = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . Database::table( 'rules' ) . " WHERE status='active' AND (starts_at IS NULL OR starts_at<=%s) AND (ends_at IS NULL OR ends_at>=%s) ORDER BY priority DESC,id ASC",
				$now,
				$now
			),
			ARRAY_A
		);
		$rules = is_array( $rules ) ? $rules : array();
		if ( $cache ) {
			$this->preview_rules = $rules;
		}
		return $rules;
	}

	/**
	 * @param array<int,array<string,mixed>> $items
	 */
	private function preview_components( array $items, string $eligible, bool $product_page ): array {
		$timestamp = time();
		$now = gmdate( 'Y-m-d H:i:s', $timestamp );
		$rules = $this->active_preview_rules( $now, $product_page );
		$context = $this->preview_context( $items, $eligible, $timestamp );
		$components = array();
		foreach ( $rules ?: array() as $rule ) {
			if ( $product_page && 'category' !== (string) $rule['type'] ) {
				continue;
			}
			$conditions = json_decode( (string) ( $rule['conditions'] ?? '{}' ), true );
			$conditions = is_array( $conditions ) ? $conditions : array();
			if ( $product_page && ! $this->product_preview_is_deterministic( $conditions ) ) {
				continue;
			}
			if ( ! $this->matches_preview( $conditions, $context ) ) {
				continue;
			}
			$base = $eligible;
			if ( 'category' === (string) $rule['type'] ) {
				$base = $this->preview_category_base( $items, array_map( 'absint', (array) ( $conditions['category_ids'] ?? array() ) ) );
				if ( Money::units( $base ) <= 0 ) {
					continue;
				}
			}
			$outcome = $this->outcome( $conditions, (string) $rule['amount'], $base, (int) $context['quantity'] );
			if ( ! $outcome ) {
				continue;
			}
			$components[] = array(
				'key' => ( 'category' === (string) $rule['type'] ? 'category_rule_' : 'cart_' ) . $rule['id'],
				'enabled' => true,
				'type' => $outcome['type'],
				'value' => $outcome['value'],
				'quantity' => $outcome['quantity'],
				'base' => $base,
				'cap' => isset( $conditions['cap'] ) && '' !== $conditions['cap'] ? $conditions['cap'] : null,
				'priority' => (int) $rule['priority'],
				'rule_id' => (int) $rule['id'],
				'rule_title' => (string) $rule['title'],
				'combinable' => ! empty( $rule['combinable'] ),
				'expiry_days' => $outcome['expiry_days'],
			);
			if ( ! empty( $rule['stop_processing'] ) ) {
				break;
			}
		}
		return $components;
	}

	/** @param array<int,array<string,mixed>> $items */
	private function preview_context( array $items, string $eligible, int $timestamp ): array {
		$product_ids = array();
		$category_ids = array();
		$quantities = array();
		$quantity = 0;
		$unique = array();
		$has_sale = false;
		foreach ( $items as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$product_id = absint( $item['product_id'] ?? ( $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id() ) );
			$variation_id = absint( $item['variation_id'] ?? ( $product->is_type( 'variation' ) ? $product->get_id() : 0 ) );
			$item_quantity = max( 1, absint( $item['quantity'] ?? 1 ) );
			$quantity += $item_quantity;
			$product_ids[] = $product_id;
			if ( $variation_id ) {
				$product_ids[] = $variation_id;
			}
			$unique[] = $variation_id ?: $product_id;
			$quantities[ $product_id ] = ( $quantities[ $product_id ] ?? 0 ) + $item_quantity;
			$category_ids = array_merge( $category_ids, $this->product_category_ids( $product_id ) );
			$has_sale = $has_sale || $product->is_on_sale();
		}
		$user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$woocommerce = function_exists( 'WC' ) ? WC() : null;
		$session = is_object( $woocommerce ) && isset( $woocommerce->session ) ? $woocommerce->session : null;
		$customer = is_object( $woocommerce ) && isset( $woocommerce->customer ) ? $woocommerce->customer : null;
		$cart = is_object( $woocommerce ) && isset( $woocommerce->cart ) ? $woocommerce->cart : null;
		return array(
			'total' => $eligible,
			'quantity' => $quantity,
			'unique_count' => count( array_unique( $unique ) ),
			'product_ids' => array_values( array_unique( array_map( 'absint', $product_ids ) ) ),
			'category_ids' => array_values( array_unique( array_map( 'absint', $category_ids ) ) ),
			'quantities' => $quantities,
			'user_roles' => $user && isset( $user->roles ) ? (array) $user->roles : array( 'guest' ),
			'customer_type' => get_current_user_id() ? 'member' : 'guest',
			'payment_method' => $session && is_callable( array( $session, 'get' ) ) ? (string) $session->get( 'chosen_payment_method', '' ) : '',
			'shipping_methods' => $session && is_callable( array( $session, 'get' ) ) ? (array) $session->get( 'chosen_shipping_methods', array() ) : array(),
			'country' => $customer && is_callable( array( $customer, 'get_billing_country' ) ) ? (string) $customer->get_billing_country() : '',
			'state' => $customer && is_callable( array( $customer, 'get_billing_state' ) ) ? (string) $customer->get_billing_state() : '',
			'email' => $customer && is_callable( array( $customer, 'get_billing_email' ) ) ? (string) $customer->get_billing_email() : '',
			'phone' => $customer && is_callable( array( $customer, 'get_billing_phone' ) ) ? (string) $customer->get_billing_phone() : '',
			'coupon_codes' => $cart && is_callable( array( $cart, 'get_applied_coupons' ) ) ? (array) $cart->get_applied_coupons() : array(),
			'has_sale_product' => $has_sale,
			'weekday' => strtolower( wp_date( 'D', $timestamp, wp_timezone() ) ),
			'hour' => (int) wp_date( 'G', $timestamp, wp_timezone() ),
		);
	}

	private function matches_preview( array $conditions, array &$context ): bool {
		$checks = array();
		$this->compare_units( $checks, $conditions, 'min_total', $context['total'], '>=' );
		$this->compare_units( $checks, $conditions, 'max_total', $context['total'], '<=' );
		$this->compare_int( $checks, $conditions, 'min_items', $context['quantity'], '>=' );
		$this->compare_int( $checks, $conditions, 'max_items', $context['quantity'], '<=' );
		$this->compare_int( $checks, $conditions, 'min_unique_items', $context['unique_count'], '>=' );
		$this->compare_int( $checks, $conditions, 'max_unique_items', $context['unique_count'], '<=' );
		if ( ! empty( $conditions['product_ids'] ) ) {
			$checks[] = (bool) array_intersect( array_map( 'absint', (array) $conditions['product_ids'] ), $context['product_ids'] );
		}
		if ( ! empty( $conditions['excluded_product_ids'] ) && array_intersect( array_map( 'absint', (array) $conditions['excluded_product_ids'] ), $context['product_ids'] ) ) {
			return false;
		}
		if ( ! empty( $conditions['category_ids'] ) ) {
			$checks[] = (bool) array_intersect( array_map( 'absint', (array) $conditions['category_ids'] ), $context['category_ids'] );
		}
		if ( ! empty( $conditions['excluded_category_ids'] ) && array_intersect( array_map( 'absint', (array) $conditions['excluded_category_ids'] ), $context['category_ids'] ) ) {
			return false;
		}
		$this->intersects( $checks, $conditions, 'user_roles', $context['user_roles'] );
		$this->one_of( $checks, $conditions, 'payment_methods', $context['payment_method'] );
		$this->intersects( $checks, $conditions, 'shipping_methods', $context['shipping_methods'] );
		$this->one_of( $checks, $conditions, 'countries', $context['country'] );
		$this->one_of( $checks, $conditions, 'states', $context['state'] );
		$this->one_of( $checks, $conditions, 'weekdays', $context['weekday'] );
		if ( isset( $conditions['customer_type'] ) && in_array( $conditions['customer_type'], array( 'member', 'guest' ), true ) ) {
			$checks[] = $conditions['customer_type'] === $context['customer_type'];
		}
		if ( isset( $conditions['has_sale_product'] ) && in_array( $conditions['has_sale_product'], array( 'yes', 'no' ), true ) ) {
			$checks[] = ( 'yes' === $conditions['has_sale_product'] ) === $context['has_sale_product'];
		}
		if ( isset( $conditions['hour_from'] ) && '' !== $conditions['hour_from'] ) {
			$checks[] = $context['hour'] >= (int) $conditions['hour_from'];
		}
		if ( isset( $conditions['hour_to'] ) && '' !== $conditions['hour_to'] ) {
			$checks[] = $context['hour'] <= (int) $conditions['hour_to'];
		}
		if ( isset( $conditions['min_product_quantity_id'], $conditions['min_product_quantity'] ) && $conditions['min_product_quantity_id'] ) {
			$checks[] = ( $context['quantities'][ absint( $conditions['min_product_quantity_id'] ) ] ?? 0 ) >= absint( $conditions['min_product_quantity'] );
		}
		$coupon_mode = (string) ( $conditions['coupon_mode'] ?? 'any' );
		if ( 'without' === $coupon_mode ) {
			$checks[] = ! $context['coupon_codes'];
		} elseif ( 'with' === $coupon_mode ) {
			$checks[] = (bool) $context['coupon_codes'];
		}
		if ( ! empty( $conditions['email_domain'] ) ) {
			$domain = strtolower( ltrim( (string) $conditions['email_domain'], '@' ) );
			$checks[] = '' !== $context['email'] && str_ends_with( strtolower( $context['email'] ), '@' . $domain );
		}
		if ( ! empty( $conditions['phone_prefix'] ) ) {
			$phone = preg_replace( '/\D+/', '', (string) $context['phone'] ) ?? '';
			$prefix = preg_replace( '/\D+/', '', (string) $conditions['phone_prefix'] ) ?? '';
			$checks[] = '' !== $phone && str_starts_with( $phone, $prefix );
		}
		if ( $this->needs_history( $conditions ) ) {
			$context['history'] ??= $this->preview_history( $context );
			$history = $context['history'];
			if ( isset( $conditions['first_order'] ) && in_array( $conditions['first_order'], array( 'yes', 'no' ), true ) ) {
				$checks[] = ( 'yes' === $conditions['first_order'] ) === ( 0 === $history['count'] );
			}
			$this->compare_int( $checks, $conditions, 'min_previous_orders', $history['count'], '>=' );
			$this->compare_int( $checks, $conditions, 'max_previous_orders', $history['count'], '<=' );
			$this->compare_units( $checks, $conditions, 'min_lifetime_spend', $history['spent'], '>=' );
			$this->compare_units( $checks, $conditions, 'max_lifetime_spend', $history['spent'], '<=' );
		}
		if ( ! $checks ) {
			return true;
		}
		return 'or' === ( $conditions['relation'] ?? 'and' ) ? in_array( true, $checks, true ) : ! in_array( false, $checks, true );
	}

	private function product_preview_is_deterministic( array $conditions ): bool {
		$unknown = array( 'payment_methods', 'shipping_methods', 'countries', 'states', 'first_order', 'min_previous_orders', 'max_previous_orders', 'min_lifetime_spend', 'max_lifetime_spend', 'email_domain', 'phone_prefix', 'coupon_mode' );
		foreach ( $unknown as $key ) {
			$value = $conditions[ $key ] ?? '';
			if ( ! empty( $value ) && ! in_array( $value, array( 'any' ), true ) ) {
				return false;
			}
		}
		return true;
	}

	private function preview_history( array $context ): array {
		$user_id = get_current_user_id();
		if ( $user_id && function_exists( 'wc_get_customer_order_count' ) && function_exists( 'wc_get_customer_total_spent' ) ) {
			return array(
				'count' => (int) wc_get_customer_order_count( $user_id ),
				'spent' => (string) wc_get_customer_total_spent( $user_id ),
			);
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array( 'count' => 0, 'spent' => '0' );
		}
		$args = array(
			'limit' => -1,
			'return' => 'objects',
			'status' => array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-refunded' ),
		);
		if ( $user_id ) {
			$args['customer_id'] = $user_id;
		} elseif ( ! empty( $context['email'] ) ) {
			$args['billing_email'] = $context['email'];
		} else {
			return array( 'count' => 0, 'spent' => '0' );
		}
		$orders = wc_get_orders( $args );
		$spent = '0';
		foreach ( $orders as $order ) {
			$spent = Money::add( $spent, (string) $order->get_total() );
		}
		return array( 'count' => count( $orders ), 'spent' => $spent );
	}

	/** @param array<int,array<string,mixed>> $items */
	private function preview_category_base( array $items, array $categories ): string {
		$base = '0';
		foreach ( $items as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$product_id = absint( $item['product_id'] ?? ( $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id() ) );
			$terms = $this->product_category_ids( $product_id );
			if ( array_intersect( $categories, array_map( 'absint', $terms ) ) ) {
				$base = Money::add( $base, (string) ( $item['line_total'] ?? 0 ) );
			}
		}
		return $base;
	}

	private function matches( \WC_Order $order, array $conditions, array $context ): bool {
		$checks = array();
		$this->compare_units( $checks, $conditions, 'min_total', $context['total'], '>=' );
		$this->compare_units( $checks, $conditions, 'max_total', $context['total'], '<=' );
		$this->compare_int( $checks, $conditions, 'min_items', $context['quantity'], '>=' );
		$this->compare_int( $checks, $conditions, 'max_items', $context['quantity'], '<=' );
		$this->compare_int( $checks, $conditions, 'min_unique_items', $context['unique_count'], '>=' );
		$this->compare_int( $checks, $conditions, 'max_unique_items', $context['unique_count'], '<=' );
		if ( ! empty( $conditions['product_ids'] ) ) {
			$checks[] = (bool) array_intersect( array_map( 'absint', (array) $conditions['product_ids'] ), $context['product_ids'] );
		}
		if ( ! empty( $conditions['excluded_product_ids'] ) ) {
			if ( array_intersect( array_map( 'absint', (array) $conditions['excluded_product_ids'] ), $context['product_ids'] ) ) {
				return false;
			}
		}
		if ( ! empty( $conditions['category_ids'] ) ) {
			$checks[] = (bool) array_intersect( array_map( 'absint', (array) $conditions['category_ids'] ), $context['category_ids'] );
		}
		if ( ! empty( $conditions['excluded_category_ids'] ) ) {
			if ( array_intersect( array_map( 'absint', (array) $conditions['excluded_category_ids'] ), $context['category_ids'] ) ) {
				return false;
			}
		}
		$this->one_of( $checks, $conditions, 'payment_methods', $context['payment_method'] );
		$this->intersects( $checks, $conditions, 'shipping_methods', $context['shipping_methods'] );
		$this->intersects( $checks, $conditions, 'user_roles', $context['user_roles'] );
		$this->one_of( $checks, $conditions, 'countries', $context['country'] );
		$this->one_of( $checks, $conditions, 'states', $context['state'] );
		$this->one_of( $checks, $conditions, 'weekdays', $context['weekday'] );
		if ( isset( $conditions['customer_type'] ) && in_array( $conditions['customer_type'], array( 'member', 'guest' ), true ) ) {
			$checks[] = $conditions['customer_type'] === $context['customer_type'];
		}
		if ( isset( $conditions['has_sale_product'] ) && in_array( $conditions['has_sale_product'], array( 'yes', 'no' ), true ) ) {
			$checks[] = ( 'yes' === $conditions['has_sale_product'] ) === $context['has_sale_product'];
		}
		$coupon_mode = (string) ( $conditions['coupon_mode'] ?? 'any' );
		if ( 'without' === $coupon_mode ) {
			$checks[] = ! $order->get_coupon_codes();
		} elseif ( 'with' === $coupon_mode ) {
			$checks[] = (bool) $order->get_coupon_codes();
		}
		if ( isset( $conditions['hour_from'] ) && '' !== $conditions['hour_from'] ) {
			$checks[] = $context['hour'] >= (int) $conditions['hour_from'];
		}
		if ( isset( $conditions['hour_to'] ) && '' !== $conditions['hour_to'] ) {
			$checks[] = $context['hour'] <= (int) $conditions['hour_to'];
		}
		if ( ! empty( $conditions['email_domain'] ) ) {
			$domain = strtolower( ltrim( (string) $conditions['email_domain'], '@' ) );
			$checks[] = str_ends_with( strtolower( $order->get_billing_email() ), '@' . $domain );
		}
		if ( ! empty( $conditions['phone_prefix'] ) ) {
			$phone = \SaeedGholami\WCSmartCashback\Identity\Phone_Normalizer::normalize( $order->get_billing_phone() );
			$checks[] = str_starts_with( $phone, preg_replace( '/\D+/', '', (string) $conditions['phone_prefix'] ) );
		}
		if ( isset( $conditions['min_product_quantity_id'], $conditions['min_product_quantity'] ) && $conditions['min_product_quantity_id'] ) {
			$checks[] = ( $context['quantities'][ absint( $conditions['min_product_quantity_id'] ) ] ?? 0 ) >= absint( $conditions['min_product_quantity'] );
		}
		if ( $this->needs_history( $conditions ) ) {
			$history = $this->history( $order );
			if ( isset( $conditions['first_order'] ) && in_array( $conditions['first_order'], array( 'yes', 'no' ), true ) ) {
				$checks[] = ( 'yes' === $conditions['first_order'] ) === ( 0 === $history['count'] );
			}
			$this->compare_int( $checks, $conditions, 'min_previous_orders', $history['count'], '>=' );
			$this->compare_int( $checks, $conditions, 'max_previous_orders', $history['count'], '<=' );
			$this->compare_units( $checks, $conditions, 'min_lifetime_spend', $history['spent'], '>=' );
			$this->compare_units( $checks, $conditions, 'max_lifetime_spend', $history['spent'], '<=' );
		}
		if ( ! $checks ) {
			return true;
		}
		return 'or' === ( $conditions['relation'] ?? 'and' ) ? in_array( true, $checks, true ) : ! in_array( false, $checks, true );
	}

	private function context( \WC_Order $order, int $order_timestamp ): array {
		$quantity = 0;
		$product_ids = array();
		$unique_keys = array();
		$category_ids = array();
		$quantities = array();
		$has_sale = false;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$quantity += (int) $item->get_quantity();
			$product_id = (int) $item->get_product_id();
			$variation_id = (int) $item->get_variation_id();
			$product_ids[] = $product_id;
			if ( $variation_id ) {
				$product_ids[] = $variation_id;
			}
			$unique_keys[] = $variation_id ?: $product_id;
			$quantities[ $product_id ] = ( $quantities[ $product_id ] ?? 0 ) + (int) $item->get_quantity();
			$category_ids = array_merge( $category_ids, $this->product_category_ids( $product_id ) );
			$product = $item->get_product();
			$has_sale = $has_sale || ( $product && $product->is_on_sale() );
		}
		$user = $order->get_user();
		$shipping_methods = array();
		foreach ( $order->get_shipping_methods() as $method ) {
			$shipping_methods[] = (string) $method->get_method_id();
		}
		return array(
			'total' => Eligible_Order_Total::calculate( $order ),
			'quantity' => $quantity,
			'unique_count' => count( array_unique( $unique_keys ) ),
			'product_ids' => array_values( array_unique( $product_ids ) ),
			'category_ids' => array_values( array_unique( $category_ids ) ),
			'quantities' => $quantities,
			'payment_method' => $order->get_payment_method(),
			'shipping_methods' => $shipping_methods,
			'user_roles' => $user ? (array) $user->roles : array( 'guest' ),
			'customer_type' => $order->get_user_id() ? 'member' : 'guest',
			'country' => $order->get_billing_country(),
			'state' => $order->get_billing_state(),
			'has_sale_product' => $has_sale,
			'weekday' => strtolower( wp_date( 'D', $order_timestamp, wp_timezone() ) ),
			'hour' => (int) wp_date( 'G', $order_timestamp, wp_timezone() ),
		);
	}

	private function outcome( array $conditions, string $default_value, string $base, int $quantity ): ?array {
		$type  = (string) ( $conditions['value_type'] ?? 'fixed' );
		$value = $default_value;
		$units = max( 1, $quantity );
		if ( 'tiered' === $type ) {
			$selected = null;
			foreach ( (array) ( $conditions['tiers'] ?? array() ) as $tier ) {
				$minimum = Money::units( $tier['min'] ?? 0 );
				$maximum = isset( $tier['max'] ) && '' !== $tier['max'] ? Money::units( $tier['max'] ) : PHP_INT_MAX;
				if ( Money::units( $base ) >= $minimum && Money::units( $base ) <= $maximum ) {
					$selected = $tier;
				}
			}
			if ( ! $selected ) {
				return null;
			}
			$type  = in_array( $selected['type'] ?? '', array( 'fixed', 'cart_percentage' ), true ) ? $selected['type'] : 'fixed';
			$value = (string) ( $selected['value'] ?? '0' );
		} elseif ( 'per_quantity' === $type ) {
			$type  = 'fixed_per_unit';
			$units = intdiv( $quantity, max( 1, absint( $conditions['quantity_step'] ?? 1 ) ) );
		}
		return array(
			'type' => $type,
			'value' => $value,
			'quantity' => $units,
			'expiry_days' => min( 3650, absint( $conditions['expiry_days'] ?? 0 ) ),
		);
	}

	private function category_meta_components( \WC_Order $order, int $order_timestamp ): array {
		$result = array();
		$mode   = (string) Settings::get( 'category_combination_mode', 'maximum' );
		$today  = wp_date( 'Y-m-d', $order_timestamp, wp_timezone() );
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$candidates = array();
			foreach ( wc_get_product_term_ids( $item->get_product_id(), 'product_cat' ) as $term_id ) {
				if ( 'yes' !== get_term_meta( $term_id, '_wcscw_category_enabled', true ) ) {
					continue;
				}
				$starts = (string) get_term_meta( $term_id, '_wcscw_category_starts_at', true );
				$ends   = (string) get_term_meta( $term_id, '_wcscw_category_ends_at', true );
				if ( ( $starts && $today < $starts ) || ( $ends && $today > $ends ) ) {
					continue;
				}
				$candidates[] = array(
					'key' => 'category_meta_' . $item->get_product_id() . '_' . $term_id,
					'enabled' => true,
					'type' => (string) get_term_meta( $term_id, '_wcscw_category_type', true ) ?: 'percentage',
					'value' => (string) get_term_meta( $term_id, '_wcscw_category_value', true ),
					'base' => (string) $item->get_total(),
					'quantity' => (int) $item->get_quantity(),
					'cap' => (string) get_term_meta( $term_id, '_wcscw_category_cap', true ) ?: null,
					'priority' => (int) get_term_meta( $term_id, '_wcscw_category_priority', true ),
					'combinable' => 'no' !== get_term_meta( $term_id, '_wcscw_category_combinable', true ),
					'category_depth' => count( get_ancestors( $term_id, 'product_cat', 'taxonomy' ) ),
					'category_id' => $term_id,
				);
			}
			$result = array_merge( $result, $this->select_categories( $candidates, $mode ) );
		}
		return $result;
	}

	private function select_categories( array $candidates, string $mode ): array {
		if ( count( $candidates ) < 2 || 'sum' === $mode ) {
			return $candidates;
		}
		usort(
			$candidates,
			function ( array $a, array $b ) use ( $mode ): int {
				return match ( $mode ) {
					'minimum' => $this->component_units( $a ) <=> $this->component_units( $b ),
					'priority' => $b['priority'] <=> $a['priority'],
					'deepest' => $b['category_depth'] <=> $a['category_depth'],
					'parent' => $a['category_depth'] <=> $b['category_depth'],
					default => $this->component_units( $b ) <=> $this->component_units( $a ),
				};
			}
		);
		return array( $candidates[0] );
	}

	private function component_units( array $component ): int {
		return match ( $component['type'] ) {
			'percentage', 'cart_percentage' => Money::units( Money::percentage( $component['base'], $component['value'] ) ),
			'fixed_per_unit' => Money::units( Money::multiply( $component['value'], (int) $component['quantity'] ) ),
			default => Money::units( $component['value'] ),
		};
	}

	private function history( \WC_Order $order ): array {
		$args = array(
			'limit' => -1,
			'return' => 'objects',
			'exclude' => array( $order->get_id() ),
			'status' => array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-refunded' ),
		);
		if ( $order->get_user_id() ) {
			$args['customer_id'] = $order->get_user_id();
		} else {
			$args['billing_email'] = $order->get_billing_email();
		}
		$orders = wc_get_orders( $args );
		$spent  = '0';
		foreach ( $orders as $previous ) {
			$spent = Money::add( $spent, $previous->get_total() );
		}
		return array( 'count' => count( $orders ), 'spent' => $spent );
	}

	private function needs_history( array $conditions ): bool {
		return (bool) array_intersect( array_keys( $conditions ), array( 'first_order', 'min_previous_orders', 'max_previous_orders', 'min_lifetime_spend', 'max_lifetime_spend' ) );
	}

	private function compare_units( array &$checks, array $conditions, string $key, string $actual, string $operator ): void {
		if ( ! isset( $conditions[ $key ] ) || '' === $conditions[ $key ] ) {
			return;
		}
		$checks[] = '>=' === $operator ? Money::units( $actual ) >= Money::units( $conditions[ $key ] ) : Money::units( $actual ) <= Money::units( $conditions[ $key ] );
	}

	private function compare_int( array &$checks, array $conditions, string $key, int $actual, string $operator ): void {
		if ( ! isset( $conditions[ $key ] ) || '' === $conditions[ $key ] ) {
			return;
		}
		$checks[] = '>=' === $operator ? $actual >= (int) $conditions[ $key ] : $actual <= (int) $conditions[ $key ];
	}

	private function one_of( array &$checks, array $conditions, string $key, string $actual ): void {
		if ( ! empty( $conditions[ $key ] ) ) {
			$checks[] = in_array( $actual, (array) $conditions[ $key ], true );
		}
	}

	private function intersects( array &$checks, array $conditions, string $key, array $actual ): void {
		if ( ! empty( $conditions[ $key ] ) ) {
			$checks[] = (bool) array_intersect( (array) $conditions[ $key ], $actual );
		}
	}

	private function category_base( \WC_Order $order, array $categories ): string {
		$base = '0';
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( array_intersect( $categories, $this->product_category_ids( $item->get_product_id() ) ) ) {
				$base = Money::add( $base, $item->get_total() );
			}
		}
		return $base;
	}

	private function product_category_ids( int $product_id ): array {
		$categories = wc_get_product_term_ids( $product_id, 'product_cat' );
		foreach ( $categories as $category_id ) {
			$categories = array_merge( $categories, get_ancestors( $category_id, 'product_cat', 'taxonomy' ) );
		}
		return array_values( array_unique( array_map( 'absint', $categories ) ) );
	}
}
