<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback;

defined( 'ABSPATH' ) || defined( 'WCSCW_TESTING' ) || exit;

/**
 * Normalizes the independent card, content and sheet print modes.
 */
final class Print_Layout {
	private const CARD_SIZES = array(
		'small'    => array( 100.0, 70.0 ),
		'a6'       => array( 105.0, 148.0 ),
		'a5'       => array( 148.0, 210.0 ),
		'business' => array( 85.0, 55.0 ),
	);

	/**
	 * @param array<string,mixed> $settings Saved plugin settings.
	 * @param array<string,mixed> $request  Per-print overrides.
	 * @return array<string,float|string>
	 */
	public static function resolve( array $settings, array $request ): array {
		$presets = array_merge( array_keys( self::CARD_SIZES ), array( 'custom' ) );
		$content_modes = array_keys( self::content_mode_options() );
		$saved_preset = self::choice( (string) ( $settings['print_preset'] ?? 'a6' ), $presets, 'a6' );
		$preset = self::choice( (string) ( $request['card_size'] ?? $saved_preset ), $presets, $saved_preset );
		$saved_content = self::choice( (string) ( $settings['print_content_mode'] ?? 'full' ), $content_modes, 'full' );
		$content_mode = self::choice( (string) ( $request['content_mode'] ?? $saved_content ), $content_modes, $saved_content );
		$saved_sheet = self::choice( (string) ( $settings['print_sheet_mode'] ?? 'card' ), array( 'card', 'a4' ), 'card' );
		$sheet_mode = self::choice( (string) ( $request['sheet_mode'] ?? $saved_sheet ), array( 'card', 'a4' ), $saved_sheet );
		if ( 'custom' === $preset ) {
			$factor = array( 'mm' => 1.0, 'cm' => 10.0, 'in' => 25.4, 'px' => 25.4 / 96 )[ (string) ( $settings['print_unit'] ?? 'mm' ) ] ?? 1.0;
			$card_width = round( max( 1.0, (float) ( $settings['print_width'] ?? 105 ) * $factor ), 3 );
			$card_height = round( max( 1.0, (float) ( $settings['print_height'] ?? 148 ) * $factor ), 3 );
			if ( 'landscape' === ( $settings['print_orientation'] ?? 'portrait' ) && $card_width < $card_height ) {
				[ $card_width, $card_height ] = array( $card_height, $card_width );
			}
		} else {
			[ $card_width, $card_height ] = self::CARD_SIZES[ $preset ];
		}
		$offset_x = 'a4' === $sheet_mode ? self::offset( $request['offset_x'] ?? ( $settings['print_a4_offset_x'] ?? 0 ) ) : 0.0;
		$offset_y = 'a4' === $sheet_mode ? self::offset( $request['offset_y'] ?? ( $settings['print_a4_offset_y'] ?? 5 ) ) : 0.0;

		return array(
			'preset'        => $preset,
			'design'        => $card_width > $card_height ? 'business' : 'a6',
			'content_mode'  => $content_mode,
			'sheet_mode'    => $sheet_mode,
			'card_width_mm' => $card_width,
			'card_height_mm'=> $card_height,
			'sheet_width_mm'=> 'a4' === $sheet_mode ? 210.0 : $card_width,
			'sheet_height_mm'=> 'a4' === $sheet_mode ? 297.0 : $card_height,
			'page_size'     => 'a4' === $sheet_mode ? 'A4 portrait' : self::number( $card_width ) . 'mm ' . self::number( $card_height ) . 'mm',
			'offset_x_mm'   => $offset_x,
			'offset_y_mm'   => $offset_y,
		);
	}

	/** @return array<string,string> */
	public static function content_mode_options(): array {
		return array(
			'full'      => 'کارت کامل با پس‌زمینه',
			'content'   => 'همه محتوا بدون پس‌زمینه و آیکون‌ها',
			'variables' => 'فقط متغیرها برای کارت آماده',
		);
	}

	/** @return array<int,string> */
	public static function variable_fields(): array {
		return array( 'amount', 'coupon_code', 'order_number', 'phone', 'expiry', 'qr' );
	}

	/**
	 * Resolve the per-design artwork attachment while preserving the legacy shared setting.
	 *
	 * @param array<string,mixed> $settings Saved plugin settings.
	 */
	public static function background_attachment_id( array $settings, string $design ): int {
		$key = 'business' === $design ? 'print_background_business_id' : 'print_background_a6_id';
		$specific = max( 0, (int) ( $settings[ $key ] ?? 0 ) );
		return $specific ?: max( 0, (int) ( $settings['print_background_id'] ?? 0 ) );
	}

	/**
	 * Resolve a printable image URL without coupling layout selection to WordPress media APIs.
	 *
	 * @param array<string,mixed> $settings Saved plugin settings.
	 * @param callable(int):bool  $is_image Validates an attachment ID.
	 * @param callable(int):mixed $get_url  Returns the attachment URL.
	 */
	public static function background_url( array $settings, string $design, callable $is_image, callable $get_url, string $fallback ): string {
		$attachment_id = self::background_attachment_id( $settings, $design );
		if ( $attachment_id && $is_image( $attachment_id ) ) {
			$url = $get_url( $attachment_id );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}

		return $fallback;
	}

	/** @param array<int,string> $allowed */
	private static function choice( string $value, array $allowed, string $fallback ): string {
		return in_array( $value, $allowed, true ) ? $value : $fallback;
	}

	private static function offset( mixed $value ): float {
		return max( -50.0, min( 50.0, (float) $value ) );
	}

	private static function number( float $value ): string {
		return rtrim( rtrim( number_format( $value, 2, '.', '' ), '0' ), '.' );
	}
}
