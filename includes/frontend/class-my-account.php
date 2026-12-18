<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Frontend;

use SaeedGholami\WCSmartCashback\Database;
use SaeedGholami\WCSmartCashback\Message_Registry;
use SaeedGholami\WCSmartCashback\Wallet\Balance_Service;

final class My_Account {
	public function __construct( private readonly Balance_Service $wallet ) {}

	public function register(): void {
		add_action( 'init', array( $this, 'endpoints' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu' ) );
		add_action( 'woocommerce_account_wallet_endpoint', array( $this, 'wallet' ) );
		add_action( 'woocommerce_account_wallet-transactions_endpoint', array( $this, 'transactions' ) );
		add_shortcode( 'wcscw_wallet_balance', array( $this, 'balance_shortcode' ) );
		add_shortcode( 'wcscw_wallet_transactions', array( $this, 'transactions_shortcode' ) );
	}

	public function endpoints(): void {
		add_rewrite_endpoint( 'wallet', EP_ROOT | EP_PAGES );
		add_rewrite_endpoint( 'wallet-transactions', EP_ROOT | EP_PAGES );
	}

	public function menu( array $items ): array {
		$logout = $items['customer-logout'] ?? null;
		unset( $items['customer-logout'] );
		$items['wallet'] = Message_Registry::get( 'account_wallet_menu' );
		$items['wallet-transactions'] = Message_Registry::get( 'account_transactions_menu' );
		if ( $logout ) {
			$items['customer-logout'] = $logout;
		}
		return $items;
	}

	public function wallet(): void {
		$user_id = get_current_user_id();
		$summary = $this->wallet->summary( $user_id );
		$nearest_expiry = $summary['nearest_expiry']
			? Message_Registry::render( 'account_nearest_expiry', array( 'expiry_date' => get_date_from_gmt( $summary['nearest_expiry'] ) ) )
			: Message_Registry::get( 'account_no_expiring' );
		$cards = array(
			array( 'account_available_label', 'balance', 'account_available_note' ),
			array( 'account_pending_label', 'pending_balance', 'account_pending_note' ),
			array( 'account_reserved_label', 'reserved_balance', 'account_reserved_note' ),
			array( 'account_expiring_label', 'expiring_soon', '' ),
			array( 'account_expired_label', 'expired_balance', 'account_expired_note' ),
			array( 'account_total_earned_label', 'total_earned', 'account_total_earned_note' ),
			array( 'account_total_spent_label', 'total_spent', 'account_total_spent_note' ),
		);
		echo '<section class="wcscw-ui wcscw-wallet-page" dir="rtl"><header><div><span>' . esc_html( Message_Registry::get( 'account_wallet_eyebrow' ) ) . '</span><h2>' . esc_html( Message_Registry::get( 'account_wallet_title' ) ) . '</h2></div><span class="wcscw-wallet-page__status">' . esc_html( Message_Registry::get( 'account_wallet_status' ) ) . '</span></header><div class="wcscw-wallet-summary">';
		foreach ( $cards as [ $label_key, $amount_key, $note_key ] ) {
			$note = 'expiring_soon' === $amount_key ? $nearest_expiry : Message_Registry::get( $note_key );
			echo '<article><span>' . esc_html( Message_Registry::get( $label_key ) ) . '</span><strong>' . wp_kses_post( wc_price( $summary[ $amount_key ], array( 'currency' => $summary['currency'] ) ) ) . '</strong><small>' . esc_html( $note ) . '</small></article>';
		}
		echo '</div><a class="wcscw-ui__button" href="' . esc_url( wc_get_account_endpoint_url( 'wallet-transactions' ) ) . '">' . esc_html( Message_Registry::get( 'account_view_transactions' ) ) . '</a></section>';
		$this->guest_history( $user_id );
	}

	private function guest_history( int $user_id ): void {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.order_id,c.cashback_amount,c.currency,c.coupon_code,c.coupon_status,c.created_at FROM " . Database::table( 'order_cashbacks' ) . " c INNER JOIN " . Database::table( 'guest_profiles' ) . " g ON c.guest_profile_id=g.id WHERE g.linked_user_id=%d AND c.status NOT IN ('cancelled','failed','reversed') ORDER BY c.id DESC LIMIT 50",
				$user_id
			)
		);
		if ( ! $rows ) {
			return;
		}
		echo '<section class="wcscw-ui wcscw-transactions-page" dir="rtl"><header><h2>' . esc_html( Message_Registry::get( 'account_guest_history_title' ) ) . '</h2><p>' . esc_html( Message_Registry::get( 'account_guest_history_note' ) ) . '</p></header><div class="wcscw-ui__table-wrap"><table><thead><tr><th>' . esc_html( Message_Registry::get( 'account_column_order' ) ) . '</th><th>' . esc_html( Message_Registry::get( 'account_column_cashback' ) ) . '</th><th>' . esc_html( Message_Registry::get( 'account_column_coupon' ) ) . '</th><th>' . esc_html( Message_Registry::get( 'account_column_status' ) ) . '</th><th>' . esc_html( Message_Registry::get( 'account_column_date' ) ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$labels = array( 'active' => Message_Registry::get( 'account_guest_active' ), 'transferred' => Message_Registry::get( 'account_guest_transferred' ), 'used' => Message_Registry::get( 'account_guest_used' ), 'expired' => Message_Registry::get( 'account_guest_expired' ) );
			echo '<tr><td>#' . esc_html( $row->order_id ) . '</td><td>' . wp_kses_post( wc_price( $row->cashback_amount, array( 'currency' => $row->currency ) ) ) . '</td><td><code>' . esc_html( $row->coupon_code ?: '—' ) . '</code></td><td>' . esc_html( $labels[ $row->coupon_status ] ?? Message_Registry::get( 'account_status_unknown' ) ) . '</td><td>' . esc_html( get_date_from_gmt( $row->created_at ) ) . '</td></tr>';
		}
		echo '</tbody></table></div></section>';
	}

