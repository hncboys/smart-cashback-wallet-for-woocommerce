<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

use SaeedGholami\WCSmartCashback\Settings;

/**
 * Farapayamak's independently configured Payamak Panel REST adapter.
 */
final class Farapayamak_Provider extends Abstract_Http_Provider {
	private const BASE_URL = 'https://rest.payamak-panel.com/api/SendSMS/';

	public function key(): string {
		return 'farapayamak';
	}

	public function supports( string $capability ): bool {
		return in_array( $capability, array( 'text', 'pattern', 'credit', 'delivery' ), true );
	}

	public function send_text( string $recipient, string $message ): Provider_Result {
		$sender = trim( (string) Settings::get( 'sms_farapayamak_sender', '' ) );
		if ( '' === $sender ) {
			return $this->failure( $this->key(), 'sender_missing', 'شماره فرستنده فراپیامک وارد نشده است.', 'text' );
		}

		return $this->request(
			'SendSMS',
			array(
				'username' => (string) Settings::get( 'sms_farapayamak_username', '' ),
				'password' => (string) Settings::get( 'sms_farapayamak_password', '' ),
				'to'       => $recipient,
				'text'     => $message,
				'from'     => $sender,
				'isflash'  => false,
			),
			'text'
		);
	}

	public function send_pattern( string $recipient, Pattern_Request $request ): Provider_Result {
		$code = trim( $request->code );
		if ( ! preg_match( '/^\d+$/', $code ) ) {
			return $this->failure( $this->key(), 'pattern_invalid', 'شناسه پترن باید یک Body ID عددی معتبر باشد.', 'pattern' );
		}
		if ( array() !== $request->named ) {
			return $this->failure( $this->key(), 'pattern_parameters_incompatible', 'فراپیامک فقط پارامترهای ترتیبی پترن را می‌پذیرد.', 'pattern' );
		}
		if ( array() === $request->positional ) {
			return $this->failure( $this->key(), 'pattern_parameters_missing', 'پارامترهای پترن خالی است.', 'pattern' );
		}

		return $this->request(
			'BaseServiceNumber',
			array(
				'username' => (string) Settings::get( 'sms_farapayamak_username', '' ),
				'password' => (string) Settings::get( 'sms_farapayamak_password', '' ),
				'to'       => $recipient,
				'text'     => $request->positional,
				'bodyId'   => $code,
			),
			'pattern'
		);
	}

	public function credit(): Provider_Result {
		return $this->request(
			'GetCredit',
			array(
				'username' => (string) Settings::get( 'sms_farapayamak_username', '' ),
				'password' => (string) Settings::get( 'sms_farapayamak_password', '' ),
			),
			'credit'
		);
	}

	public function delivery_status( string $provider_message_id ): Provider_Result {
		if ( ! preg_match( '/^\d+$/', $provider_message_id ) ) {
			return $this->failure( $this->key(), 'message_id_invalid', 'شناسه پیام Provider معتبر نیست.', 'delivery' );
		}

		return $this->request(
			'GetDeliveries2',
			array(
				'username' => (string) Settings::get( 'sms_farapayamak_username', '' ),
				'password' => (string) Settings::get( 'sms_farapayamak_password', '' ),
				'recId'    => $provider_message_id,
			),
			'delivery'
		);
	}

	private function request( string $operation, array $body, string $request_type ): Provider_Result {
		$username = (string) $body['username'];
		$password = (string) $body['password'];
		if ( '' === trim( $username ) || '' === trim( $password ) ) {
			return $this->failure( $this->key(), 'credentials_missing', 'نام کاربری یا رمز عبور فراپیامک وارد نشده است.', $request_type );
		}

		$exchange = $this->form_request(
			$this->key(),
			self::BASE_URL . rawurlencode( $operation ),
			array(),
			$body,
			$request_type,
			array( $username, $password )
		);
		if ( $exchange instanceof Provider_Result ) {
			return $exchange;
		}

		$data    = $exchange['payload'];
		$value   = isset( $data['Value'] ) ? $this->clean( $data['Value'] ) : '';
		$status  = $this->exact_integer_string( $data['RetStatus'] ?? null );
		$message = isset( $data['StrRetStatus'] ) ? $this->safe_provider_message( $data['StrRetStatus'], array( $username, $password ) ) : '';
		if ( null === $status ) {
			return $this->failure( $this->key(), 'malformed_response', 'پاسخ فراپیامک وضعیت عددی معتبر ندارد.', $request_type, false, $exchange['raw'], $exchange['duration'] );
		}
		$success = '1' === $status && '' !== $value && is_numeric( $value ) && (
			in_array( $request_type, array( 'credit', 'delivery' ), true ) ? (float) $value >= 0 : (float) $value > 0
		);
		if ( $success ) {
			return $this->success( $this->key(), '1', $message ?: 'عملیات موفق بود.', $value, $request_type, $exchange['raw'], $exchange['duration'] );
		}

		return new Provider_Result(
			false,
			$status,
			$message ?: 'عملیات فراپیامک ناموفق بود.',
			$value,
			'6' === $status,
			$this->key(),
			$request_type,
			$exchange['raw'],
			$this->provider_timestamp(),
			$exchange['duration']
		);
	}
}
