<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

interface Provider_Interface {
	public function key(): string;

	public function supports( string $capability ): bool;

	public function send_text( string $recipient, string $message ): Provider_Result;

	public function send_pattern( string $recipient, Pattern_Request $request ): Provider_Result;

	public function credit(): Provider_Result;

	public function delivery_status( string $provider_message_id ): Provider_Result;
}
