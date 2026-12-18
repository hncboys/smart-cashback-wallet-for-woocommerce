<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

use SaeedGholami\WCSmartCashback\Settings;

final class Smsir_Provider extends Abstract_Http_Provider {
	private const BASE_URL = 'https://api.sms.ir/v1/';

	public function key(): string {
		return 'smsir';
	}

	public function supports( string $capability ): bool {
		return in_array( $capability, array( 'text', 'pattern', 'credit', 'delivery' ), true );
	}

	public function send_text( string $recipient, string $message ): Provider_Result {
		$sender = trim( (string) Settings::get( 'sms_smsir_sender', '' ) );
		if ( '' === $sender || ! ctype_digit( $sender ) ) {
			return $this->failure( $this->key(), 'sender_missing', 'شماره خط عددی SMS.ir وارد نشده است.', 'text' );
		}

		return $this->request(
			'send/bulk',
			'POST',
			array(
				'lineNumber'  => (int) $sender,
				'messageText' => $message,
				'mobiles'     => array( $recipient ),
				'sendDateTime' => null,
			),
			'text'
		);
	}

	public function send_pattern( string $recipient, Pattern_Request $request ): Provider_Result {
		$code = trim( $request->code );
		if ( ! preg_match( '/^\d+$/', $code ) ) {
			return $this->failure( $this->key(), 'pattern_invalid', 'شناسه قالب SMS.ir باید عددی باشد.', 'pattern' );
		}
		if ( array() !== $request->positional ) {
			return $this->failure( $this->key(), 'pattern_parameters_incompatible', 'SMS.ir فقط پارامترهای نام‌دار پترن را می‌پذیرد.', 'pattern' );
		}
		if ( array() === $request->named ) {
			return $this->failure( $this->key(), 'pattern_parameters_missing', 'پارامترهای نام‌دار پترن SMS.ir خالی است.', 'pattern' );
		}

		$parameters = array();
		foreach ( $request->named as $name => $value ) {
			$parameters[] = array( 'name' => (string) $name, 'value' => (string) $value );
		}

		return $this->request(
			'send/verify',
			'POST',
			array(
				'mobile'     => $recipient,
				'templateId' => (int) $code,
				'parameters' => $parameters,
			),
			'pattern'
		);
	}

	public function credit(): Provider_Result {
		return $this->request( 'credit', 'GET', null, 'credit' );
	}

	public function delivery_status( string $provider_message_id ): Provider_Result {
		if ( ! preg_match( '/^\d+$/', $provider_message_id ) ) {
			return $this->failure( $this->key(), 'message_id_invalid', 'شناسه پیام SMS.ir معتبر نیست.', 'delivery' );
		}
		return $this->request( 'send/' . rawurlencode( $provider_message_id ), 'GET', null, 'delivery' );
	}

	private function request( string $operation, string $method, ?array $body, string $request_type ): Provider_Result {
		$api_key = trim( (string) Settings::get( 'sms_smsir_api_key', '' ) );
		if ( '' === $api_key ) {
			return $this->failure( $this->key(), 'credentials_missing', 'کلید API سرویس SMS.ir وارد نشده است.', $request_type );
		}

		$exchange = $this->json_request(
			$this->key(),
			self::BASE_URL . $operation,
			$method,
			array( 'X-API-KEY' => $api_key ),
			$body,
			$request_type,
			array( $api_key )
		);
		if ( $exchange instanceof Provider_Result ) {
			return $exchange;
		}

		$data    = $exchange['payload'];
		$status  = $this->exact_integer_string( $data['status'] ?? null );
		$message = isset( $data['message'] ) ? $this->safe_provider_message( $data['message'], array( $api_key ) ) : '';
		if ( null === $status ) {
			return $this->failure( $this->key(), 'malformed_response', 'پاسخ SMS.ir وضعیت عددی معتبر ندارد.', $request_type, false, $exchange['raw'], $exchange['duration'] );
		}
		if ( '1' !== $status ) {
			return $this->failure( $this->key(), $status, $message ?: 'درخواست SMS.ir رد شد.', $request_type, false, $exchange['raw'], $exchange['duration'] );
		}

		$value = $this->extract_value( $data['data'] ?? null, $request_type );
		if ( '' === $value ) {
			return $this->failure( $this->key(), 'malformed_response', 'پاسخ موفق SMS.ir مقدار مستند مورد انتظار را ندارد.', $request_type, false, $exchange['raw'], $exchange['duration'] );
		}

		return $this->success( $this->key(), '1', $message ?: 'عملیات موفق بود.', $value, $request_type, $exchange['raw'], $exchange['duration'] );
	}

	private function extract_value( mixed $data, string $request_type ): string {
		if ( 'credit' === $request_type && is_numeric( $data ) && (float) $data >= 0 ) {
			return $this->clean( $data );
		}
		if ( ! is_array( $data ) ) {
			return '';
		}
		if ( 'pattern' === $request_type && isset( $data['messageId'] ) && is_numeric( $data['messageId'] ) && (float) $data['messageId'] > 0 ) {
			return $this->clean( $data['messageId'] );
		}
		if ( 'text' === $request_type && isset( $data['messageIds'][0] ) && is_numeric( $data['messageIds'][0] ) && (float) $data['messageIds'][0] > 0 ) {
			return $this->clean( $data['messageIds'][0] );
		}
		if ( 'delivery' === $request_type && array_key_exists( 'deliveryState', $data ) && is_numeric( $data['deliveryState'] ) ) {
			return $this->clean( $data['deliveryState'] );
		}
		return '';
	}
}
