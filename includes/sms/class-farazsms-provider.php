<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

use SaeedGholami\WCSmartCashback\Settings;

final class Farazsms_Provider extends Abstract_Http_Provider {
	private const BASE_URL = 'https://api.iranpayamak.com/ws/v1/';

	public function key(): string {
		return 'farazsms';
	}

	public function supports( string $capability ): bool {
		return in_array( $capability, array( 'pattern', 'credit', 'delivery' ), true );
	}

	public function send_text( string $recipient, string $message ): Provider_Result {
		return $this->failure( $this->key(), 'capability_unsupported', 'فراز اس‌ام‌اس در این افزونه فقط ارسال پترن را پشتیبانی می‌کند.', 'text' );
	}

	public function send_pattern( string $recipient, Pattern_Request $request ): Provider_Result {
		if ( '' === trim( $request->code ) ) {
			return $this->failure( $this->key(), 'pattern_invalid', 'کد پترن فراز اس‌ام‌اس وارد نشده است.', 'pattern' );
		}
		if ( array() !== $request->positional ) {
			return $this->failure( $this->key(), 'pattern_parameters_incompatible', 'فراز اس‌ام‌اس فقط پارامترهای نام‌دار پترن را می‌پذیرد.', 'pattern' );
		}
		if ( array() === $request->named ) {
			return $this->failure( $this->key(), 'pattern_parameters_missing', 'پارامترهای نام‌دار پترن فراز اس‌ام‌اس خالی است.', 'pattern' );
		}
		$sender = trim( (string) Settings::get( 'sms_farazsms_sender', '' ) );
		if ( '' === $sender ) {
			return $this->failure( $this->key(), 'sender_missing', 'شماره فرستنده فراز اس‌ام‌اس وارد نشده است.', 'pattern' );
		}

		return $this->request(
			'sms/pattern',
			'POST',
			array(
				'code'          => trim( $request->code ),
				'attributes'    => array_map( 'strval', $request->named ),
				'recipient'     => $recipient,
				'line_number'   => $sender,
				'number_format' => 'english',
			),
			'pattern'
		);
	}

	public function credit(): Provider_Result {
		return $this->request( 'account/balance', 'GET', null, 'credit' );
	}

	public function delivery_status( string $provider_message_id ): Provider_Result {
		if ( ! preg_match( '/^\d+$/', $provider_message_id ) ) {
			return $this->failure( $this->key(), 'message_id_invalid', 'شناسه درخواست فراز اس‌ام‌اس معتبر نیست.', 'delivery' );
		}
		return $this->request( 'send_request/' . rawurlencode( $provider_message_id ), 'GET', null, 'delivery' );
	}

	private function request( string $operation, string $method, ?array $body, string $request_type ): Provider_Result {
		$api_key = trim( (string) Settings::get( 'sms_farazsms_api_key', '' ) );
		if ( '' === $api_key ) {
			return $this->failure( $this->key(), 'credentials_missing', 'کلید API فراز اس‌ام‌اس وارد نشده است.', $request_type );
		}

		$exchange = $this->json_request(
			$this->key(),
			self::BASE_URL . $operation,
			$method,
			array( 'Api-Key' => $api_key ),
			$body,
			$request_type,
			array( $api_key )
		);
		if ( $exchange instanceof Provider_Result ) {
			return $exchange;
		}

		$data    = $exchange['payload'];
		$status  = isset( $data['status'] ) ? $this->clean( $data['status'] ) : '';
		$message = $this->message( $data['messages'] ?? ( $data['message'] ?? '' ), array( $api_key ) );
		if ( 'success' !== strtolower( $status ) ) {
			return $this->failure( $this->key(), $status ?: 'business_rejected', $message ?: 'درخواست فراز اس‌ام‌اس رد شد.', $request_type, false, $exchange['raw'], $exchange['duration'] );
		}

		$value = '';
		if ( 'pattern' === $request_type && isset( $data['data'] ) && is_scalar( $data['data'] ) && is_numeric( (string) $data['data'] ) && (float) $data['data'] >= 0 ) {
			$value = $this->clean( $data['data'] );
		} elseif ( 'credit' === $request_type && isset( $data['data']['balanceAmount'] ) && is_numeric( (string) $data['data']['balanceAmount'] ) ) {
			$value = $this->clean( $data['data']['balanceAmount'] );
		} elseif ( 'delivery' === $request_type && isset( $data['data'] ) && is_array( $data['data'] ) ) {
			foreach ( array( 'deliveryState', 'status', 'state' ) as $field ) {
				if ( isset( $data['data'][ $field ] ) && is_scalar( $data['data'][ $field ] ) ) {
					$value = $this->clean( $data['data'][ $field ] );
					break;
				}
			}
		}
		if ( '' === $value ) {
			return $this->failure( $this->key(), 'malformed_response', 'پاسخ موفق فراز اس‌ام‌اس مقدار مستند مورد انتظار را ندارد.', $request_type, false, $exchange['raw'], $exchange['duration'] );
		}

		return $this->success( $this->key(), $status, $message ?: 'عملیات موفق بود.', $value, $request_type, $exchange['raw'], $exchange['duration'] );
	}

	private function message( mixed $message, array $secrets ): string {
		if ( is_scalar( $message ) ) {
			return $this->safe_provider_message( $message, $secrets );
		}
		if ( is_array( $message ) ) {
			return $this->safe_provider_message( implode( '، ', array_map( 'strval', $message ) ), $secrets );
		}
		return '';
	}
}
