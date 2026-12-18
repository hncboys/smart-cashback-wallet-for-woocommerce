<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

use SaeedGholami\WCSmartCashback\Settings;

/**
 * Native WordPress transport for the public Melipayamak REST contract.
 */
final class Melipayamak_Provider extends Abstract_Http_Provider {
	private const BASE_URL = 'https://rest.payamak-panel.com/api/SendSMS/';

	public function key(): string {
		return 'melipayamak';
	}

	public function supports( string $capability ): bool {
		return in_array( $capability, array( 'text', 'pattern', 'credit', 'delivery' ), true );
	}

	public function send_text( string $recipient, string $message ): Provider_Result {
		$sender = trim( (string) Settings::get( 'sms_sender', '' ) );
		if ( '' === $sender ) {
			return $this->local_error( 'sender_missing', 'شماره فرستنده ملی‌پیامک وارد نشده است.', 'text' );
		}
		$body = array(
			'username' => (string) Settings::get( 'sms_username', '' ),
			'password' => (string) Settings::get( 'sms_password', '' ),
			'to'       => $recipient,
			'text'     => $message,
		);
		$body['from']    = $sender;
		$body['isflash'] = false;
		return $this->request( 'SendSMS', $body, 'text' );
	}

	public function send_pattern( string $recipient, Pattern_Request $request ): Provider_Result {
		$pattern_code = trim( $request->code );
		if ( ! preg_match( '/^\d+$/', $pattern_code ) ) {
			return $this->local_error( 'pattern_invalid', 'شناسه پترن باید یک Body ID عددی معتبر باشد.', 'pattern' );
		}
		if ( array() !== $request->named ) {
			return $this->local_error( 'pattern_parameters_incompatible', 'ملی‌پیامک فقط پارامترهای ترتیبی پترن را می‌پذیرد.', 'pattern' );
		}
		if ( array() === $request->positional ) {
			return $this->local_error( 'pattern_parameters_missing', 'پارامترهای پترن خالی است.', 'pattern' );
		}
		return $this->request(
			'BaseServiceNumber',
			array(
				'username' => (string) Settings::get( 'sms_username', '' ),
				'password' => (string) Settings::get( 'sms_password', '' ),
				'to' => $recipient,
				'text' => implode( ';', $request->positional ),
				'bodyId' => (int) $pattern_code,
			),
			'pattern',
			true
		);
	}

	public function credit(): Provider_Result {
		return $this->request(
			'GetCredit',
			array(
				'username' => (string) Settings::get( 'sms_username', '' ),
				'password' => (string) Settings::get( 'sms_password', '' ),
			),
			'credit'
		);
	}

	public function delivery_status( string $provider_message_id ): Provider_Result {
		if ( ! preg_match( '/^\d+$/', $provider_message_id ) ) {
			return $this->local_error( 'message_id_invalid', 'شناسه پیام Provider معتبر نیست.', 'delivery' );
		}
		return $this->request(
			'GetDeliveries2',
			array(
				'username' => (string) Settings::get( 'sms_username', '' ),
				'password' => (string) Settings::get( 'sms_password', '' ),
				'recId' => $provider_message_id,
			),
			'delivery'
		);
	}

