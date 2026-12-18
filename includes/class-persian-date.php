<?php

declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

final class Persian_Date {
	/**
	 * Convert a Gregorian date to the Solar Hijri (Jalali) calendar.
	 *
	 * @return array{0:int,1:int,2:int}
	 */
	public static function gregorian_to_jalali( int $year, int $month, int $day ): array {
		$month_days = array( 0, 31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31 );
		if ( $year > 1600 ) {
			$jalali_year = 979;
			$year -= 1600;
		} else {
			$jalali_year = 0;
			$year -= 621;
		}

		$year_for_leap = $month > 2 ? $year + 1 : $year;
		$days = ( 365 * $year )
			+ intdiv( $year_for_leap + 3, 4 )
			- intdiv( $year_for_leap + 99, 100 )
			+ intdiv( $year_for_leap + 399, 400 )
			- 80
			+ $day;

		for ( $index = 0; $index < $month; ++$index ) {
			$days += $month_days[ $index ];
		}

		$jalali_year += 33 * intdiv( $days, 12053 );
		$days %= 12053;
		$jalali_year += 4 * intdiv( $days, 1461 );
		$days %= 1461;

		if ( $days > 365 ) {
			$jalali_year += intdiv( $days - 1, 365 );
			$days = ( $days - 1 ) % 365;
		}

		if ( $days < 186 ) {
			return array( $jalali_year, 1 + intdiv( $days, 31 ), 1 + ( $days % 31 ) );
		}

		return array( $jalali_year, 7 + intdiv( $days - 186, 30 ), 1 + ( ( $days - 186 ) % 30 ) );
	}

	public static function format_local( string $date, bool $include_time = true ): string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/', trim( $date ), $matches ) ) {
			return '—';
		}

		[ $year, $month, $day ] = self::gregorian_to_jalali(
			(int) $matches[1],
			(int) $matches[2],
			(int) $matches[3]
		);
		$formatted = sprintf( '%04d/%02d/%02d', $year, $month, $day );
		if ( $include_time && isset( $matches[4], $matches[5] ) ) {
			$formatted .= sprintf( '، %02d:%02d', (int) $matches[4], (int) $matches[5] );
		}

		return self::digits( $formatted );
	}

	public static function from_gmt( string $date, bool $include_time = true ): string {
		if ( '' === trim( $date ) ) {
			return '—';
		}
		$format = $include_time ? 'Y-m-d H:i:s' : 'Y-m-d';
		$local  = function_exists( 'get_date_from_gmt' ) ? get_date_from_gmt( $date, $format ) : $date;
		return "\u{2066}" . self::format_local( $local, $include_time ) . "\u{2069}";
	}

	public static function local_day_boundary_to_gmt(
		string $date,
		bool $end_of_day = false,
		?\DateTimeZone $timezone = null
	): string {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return '';
		}
		$timezone ??= function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$time = $end_of_day ? '23:59:59' : '00:00:00';
		$local = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $date . ' ' . $time, $timezone );
		if ( ! $local ) {
			return '';
		}
		return $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	public static function digits( string $value ): string {
		return strtr(
			$value,
			array(
				'0' => '۰',
				'1' => '۱',
				'2' => '۲',
				'3' => '۳',
				'4' => '۴',
				'5' => '۵',
				'6' => '۶',
				'7' => '۷',
				'8' => '۸',
				'9' => '۹',
			)
		);
	}
}
