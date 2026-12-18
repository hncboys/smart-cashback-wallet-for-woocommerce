<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Frontend;

use SaeedGholami\WCSmartCashback\Cashback\Calculator;
use SaeedGholami\WCSmartCashback\Cashback\Rule_Engine;
use SaeedGholami\WCSmartCashback\Logger;
use SaeedGholami\WCSmartCashback\Message_Registry;
use SaeedGholami\WCSmartCashback\Money;
use SaeedGholami\WCSmartCashback\Settings;

/**
 * The one canonical resolver for every product cashback presentation surface.
 */
final class Product_Cashback_View_Service {
	private ?Rule_Engine $rules;
	private ?Calculator $calculator;

	public function __construct( ?Rule_Engine $rules = null, ?Calculator $calculator = null ) {
		$this->rules = $rules;
		$this->calculator = $calculator;
	}

	public function resolve( \WC_Product $product, array $context = array() ): array {
		$view = $this->combine_views(
			$product,
			array(
				$this->resolve_product_rule( $product ),
				$this->resolve_category_rule( $product ),
				$this->resolve_persisted_rule( $product ),
			)
		);
		$view = array_merge(
			array(
				'eligible' => false,
				'amount' => '0',
				'formatted_amount' => '',
				'percentage' => '0',
				'product_id' => $product->get_id(),
				'product_name' => sanitize_text_field( $product->get_name() ),
				'expires_at' => '',
				'start_date' => null,
				'expiry_date' => null,
				'minimum_quantity' => 1,
				'source' => 'none',
				'rule_ids' => array(),
				'is_estimate' => true,
				'reason' => 'no_rule',
			),
			$view
		);
		$view['formatted_amount'] = $view['eligible'] ? wc_price( $view['amount'] ) : '';
		$message_amount = $view['formatted_amount']
			? html_entity_decode(
				wp_strip_all_tags( $view['formatted_amount'] ),
				ENT_QUOTES | ENT_HTML5,
				(string) get_option( 'blog_charset', 'UTF-8' ) ?: 'UTF-8'
			)
			: '';
		$view['start_date'] = $view['starts_at'] ?? null;
		$view['expiry_date'] = $view['expires_at'] ?: null;
		$required_status = (string) Settings::get( 'credit_status', 'processing' );
		$view['message_key'] = $view['eligible']
			? ( 'completed' === $required_status ? 'product_pending' : 'product_available' )
			: 'product_estimate';
		$view['message'] = Message_Registry::render(
			$view['message_key'],
			array(
				'cashback_amount' => $message_amount,
				'cashback_percent' => $view['percentage'] ? $view['percentage'] . '٪' : '',
				'product_name' => $view['product_name'],
				'wallet_expiry' => $view['expires_at'],
				'required_order_status' => wc_get_order_status_name( $required_status ),
			),
			true
		);
		$view = apply_filters( 'wcscw_product_cashback_view', $view, $product, $context );
		if ( 'yes' === Settings::get( 'product_notice_debug', 'no' ) ) {
			Logger::log(
				'debug',
				'Product cashback view resolved.',
				array(
					'product_id' => $product->get_id(),
					'product_type' => $product->get_type(),
					'variation_id' => $product->is_type( 'variation' ) ? $product->get_id() : 0,
					'user_id' => get_current_user_id(),
					'rule_ids' => $view['rule_ids'],
					'amount' => $view['amount'],
					'view_model' => $view,
					'eligible' => $view['eligible'],
					'source' => $view['source'],
					'reason' => $view['reason'],
				)
			);
		}
		return $view;
	}

	private function combine_views( \WC_Product $product, array $views ): array {
		$views = array_values( array_filter( $views, static fn( array $view ): bool => ! empty( $view['eligible'] ) ) );
		if ( ! $views ) {
			return array( 'eligible' => false, 'reason' => 'no_rule' );
		}
		if ( 1 === count( $views ) ) {
			return $views[0];
		}
		$components = array();
		$rule_ids = array();
		foreach ( $views as $index => $candidate ) {
			$rule_ids = array_merge( $rule_ids, (array) ( $candidate['rule_ids'] ?? array() ) );
			if ( ! empty( $candidate['components'] ) ) {
				$components = array_merge( $components, $candidate['components'] );
				continue;
			}
			$components[] = array(
				'key' => 'product_view_' . $index,
				'enabled' => true,
				'type' => 'fixed',
				'value' => (string) $candidate['amount'],
				'base' => (string) $product->get_price(),
				'quantity' => 1,
				'cap' => null,
				'priority' => (int) ( $candidate['priority'] ?? 0 ),
				'combinable' => $candidate['combinable'] ?? true,
			);
		}
		$exclusive = array_values( array_filter( $components, static fn( array $component ): bool => array_key_exists( 'combinable', $component ) && ! $component['combinable'] ) );
		if ( $exclusive ) {
			usort( $exclusive, static fn( array $a, array $b ): int => (int) ( $b['priority'] ?? 0 ) <=> (int) ( $a['priority'] ?? 0 ) );
			$components = array( $exclusive[0] );
		}
		$result = $this->calculator()->calculate(
			(string) $product->get_price(),
			$components,
			(string) Settings::get( 'combination_mode', 'sum' ),
			wc_get_price_decimals()
		);
		$view = $views[0];
		$view['eligible'] = Money::units( $result['amount'] ) > 0;
		$view['amount'] = $result['amount'];
		$view['percentage'] = 1 === count( $components ) && in_array( $components[0]['type'], array( 'percentage', 'cart_percentage' ), true ) ? wc_format_decimal( $components[0]['value'], 2 ) : '0';
		$view['source'] = implode( '+', array_values( array_unique( array_column( $views, 'source' ) ) ) );
		$view['rule_ids'] = array_values( array_unique( $rule_ids ) );
		$view['reason'] = $view['eligible'] ? 'eligible' : 'zero_amount';
		return $view;
	}

