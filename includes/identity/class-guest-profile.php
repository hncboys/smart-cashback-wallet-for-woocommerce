<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Identity;

use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Settings;
use SaeedGholami\WCSmartCashback\Wallet\Balance_Service;
use SaeedGholami\WCSmartCashback\Logger;

/**
 * Persistent identity for cashback earned before registration.
 */
final class Guest_Profile {
	public function upsert_from_order( \WC_Order $order ): int {
		global $wpdb;
		$phone = Phone_Normalizer::normalize( $order->get_billing_phone() );
		$hash  = Phone_Normalizer::hash( $phone );
		$email = sanitize_email( strtolower( $order->get_billing_email() ) );
		if ( ! $hash && ! $email ) {
			return 0;
		}
		$table = Database::table( 'guest_profiles' );
		$id    = $hash ? $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE phone_hash=%s", $hash ) ) : null;
		if ( ! $id && $email ) {
			$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE normalized_email=%s ORDER BY id ASC LIMIT 1", $email ) );
		}
		$data = array(
			'normalized_phone' => $phone ?: null,
			'phone_hash' => $hash ?: null,
			'normalized_email' => $email ?: null,
			'first_name' => sanitize_text_field( $order->get_billing_first_name() ),
			'last_name' => sanitize_text_field( $order->get_billing_last_name() ),
			'updated_at' => current_time( 'mysql', true ),
		);
		if ( $id ) {
			$wpdb->update( $table, $data, array( 'id' => (int) $id ) );
			return (int) $id;
		}
		$data['status']     = 'active';
		$data['created_at'] = current_time( 'mysql', true );
		$data['metadata']   = '{}';
		$wpdb->insert( $table, $data );
		return (int) $wpdb->insert_id;
	}

	public function link_user( int $user_id ): int {
		global $wpdb;
		$user  = get_userdata( $user_id );
		$phone = Phone_Normalizer::normalize( (string) get_user_meta( $user_id, 'billing_phone', true ) );
		$hash  = Phone_Normalizer::hash( $phone );
		$email = $user ? sanitize_email( strtolower( $user->user_email ) ) : '';
		$phone_verified = 'yes' === get_user_meta( $user_id, '_wcscw_phone_verified', true );
		$email_verified = 'yes' === get_user_meta( $user_id, '_wcscw_email_verified', true );
		$phone_verified = (bool) apply_filters( 'wcscw_guest_identity_verified', $phone_verified, $user_id, 'phone', $phone );
		$email_verified = (bool) apply_filters( 'wcscw_guest_identity_verified', $email_verified, $user_id, 'email', $email );
		if ( ( ! $hash || ! $phone_verified ) && ( ! $email || ! $email_verified ) ) {
			return 0;
		}
		$table = Database::table( 'guest_profiles' );
		$profiles = $hash && $phone_verified
			? $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $table WHERE phone_hash=%s AND (linked_user_id IS NULL OR linked_user_id=%d)", $hash, $user_id ) )
			: $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $table WHERE normalized_email=%s AND (linked_user_id IS NULL OR linked_user_id=%d)", $email, $user_id ) );
		if ( ! $profiles ) {
			return 0;
		}
		$placeholders = implode( ',', array_fill( 0, count( $profiles ), '%d' ) );
		$args = array_merge( array( $user_id, current_time( 'mysql', true ), current_time( 'mysql', true ) ), array_map( 'absint', $profiles ) );
		$count = $wpdb->query(
			$wpdb->prepare(
				"UPDATE $table SET linked_user_id=%d,status='linked',linked_at=%s,updated_at=%s
				WHERE id IN ($placeholders)",
				...$args
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Database::table( 'order_cashbacks' ) . " c INNER JOIN $table g ON c.guest_profile_id=g.id
				SET c.user_id=%d,c.updated_at=%s WHERE g.linked_user_id=%d AND (c.user_id IS NULL OR c.user_id=%d)",
				$user_id,
				current_time( 'mysql', true ),
				$user_id,
				$user_id
			)
		);
		if ( 'transfer_open_credit' === Settings::get( 'guest_link_behavior' ) ) {
			$this->transfer_open_credit( $user_id, $profiles );
		}
		return (int) $count;
	}

	private function transfer_open_credit( int $user_id, array $profile_ids ): void {
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $profile_ids ), '%d' ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id,order_id,coupon_id,cashback_amount,currency,coupon_status FROM ' . Database::table( 'order_cashbacks' ) . " WHERE guest_profile_id IN ($placeholders) AND coupon_status IN ('active','transferring')",
				...array_map( 'absint', $profile_ids )
			),
			ARRAY_A
		);
		$wallet = new Balance_Service();
		foreach ( $rows as $row ) {
			$lock = 'wcscw_guest_transfer_' . $row['id'];
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,5)', $lock ) ) ) {
				continue;
			}
			try {
				$current = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'order_cashbacks' ) . ' WHERE id=%d', $row['id'] ), ARRAY_A );
				if ( ! $current || ! in_array( $current['coupon_status'], array( 'active', 'transferring' ), true ) ) {
					continue;
				}
				$coupon = $current['coupon_id'] ? new \WC_Coupon( (int) $current['coupon_id'] ) : null;
				if ( ! $coupon || ! $coupon->get_id() || $coupon->get_usage_count() > 0 || ( $coupon->get_date_expires() && $coupon->get_date_expires()->getTimestamp() < time() ) ) {
					continue;
				}
				if ( 'active' === $current['coupon_status'] ) {
					$wpdb->query( 'START TRANSACTION' );
					try {
						$coupon->set_status( 'draft' );
						$coupon->save();
						$changed = $wpdb->update(
							Database::table( 'order_cashbacks' ),
							array( 'coupon_status' => 'transferring', 'updated_at' => current_time( 'mysql', true ) ),
							array( 'id' => $row['id'], 'coupon_status' => 'active' )
						);
						if ( 1 !== $changed ) {
							throw new \RuntimeException( 'Guest coupon transfer state changed concurrently.' );
						}
						$wpdb->query( 'COMMIT' );
					} catch ( \Throwable $error ) {
						$wpdb->query( 'ROLLBACK' );
						clean_post_cache( $coupon->get_id() );
						throw $error;
					}
				}
				$transaction = $wallet->credit(
					$user_id,
					(string) $row['cashback_amount'],
					'guest-transfer-cashback-' . $row['id'],
					array( 'coupon_id' => $coupon->get_id(), 'type' => 'cashback_credit', 'currency' => $row['currency'], 'source' => 'guest_profile_transfer' )
				);
				$completed = $wpdb->update(
					Database::table( 'order_cashbacks' ),
					array( 'status' => 'credited', 'coupon_status' => 'transferred', 'wallet_transaction_id' => $transaction, 'updated_at' => current_time( 'mysql', true ) ),
					array( 'id' => $row['id'], 'coupon_status' => 'transferring' )
				);
				if ( 1 === $completed ) {
					do_action( 'wcscw_guest_coupon_transferred', (int) $row['order_id'], $user_id );
				}
			} catch ( \Throwable $error ) {
				Logger::log( 'error', 'Guest coupon transfer failed: ' . $error->getMessage(), array( 'cashback_id' => $row['id'], 'user_id' => $user_id ) );
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}
	}
}
