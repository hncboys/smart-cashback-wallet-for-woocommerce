<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Sms;

use SaeedGholami\WCSmartCashback\Settings;

abstract class Abstract_Http_Provider implements Provider_Interface {
	private const JSON_RESPONSE_LIMIT = 262144;
	private const URL_VALID           = 'valid';
	private const URL_INVALID         = 'invalid';
	private const URL_DNS_FAILED      = 'dns_failed';
	private const IPV6_SPECIAL_USE_PREFIXES = array(
		array( '::', 96 ),
		array( '::1', 128 ),
		array( '::ffff:0:0', 96 ),
		array( '64:ff9b::', 96 ),
		array( '64:ff9b:1::', 48 ),
		array( '100::', 64 ),
		array( '100:0:0:1::', 64 ),
		array( '2001::', 23 ),
		array( '2001:db8::', 32 ),
		array( '2002::', 16 ),
		array( '2620:4f:8000::', 48 ),
		array( '3fff::', 20 ),
		array( '5f00::', 16 ),
		array( 'fc00::', 7 ),
		array( 'fe80::', 10 ),
		array( 'fec0::', 10 ),
		array( 'ff00::', 8 ),
	);
	private const IPV6_ALLOCATED_GLOBAL_UNICAST_PREFIXES = array(
		array( '2001:200::', 23 ),
		array( '2001:400::', 23 ),
		array( '2001:600::', 23 ),
		array( '2001:800::', 22 ),
		array( '2001:c00::', 23 ),
		array( '2001:e00::', 23 ),
		array( '2001:1200::', 23 ),
		array( '2001:1400::', 22 ),
		array( '2001:1800::', 23 ),
		array( '2001:1a00::', 23 ),
		array( '2001:1c00::', 22 ),
		array( '2001:2000::', 19 ),
		array( '2001:4000::', 23 ),
		array( '2001:4200::', 23 ),
		array( '2001:4400::', 23 ),
		array( '2001:4600::', 23 ),
		array( '2001:4800::', 23 ),
		array( '2001:4a00::', 23 ),
		array( '2001:4c00::', 23 ),
		array( '2001:5000::', 20 ),
		array( '2001:8000::', 19 ),
		array( '2001:a000::', 20 ),
		array( '2001:b000::', 20 ),
		array( '2003::', 18 ),
		array( '2400::', 11 ),
		array( '2600::', 12 ),
		array( '2610::', 23 ),
		array( '2620::', 23 ),
		array( '2630::', 12 ),
		array( '2800::', 12 ),
		array( '2a00::', 11 ),
		array( '2c00::', 12 ),
	);

	/** @var null|callable(string):(array|false) */
	private $dns_resolver = null;

	/**
	 * @param null|callable(string):(array|false) $dns_resolver
	 */
	public function __construct( ?callable $dns_resolver = null ) {
		$this->dns_resolver = $dns_resolver;
	}

	/**
	 * A provider endpoint must be safe before credentials are passed to WordPress HTTP.
	 *
	 * @param null|callable(string):(array|false) $dns_resolver
	 */
	public static function validate_https_url( string $url, ?callable $dns_resolver = null ): bool {
		return self::URL_VALID === self::https_url_validation_status( $url, $dns_resolver );
	}

	/**
	 * @param null|callable(string):(array|false) $dns_resolver
	 */
	private static function https_url_validation_status( string $url, ?callable $dns_resolver = null ): string {
		$parts = parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			return self::URL_INVALID;
		}

		if ( '' === trim( (string) ( $parts['host'] ?? '' ) ) ) {
			return self::URL_INVALID;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return self::URL_INVALID;
		}

		if ( function_exists( 'wp_http_validate_url' ) && false === wp_http_validate_url( $url ) ) {
			return self::URL_INVALID;
		}