	private function calculator(): Calculator {
		$this->calculator ??= new Calculator();
		return $this->calculator;
	}

	private function resolve_persisted_rule( \WC_Product $product ): array {
		if ( ! class_exists( Rule_Engine::class ) || ! class_exists( Calculator::class ) ) {
			return array( 'eligible' => false, 'reason' => 'rule_engine_unavailable' );
		}
		$this->rules ??= new Rule_Engine();
		$components = $this->rules->components_for_product( $product );
		if ( ! $components ) {
			return array( 'eligible' => false, 'reason' => 'no_persisted_rule' );
		}
		$result = $this->calculator()->calculate(
			(string) $product->get_price(),
			$components,
			(string) Settings::get( 'combination_mode', 'sum' ),
			wc_get_price_decimals()
		);
		$single = 1 === count( $components ) ? $components[0] : null;
		return array(
			'eligible' => Money::units( $result['amount'] ) > 0,
			'amount' => $result['amount'],
			'percentage' => $single && in_array( $single['type'], array( 'percentage', 'cart_percentage' ), true ) ? wc_format_decimal( $single['value'], 2 ) : '0',
			'product_id' => $product->get_id(),
			'product_name' => sanitize_text_field( $product->get_name() ),
			'expires_at' => '',
			'starts_at' => '',
			'minimum_quantity' => 1,
			'source' => 'persisted_rule',
			'rule_ids' => array_values( array_map( static fn( array $component ): string => 'rule:' . (int) $component['rule_id'], $components ) ),
			'is_estimate' => true,
			'reason' => Money::units( $result['amount'] ) > 0 ? 'eligible' : 'zero_amount',
			'components' => $components,
		);
	}

