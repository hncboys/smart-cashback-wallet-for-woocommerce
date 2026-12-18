<?php
defined( 'ABSPATH' ) || exit;
$preview = ! empty( $preview );
$design = in_array( $design ?? '', array( 'a6', 'business' ), true ) ? $design : 'a6';
$expiry_value = trim( (string) ( $data['expiry']['label'] ?? $data['expiry'] ?? '' ) );
$expiry_value = preg_replace( '/^(?:تاریخ\s*)?انقضا\s*:\s*/u', '', $expiry_value ) ?: $expiry_value;
?>
<img class="wcscw-card-artwork" src="<?php echo esc_url( (string) $artwork_url ); ?>" alt="" aria-hidden="true">
<header class="wcscw-card-brand wcscw-print-static">
	<?php if ( 'yes' === $settings['print_show_logo'] && $logo_url ) : ?>
		<img class="wcscw-card-brand__logo" src="<?php echo esc_url( $logo_url ); ?>" alt="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
	<?php elseif ( $preview ) : ?>
		<span class="wcscw-card-brand__placeholder">لوگوی فروشگاه</span>
	<?php endif; ?>
	<?php if ( 'yes' === $settings['print_show_site'] ) : ?><small><?php echo esc_html( get_bloginfo( 'name' ) ); ?></small><?php endif; ?>
</header>

<h1 class="wcscw-card-title wcscw-print-static" data-preview-title><?php echo esc_html( $content['title'] ); ?></h1>
<?php if ( 'yes' === ( $settings['print_show_message'] ?? 'no' ) ) : ?><div class="wcscw-card-personal-message wcscw-print-static" data-preview-message><?php echo $content['message']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe_Message_Html output. ?></div><?php endif; ?>

<section class="wcscw-card-amount" aria-label="<?php echo esc_attr( $message( 'print_amount_title' ) ); ?>">
	<strong class="wcscw-print-variable wcscw-print-variable--amount"><?php echo wp_kses_post( $data['amount'] ); ?></strong>
	<small class="wcscw-print-static"><?php echo esc_html( $message( 'print_subtitle' ) ); ?></small>
</section>

<?php if ( ! empty( $data['coupon_code'] ) ) : ?>
	<div class="wcscw-card-coupon">
		<b class="wcscw-print-variable wcscw-print-variable--coupon" dir="ltr"><?php echo esc_html( $data['coupon_code'] ); ?></b>
	</div>
<?php endif; ?>

<dl class="wcscw-card-facts">
	<?php if ( 'yes' === $settings['print_show_order'] ) : ?>
		<div class="wcscw-card-fact wcscw-card-fact--order">
			<dt class="wcscw-print-static"><?php echo esc_html( $message( 'print_order_title' ) ); ?></dt>
			<dd class="wcscw-print-variable wcscw-print-variable--order"><?php echo esc_html( $data['order_number'] ); ?></dd>
		</div>
	<?php endif; ?>
	<?php if ( 'yes' === $settings['print_show_phone'] && $data['phone'] ) : ?>
		<div class="wcscw-card-fact wcscw-card-fact--phone">
			<dt class="wcscw-print-static"><?php echo esc_html( $message( 'print_phone_title' ) ); ?></dt>
			<dd class="wcscw-print-variable wcscw-print-variable--phone" dir="ltr"><?php echo esc_html( $data['phone'] ); ?></dd>
		</div>
	<?php endif; ?>
	<?php if ( 'yes' === $settings['print_show_expiry'] ) : ?>
		<div class="wcscw-card-fact wcscw-card-fact--expiry">
			<dt class="wcscw-print-static"><?php echo esc_html( $message( 'print_date_title' ) ); ?></dt>
			<dd class="wcscw-print-variable wcscw-print-variable--expiry" dir="ltr"><?php echo esc_html( $expiry_value ?: $message( 'print_no_expiry' ) ); ?></dd>
		</div>
	<?php endif; ?>
</dl>

<?php if ( 'yes' === $settings['print_show_qr'] && $data['qr_url'] ) : ?>
	<div class="wcscw-card-qr wcscw-print-variable wcscw-print-variable--qr">
		<canvas width="240" height="240" data-wcscw-qr="<?php echo esc_attr( $data['qr_url'] ); ?>" aria-label="<?php echo esc_attr( $message( 'print_qr_text' ) ); ?>"></canvas>
	</div>
<?php endif; ?>

<?php if ( 'yes' === $settings['print_show_guide'] ) : ?><div class="wcscw-card-guide wcscw-print-static"><?php echo $content['guide']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe_Message_Html output. ?></div><?php endif; ?>
<?php if ( 'yes' === $settings['print_show_site_url'] && 'a6' === $design ) : ?><p class="wcscw-card-site wcscw-print-static" dir="ltr"><?php echo esc_html( $data['site_url'] ); ?></p><?php endif; ?>
<?php if ( 'yes' === $settings['print_show_terms'] && 'a6' === $design ) : ?><div class="wcscw-card-terms wcscw-print-static"><?php echo $content['terms']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe_Message_Html output. ?></div><?php endif; ?>

<?php if ( $preview ) : ?><button type="button" class="wcscw-preview-print-button" data-wcscw-print><?php echo esc_html( $message( 'print_button' ) ); ?></button><?php endif; ?>
