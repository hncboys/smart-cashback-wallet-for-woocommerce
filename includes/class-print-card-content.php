<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

final class Print_Card_Content {
	/**
	 * Resolve the four canonical print-content settings.
	 *
	 * @param array<string,mixed>       $settings
	 * @param array<string,scalar|null> $values
	 * @return array{title:string,message:string,guide:string,terms:string}
	 */
	public static function resolve( array $settings, array $values = array() ): array {
		$settings = array_merge( Settings::defaults(), $settings );
		return array(
			'title' => trim( strip_tags( (string) $settings['print_title'] ) ),
			'message' => Safe_Message_Html::render( (string) $settings['print_message'], $values ),
			'guide' => Safe_Message_Html::render( (string) $settings['print_guide'], $values ),
			'terms' => Safe_Message_Html::render( (string) $settings['print_terms'], $values ),
		);
	}

	/**
	 * Preserve legacy message customizations without overwriting newer print settings.
	 *
	 * @param array<string,mixed> $settings
	 * @param array<string,mixed> $messages
	 * @return array<string,mixed>
	 */
	public static function migrate_legacy_messages( array $settings, array $messages ): array {
		$defaults = Settings::defaults();
		$definitions = Message_Registry::definitions();
		$map = array(
			'print_title' => 'print_title',
			'print_message' => 'print_thanks',
			'print_guide' => 'print_guide',
			'print_terms' => 'print_terms',
		);
		foreach ( $map as $setting_key => $message_key ) {
			$current = (string) ( $settings[ $setting_key ] ?? $defaults[ $setting_key ] );
			$legacy = isset( $messages[ $message_key ]['value'] ) ? (string) $messages[ $message_key ]['value'] : '';
			$legacy_default = (string) ( $definitions[ $message_key ]['default'] ?? '' );
			if ( $current !== (string) $defaults[ $setting_key ] || '' === trim( $legacy ) || $legacy === $legacy_default ) {
				continue;
			}
			$settings[ $setting_key ] = 'print_title' === $setting_key
				? trim( strip_tags( $legacy ) )
				: Safe_Message_Html::sanitize( $legacy );
		}
		return $settings;
	}

	/**
	 * Complete, non-sensitive sample data for the settings preview.
	 *
	 * @return array<string,string>
	 */
	public static function preview_data(): array {
		return array(
			'order_number' => '۴۳۸۴۲',
			'customer' => 'سعید غلامی',
			'phone' => '۰۹۳۵***۸۳۱۶',
			'date' => '۱۴۰۵/۰۵/۲۳',
			'order_total' => '۳۲۰٬۰۰۰ تومان',
			'amount' => '۲۵٬۰۰۰ تومان',
			'coupon_code' => 'CB-43842-9F111998',
			'cashback_type' => 'کوپن کش‌بک مهمان',
			'expiry' => '۱۴۰۵/۰۶/۲۳',
			'qr_url' => 'https://example.test/cashback-card/preview',
			'site_url' => 'https://example.test/',
		);
	}
}