	private function request( string $operation, array $body, string $request_type, bool $json = false ): Provider_Result {
		if ( '' === $body['username'] || '' === $body['password'] ) {
			return $this->local_error( 'credentials_missing', 'نام کاربری یا رمز عبور ملی‌پیامک وارد نشده است.', $request_type );
		}
		$url = self::BASE_URL . rawurlencode( $operation );
		$endpoint_failure = $this->endpoint_validation_failure( 'melipayamak', $url, $request_type );
		if ( $endpoint_failure instanceof Provider_Result ) {
			return $endpoint_failure;
		}
		$started = microtime( true );
		$headers = array( 'Accept' => 'application/json' );
		if ( $json ) {
			$headers['Content-Type'] = 'application/json; charset=utf-8';
		}
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => max( 5, min( 30, (int) Settings::get( 'sms_timeout', 10 ) ) ),
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => $headers,
				'body'        => $json ? wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : $body,
			)
		);
		$duration = (int) round( ( microtime( true ) - $started ) * 1000 );
		if ( is_wp_error( $response ) ) {
			return new Provider_Result( false, $response->get_error_code(), $response->get_error_message(), '', true, 'melipayamak', $request_type, '', $this->timestamp(), $duration );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$safe_raw = $this->redact( $raw );
		if ( $status < 200 || $status >= 300 ) {
			return new Provider_Result( false, 'http_' . $status, 'پاسخ HTTP ناموفق از ملی‌پیامک دریافت شد.', '', 429 === $status || $status >= 500, 'melipayamak', $request_type, $safe_raw, $this->timestamp(), $duration );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return new Provider_Result( false, 'invalid_json', 'پاسخ ملی‌پیامک قابل خواندن نیست.', '', false, 'melipayamak', $request_type, $safe_raw, $this->timestamp(), $duration );
		}
		$value   = isset( $data['Value'] ) ? sanitize_text_field( (string) $data['Value'] ) : '';
		$ret     = isset( $data['RetStatus'] ) ? (int) $data['RetStatus'] : 0;
		$is_query = in_array( $request_type, array( 'credit', 'delivery' ), true );
		$success = 1 === $ret && '' !== $value && is_numeric( $value ) && (
			$is_query
				? (float) $value >= 0
				: ctype_digit( $value ) && strlen( $value ) > 15
		);
		$effective_status = $ret;
		if ( ! $is_query && 1 === $ret && ! $success && is_numeric( $value ) ) {
			$effective_status = (int) $value;
		}
		$message = $this->response_message(
			$effective_status,
			isset( $data['StrRetStatus'] ) ? sanitize_text_field( (string) $data['StrRetStatus'] ) : '',
			35 === $ret
		);
		$retryable = 6 === $effective_status;
		return new Provider_Result(
			$success,
			(string) $effective_status,
			$message ?: ( $success ? 'عملیات موفق بود.' : 'عملیات ملی‌پیامک ناموفق بود.' ),
			$value,
			$retryable,
			'melipayamak',
			$request_type,
			$safe_raw,
			$this->timestamp(),
			$duration
		);
	}

	private function response_message( int $status, string $provider_message, bool $invalid_envelope = false ): string {
		if ( 35 === $status ) {
			return $invalid_envelope
				? 'ساختار درخواست پترن برای ملی‌پیامک معتبر نیست؛ نوع ارسال، ترتیب متغیرها و Body ID را بررسی کنید.'
				: 'شماره گیرنده در لیست سیاه مخابرات است؛ ارسال باید با پترن خدماتی تأییدشده انجام شود.';
		}
		$messages = array(
			-110 => 'کلید API ملی‌پیامک الزامی یا نامعتبر است؛ کلید API را در تنظیمات بررسی کنید.',
			-109 => 'IP سرور در ملی‌پیامک مجاز نیست؛ IP را در فهرست مجاز پنل ثبت کنید.',
			-5   => 'مقادیر پترن با متغیرهای Body ID هم‌خوان نیستند؛ ترتیب و تعداد پارامترها را بررسی کنید.',
			-4   => 'Body ID پترن نامعتبر یا تأییدنشده است؛ شناسه پترن خدماتی را بررسی کنید.',
			-1   => 'درخواست ملی‌پیامک نامعتبر است؛ تنظیمات ارسال را بررسی کنید.',
			0    => 'عملیات ملی‌پیامک ناموفق بود؛ پاسخ سرویس را بررسی کنید.',
			2    => 'شماره گیرنده نامعتبر است؛ شماره موبایل را بررسی کنید.',
			6    => 'سرویس ملی‌پیامک موقتاً در حال نگهداری است؛ بعداً دوباره تلاش کنید.',
			18   => 'متن یا پارامترهای پیام مجاز نیست؛ محتوا را در پنل بررسی کنید.',
			19   => 'ارسال پیام توسط ملی‌پیامک محدود شده است؛ وضعیت حساب و محدودیت‌ها را بررسی کنید.',
		);

		return $messages[ $status ] ?? $provider_message;
	}

	private function local_error( string $code, string $message, string $request_type ): Provider_Result {
		return new Provider_Result( false, $code, $message, '', false, 'melipayamak', $request_type, '', $this->timestamp(), 0 );
	}

	private function redact( string $raw ): string {
		$safe = preg_replace( '/("(?:username|password|api[_-]?key|token)"\s*:\s*")[^"]*(")/i', '$1***$2', $raw );
		foreach ( array( Settings::get( 'sms_username', '' ), Settings::get( 'sms_password', '' ) ) as $secret ) {
			$secret = (string) $secret;
			if ( '' !== $secret ) {
				$safe = str_replace( $secret, '***', (string) $safe );
			}
		}
		$safe = function_exists( 'mb_substr' ) ? mb_substr( (string) $safe, 0, 4000 ) : substr( (string) $safe, 0, 4000 );
		return trim( strip_tags( $safe ) );
	}

	private function timestamp(): string {
		return function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
	}
}
