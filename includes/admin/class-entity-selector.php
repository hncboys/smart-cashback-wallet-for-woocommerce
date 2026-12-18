<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Admin;

/**
 * خروجی یکسان برای انتخابگرهای جست‌وجوشونده مدیریت.
 */
final class Entity_Selector {
	public static function id( string $name ): string {
		if ( preg_match( '/^wcscw\[([a-z0-9_]+)\]$/', $name, $matches ) ) {
			return 'wcscw-' . $matches[1];
		}
		return 'wcscw-selector-' . sanitize_html_class( str_replace( array( '[', ']' ), '-', $name ) );
	}

	public static function products(
		string $name,
		string $placeholder,
		bool $multiple = true,
		array $selected = array(),
		bool $required = false
	): string {
		return self::select(
			$name,
			$placeholder,
			'wc-product-search wcscw-entity-selector',
			$multiple,
			$selected,
			$required,
			array(
				'data-action'   => 'woocommerce_json_search_products_and_variations',
				'data-security' => wp_create_nonce( 'search-products' ),
			),
			array_keys( $selected )
		);
	}

	public static function categories(
		string $name,
		string $placeholder,
		bool $multiple = true,
		array $selected = array(),
		bool $required = false
	): string {
		return self::select(
			$name,
			$placeholder,
			'wcscw-category-search wcscw-entity-selector',
			$multiple,
			$selected,
			$required,
			array(),
			array_keys( $selected )
		);
	}

	public static function customers( string $name, string $placeholder, bool $required = false ): string {
		return self::select(
			$name,
			$placeholder,
			'wc-customer-search wcscw-entity-selector',
			false,
			array(),
			$required,
			array(
				'data-action'   => 'woocommerce_json_search_customers',
				'data-security' => wp_create_nonce( 'search-customers' ),
			)
		);
	}

	public static function states( string $name, string $placeholder, string $country_selector, array $selected = array() ): string {
		$attributes = array(
			'data-country-selector' => '#' . ltrim( $country_selector, '#' ),
		);
		if ( ! $selected ) {
			$attributes['disabled'] = 'disabled';
		}
		return self::select(
			$name,
			$placeholder,
			'wcscw-state-search wcscw-entity-selector',
			true,
			$selected,
			false,
			$attributes,
			array_keys( $selected )
		);
	}

	public static function choices(
		string $name,
		string $placeholder,
		array $options,
		bool $multiple = true,
		bool $required = false,
		array $selected_values = array()
	): string {
		foreach ( $selected_values as $selected_value ) {
			$key = (string) $selected_value;
			if ( '' !== $key && ! array_key_exists( $key, $options ) ) {
				$options[ $key ] = 'گزینه ناموجود (' . $key . ')';
			}
		}
		return self::select(
			$name,
			$placeholder,
			'wcscw-enhanced-select wcscw-entity-selector',
			$multiple,
			$options,
			$required,
			array(),
			$selected_values
		);
	}

	private static function select(
		string $name,
		string $placeholder,
		string $classes,
		bool $multiple,
		array $options,
		bool $required,
		array $attributes = array(),
		array $selected_values = array()
	): string {
		$field_name = $multiple ? $name . '[]' : $name;
		$html       = '<select id="' . esc_attr( self::id( $name ) ) . '" class="' . esc_attr( $classes ) . '" name="' . esc_attr( $field_name ) . '" data-placeholder="' . esc_attr( $placeholder ) . '" data-allow_clear="true" style="width:100%"';
		$html      .= $multiple ? ' multiple="multiple"' : '';
		$html      .= $required ? ' required' : '';
		foreach ( $attributes as $attribute => $value ) {
			$html .= ' ' . esc_attr( $attribute ) . '="' . esc_attr( $value ) . '"';
		}
		$html .= '>';
		if ( ! $multiple ) {
			$html .= '<option value=""></option>';
		}
		foreach ( $options as $value => $label ) {
			$is_selected = in_array( (string) $value, array_map( 'strval', $selected_values ), true );
			$html       .= '<option value="' . esc_attr( (string) $value ) . '"' . ( $is_selected ? ' selected="selected"' : '' ) . '>' . esc_html( (string) $label ) . '</option>';
		}
		return $html . '</select>';
	}
}
