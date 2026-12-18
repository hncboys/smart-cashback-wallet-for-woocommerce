<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

use SaeedGholami\WCSmartCashback\Settings;

final class Asiasms_Provider extends Abstract_Http_Provider {
	private const PUBLISHED_HTTP_ENDPOINT = 'http://api.asiasms.ir:8080/Messages/Send';

	public function key(): string {
		return 'asiasms';
	}

	public function supports( string $capability ): bool {
		return 'text' === $capability;
	}

	public function send_text( string $recipient, string $message ): Provider_Result {
		$endpoint = trim( (string) Settings::get( 'sms_asiasms_endpoint', self::PUBLISHED_HTTP_ENDPOINT ) );
		$endpoint_failure = $this->endpoint_validation_failure(
			$this->key(),
			$endpoint,
			'text',
			'secure_endpoint_required',
			'AsiaSMS فقط با endpoint اختصاصی HTTPS قابل استفاده است؛ نشانی HTTP منتشرشده مسدود است.'
		);
		if ( $endpoint_failure instanceof Provider_Result ) {
			return $endpoint_failure;
		}
		$username = trim( (string) Settings::get( 'sms_asiasms_username', '' ) );
		$password = (string) Settings::get( 'sms_asiasms_password', '' );
		if ( '' === $username || '' === trim( $password ) ) {
			return $this->failure( $this->key(), 'credentials_missing', 'نام کاربری یا رمز عبور AsiaSMS وارد نشده است.', 'text' );
		}

		$exchange = $this->json_request(
			$this->key(),
			$endpoint,
			'POST',
			array( 'username' => $username, 'password' => $password ),
			array(
				'SmsText'   => $message,
				'Receivers' => $this->international_recipient( $recipient ),
				'SenderId'  => trim( (string) Settings::get( 'sms_asiasms_sender', '' ) ),
				'IsUnicode' => true,
				'IsFlash'   => false,
				'UDH'       => '',
				'CheckId'   => '',
			),
			'text',
			array( $username, $password )
		);
		if ( $exchange instanceof Provider_Result ) {
			return $exchange;
		}

		$data       = $exchange['payload'];
		$is_success = true === ( $data['IsSuccessful'] ?? false );
		$status     = isset( $data['StatusCode'] ) ? (string) $data['StatusCode'] : 'business_rejected';
		if ( ! $is_success || '0' !== $status ) {
			return $this->failure( $this->key(), $status, 'درخواست AsiaSMS رد شد.', 'text', false, $exchange['raw'], $exchange['duration'] );
		}
		$batch_id = isset( $data['BatchId'] ) && is_scalar( $data['BatchId'] ) ? $this->clean( $data['BatchId'] ) : '';
		if ( '' === $batch_id ) {
			return $this->failure( $this->key(), 'malformed_response', 'پاسخ موفق AsiaSMS شناسه BatchId ندارد.', 'text', false, $exchange['raw'], $exchange['duration'] );
		}

		return $this->success( $this->key(), '0', 'ارسال AsiaSMS موفق بود.', $batch_id, 'text', $exchange['raw'], $exchange['duration'] );
	}

	public function send_pattern( string $recipient, Pattern_Request $request ): Provider_Result {
		return $this->unsupported( 'pattern' );
	}

	public function credit(): Provider_Result {
		return $this->unsupported( 'credit' );
	}

	public function delivery_status( string $provider_message_id ): Provider_Result {
		return $this->unsupported( 'delivery' );
	}

	private function unsupported( string $request_type ): Provider_Result {
		return $this->failure( $this->key(), 'capability_unsupported', 'این قابلیت در قرارداد امن AsiaSMS پشتیبانی نمی‌شود.', $request_type );
	}

	private function international_recipient( string $recipient ): string {
		$recipient = preg_replace( '/\D+/', '', $recipient ) ?? '';
		if ( str_starts_with( $recipient, '09' ) ) {
			return '98' . substr( $recipient, 1 );
		}
		return $recipient;
	}
}
