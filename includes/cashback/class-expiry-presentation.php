<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Cashback;

use SaeedGholami\WCSmartCashback\Persian_Date;
use SaeedGholami\WCSmartCashback\Settings;

/** Builds the single read-only expiry model used by customer and admin views. */
final class Expiry_Presentation {
	/**
	 * @param array<string,mixed>      $cashback
	 * @param array<string,mixed>      $calculation
	 * @param array<string,mixed>|null $transaction
	 * @param array<string,mixed>|null $settings
	 * @return array{mode:string,days:?int,expires_at:string,label:string}
	 */
	public static function resolve( array $cashback, array $calculation, ?array $transaction = null, ?array $settings = null ): array {
		$customer_type = (string) ( $cashback['customer_type'] ?? 'guest' );
		$exact = 'member' === $customer_type
			? (string) ( $transaction['expires_at'] ?? '' )
			: (string) ( $cashback['coupon_expires_at'] ?? '' );
		if ( '' !== trim( $exact ) ) {
			return array(
				'mode' => 'exact_date',
				'days' => null,
				'expires_at' => $exact,
				'label' => 'تاریخ انقضا: ' . Persian_Date::from_gmt( $exact, false ),
			);
		}

		$days = Expiry_Resolver::component_days( $calculation );
		if ( null === $days ) {
			$settings ??= self::general_settings();
			if ( 'member' === $customer_type ) {
				$days = 'yes' === (string) ( $settings['wallet_expiry_enabled'] ?? 'no' )
					? max( 1, absint( $settings['wallet_expiry_days'] ?? 365 ) )
					: null;
			} else {
				$days = max( 1, absint( $settings['guest_coupon_expiry_days'] ?? 30 ) );
			}
		}

		if ( null === $days ) {
			return array( 'mode' => 'no_expiry', 'days' => null, 'expires_at' => '', 'label' => 'بدون انقضا' );
		}

		return array(
			'mode' => 'pending_days',
			'days' => $days,
			'expires_at' => '',
			'label' => 'مدت اعتبار: ' . Persian_Date::digits( (string) $days ) . ' روز پس از تکمیل سفارش',
		);
	}

	/** @return array<string,mixed> */
	private static function general_settings(): array {
		return array(
			'guest_coupon_expiry_days' => Settings::get( 'guest_coupon_expiry_days', 30 ),
			'wallet_expiry_enabled' => Settings::get( 'wallet_expiry_enabled', 'no' ),
			'wallet_expiry_days' => Settings::get( 'wallet_expiry_days', 365 ),
		);
	}
}
