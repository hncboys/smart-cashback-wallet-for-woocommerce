<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

use SaeedGholami\WCSmartCashback\Settings;

/**
 * Carries the structured endpoint-validation failure through the SOAP APIs,
 * whose extension hooks can only signal failure by throwing.
 */
final class Zero_Zero_Nine_Eight_Endpoint_Exception extends \RuntimeException {
	public function __construct( public readonly Provider_Result $result ) {
		parent::__construct( $result->message );
	}
}

/**
 * 0098SMS publishes operation names, while each panel supplies its own WSDL.
 */
final class Zero_Zero_Nine_Eight_Provider extends Abstract_Http_Provider {
	private const WSDL_RESPONSE_LIMIT = 1048576;
	private const SOAP_RESPONSE_LIMIT = 2097152;

	/** @var callable(string):(?object)|null */
	private $soap_factory;

	public function __construct( ?callable $soap_factory = null, ?callable $dns_resolver = null ) {
		parent::__construct( $dns_resolver );
		$this->soap_factory = $soap_factory;
	}

	public function key(): string {
		return '0098sms';
	}

	public function supports( string $capability ): bool {
		return in_array( $capability, array( 'text', 'credit', 'delivery' ), true );
	}

	public function send_text( string $recipient, string $message ): Provider_Result {
		return $this->call(
			'SendSMSWithID',
			array(
				'username' => (string) Settings::get( 'sms_0098sms_username', '' ),
				'password' => (string) Settings::get( 'sms_0098sms_password', '' ),
				'mobileno' => $recipient,
				'pnlno'    => (string) Settings::get( 'sms_0098sms_sender', '' ),
				'text'     => $message,
				'isflash'  => false,
			),
			'SendSMSWithIDResult',
			'text'
		);
	}

	public function send_pattern( string $recipient, Pattern_Request $request ): Provider_Result {
		return $this->failure( $this->key(), 'capability_unsupported', '0098SMS پترن مستقل مستندی ارائه نکرده است.', 'pattern' );
	}

	public function credit(): Provider_Result {
		return $this->call(
			'RemainSms',
			array(
				'username' => (string) Settings::get( 'sms_0098sms_username', '' ),
				'password' => (string) Settings::get( 'sms_0098sms_password', '' ),
				'isflash'  => false,
			),
			'remainResult',
			'credit'
		);
	}

	public function delivery_status( string $provider_message_id ): Provider_Result {
		if ( '' === trim( $provider_message_id ) ) {
			return $this->failure( $this->key(), 'message_id_invalid', 'شناسه پیام 0098SMS معتبر نیست.', 'delivery' );
		}
		return $this->call(
			'smsdeliveryState',
			array(
				'username' => (string) Settings::get( 'sms_0098sms_username', '' ),
				'password' => (string) Settings::get( 'sms_0098sms_password', '' ),
				'smsid'    => $provider_message_id,
				'isflash'  => false,
			),
			'smsdeliveryStateResult',
			'delivery'
		);
	}

