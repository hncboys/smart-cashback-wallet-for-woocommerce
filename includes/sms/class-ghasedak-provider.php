<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

use SaeedGholami\WCSmartCashback\Settings;

final class Ghasedak_Provider extends Abstract_Http_Provider {
	private const BASE_URL = 'https://gateway.ghasedak.me/rest/api/v1/webservice/';

	public function key(): string {
		return 'ghasedak';
	}

	public function supports( string $capability ): bool {
		return in_array( $capability, array( 'text', 'pattern', 'credit', 'delivery' ), true );
	}

	public function send_text( string $recipient, string $message ): Provider_Result {
		$body = array( 'message' => $message, 'receptor' => $recipient );
		$sender = trim( (string) Settings::get( 'sms_ghasedak_sender', '' ) );
		if ( '' !== $sender ) {
			$body['lineNumber'] = $sender;
		}
		return $this->request( 'sendsinglesms', 'POST', $body, 'text' );
	}

	public function send_pattern( string $recipient, Pattern_Request $request ): Provider_Result {
		if ( '' === trim( $request->code ) ) {
			return $this->failure( $this->key(), 'pattern_invalid', 'نام قالب قاصدک وارد نشده است.', 'pattern' );
		}
		if ( array() !== $request->named ) {
			return $this->failure( $this->key(), 'pattern_parameters_incompatible', 'قاصدک فقط پارامترهای ترتیبی پترن را می‌پذیرد.', 'pattern' );
		}
		if ( array() === $request->positional ) {
			return $this->failure( $this->key(), 'pattern_parameters_missing', 'حداقل یک پارامتر پترن قاصدک لازم است.', 'pattern' );
		}
		if ( count( $request->positional ) > 10 ) {
			return $this->failure( $this->key(), 'pattern_parameter_limit', 'قاصدک حداکثر ده پارامتر پترن را می‌پذیرد.', 'pattern' );
		}

		$body = array(
			'receptors'    => array( array( 'mobile' => $recipient, 'clientReferenceId' => '' ) ),
			'templateName' => trim( $request->code ),
		);
		foreach ( array_values( $request->positional ) as $index => $value ) {
			$body[ 'param' . ( $index + 1 ) ] = (string) $value;
		}
		$body['isVoice'] = false;
		$body['udh']     = false;

		return $this->request( 'sendotpwithparams', 'POST', $body, 'pattern' );
	}

	public function credit(): Provider_Result {
		return $this->request( 'getaccountinformation', 'GET', null, 'credit' );
	}

	public function delivery_status( string $provider_message_id ): Provider_Result {
		if ( '' === trim( $provider_message_id ) ) {
			return $this->failure( $this->key(), 'message_id_invalid', 'شناسه پیام قاصدک معتبر نیست.', 'delivery' );
		}
		$url = 'checksmsstatus?ids=' . rawurlencode( $provider_message_id ) . '&type=1';
		return $this->request( $url, 'GET', null, 'delivery' );
	}

	private function request( string $operation, string $method, ?array $body, string $request_type ): Provider_Result {
		$api_key = trim( (string) Settings::get( 'sms_ghasedak_api_key', '' ) );
		if ( '' === $api_key ) {
			return $this->failure( $this->key(), 'credentials_missing', 'کلید API قاصدک وارد نشده است.', $request_type );
		}

		$exchange = $this->json_request(
			$this->key(),
			self::BASE_URL . $operation,
			$method,
			array( 'apikey' => $api_key ),
			$body,
			$request_type,
			array( $api_key ),
			'کلید API یا محدودیت IP قاصدک معتبر نیست؛ IP سرور را در پنل قاصدک ثبت کنید.'
		);
		if ( $exchange instanceof Provider_Result ) {
			return $exchange;
		}

		$data       = $exchange['payload'];
		$is_success = true === ( $data['isSuccess'] ?? false );
		$status     = $this->exact_integer_string( $data['statusCode'] ?? null ) ?? 'business_rejected';
		$message    = isset( $data['message'] ) ? $this->safe_provider_message( $data['message'], array( $api_key ) ) : '';
		if ( ! $is_success ) {
			if ( '401' === $status ) {
				$message = 'کلید API یا محدودیت IP قاصدک معتبر نیست؛ IP سرور را در فهرست مجاز پنل قاصدک ثبت کنید.';
			}
			return $this->failure( $this->key(), $status, $message ?: 'درخواست قاصدک رد شد.', $request_type, false, $exchange['raw'], $exchange['duration'] );
		}

		$value = $this->extract_value( $data['data'] ?? null, $request_type );
		if ( '' === $value ) {
			return $this->failure( $this->key(), 'malformed_response', 'پاسخ موفق قاصدک مقدار مورد انتظار را ندارد.', $request_type, false, $exchange['raw'], $exchange['duration'] );
		}

		return $this->success( $this->key(), $status, $message ?: 'عملیات موفق بود.', $value, $request_type, $exchange['raw'], $exchange['duration'] );
	}

	private function extract_value( mixed $data, string $request_type ): string {
		if ( ! is_array( $data ) ) {
			return '';
		}

		if ( in_array( $request_type, array( 'text', 'pattern' ), true ) ) {
			$message_id = $this->exact_integer_string( $data['messageId'] ?? null );
			return null !== $message_id && (float) $message_id > 0 ? $message_id : '';
		}
		if ( 'credit' === $request_type ) {
			$credit = $data['credit'] ?? null;
			return ( is_int( $credit ) || is_float( $credit ) || ( is_string( $credit ) && 1 === preg_match( '/^\d+(?:\.\d+)?$/D', $credit ) ) ) && (float) $credit >= 0
				? $this->clean( $credit )
				: '';
		}
		if ( 'delivery' === $request_type && isset( $data[0] ) && is_array( $data[0] ) ) {
			$state = $this->exact_integer_string( $data[0]['deliveryState'] ?? null );
			return $state ?? '';
		}
		return '';
	}
}