	public function transactions(): void {
		global $wpdb;
		$user_id = get_current_user_id();
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT type,direction,amount,remaining_amount,balance_after,currency,order_id,status,expiration_status,expires_at,expired_at,description,created_at FROM ' . Database::table( 'transactions' ) . ' WHERE user_id=%d ORDER BY id DESC LIMIT 100', $user_id ) );
		echo '<section class="wcscw-ui wcscw-transactions-page" dir="rtl"><header><h2>' . esc_html( Message_Registry::get( 'account_transactions_title' ) ) . '</h2><p>' . esc_html( Message_Registry::get( 'account_transactions_note' ) ) . '</p></header><div class="wcscw-ui__table-wrap"><table><thead><tr><th>' . esc_html( Message_Registry::get( 'account_column_date' ) ) . '</th><th>' . esc_html( Message_Registry::get( 'account_column_description' ) ) . '</th><th>' . esc_html( Message_Registry::get( 'account_column_order' ) ) . '</th><th>' . esc_html( Message_Registry::get( 'account_column_initial_amount' ) ) . '</th><th>' . esc_html( Message_Registry::get( 'account_column_remaining_amount' ) ) . '</th><th>' . esc_html( Message_Registry::get( 'account_column_expiry' ) ) . '</th><th>' . esc_html( Message_Registry::get( 'account_column_status' ) ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$sign = 'debit' === $row->direction ? '−' : '+';
			echo '<tr><td>' . esc_html( get_date_from_gmt( $row->created_at ) ) . '</td><td>' . esc_html( $this->transaction_label( $row->type ) ) . '</td><td>' . ( $row->order_id ? '<a href="' . esc_url( wc_get_endpoint_url( 'view-order', (string) $row->order_id, wc_get_page_permalink( 'myaccount' ) ) ) . '">#' . esc_html( (string) $row->order_id ) . '</a>' : '—' ) . '</td><td class="' . ( 'debit' === $row->direction ? 'is-debit' : 'is-credit' ) . '">' . esc_html( $sign ) . wp_kses_post( wc_price( $row->amount, array( 'currency' => $row->currency ) ) ) . '</td><td>' . ( 'credit' === $row->direction ? wp_kses_post( wc_price( $row->remaining_amount ?? 0, array( 'currency' => $row->currency ) ) ) : '—' ) . '</td><td>' . esc_html( $row->expires_at ? get_date_from_gmt( $row->expires_at ) : Message_Registry::get( 'account_no_expiry' ) ) . '</td><td>' . esc_html( $this->status_label( 'expired' === $row->expiration_status ? 'expired' : $row->status ) ) . '</td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="7"><div class="wcscw-ui__empty"><b>' . esc_html( Message_Registry::get( 'account_transactions_empty' ) ) . '</b><span>' . esc_html( Message_Registry::get( 'account_transactions_empty_note' ) ) . '</span></div></td></tr>';
		}
		echo '</tbody></table></div></section>';
	}

	private function transaction_label( string $type ): string {
		return array( 'cashback_credit' => Message_Registry::get( 'account_transaction_cashback_credit' ), 'wallet_debit' => Message_Registry::get( 'account_transaction_wallet_debit' ), 'refund_reversal' => Message_Registry::get( 'account_transaction_refund_reversal' ), 'order_payment' => Message_Registry::get( 'account_transaction_order_payment' ), 'refund_credit' => Message_Registry::get( 'account_transaction_refund_credit' ), 'expiration' => Message_Registry::get( 'account_transaction_expiration' ) )[ $type ] ?? Message_Registry::get( 'account_transaction_adjustment' );
	}

	private function status_label( string $status ): string {
		return array(
			'completed' => Message_Registry::get( 'account_status_completed' ),
			'pending' => Message_Registry::get( 'account_status_pending' ),
			'failed' => Message_Registry::get( 'account_status_failed' ),
			'expired' => Message_Registry::get( 'account_status_expired' ),
			'reversed' => Message_Registry::get( 'account_status_reversed' ),
			'cancelled' => Message_Registry::get( 'account_status_cancelled' ),
		)[ $status ] ?? Message_Registry::get( 'account_status_unknown' );
	}

	public function balance_shortcode(): string {
		return is_user_logged_in() ? wp_kses_post( wc_price( $this->wallet->balance( get_current_user_id() ) ) ) : '';
	}

	public function transactions_shortcode(): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}
		ob_start();
		$this->transactions();
		return (string) ob_get_clean();
	}
}
