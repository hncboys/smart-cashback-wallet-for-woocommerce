<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

final class Provider_Registry {
	/**
	 * @return array<string,array{label:string,class:class-string,capabilities:array<int,string>,fields:array<string,string>}>
	 */
	public static function definitions(): array {
		return array(
			'melipayamak' => array(
				'label' => 'ملی‌پیامک',
				'class' => Melipayamak_Provider::class,
				'capabilities' => array( 'text', 'pattern', 'credit', 'delivery' ),
				'fields' => array( 'sms_username' => 'username', 'sms_password' => 'password', 'sms_sender' => 'sender' ),
			),
			'farapayamak' => array(
				'label' => 'فراپیامک',
				'class' => Farapayamak_Provider::class,
				'capabilities' => array( 'text', 'pattern', 'credit', 'delivery' ),
				'fields' => array( 'sms_farapayamak_username' => 'username', 'sms_farapayamak_password' => 'password', 'sms_farapayamak_sender' => 'sender' ),
			),
			'ghasedak' => array(
				'label' => 'قاصدک',
				'class' => Ghasedak_Provider::class,
				'capabilities' => array( 'text', 'pattern', 'credit', 'delivery' ),
				'fields' => array( 'sms_ghasedak_api_key' => 'api_key', 'sms_ghasedak_sender' => 'sender' ),
			),
			'farazsms' => array(
				'label' => 'فراز اس‌ام‌اس',
				'class' => Farazsms_Provider::class,
				'capabilities' => array( 'pattern', 'credit', 'delivery' ),
				'fields' => array( 'sms_farazsms_api_key' => 'api_key', 'sms_farazsms_sender' => 'sender' ),
			),
			'smsir' => array(
				'label' => 'SMS.ir',
				'class' => Smsir_Provider::class,
				'capabilities' => array( 'text', 'pattern', 'credit', 'delivery' ),
				'fields' => array( 'sms_smsir_api_key' => 'api_key', 'sms_smsir_sender' => 'sender' ),
			),
			'0098sms' => array(
				'label' => '0098SMS',
				'class' => Zero_Zero_Nine_Eight_Provider::class,
				'capabilities' => array( 'text', 'credit', 'delivery' ),
				'fields' => array( 'sms_0098sms_endpoint' => 'endpoint', 'sms_0098sms_username' => 'username', 'sms_0098sms_password' => 'password', 'sms_0098sms_sender' => 'sender' ),
			),
			'asiasms' => array(
				'label' => 'AsiaSMS',
				'class' => Asiasms_Provider::class,
				'capabilities' => array( 'text' ),
				'fields' => array( 'sms_asiasms_endpoint' => 'endpoint', 'sms_asiasms_username' => 'username', 'sms_asiasms_password' => 'password', 'sms_asiasms_sender' => 'sender' ),
			),
		);
	}

	/** @return array<string,string> */
	public static function options(): array {
		$options = array();
		foreach ( self::definitions() as $key => $definition ) {
			$options[ $key ] = $definition['label'];
		}
		return $options;
	}

	/** @return array<int,string> */
	public static function sensitive_setting_keys(): array {
		$keys = array();
		foreach ( self::definitions() as $definition ) {
			foreach ( $definition['fields'] as $setting_key => $field_type ) {
				if ( in_array( $field_type, array( 'password', 'api_key' ), true ) ) {
					$keys[] = $setting_key;
				}
			}
		}
		return $keys;
	}
}
