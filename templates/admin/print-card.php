<?php
defined( 'ABSPATH' ) || exit;

$settings = wp_parse_args(
	get_option( \SaeedGholami\WCSmartCashback\Settings::OPTION, array() ),
	\SaeedGholami\WCSmartCashback\Settings::defaults()
);
$request = array(
	'card_size'    => sanitize_key( wp_unslash( $_GET['card_size'] ?? '' ) ),
	'content_mode' => sanitize_key( wp_unslash( $_GET['content_mode'] ?? '' ) ),
	'sheet_mode'   => sanitize_key( wp_unslash( $_GET['sheet_mode'] ?? '' ) ),
	'offset_x'     => sanitize_text_field( wp_unslash( $_GET['offset_x'] ?? (string) $settings['print_a4_offset_x'] ) ),
	'offset_y'     => sanitize_text_field( wp_unslash( $_GET['offset_y'] ?? (string) $settings['print_a4_offset_y'] ) ),
);
$layout = \SaeedGholami\WCSmartCashback\Print_Layout::resolve( $settings, $request );
$design = (string) $layout['design'];
$card_width = (string) $layout['card_width_mm'];
$card_height = (string) $layout['card_height_mm'];
$sheet_width = (string) $layout['sheet_width_mm'];
$sheet_height = (string) $layout['sheet_height_mm'];
$artwork_url = \SaeedGholami\WCSmartCashback\Print_Layout::background_url(
	$settings,
	$design,
	'wp_attachment_is_image',
	static fn( int $attachment_id ): mixed => wp_get_attachment_image_url( $attachment_id, 'full' ),
	WCSCW_URL . 'assets/images/print-card-' . $design . '-background.png'
);
$logo_id = absint( $settings['print_logo_id'] );
$logo_url = $logo_id && wp_attachment_is_image( $logo_id ) ? wp_get_attachment_image_url( $logo_id, 'full' ) : '';
$print_primary = sanitize_hex_color( $settings['print_primary_color'] ) ?: '#6d28d9';
$print_foreground = \SaeedGholami\WCSmartCashback\Color_Contrast::foreground( $print_primary );
$debug_enabled = current_user_can( 'manage_wcscw' ) && 'yes' === ( $settings['print_debug'] ?? 'no' );
$message_values = array(
	'site_name' => get_bloginfo( 'name' ),
	'site_url' => $data['site_url'],
	'customer_name' => $data['customer'],
	'order_number' => $data['order_number'],
	'coupon_code' => $data['coupon_code'],
	'coupon_expiry' => $data['expiry']['label'],
);
$message = static fn( string $key ): string => \SaeedGholami\WCSmartCashback\Message_Registry::render( $key, $message_values );
$content = \SaeedGholami\WCSmartCashback\Print_Card_Content::resolve( $settings, $message_values );
$preview = false;
$size_options = array(
	'a6' => 'A6 — ۱۰۵ × ۱۴۸ میلی‌متر',
	'business' => 'کارت ۸۵ × ۵۵ میلی‌متر',
	'small' => 'کارت قدیمی ۱۰۰ × ۷۰ میلی‌متر',
	'a5' => 'A5 — ۱۴۸ × ۲۱۰ میلی‌متر',
	'custom' => 'ابعاد سفارشی تنظیمات',
);
?><!doctype html>
<html <?php language_attributes(); ?> dir="rtl">
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width,initial-scale=1">
	<title><?php echo esc_html__( 'چاپ کارت کش‌بک', 'wc-smart-cashback-wallet' ); ?></title>
	<link rel="stylesheet" href="<?php echo esc_url( WCSCW_URL . 'assets/css/print.css?ver=' . WCSCW_VERSION ); ?>">
	<style>@page { size: <?php echo esc_html( (string) $layout['page_size'] ); ?>; margin: 0; }</style>