	private function resolve_product_rule( \WC_Product $product ): array {
		$source = $product;
		$enabled = 'yes' === $source->get_meta( '_wcscw_enabled' );
		if ( ! $enabled && $product->is_type( 'variation' ) && 'yes' === $product->get_meta( '_wcscw_inherit' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( $parent ) {
				$source = $parent;
				$enabled = 'yes' === $parent->get_meta( '_wcscw_enabled' );
			}
		}
		$display_was_configured = 'yes' === $source->get_meta( '_wcscw_display_configured' );
		if ( ! $enabled || ( $display_was_configured && 'no' === $source->get_meta( '_wcscw_display' ) ) ) {
			return array( 'eligible' => false, 'reason' => $enabled ? 'display_explicitly_disabled' : 'no_product_rule' );
		}
		$today = wp_date( 'Y-m-d', null, wp_timezone() );
		$starts = (string) $source->get_meta( '_wcscw_starts_at' );
		$ends = (string) $source->get_meta( '_wcscw_ends_at' );
		if ( ( $starts && $today < $starts ) || ( $ends && $today > $ends ) ) {
			return array( 'eligible' => false, 'reason' => 'outside_schedule' );
		}
		if ( 'yes' !== Settings::get( 'allow_sale_products', 'yes' ) && $product->is_on_sale() ) {
			return array( 'eligible' => false, 'reason' => 'sale_excluded' );
		}
		$type = (string) $source->get_meta( '_wcscw_type' ) ?: 'fixed';
		$value = (string) $source->get_meta( '_wcscw_value' );
		$amount = 'percentage' === $type ? Money::percentage( (string) $product->get_price(), $value ) : $value;
		$cap = (string) $source->get_meta( '_wcscw_cap' );
		if ( $cap && Money::units( $amount ) > Money::units( $cap ) ) {
			$amount = $cap;
		}
		return array(
			'eligible' => Money::units( $amount ) > 0,
			'amount' => wc_format_decimal( $amount, wc_get_price_decimals() ),
			'percentage' => 'percentage' === $type ? wc_format_decimal( $value, 2 ) : '0',
			'product_id' => $product->get_id(),
			'product_name' => sanitize_text_field( $product->get_name() ),
			'expires_at' => sanitize_text_field( $ends ),
			'starts_at' => sanitize_text_field( $starts ),
			'minimum_quantity' => max( 1, (int) $source->get_meta( '_wcscw_min_quantity' ) ),
			'source' => $product->is_type( 'variation' ) && $source->get_id() !== $product->get_id() ? 'parent_product' : 'product',
			'rule_ids' => array( 'product:' . $source->get_id() ),
			'is_estimate' => true,
			'reason' => Money::units( $amount ) > 0 ? 'eligible' : 'zero_amount',
			'priority' => (int) $source->get_meta( '_wcscw_priority' ),
			'combinable' => 'no' !== $source->get_meta( '_wcscw_combinable' ),
		);
	}

	private function resolve_category_rule( \WC_Product $product ): array {
		$product_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		$today = wp_date( 'Y-m-d', null, wp_timezone() );
		$candidates = array();
		$term_ids = wc_get_product_term_ids( $product_id, 'product_cat' );
		foreach ( $term_ids as $term_id ) {
			$term_ids = array_merge( $term_ids, get_ancestors( $term_id, 'product_cat', 'taxonomy' ) );
		}
		foreach ( array_values( array_unique( array_map( 'absint', $term_ids ) ) ) as $term_id ) {
			if ( 'yes' !== get_term_meta( $term_id, '_wcscw_category_enabled', true ) ) {
				continue;
			}
			$starts = (string) get_term_meta( $term_id, '_wcscw_category_starts_at', true );
			$ends = (string) get_term_meta( $term_id, '_wcscw_category_ends_at', true );
			if ( ( $starts && $today < $starts ) || ( $ends && $today > $ends ) ) {
				continue;
			}
			$type = (string) get_term_meta( $term_id, '_wcscw_category_type', true ) ?: 'percentage';
			$value = (string) get_term_meta( $term_id, '_wcscw_category_value', true );
			$amount = 'percentage' === $type ? Money::percentage( (string) $product->get_price(), $value ) : $value;
			$cap = (string) get_term_meta( $term_id, '_wcscw_category_cap', true );
			if ( $cap && Money::units( $amount ) > Money::units( $cap ) ) {
				$amount = $cap;
			}
			if ( Money::units( $amount ) <= 0 ) {
				continue;
			}
			$candidates[] = array(
				'amount' => $amount,
				'percentage' => 'percentage' === $type ? $value : '0',
				'priority' => (int) get_term_meta( $term_id, '_wcscw_category_priority', true ),
				'depth' => count( get_ancestors( $term_id, 'product_cat', 'taxonomy' ) ),
				'expires_at' => $ends,
				'starts_at' => $starts,
				'term_id' => (int) $term_id,
				'combinable' => 'no' !== get_term_meta( $term_id, '_wcscw_category_combinable', true ),
			);
		}
		if ( ! $candidates ) {
			return array( 'eligible' => false, 'reason' => 'no_category_rule' );
		}
		$mode = (string) Settings::get( 'category_combination_mode', 'maximum' );
		if ( 'sum' === $mode ) {
			$selected = array_shift( $candidates );
			$rule_ids = array( 'category:' . $selected['term_id'] );
			foreach ( $candidates as $candidate ) {
				$selected['amount'] = Money::add( $selected['amount'], $candidate['amount'] );
				$rule_ids[] = 'category:' . $candidate['term_id'];
				$selected['priority'] = max( $selected['priority'], $candidate['priority'] );
				$selected['combinable'] = $selected['combinable'] && $candidate['combinable'];
			}
			$selected['percentage'] = '0';
		} else {
			usort(
				$candidates,
				static fn( array $a, array $b ): int => match ( $mode ) {
					'minimum' => Money::units( $a['amount'] ) <=> Money::units( $b['amount'] ),
					'priority' => $b['priority'] <=> $a['priority'],
					'deepest' => $b['depth'] <=> $a['depth'],
					'parent' => $a['depth'] <=> $b['depth'],
					default => Money::units( $b['amount'] ) <=> Money::units( $a['amount'] ),
				}
			);
			$selected = $candidates[0];
			$rule_ids = array( 'category:' . $selected['term_id'] );
		}
		return array(
			'eligible' => true,
			'amount' => wc_format_decimal( $selected['amount'], wc_get_price_decimals() ),
			'percentage' => wc_format_decimal( $selected['percentage'], 2 ),
			'product_id' => $product->get_id(),
			'product_name' => sanitize_text_field( $product->get_name() ),
			'expires_at' => sanitize_text_field( $selected['expires_at'] ),
			'starts_at' => sanitize_text_field( $selected['starts_at'] ?? '' ),
			'minimum_quantity' => 1,
			'source' => 'category',
			'rule_ids' => $rule_ids,
			'is_estimate' => true,
			'reason' => 'eligible',
			'priority' => (int) $selected['priority'],
			'combinable' => (bool) $selected['combinable'],
		);
	}
}
