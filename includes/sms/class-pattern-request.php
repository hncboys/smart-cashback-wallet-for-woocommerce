<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

final class Pattern_Request {
	public function __construct(
		public readonly string $code,
		public readonly array $positional,
		public readonly array $named
	) {}
}