</head>
<body class="wcscw-print-document">
<main
	class="wcscw-print-sheet wcscw-print-sheet--<?php echo esc_attr( (string) $layout['sheet_mode'] ); ?>"
	style="--wcscw-sheet-width:<?php echo esc_attr( $sheet_width ); ?>mm;--wcscw-sheet-height:<?php echo esc_attr( $sheet_height ); ?>mm;--wcscw-card-width:<?php echo esc_attr( $card_width ); ?>mm;--wcscw-card-height:<?php echo esc_attr( $card_height ); ?>mm;--wcscw-offset-x:<?php echo esc_attr( (string) $layout['offset_x_mm'] ); ?>mm;--wcscw-offset-y:<?php echo esc_attr( (string) $layout['offset_y_mm'] ); ?>mm;"
>
	<article
		class="wcscw-print-page wcscw-print-page--<?php echo esc_attr( $design ); ?> wcscw-print-page--<?php echo esc_attr( (string) $layout['content_mode'] ); ?>"
		data-print-width="<?php echo esc_attr( $card_width ); ?>"
		data-print-height="<?php echo esc_attr( $card_height ); ?>"
		data-print-unit="mm"
		style="--wcscw-print-primary:<?php echo esc_attr( $print_primary ); ?>;--wcscw-print-text:<?php echo esc_attr( $settings['print_text_color'] ); ?>;--wcscw-artwork:url('<?php echo esc_url( $artwork_url ); ?>');"
	>
		<?php include WCSCW_PATH . 'templates/admin/print-card-body.php'; ?>
	</article>
</main>

<aside class="wcscw-print-toolbar" aria-label="<?php echo esc_attr__( 'تنظیمات خروجی چاپ', 'wc-smart-cashback-wallet' ); ?>" style="--wcscw-print-primary:<?php echo esc_attr( $print_primary ); ?>;--wcscw-print-foreground:<?php echo esc_attr( $print_foreground ); ?>;">
	<form method="get" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wcscw-print-toolbar__form">
		<input type="hidden" name="action" value="wcscw_print_card">
		<input type="hidden" name="order_id" value="<?php echo esc_attr( (string) $order->get_id() ); ?>">
		<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'wcscw_print_' . $order->get_id() ) ); ?>">
		<label><span>اندازه کارت</span><select name="card_size"><?php foreach ( $size_options as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $layout['preset'], $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
		<label><span>محتوای چاپ</span><select name="content_mode"><?php foreach ( \SaeedGholami\WCSmartCashback\Print_Layout::content_mode_options() as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $layout['content_mode'], $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label>
		<label><span>نوع کاغذ</span><select name="sheet_mode"><option value="card" <?php selected( $layout['sheet_mode'], 'card' ); ?>>اندازه خود کارت</option><option value="a4" <?php selected( $layout['sheet_mode'], 'a4' ); ?>>صفحه A4</option></select></label>
		<label class="wcscw-print-toolbar__offset"><span>جابجایی افقی (mm)</span><input type="number" step="0.5" min="-50" max="50" name="offset_x" value="<?php echo esc_attr( (string) $layout['offset_x_mm'] ); ?>"></label>
		<label class="wcscw-print-toolbar__offset"><span>فاصله از بالا (mm)</span><input type="number" step="0.5" min="-50" max="50" name="offset_y" value="<?php echo esc_attr( (string) $layout['offset_y_mm'] ); ?>"></label>
		<button type="submit" class="wcscw-print-toolbar__apply">اعمال پیش‌نمایش</button>
	</form>
	<button type="button" class="wcscw-print-toolbar__print" data-wcscw-print disabled><?php echo esc_html( $message( 'print_button' ) ); ?></button>
</aside>

<?php if ( $debug_enabled ) : ?><aside class="wcscw-print-debug" data-wcscw-print-debug role="status">در حال اندازه‌گیری صفحه چاپ…</aside><?php endif; ?>
<?php if ( $data['qr_url'] ) : ?><script src="<?php echo esc_url( WCSCW_URL . 'assets/js/print-qr.js?ver=' . WCSCW_VERSION ); ?>"></script><?php endif; ?>
<script src="<?php echo esc_url( WCSCW_URL . 'assets/js/print.js?ver=' . WCSCW_VERSION ); ?>"></script>
</body>
</html>
