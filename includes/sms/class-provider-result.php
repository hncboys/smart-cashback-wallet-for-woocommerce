<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

final class Provider_Result {
	public function __construct(
		public readonly bool $success,
		public readonly string $code,
		public readonly string $message,
		public readonly string $value = '',
		public readonly bool $retryable = false,
		public readonly string $provider = 'melipayamak',
		public readonly string $request_type = '',
		public readonly string $raw_response = '',
		public readonly string $sent_at = '',
		public readonly int $duration_ms = 0
	) {}

	public function safe_context(): array {
		return array(
			'provider'            => $this->provider,
			'request_type'        => $this->request_type,
			'response_code'       => $this->code,
			'provider_message_id' => $this->value,
			'raw_response'        => $this->raw_response,
			'retryable'           => $this->retryable,
			'sent_at'             => $this->sent_at,
			'duration_ms'         => $this->duration_ms,
		);
	}
}
