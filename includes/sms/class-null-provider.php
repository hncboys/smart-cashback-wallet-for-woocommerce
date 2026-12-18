<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

final class Null_Provider implements Provider_Interface {
	private const UNKNOWN_PROVIDER = 'provider_unknown';
	private const UNSUPPORTED_CAPABILITY = 'capability_unsupported';

	private string $code;

	public function __construct( string $code = self::UNKNOWN_PROVIDER ) {
		$this->code = self::UNSUPPORTED_CAPABILITY === $code ? self::UNSUPPORTED_CAPABILITY : self::UNKNOWN_PROVIDER;
	}

	public function key(): string {
		return 'null';
	}

	public function supports( string $capability ): bool {
		return false;
	}

	public function send_text( string $recipient, string $message ): Provider_Result {
		return $this->failure( 'text' );
	}

	public function send_pattern( string $recipient, Pattern_Request $request ): Provider_Result {
		return $this->failure( 'pattern' );
	}

	public function credit(): Provider_Result {
		return $this->failure( 'credit' );
	}

	public function delivery_status( string $provider_message_id ): Provider_Result {
		return $this->failure( 'delivery' );
	}

	private function failure( string $request_type ): Provider_Result {
		$message = self::UNSUPPORTED_CAPABILITY === $this->code
			? 'قابلیت درخواستی توسط ارائه‌دهنده پیامک پشتیبانی نمی‌شود.'
			: 'ارائه‌دهنده پیامک انتخاب‌شده معتبر یا در دسترس نیست.';

		return new Provider_Result( false, $this->code, $message, '', false, $this->key(), $request_type );
	}
}