		$host = strtolower( rtrim( trim( (string) $parts['host'], '[]' ), '.' ) );
		if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return self::URL_INVALID;
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::is_public_ip( $host ) ? self::URL_VALID : self::URL_INVALID;
		}

		$resolver = $dns_resolver ?? self::default_dns_resolver( ... );
		try {
			$answers = $resolver( $host );
		} catch ( \Throwable ) {
			return self::URL_DNS_FAILED;
		}
		if ( ! is_array( $answers ) ) {
			return self::URL_DNS_FAILED;
		}

		$addresses = array();
		foreach ( $answers as $answer ) {
			if ( is_string( $answer ) ) {
				$addresses[] = $answer;
				continue;
			}
			if ( ! is_array( $answer ) ) {
				continue;
			}
			if ( isset( $answer['ip'] ) && is_string( $answer['ip'] ) ) {
				$addresses[] = $answer['ip'];
			}
			if ( isset( $answer['ipv6'] ) && is_string( $answer['ipv6'] ) ) {
				$addresses[] = $answer['ipv6'];
			}
		}
		if ( array() === $addresses ) {
			return self::URL_DNS_FAILED;
		}
		foreach ( array_unique( $addresses ) as $address ) {
			if ( ! self::is_public_ip( $address ) ) {
				return self::URL_INVALID;
			}
		}

		return self::URL_VALID;
	}

	/**
	 * @return array<int,array<string,string>>|false
	 */
	private static function default_dns_resolver( string $host ): array|false {
		if ( ! function_exists( 'dns_get_record' ) ) {
			return false;
		}
		$records = @dns_get_record( $host, DNS_A | DNS_AAAA );
		return is_array( $records ) && array() !== $records ? $records : false;
	}

	private static function is_public_ip( string $address ): bool {
		if ( false === filter_var( $address, FILTER_VALIDATE_IP ) ) {
			return false;
		}

		$packed = @inet_pton( $address );
		if ( is_string( $packed ) && 4 === strlen( $packed ) ) {
			$octets = array_values( unpack( 'C4', $packed ) );
			if (
				0 === $octets[0]
				|| 10 === $octets[0]
				|| 127 === $octets[0]
				|| $octets[0] >= 224
				|| ( 100 === $octets[0] && $octets[1] >= 64 && $octets[1] <= 127 )
				|| ( 169 === $octets[0] && 254 === $octets[1] )
				|| ( 172 === $octets[0] && $octets[1] >= 16 && $octets[1] <= 31 )
				|| ( 192 === $octets[0] && 0 === $octets[1] && in_array( $octets[2], array( 0, 2 ), true ) )
				|| ( 192 === $octets[0] && 88 === $octets[1] && 99 === $octets[2] )
				|| ( 192 === $octets[0] && 168 === $octets[1] )
				|| ( 198 === $octets[0] && in_array( $octets[1], array( 18, 19 ), true ) )
				|| ( 198 === $octets[0] && 51 === $octets[1] && 100 === $octets[2] )
				|| ( 203 === $octets[0] && 0 === $octets[1] && 113 === $octets[2] )
			) {
				return false;
			}
		}
		if ( is_string( $packed ) && 16 === strlen( $packed ) ) {
			foreach ( self::IPV6_SPECIAL_USE_PREFIXES as $prefix_definition ) {
				if ( self::packed_ip_matches_prefix( $packed, $prefix_definition[0], $prefix_definition[1] ) ) {
					return false;
				}
			}
			foreach ( self::IPV6_ALLOCATED_GLOBAL_UNICAST_PREFIXES as $prefix_definition ) {
				if ( self::packed_ip_matches_prefix( $packed, $prefix_definition[0], $prefix_definition[1] ) ) {
					return true;
				}
			}
			return false;
		}

		return false !== filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	private static function packed_ip_matches_prefix( string $packed_address, string $prefix, int $prefix_length ): bool {
		$packed_prefix = @inet_pton( $prefix );
		if ( ! is_string( $packed_prefix ) || strlen( $packed_address ) !== strlen( $packed_prefix ) ) {
			return false;
		}

		$whole_bytes = intdiv( $prefix_length, 8 );
		if ( 0 !== $whole_bytes && substr( $packed_address, 0, $whole_bytes ) !== substr( $packed_prefix, 0, $whole_bytes ) ) {
			return false;
		}

		$remaining_bits = $prefix_length % 8;
		if ( 0 === $remaining_bits ) {
			return true;
		}

		$mask = ( 0xff << ( 8 - $remaining_bits ) ) & 0xff;
		return ( ord( $packed_address[ $whole_bytes ] ) & $mask ) === ( ord( $packed_prefix[ $whole_bytes ] ) & $mask );
	}

	protected function endpoint_validation_failure(
		string $provider,
		string $url,
		string $request_type,
		string $invalid_code = 'endpoint_invalid',
		string $invalid_message = 'نشانی سرویس پیامک امن و معتبر نیست.'
	): ?Provider_Result {
		$status = self::https_url_validation_status( $url, $this->dns_resolver );
		if ( self::URL_DNS_FAILED === $status ) {
			return $this->failure( $provider, 'dns_resolution_failed', 'نام میزبان سرویس پیامک موقتاً قابل ترجمه نیست؛ کمی بعد دوباره تلاش کنید.', $request_type, true );
		}
		if ( self::URL_INVALID === $status ) {
			return $this->failure( $provider, $invalid_code, $invalid_message, $request_type );
		}
		return null;
	}

	protected function endpoint_is_valid( string $url ): bool {
		return self::URL_VALID === self::https_url_validation_status( $url, $this->dns_resolver );
	}

	/**
	 * @return array{payload:array,raw:string,duration:int}|Provider_Result
	 */
	protected function json_request(
		string $provider,
		string $url,
		string $method,
		array $headers,
		?array $body,
		string $request_type,
		array $secrets,
		string $unauthorized_message = ''
	): array|Provider_Result {
		$endpoint_failure = $this->endpoint_validation_failure( $provider, $url, $request_type );
		if ( $endpoint_failure instanceof Provider_Result ) {
			return $endpoint_failure;
		}

		$args = array(
			'method'      => strtoupper( $method ),
			'timeout'     => max( 5, min( 30, (int) Settings::get( 'sms_timeout', 10 ) ) ),
			'redirection' => 0,
			'sslverify'   => true,
			'reject_unsafe_urls' => true,
			'limit_response_size' => self::JSON_RESPONSE_LIMIT,
			'headers'     => array_merge(
				array( 'Accept' => 'application/json', 'Content-Type' => 'application/json' ),
				$headers
			),
		);
		if ( null !== $body ) {
			try {
				$args['body'] = json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
			} catch ( \JsonException ) {
				return $this->failure( $provider, 'request_invalid', 'داده‌های درخواست پیامک قابل تبدیل نیست.', $request_type );
			}
		}

		return $this->perform_http_request( $provider, $url, $args, $request_type, $secrets, $unauthorized_message );
	}

	/**
	 * @return array{payload:array,raw:string,duration:int}|Provider_Result
	 */
	protected function form_request(
		string $provider,
		string $url,
		array $headers,
		array $body,
		string $request_type,
		array $secrets
	): array|Provider_Result {
		$endpoint_failure = $this->endpoint_validation_failure( $provider, $url, $request_type );
		if ( $endpoint_failure instanceof Provider_Result ) {
			return $endpoint_failure;
		}

		return $this->perform_http_request(
			$provider,
			$url,
			array(
				'method'      => 'POST',
				'timeout'     => max( 5, min( 30, (int) Settings::get( 'sms_timeout', 10 ) ) ),
				'redirection' => 0,
				'sslverify'   => true,
				'reject_unsafe_urls' => true,
				'limit_response_size' => self::JSON_RESPONSE_LIMIT,
				'headers'     => array_merge( array( 'Accept' => 'application/json' ), $headers ),
				'body'        => $body,
			),
			$request_type,
			$secrets
		);
	}

	/**
	 * @return array{payload:array,raw:string,duration:int}|Provider_Result
	 */
	private function perform_http_request(
		string $provider,
		string $url,
		array $args,
		string $request_type,
		array $secrets,
		string $unauthorized_message = ''
	): array|Provider_Result {
		$started  = microtime( true );
		$response = function_exists( 'wp_safe_remote_request' )
			? wp_safe_remote_request( $url, $args )
			: wp_remote_request( $url, $args );
		$duration = (int) round( ( microtime( true ) - $started ) * 1000 );
		if ( is_wp_error( $response ) ) {
			$raw = $this->redact_response( $response->get_error_message(), $secrets );
			$code = (string) $response->get_error_code();
			return $this->failure( $provider, $code, $raw, $request_type, $this->transport_error_is_retryable( $code, $raw ), $raw, $duration );
		}

		$status   = (int) wp_remote_retrieve_response_code( $response );
		$raw      = wp_remote_retrieve_body( $response );
		$safe_raw = $this->redact_response( $raw, $secrets );
		if ( $status < 200 || $status >= 300 ) {
			$message = 401 === $status && '' !== $unauthorized_message
				? $unauthorized_message
				: 'پاسخ HTTP ناموفق از سرویس پیامک دریافت شد.';
			return $this->failure( $provider, 'http_' . $status, $message, $request_type, 408 === $status || 429 === $status || $status >= 500, $safe_raw, $duration );
		}
		if ( strlen( $raw ) >= self::JSON_RESPONSE_LIMIT ) {
			return $this->failure( $provider, 'response_too_large', 'پاسخ سرویس پیامک بیش از حد مجاز است و پردازش نشد.', $request_type, false, $safe_raw, $duration );
		}

		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return $this->failure( $provider, 'invalid_json', 'پاسخ سرویس پیامک قابل خواندن نیست.', $request_type, false, $safe_raw, $duration );
		}

		return array( 'payload' => $data, 'raw' => $safe_raw, 'duration' => $duration );
	}

	private function transport_error_is_retryable( string $code, string $message ): bool {
		if ( in_array( $code, array( '6', '7', '28', '52', '55', '56', 'dns_resolution_failed', 'http_request_timeout' ), true ) ) {
			return true;
		}

		$message = strtolower( $message );
		foreach ( array( 'temporary failure in name resolution', 'could not resolve host', 'getaddrinfo failed', 'php_network_getaddresses', 'timed out', 'timeout', 'connection reset', 'reset by peer', 'connection refused', 'refused to connect', 'could not connect', 'couldn\'t connect', 'empty reply', 'recv failure', 'send failure' ) as $marker ) {
			if ( str_contains( $message, $marker ) ) {
				return true;
			}
		}

		return false;
	}

	protected function failure(
		string $provider,
		string $code,
		string $message,
		string $request_type,
		bool $retryable = false,
		string $raw_response = '',
		int $duration_ms = 0
	): Provider_Result {
		return new Provider_Result( false, $code, $message, '', $retryable, $provider, $request_type, $raw_response, $this->provider_timestamp(), $duration_ms );
	}

	protected function success(
		string $provider,
		string $code,
		string $message,
		string $value,
		string $request_type,
		string $raw_response,
		int $duration_ms
	): Provider_Result {
		return new Provider_Result( true, $code, $message, $value, false, $provider, $request_type, $raw_response, $this->provider_timestamp(), $duration_ms );
	}

	protected function redact_response( string $raw, array $secrets ): string {
		$safe = preg_replace( '/("(?:username|password|api[_-]?key|token)"\s*:\s*")[^"]*(")/i', '$1***$2', $raw );
		$safe = preg_replace( '/(<(?:username|password|api[_-]?key|token)>)[^<]*(<\/[^>]+>)/i', '$1***$2', (string) $safe );
		foreach ( $secrets as $secret ) {
			$secret = (string) $secret;
			if ( '' !== $secret ) {
				$safe = str_replace( $secret, '***', (string) $safe );
			}
		}
		$safe = function_exists( 'mb_substr' ) ? mb_substr( (string) $safe, 0, 4000 ) : substr( (string) $safe, 0, 4000 );
		return trim( strip_tags( (string) $safe ) );
	}

	protected function safe_provider_message( mixed $message, array $secrets ): string {
		return $this->redact_response( $this->clean( $message ), $secrets );
	}

	protected function exact_integer_string( mixed $value ): ?string {
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/D', $value ) ) {
			return $value;
		}
		return null;
	}

	protected function clean( mixed $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) $value;
		return function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $value ) : trim( strip_tags( $value ) );
	}

	protected function provider_timestamp(): string {
		return function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' );
	}
}