	private function call( string $operation, array $parameters, string $result_field, string $request_type ): Provider_Result {
		$endpoint = trim( (string) Settings::get( 'sms_0098sms_endpoint', '' ) );
		if ( '' === $endpoint ) {
			return $this->failure( $this->key(), 'endpoint_missing', 'نشانی HTTPS وب‌سرویس 0098SMS را از پنل دریافت و وارد کنید.', $request_type );
		}
		$endpoint_failure = $this->endpoint_validation_failure(
			$this->key(),
			$endpoint,
			$request_type,
			'secure_endpoint_required',
			'نشانی WSDL سرویس 0098SMS باید HTTPS معتبر باشد.'
		);
		if ( $endpoint_failure instanceof Provider_Result ) {
			return $endpoint_failure;
		}

		$username = trim( (string) ( $parameters['username'] ?? '' ) );
		$password = (string) ( $parameters['password'] ?? '' );
		if ( '' === $username || '' === trim( $password ) ) {
			return $this->failure( $this->key(), 'credentials_missing', 'نام کاربری یا رمز وب‌سرویس 0098SMS وارد نشده است.', $request_type );
		}
		if ( 'text' === $request_type && '' === trim( (string) ( $parameters['pnlno'] ?? '' ) ) ) {
			return $this->failure( $this->key(), 'sender_missing', 'شماره فرستنده 0098SMS وارد نشده است.', $request_type );
		}

		$factory = $this->soap_factory;
		if ( null === $factory ) {
			if ( ! class_exists( '\\SoapClient' ) ) {
				return $this->failure( $this->key(), 'soap_extension_missing', 'افزونه SOAP در PHP فعال نیست؛ برای استفاده از 0098SMS آن را فعال کنید.', $request_type );
			}
			$factory = fn ( string $wsdl ): object => $this->safe_soap_client( $wsdl, $request_type );
		}

		$started = microtime( true );
		try {
			$client   = $factory( $endpoint );
			if ( ! is_object( $client ) ) {
				return $this->failure( $this->key(), 'soap_extension_missing', 'کلاینت SOAP برای 0098SMS در دسترس نیست.', $request_type );
			}
			$response = $client->__soapCall( $operation, array( $parameters ) );
		} catch ( \Throwable $error ) {
			$duration = (int) round( ( microtime( true ) - $started ) * 1000 );
			if ( $error instanceof Zero_Zero_Nine_Eight_Endpoint_Exception ) {
				return $this->failure(
					$this->key(),
					$error->result->code,
					$error->result->message,
					$request_type,
					$error->result->retryable,
					'',
					$duration
				);
			}
			$safe_raw = $this->redact_response( $error->getMessage(), array( $username, $password ) );
			$retryable = $this->soap_error_is_retryable( $error );
			return $this->failure(
				$this->key(),
				$retryable ? 'soap_transport_error' : 'soap_fault',
				$retryable ? 'ارتباط SOAP با 0098SMS موقتاً ناموفق بود.' : 'درخواست SOAP سرویس 0098SMS رد شد.',
				$request_type,
				$retryable,
				$safe_raw,
				$duration
			);
		}
		$duration = (int) round( ( microtime( true ) - $started ) * 1000 );
		$encoded  = json_encode( $response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$safe_raw = $this->redact_response( false === $encoded ? '' : $encoded, array( $username, $password ) );
		$value    = is_object( $response ) && isset( $response->{$result_field} ) && is_scalar( $response->{$result_field} )
			? $this->clean( $response->{$result_field} )
			: '';
		if ( '' === $value ) {
			return $this->failure( $this->key(), 'invalid_xml', 'پاسخ SOAP سرویس 0098SMS قابل خواندن نیست.', $request_type, false, $safe_raw, $duration );
		}
		$valid = is_numeric( $value ) && ( 'text' === $request_type ? (float) $value > 0 : (float) $value >= 0 );
		if ( ! $valid ) {
			return $this->failure( $this->key(), 'business_rejected', 'درخواست 0098SMS توسط سرویس رد شد.', $request_type, false, $safe_raw, $duration );
		}

		return $this->success( $this->key(), 'success', 'عملیات 0098SMS موفق بود.', $value, $request_type, $safe_raw, $duration );
	}

	private function safe_soap_client( string $wsdl, string $request_type ): object {
		$timeout = max( 5, min( 30, (int) Settings::get( 'sms_timeout', 10 ) ) );
		$xml     = $this->fetch_validated_wsdl( $wsdl, $request_type );

		$temp_file = function_exists( 'wp_tempnam' ) ? wp_tempnam( 'wcscw-0098.wsdl' ) : false;
		if ( ! is_string( $temp_file ) || '' === $temp_file || false === file_put_contents( $temp_file, $xml ) ) {
			throw new \RuntimeException( 'Unable to create the validated local WSDL.' );
		}

		try {
			$transport = fn ( string $request, string $location, string $action, int $version, bool $one_way ): ?string => $this->soap_request( $wsdl, $request, $location, $action, $version, $one_way, $request_type );
			return new class(
				$temp_file,
				array(
					'encoding'           => 'UTF-8',
					'cache_wsdl'         => WSDL_CACHE_NONE,
					'connection_timeout' => $timeout,
					'exceptions'         => true,
				),
				$transport
			) extends \SoapClient {
				public function __construct( string $local_wsdl, array $options, private \Closure $transport ) {
					parent::__construct( $local_wsdl, $options );
				}

				public function __doRequest( string $request, string $location, string $action, int $version, bool $one_way = false ): ?string {
					return ( $this->transport )( $request, $location, $action, $version, $one_way );
				}
			};
		} finally {
			@unlink( $temp_file );
		}
	}

	/** @internal Exposed so the security boundary can be tested without ext-soap. */
	public function fetch_validated_wsdl( string $wsdl, string $request_type = 'soap' ): string {
		$this->assert_valid_endpoint( $wsdl, $request_type );
		if ( ! function_exists( 'wp_safe_remote_get' ) || ! class_exists( '\\DOMDocument' ) ) {
			throw new \RuntimeException( 'Safe WSDL transport dependencies are unavailable.' );
		}
		$response = wp_safe_remote_get(
			$wsdl,
			array(
				'timeout'             => max( 5, min( 30, (int) Settings::get( 'sms_timeout', 10 ) ) ),
				'redirection'         => 0,
				'sslverify'           => true,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => self::WSDL_RESPONSE_LIMIT,
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new \RuntimeException( 'WSDL load failed: ' . $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			throw new \RuntimeException( 'WSDL HTTP ' . $status );
		}
		$xml = wp_remote_retrieve_body( $response );
		if ( strlen( $xml ) >= self::WSDL_RESPONSE_LIMIT ) {
			throw new \RuntimeException( 'WSDL response exceeds the allowed size.' );
		}
		$this->validate_self_contained_wsdl( $xml );
		return $xml;
	}

	/** @internal Exposed so the security boundary can be tested without ext-soap. */
	public function soap_request( string $wsdl, string $request, string $location, string $action, int $version, bool $one_way, string $request_type = 'soap' ): ?string {
		$this->assert_valid_endpoint( $wsdl, $request_type );
		$this->assert_valid_endpoint( $location, $request_type );
		if ( ! $this->soap_location_matches_wsdl( $wsdl, $location ) ) {
			throw new \RuntimeException( 'SOAP endpoint does not match the configured WSDL origin.' );
		}
		if ( ! function_exists( 'wp_safe_remote_request' ) ) {
			throw new \RuntimeException( 'Safe SOAP transport is unavailable.' );
		}
		$content_type = 2 === $version
			? 'application/soap+xml; charset=utf-8; action="' . $action . '"'
			: 'text/xml; charset=utf-8';
		$headers = array( 'Content-Type' => $content_type );
		if ( 2 !== $version ) {
			$headers['SOAPAction'] = '"' . $action . '"';
		}
		$response = wp_safe_remote_request(
			$location,
			array(
				'method'              => 'POST',
				'timeout'             => max( 5, min( 30, (int) Settings::get( 'sms_timeout', 10 ) ) ),
				'redirection'         => 0,
				'sslverify'           => true,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => self::SOAP_RESPONSE_LIMIT,
				'headers'             => $headers,
				'body'                => $request,
			)
		);
		if ( is_wp_error( $response ) ) {
			$error_code = (string) $response->get_error_code();
			throw new \RuntimeException( $response->get_error_message(), ctype_digit( $error_code ) ? (int) $error_code : 0 );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) >= self::SOAP_RESPONSE_LIMIT ) {
			throw new \RuntimeException( 'SOAP response exceeds the allowed size.' );
		}
		if ( $status < 200 || $status >= 300 ) {
			if ( 500 === $status && self::is_soap_fault_response( $body ) ) {
				return $body;
			}
			throw new \RuntimeException( 'HTTP ' . $status, $status );
		}
		return $one_way ? null : $body;
	}

	private function assert_valid_endpoint( string $endpoint, string $request_type ): void {
		$endpoint_failure = $this->endpoint_validation_failure(
			$this->key(),
			$endpoint,
			$request_type,
			'secure_endpoint_required',
			'نشانی WSDL سرویس 0098SMS باید HTTPS معتبر باشد.'
		);
		if ( $endpoint_failure instanceof Provider_Result ) {
			throw new Zero_Zero_Nine_Eight_Endpoint_Exception( $endpoint_failure );
		}
	}

	private function soap_location_matches_wsdl( string $wsdl, string $location ): bool {
		$wsdl_parts     = parse_url( $wsdl );
		$location_parts = parse_url( $location );
		if ( ! is_array( $wsdl_parts ) || ! is_array( $location_parts ) ) {
			return false;
		}
		return strtolower( (string) $wsdl_parts['host'] ) === strtolower( (string) $location_parts['host'] )
			&& (int) ( $wsdl_parts['port'] ?? 443 ) === (int) ( $location_parts['port'] ?? 443 );
	}

	private static function is_soap_fault_response( string $body ): bool {
		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument();
		$loaded   = $document->loadXML( $body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded || null !== $document->doctype ) {
			return false;
		}
		foreach ( $document->getElementsByTagName( '*' ) as $element ) {
			if (
				'Fault' === $element->localName
				&& in_array( $element->namespaceURI, array( 'http://schemas.xmlsoap.org/soap/envelope/', 'http://www.w3.org/2003/05/soap-envelope' ), true )
			) {
				return true;
			}
		}
		return false;
	}

	private function validate_self_contained_wsdl( string $xml ): void {
		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument();
		$loaded   = $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded || null !== $document->doctype ) {
			throw new \RuntimeException( 'WSDL XML is invalid or contains a forbidden document type.' );
		}
		foreach ( $document->getElementsByTagName( '*' ) as $element ) {
			if ( ! in_array( strtolower( $element->localName ), array( 'import', 'include', 'redefine' ), true ) ) {
				continue;
			}
			if ( $element->hasAttribute( 'location' ) || $element->hasAttribute( 'schemaLocation' ) ) {
				throw new \RuntimeException( 'External WSDL imports are not allowed.' );
			}
		}
	}

	private function soap_error_is_retryable( \Throwable $error ): bool {
		$status = $error->getCode();
		if ( 408 === $status || 429 === $status || $status >= 500 ) {
			return true;
		}
		$message = strtolower( $error->getMessage() );
		foreach ( array( 'timed out', 'timeout', 'could not connect', 'couldn\'t connect', 'connection refused', 'error fetching http headers', 'could not resolve', 'php_network_getaddresses', 'couldn\'t load from', 'failed to load external entity', 'http 408', 'http 429', 'http 5' ) as $marker ) {
			if ( str_contains( $message, $marker ) ) {
				return true;
			}
		}
		return false;
	}
}
