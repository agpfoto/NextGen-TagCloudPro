<?php
/**
 * NGG TagCloud Pro – Admin Settings Form
 *
 * Extends A_Search_Form (NGG Pro's Search admin adapter) so all existing
 * Search settings fields are inherited unchanged.
 *
 * Overrides:
 *  - get_display_type_name()   → targets NGG_PRO_TAGCLOUD
 *  - _get_field_names()        → prepends the 3 TagCloud-specific fields
 *  - render methods for those 3 fields
 *  - _render_nextgen_frontend_search_gallery_display_type_field()
 *                              → excludes TagCloud from its own "Display results as" list
 *
 * This file is only included on admin/ATP requests.
 *
 * @package NGG_TagCloud_Pro
 */

defined( 'ABSPATH' ) || exit;

// Guard: A_Search_Form must be loaded before we can extend it.
if ( ! class_exists( 'A_Search_Form' ) ) {
	return;
}

// phpcs:disable Generic.Commenting.DocComment.MissingShort, PSR2.Methods.MethodDeclaration.Underscore

class A_ProTagCloud_Form extends A_Search_Form {

	/**
	 * Bind this form adapter to the TagCloud display type.
	 *
	 * @return string
	 */
	public function get_display_type_name() {
		return NGG_PRO_TAGCLOUD;
	}

	/**
	 * Prepend the 3 TagCloud-specific fields before the inherited Search fields.
	 *
	 * @return string[]
	 */
	public function _get_field_names() {
		return array_merge(
			[
				'ngg_pro_tagcloud_required_container_ids',
				'ngg_pro_tagcloud_related_tag_maxcount',
				'ngg_pro_tagcloud_related_tag_maxcount_mobile',
			],
			parent::_get_field_names()
		);
	}

	// ── required_container_ids ────────────────────────────────────────────────

	/**
	 * Render the "Required tags" text input.
	 *
	 * @param object $display_type
	 * @return string
	 */
	public function _render_ngg_pro_tagcloud_required_container_ids_field( $display_type ) {
		$field_id    = esc_attr( NGG_PRO_TAGCLOUD . '_required_container_ids' );
		$field_name  = esc_attr( NGG_PRO_TAGCLOUD . '[required_container_ids]' );
		$field_value = esc_attr( $display_type->settings['required_container_ids'] ?? '' );
		$label       = esc_html__( 'Required tags (comma-separated)', 'ngg-tagcloud-pro' );
		$description = esc_html__(
			'Images must carry ALL of these tags to appear by default (before any visitor search). Multi-word tags are supported, e.g. "blue ocean,coastal scenery".',
			'ngg-tagcloud-pro'
		);

		return "<div class='ngg-setting-row'>
			<label for='{$field_id}'>{$label}</label>
			<input type='text'
			       id='{$field_id}'
			       name='{$field_name}'
			       value='{$field_value}'
			       class='ngg-setting-input' />
			<p class='ngg-setting-description'>{$description}</p>
		</div>";
	}

	// ── related_tag_maxcount ──────────────────────────────────────────────────

	/**
	 * Render the "Max tag buttons (desktop)" number field.
	 *
	 * @param object $display_type
	 * @return string
	 */
	public function _render_ngg_pro_tagcloud_related_tag_maxcount_field( $display_type ) {
		return $this->object->_render_number_field(
			$display_type,
			'related_tag_maxcount',
			NGG_PRO_TAGCLOUD,
			__( 'Max tag filter buttons (desktop)', 'ngg-tagcloud-pro' ),
			__( 'Maximum number of related-tag filter buttons displayed on desktop. Tags are selected by usage count (highest first) then sorted A-Z.', 'ngg-tagcloud-pro' )
		);
	}

	// ── related_tag_maxcount_mobile ───────────────────────────────────────────

	/**
	 * Render the "Max tag buttons (mobile)" number field.
	 *
	 * @param object $display_type
	 * @return string
	 */
	public function _render_ngg_pro_tagcloud_related_tag_maxcount_mobile_field( $display_type ) {
		return $this->object->_render_number_field(
			$display_type,
			'related_tag_maxcount_mobile',
			NGG_PRO_TAGCLOUD,
			__( 'Max tag filter buttons (mobile)', 'ngg-tagcloud-pro' ),
			__( 'Maximum number of related-tag filter buttons on mobile (wp_is_mobile()). Use a smaller number to avoid an overly long list on small screens.', 'ngg-tagcloud-pro' )
		);
	}

	// ── Override: exclude TagCloud from its own "Display results as" list ─────

	/**
	 * Removes NGG_PRO_TAGCLOUD from the child display-type selector so the
	 * TagCloud cannot accidentally render itself recursively.
	 *
	 * @param object $display_type
	 * @return string
	 */
	public function _render_nextgen_frontend_search_gallery_display_type_field( $display_type ) {
		// Let the parent build the field HTML first.
		$html = parent::_render_nextgen_frontend_search_gallery_display_type_field( $display_type );

		// Remove the <option> whose value equals our own display-type ID.
		$escaped = esc_attr( NGG_PRO_TAGCLOUD );
		$html = preg_replace(
			'/<option[^>]+value=["\']' . preg_quote( $escaped, '/' ) . '["\'][^>]*>.*?<\/option>/is',
			'',
			$html
		);

		return $html;
	}

	// ── Override: add "Random" to the "Order search results by" list ──────────

	/**
	 * NGG Pro's Search form only offers pid / galleryid / filename / imagedate.
	 * TagCloud also supports random order, so offer it here. Without this option
	 * the select has no matching <option> for a saved 'rand' value, and saving
	 * the page silently resets it to "Image ID".
	 *
	 * @param object $display_type
	 * @return string
	 */
	public function _render_nextgen_frontend_search_order_by_field( $display_type ) {
		$options = [
			'rand'      => __( 'Random', 'ngg-tagcloud-pro' ),
			'pid'       => __( 'Image ID', 'nextgen-gallery-pro' ),
			'galleryid' => __( 'Gallery ID', 'nextgen-gallery-pro' ),
			'filename'  => __( 'Image filename', 'nextgen-gallery-pro' ),
			'imagedate' => __( 'Image date (EXIF or time of upload)', 'nextgen-gallery-pro' ),
		];
		return $this->object->_render_select_field(
			$display_type,
			'order_by',
			__( 'Order search results by', 'nextgen-gallery-pro' ),
			$options,
			$display_type->settings['order_by'] ?? 'rand'
		);
	}
}
