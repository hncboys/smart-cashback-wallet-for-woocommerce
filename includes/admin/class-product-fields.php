<?php
declare(strict_types=1);

namespace SaeedGholami\WCSmartCashback\Admin;

final class Product_Fields {
	private function jalali_attributes( string $label ): array {
		return array(
			'data-wcscw-jalali-source' => '1',
			'data-wcscw-date-label'    => $label,
		);
	}

	public function register(): void {
		add_filter( 'woocommerce_product_data_tabs', array( $this, 'tab' ) );
		add_action( 'woocommerce_product_data_panels', array( $this, 'panel' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( $this, 'variation_fields' ), 20, 3 );
		add_action( 'woocommerce_save_product_variation', array( $this, 'save_variation' ), 20, 2 );
		add_action( 'woocommerce_product_bulk_edit_start', array( $this, 'bulk_fields' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( $this, 'bulk_save' ) );
		add_action( 'product_cat_add_form_fields', array( $this, 'category_add_fields' ) );
		add_action( 'product_cat_edit_form_fields', array( $this, 'category_edit_fields' ) );
		add_action( 'created_product_cat', array( $this, 'save_category' ) );
		add_action( 'edited_product_cat', array( $this, 'save_category' ) );
	}

	public function tab( array $tabs ): array {
		$tabs['wcscw'] = array( 'label' => __( 'کش‌بک', 'wc-smart-cashback-wallet' ), 'target' => 'wcscw_product_data', 'class' => array() );
		return $tabs;
	}

	public function panel(): void {
		global $post;
		$display_was_configured = $post instanceof \WP_Post && 'yes' === get_post_meta( $post->ID, '_wcscw_display_configured', true );
		$display_value = $display_was_configured ? (string) get_post_meta( $post->ID, '_wcscw_display', true ) : 'yes';
		echo '<div id="wcscw_product_data" class="panel woocommerce_options_panel">';
		woocommerce_wp_checkbox( array( 'id' => '_wcscw_enabled', 'label' => __( 'فعال‌سازی کش‌بک محصول', 'wc-smart-cashback-wallet' ), 'description' => __( 'برای این محصول اعتبار هدیه محاسبه شود.', 'wc-smart-cashback-wallet' ) ) );
		woocommerce_wp_select( array( 'id' => '_wcscw_type', 'label' => __( 'نوع کش‌بک', 'wc-smart-cashback-wallet' ), 'options' => array( 'fixed' => __( 'مبلغ ثابت برای ردیف سفارش', 'wc-smart-cashback-wallet' ), 'percentage' => __( 'درصدی از مبلغ محصول', 'wc-smart-cashback-wallet' ), 'fixed_per_unit' => __( 'مبلغ ثابت به‌ازای هر واحد', 'wc-smart-cashback-wallet' ) ) ) );
		$fields = array(
			'_wcscw_value' => __( 'مقدار کش‌بک', 'wc-smart-cashback-wallet' ),
			'_wcscw_min_quantity' => __( 'حداقل تعداد محصول', 'wc-smart-cashback-wallet' ),
			'_wcscw_max_quantity' => __( 'حداکثر تعداد محصول', 'wc-smart-cashback-wallet' ),
			'_wcscw_cap' => __( 'حداکثر کش‌بک محصول', 'wc-smart-cashback-wallet' ),
			'_wcscw_priority' => __( 'اولویت قانون', 'wc-smart-cashback-wallet' ),
		);
		foreach ( $fields as $id => $label ) {
			woocommerce_wp_text_input( array( 'id' => $id, 'label' => $label, 'type' => 'number', 'custom_attributes' => array( 'min' => '0', 'step' => 'any' ) ) );
		}
		woocommerce_wp_text_input(
			array(
				'id'                => '_wcscw_expiry_days',
				'label'             => __( 'مدت اعتبار کش‌بک (روز)', 'wc-smart-cashback-wallet' ),
				'type'              => 'number',
				'description'       => __( 'تعداد روزهای اعتبار از زمان صدور کوپن یا واریز به کیف پول. خالی یا صفر یعنی استفاده از تنظیمات عمومی انقضا.', 'wc-smart-cashback-wallet' ),
				'desc_tip'          => true,
				'custom_attributes' => array( 'min' => '0', 'step' => '1' ),
			)
		);
		woocommerce_wp_text_input( array( 'id' => '_wcscw_starts_at', 'label' => __( 'تاریخ شروع', 'wc-smart-cashback-wallet' ), 'type' => 'date', 'description' => __( 'خالی یعنی شروع فوری.', 'wc-smart-cashback-wallet' ), 'custom_attributes' => $this->jalali_attributes( __( 'تاریخ شروع', 'wc-smart-cashback-wallet' ) ) ) );
		woocommerce_wp_text_input( array( 'id' => '_wcscw_ends_at', 'label' => __( 'تاریخ پایان', 'wc-smart-cashback-wallet' ), 'type' => 'date', 'description' => __( 'خالی یعنی بدون تاریخ پایان.', 'wc-smart-cashback-wallet' ), 'custom_attributes' => $this->jalali_attributes( __( 'تاریخ پایان', 'wc-smart-cashback-wallet' ) ) ) );
		woocommerce_wp_checkbox( array( 'id' => '_wcscw_combinable', 'label' => __( 'ترکیب با کش‌بک سبد', 'wc-smart-cashback-wallet' ), 'description' => __( 'اجازه جمع‌شدن این کش‌بک با قوانین سبد.', 'wc-smart-cashback-wallet' ) ) );
		woocommerce_wp_checkbox( array( 'id' => '_wcscw_display', 'value' => $display_value, 'label' => __( 'نمایش در صفحه محصول', 'wc-smart-cashback-wallet' ), 'description' => __( 'پیام تخمینی این قانون به مشتری نمایش داده شود. برای محصولات قدیمی به‌صورت پیش‌فرض فعال است.', 'wc-smart-cashback-wallet' ) ) );
		woocommerce_wp_textarea_input( array( 'id' => '_wcscw_customer_message', 'label' => __( 'پیام قابل نمایش به مشتری', 'wc-smart-cashback-wallet' ), 'description' => __( 'در صورت خالی‌بودن، پیام عمومی افزونه نمایش داده می‌شود.', 'wc-smart-cashback-wallet' ) ) );
		woocommerce_wp_textarea_input( array( 'id' => '_wcscw_admin_note', 'label' => __( 'یادداشت داخلی مدیر', 'wc-smart-cashback-wallet' ), 'description' => __( 'این متن به مشتری نمایش داده نمی‌شود.', 'wc-smart-cashback-wallet' ) ) );
		echo '</div>';
	}

	public function save( int $product_id ): void {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return;
		}
		$product->update_meta_data( '_wcscw_enabled', isset( $_POST['_wcscw_enabled'] ) ? 'yes' : 'no' );
		$product->update_meta_data( '_wcscw_combinable', isset( $_POST['_wcscw_combinable'] ) ? 'yes' : 'no' );
		$product->update_meta_data( '_wcscw_display', isset( $_POST['_wcscw_display'] ) ? 'yes' : 'no' );
		$product->update_meta_data( '_wcscw_display_configured', 'yes' );
		foreach ( array( '_wcscw_type', '_wcscw_value', '_wcscw_min_quantity', '_wcscw_max_quantity', '_wcscw_cap', '_wcscw_priority', '_wcscw_starts_at', '_wcscw_ends_at', '_wcscw_customer_message', '_wcscw_admin_note' ) as $key ) {
			if ( isset( $_POST[ $key ] ) ) {
				$value = in_array( $key, array( '_wcscw_customer_message', '_wcscw_admin_note' ), true ) ? wp_kses_post( wp_unslash( $_POST[ $key ] ) ) : sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
				$product->update_meta_data( $key, $value );
			}
		}
		$product->update_meta_data( '_wcscw_expiry_days', absint( wp_unslash( $_POST['_wcscw_expiry_days'] ?? 0 ) ) );
		$product->save();
	}

	public function variation_fields( int $loop, array $variation_data, \WP_Post $variation ): void {
		$inherit = (string) get_post_meta( $variation->ID, '_wcscw_inherit', true );
		$enabled = (string) get_post_meta( $variation->ID, '_wcscw_enabled', true );
		echo '<section class="wcscw-variation-cashback" data-wcscw-variation-cashback data-wcscw-loop="' . esc_attr( (string) $loop ) . '">';
		echo '<header class="wcscw-variation-cashback__head"><span class="dashicons dashicons-money-alt" aria-hidden="true"></span><div><h4>' . esc_html__( 'کش‌بک این متغیر', 'wc-smart-cashback-wallet' ) . '</h4><p>' . esc_html__( 'تنظیمات این بخش فقط روی همین انتخاب از محصول اعمال می‌شود.', 'wc-smart-cashback-wallet' ) . '</p></div><span class="wcscw-variation-cashback__status" data-wcscw-variation-status role="status" aria-live="polite"></span></header>';
		echo '<fieldset class="wcscw-variation-cashback__modes"><legend class="screen-reader-text">' . esc_html__( 'روش اعمال کش‌بک روی این متغیر', 'wc-smart-cashback-wallet' ) . '</legend>';
		woocommerce_wp_checkbox( array( 'id' => "_wcscw_inherit_$loop", 'name' => "_wcscw_inherit[$loop]", 'value' => $inherit, 'label' => __( 'ارث‌بری از محصول مادر', 'wc-smart-cashback-wallet' ), 'description' => __( 'مقادیر کش‌بک محصول اصلی استفاده شود.', 'wc-smart-cashback-wallet' ), 'wrapper_class' => 'wcscw-variation-cashback__mode', 'custom_attributes' => array( 'data-wcscw-variation-inherit' => '1' ) ) );
		woocommerce_wp_checkbox( array( 'id' => "_wcscw_enabled_$loop", 'name' => "_wcscw_enabled[$loop]", 'value' => $enabled, 'label' => __( 'کش‌بک مستقل این متغیر', 'wc-smart-cashback-wallet' ), 'description' => __( 'برای این متغیر مقدار و شرایط جداگانه تعریف شود.', 'wc-smart-cashback-wallet' ), 'wrapper_class' => 'wcscw-variation-cashback__mode', 'custom_attributes' => array( 'data-wcscw-variation-enabled' => '1' ) ) );
		echo '</fieldset>';
		echo '<div class="wcscw-variation-cashback__settings" data-wcscw-variation-settings><div class="wcscw-variation-cashback__grid">';
		woocommerce_wp_select( array( 'id' => "_wcscw_type_$loop", 'name' => "_wcscw_type[$loop]", 'value' => get_post_meta( $variation->ID, '_wcscw_type', true ), 'label' => __( 'نوع کش‌بک', 'wc-smart-cashback-wallet' ), 'wrapper_class' => 'wcscw-variation-cashback__field', 'options' => array( 'fixed' => __( 'مبلغ ثابت برای ردیف', 'wc-smart-cashback-wallet' ), 'percentage' => __( 'درصدی از مبلغ', 'wc-smart-cashback-wallet' ), 'fixed_per_unit' => __( 'مبلغ ثابت برای هر واحد', 'wc-smart-cashback-wallet' ) ) ) );
		woocommerce_wp_text_input( array( 'id' => "_wcscw_value_$loop", 'name' => "_wcscw_value[$loop]", 'value' => get_post_meta( $variation->ID, '_wcscw_value', true ), 'label' => __( 'مقدار کش‌بک', 'wc-smart-cashback-wallet' ), 'type' => 'number', 'wrapper_class' => 'wcscw-variation-cashback__field', 'custom_attributes' => array( 'min' => '0', 'step' => 'any' ) ) );
		foreach ( array( '_wcscw_min_quantity' => 'حداقل تعداد', '_wcscw_max_quantity' => 'حداکثر تعداد', '_wcscw_cap' => 'سقف', '_wcscw_priority' => 'اولویت' ) as $key => $label ) {
			woocommerce_wp_text_input( array( 'id' => $key . "_$loop", 'name' => $key . "[$loop]", 'value' => get_post_meta( $variation->ID, $key, true ), 'label' => $label, 'type' => 'number', 'wrapper_class' => 'wcscw-variation-cashback__field', 'custom_attributes' => array( 'min' => '0', 'step' => 'any' ) ) );
		}
		echo '</div><div class="wcscw-variation-cashback__validity"><h5>' . esc_html__( 'زمان‌بندی و اعتبار', 'wc-smart-cashback-wallet' ) . '</h5><div class="wcscw-variation-cashback__grid">';
		woocommerce_wp_text_input( array( 'id' => "_wcscw_expiry_days_$loop", 'name' => "_wcscw_expiry_days[$loop]", 'value' => get_post_meta( $variation->ID, '_wcscw_expiry_days', true ), 'label' => __( 'مدت اعتبار (روز)', 'wc-smart-cashback-wallet' ), 'description' => __( 'صفر یعنی استفاده از تنظیمات عمومی.', 'wc-smart-cashback-wallet' ), 'type' => 'number', 'wrapper_class' => 'wcscw-variation-cashback__field', 'custom_attributes' => array( 'min' => '0', 'step' => '1' ) ) );
		woocommerce_wp_text_input( array( 'id' => "_wcscw_starts_at_$loop", 'name' => "_wcscw_starts_at[$loop]", 'value' => get_post_meta( $variation->ID, '_wcscw_starts_at', true ), 'label' => __( 'تاریخ شروع', 'wc-smart-cashback-wallet' ), 'type' => 'date', 'wrapper_class' => 'wcscw-variation-cashback__field', 'custom_attributes' => $this->jalali_attributes( __( 'تاریخ شروع', 'wc-smart-cashback-wallet' ) ) ) );
		woocommerce_wp_text_input( array( 'id' => "_wcscw_ends_at_$loop", 'name' => "_wcscw_ends_at[$loop]", 'value' => get_post_meta( $variation->ID, '_wcscw_ends_at', true ), 'label' => __( 'تاریخ پایان', 'wc-smart-cashback-wallet' ), 'type' => 'date', 'wrapper_class' => 'wcscw-variation-cashback__field', 'custom_attributes' => $this->jalali_attributes( __( 'تاریخ پایان', 'wc-smart-cashback-wallet' ) ) ) );
		echo '</div></div></div></section>';
	}

	public function save_variation( int $variation_id, int $loop ): void {
		$product = wc_get_product( $variation_id );
		foreach ( array( '_wcscw_inherit', '_wcscw_enabled' ) as $key ) {
			$product->update_meta_data( $key, isset( $_POST[ $key ][ $loop ] ) ? 'yes' : 'no' );
		}
		foreach ( array( '_wcscw_value', '_wcscw_min_quantity', '_wcscw_max_quantity', '_wcscw_cap', '_wcscw_priority' ) as $key ) {
			if ( isset( $_POST[ $key ][ $loop ] ) ) {
				$product->update_meta_data( $key, wc_format_decimal( wp_unslash( $_POST[ $key ][ $loop ] ) ) );
			}
		}
		$product->update_meta_data( '_wcscw_expiry_days', absint( wp_unslash( $_POST['_wcscw_expiry_days'][ $loop ] ?? 0 ) ) );
		if ( isset( $_POST['_wcscw_type'][ $loop ] ) ) {
			$type = sanitize_key( wp_unslash( $_POST['_wcscw_type'][ $loop ] ) );
			$product->update_meta_data( '_wcscw_type', in_array( $type, array( 'fixed', 'percentage', 'fixed_per_unit' ), true ) ? $type : 'fixed' );
		}
		foreach ( array( '_wcscw_starts_at', '_wcscw_ends_at' ) as $key ) {
			if ( isset( $_POST[ $key ][ $loop ] ) ) {
				$date = sanitize_text_field( wp_unslash( $_POST[ $key ][ $loop ] ) );
				$product->update_meta_data( $key, preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '' );
			}
		}
		$product->save();
	}

	public function bulk_fields(): void {
		echo '<div class="inline-edit-group"><label class="alignleft"><span class="title">کش‌بک گروهی</span><select name="_wcscw_bulk_enabled"><option value="">— بدون تغییر —</option><option value="yes">فعال</option><option value="no">غیرفعال</option></select></label><label class="alignleft"><span class="title">نوع کش‌بک</span><select name="_wcscw_bulk_type"><option value="">— بدون تغییر —</option><option value="fixed">مبلغ ثابت</option><option value="percentage">درصدی</option><option value="fixed_per_unit">ثابت به‌ازای هر واحد</option></select></label><label class="alignleft"><span class="title">مقدار</span><span class="input-text-wrap"><input type="number" min="0" step="any" name="_wcscw_bulk_value"></span></label><label class="alignleft"><span class="title">اعتبار (روز)</span><span class="input-text-wrap"><input type="number" min="0" step="1" name="_wcscw_bulk_expiry_days"></span></label></div>';
	}

	public function bulk_save( \WC_Product $product ): void {
		if ( isset( $_REQUEST['_wcscw_bulk_enabled'] ) && in_array( $_REQUEST['_wcscw_bulk_enabled'], array( 'yes', 'no' ), true ) ) {
			$product->update_meta_data( '_wcscw_enabled', sanitize_key( wp_unslash( $_REQUEST['_wcscw_bulk_enabled'] ) ) );
		}
		if ( isset( $_REQUEST['_wcscw_bulk_type'] ) && in_array( $_REQUEST['_wcscw_bulk_type'], array( 'fixed', 'percentage', 'fixed_per_unit' ), true ) ) {
			$product->update_meta_data( '_wcscw_type', sanitize_key( wp_unslash( $_REQUEST['_wcscw_bulk_type'] ) ) );
		}
		if ( isset( $_REQUEST['_wcscw_bulk_value'] ) && '' !== $_REQUEST['_wcscw_bulk_value'] ) {
			$product->update_meta_data( '_wcscw_value', wc_format_decimal( wp_unslash( $_REQUEST['_wcscw_bulk_value'] ) ) );
		}
		if ( isset( $_REQUEST['_wcscw_bulk_expiry_days'] ) && '' !== $_REQUEST['_wcscw_bulk_expiry_days'] ) {
			$product->update_meta_data( '_wcscw_expiry_days', absint( wp_unslash( $_REQUEST['_wcscw_bulk_expiry_days'] ) ) );
		}
		$product->save();
	}

	public function category_add_fields(): void {
		$this->category_fields();
	}

	public function category_edit_fields( \WP_Term $term ): void {
		$this->category_fields( $term );
	}

	private function category_fields( ?\WP_Term $term = null ): void {
		$id = $term?->term_id ?? 0;
		$get = static fn( string $key, string $default = '' ): string => $id ? (string) get_term_meta( $id, $key, true ) : $default;
		$fields = array(
			'_wcscw_category_enabled' => array( 'فعال‌سازی کش‌بک دسته', 'checkbox', $get( '_wcscw_category_enabled', 'no' ) ),
			'_wcscw_category_type' => array( 'نوع کش‌بک', 'select', $get( '_wcscw_category_type', 'percentage' ) ),
			'_wcscw_category_value' => array( 'مقدار', 'number', $get( '_wcscw_category_value', '0' ) ),
			'_wcscw_category_cap' => array( 'سقف کش‌بک دسته', 'number', $get( '_wcscw_category_cap', '' ) ),
			'_wcscw_category_priority' => array( 'اولویت', 'number', $get( '_wcscw_category_priority', '10' ) ),
			'_wcscw_category_starts_at' => array( 'تاریخ شروع', 'date', $get( '_wcscw_category_starts_at', '' ) ),
			'_wcscw_category_ends_at' => array( 'تاریخ پایان', 'date', $get( '_wcscw_category_ends_at', '' ) ),
			'_wcscw_category_combinable' => array( 'ترکیب‌پذیر', 'checkbox', $get( '_wcscw_category_combinable', 'yes' ) ),
		);
		foreach ( $fields as $key => [ $label, $type, $value ] ) {
			$tag = $term ? 'tr' : 'div';
			echo '<' . $tag . ' class="form-field wcscw-category-field">';
			if ( $term ) {
				echo '<th scope="row"><label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
			} else {
				echo '<label for="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label>';
			}
			if ( 'checkbox' === $type ) {
				echo '<input type="checkbox" id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="yes" ' . checked( $value, 'yes', false ) . '>';
			} elseif ( 'select' === $type ) {
				echo '<select id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '"><option value="fixed" ' . selected( $value, 'fixed', false ) . '>مبلغ ثابت برای ردیف</option><option value="percentage" ' . selected( $value, 'percentage', false ) . '>درصد مبلغ دسته</option><option value="fixed_per_unit" ' . selected( $value, 'fixed_per_unit', false ) . '>ثابت به‌ازای هر واحد</option></select>';
			} else {
				$attributes = 'number' === $type
					? ' min="0" step="any"'
					: ( 'date' === $type ? ' data-wcscw-jalali-source data-wcscw-date-label="' . esc_attr( $label ) . '"' : '' );
				echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '"' . $attributes . '>';
			}
			echo '<p class="description">این قانون برای محصولات این دسته روی سفارش نهایی ارزیابی می‌شود.</p>';
			if ( $term ) {
				echo '</td>';
			}
			echo '</' . $tag . '>';
		}
	}

	public function save_category( int $term_id ): void {
		if ( ! current_user_can( 'manage_product_terms' ) ) {
			return;
		}
		update_term_meta( $term_id, '_wcscw_category_enabled', isset( $_POST['_wcscw_category_enabled'] ) ? 'yes' : 'no' );
		update_term_meta( $term_id, '_wcscw_category_combinable', isset( $_POST['_wcscw_category_combinable'] ) ? 'yes' : 'no' );
		$type = sanitize_key( wp_unslash( $_POST['_wcscw_category_type'] ?? 'percentage' ) );
		update_term_meta( $term_id, '_wcscw_category_type', in_array( $type, array( 'fixed', 'percentage', 'fixed_per_unit' ), true ) ? $type : 'percentage' );
		foreach ( array( '_wcscw_category_value', '_wcscw_category_cap', '_wcscw_category_priority' ) as $key ) {
			update_term_meta( $term_id, $key, wc_format_decimal( wp_unslash( $_POST[ $key ] ?? '' ) ) );
		}
		foreach ( array( '_wcscw_category_starts_at', '_wcscw_category_ends_at' ) as $key ) {
			$date = sanitize_text_field( wp_unslash( $_POST[ $key ] ?? '' ) );
			update_term_meta( $term_id, $key, preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ? $date : '' );
		}
	}
}
