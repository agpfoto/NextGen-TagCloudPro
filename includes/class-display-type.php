<?php
/**
 * NGG TagCloud Pro – Display Type Controller
 *
 * Extends the built-in NGG Pro Search display type and adds:
 *  - required_container_ids  Pre-fill the gallery with images matching ALL
 *                            of a comma-separated list of tag names.
 *  - related_tag_maxcount    Max tag-filter buttons shown on desktop.
 *  - related_tag_maxcount_mobile  Same for mobile.
 *
 * On pages whose URL contains "tagsearch" a full text-search form is shown.
 * All other pages show only the tag-filter button strip.
 *
 * @package NGG_TagCloud_Pro
 */

namespace Imagely\NGGTagCloud;

use Imagely\NGGPro\DisplayTypes\Search;
use Imagely\NGG\DataTypes\DisplayedGallery;
use Imagely\NGG\DisplayedGallery\Renderer as GalleryRenderer;
use Imagely\NGG\Util\Transient;
use Imagely\NGG\Settings\Settings;
use Imagely\NGG\Util\Router;

defined( 'ABSPATH' ) || exit;

class DisplayType extends Search {

	// =========================================================================
	// Static state  (mirrors parent Search pattern)
	// =========================================================================

	/** @var array<string,bool> */
	public static $galleries_displayed = [];

	/** @var array<string,string> */
	public static $displayed_galleries_rendering = [];

	/** @var array<string,DisplayedGallery> */
	public static $alternate_displayed_galleries = [];

	// =========================================================================
	// Install  – creates the display-type record in the NGG database table
	// =========================================================================

	public function install( $reset = false ) {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// Ensure FULLTEXT indexes exist on ngg_pictures for text-search.
		\dbDelta( "CREATE TABLE {$wpdb->prefix}ngg_pictures (
			description mediumtext NULL,
			alttext     mediumtext NULL,
			FULLTEXT KEY `alttext_search`    (`alttext`),
			FULLTEXT KEY `description_search`(`description`),
			FULLTEXT KEY `combined_search`   (`alttext`,`description`)
		);" );

		$view_order = defined( 'NGG_DISPLAY_PRIORITY_BASE' ) && defined( 'NGG_DISPLAY_PRIORITY_STEP' )
			? NGG_DISPLAY_PRIORITY_BASE + ( NGG_DISPLAY_PRIORITY_STEP * 10 ) + 65
			: 650;

		$this->install_display_type(
			NGG_PRO_TAGCLOUD,
			[
				'title'          => __( 'NextGEN Pro TagCloud', 'ngg-tagcloud-pro' ),
				'entity_types'   => [ 'gallery', 'album', 'image' ],
				'default_source' => 'tags',
				'hidden_from_ui' => false,
				'view_order'     => $view_order,
				'settings'       => $this->get_default_settings(),
				'aliases'        => [],
			],
			$reset
		);
	}

	// =========================================================================
	// Default settings
	// =========================================================================

	public function get_default_settings() : array {
		$mosaic = defined( 'NGG_PRO_MOSAIC' ) ? NGG_PRO_MOSAIC : 'photocrati-nextgen_pro_mosaic';

		return \apply_filters(
			'ngg_pro_tagcloud_default_settings',
			array_merge(
				parent::get_default_settings(),
				[
					'required_container_ids'      => '',
					'related_tag_maxcount'        => '20',
					'related_tag_maxcount_mobile' => '10',
					'gallery_display_type'        => $mosaic,
					'order_by'                    => 'rand',
				]
			)
		);
	}

	// =========================================================================
	// Validation – re-allow 'rand' (parent Search disallows it)
	// =========================================================================

	public function validate_displayed_gallery_settings( array $settings ) : array {
		// NGG Pro 4.6+ parent validation rewrites 'rand' to 'pid', so remember
		// the requested value before calling it and restore it afterwards.
		$wants_rand = ( 'rand' === strtolower( (string) ( $settings['order_by'] ?? '' ) ) );

		$settings = parent::validate_displayed_gallery_settings( $settings );

		if ( $wants_rand ) {
			$settings['order_by'] = 'rand';
		} elseif ( ! in_array( $settings['order_by'],
			[ 'pid', 'galleryid', 'filename', 'imagedate' ], true ) ) {
			$settings['order_by'] = 'pid';
		}
		return $settings;
	}

	/**
	 * The rendered HTML must not be cached: with random order (and with tag
	 * filters in the URL) every request produces a different child gallery,
	 * and a cached outer wrapper would point at a stale child gallery ID.
	 */
	public function is_cachable() {
		return false;
	}

	/**
	 * Parent Search::search_images() re-validates and interpolates order_by as a
	 * column name, so it cannot order by RAND(). For random order, fetch the
	 * unlimited result set with a safe column order, then shuffle and apply the
	 * limit in PHP. The parent's result cache is fine here: we shuffle after it.
	 */
	public function search_images( string $request = '', array $gallery_ids = [], array $term_ids = [], array $display_settings = [], array $scope_term_ids = [] ) : array {
		if ( 'rand' !== ( $display_settings['order_by'] ?? '' ) ) {
			return parent::search_images( $request, $gallery_ids, $term_ids, $display_settings, $scope_term_ids );
		}

		$limit = intval( $display_settings['limit'] ?? 0 );

		$display_settings['order_by']           = 'pid';
		$display_settings['order_by_relevance'] = 0;
		$display_settings['limit']              = 0;

		$results = parent::search_images( $request, $gallery_ids, $term_ids, $display_settings, $scope_term_ids );
		shuffle( $results );

		return $limit > 0 ? array_slice( $results, 0, $limit ) : $results;
	}

	// =========================================================================
	// Preview image
	// =========================================================================

	public function get_preview_image_url() : string {
		return NGG_TAGCLOUD_PLUGIN_URL . 'static/preview.png';
	}

	// =========================================================================
	// resolve_nggsearch_term
	// Parent declares this private; redeclared here so our methods can call it.
	// =========================================================================

	protected function resolve_nggsearch_term() : string {
		$router = Router::get_instance();
		$raw    = $router->get_parameter( 'nggsearch' );

		if ( ! is_string( $raw ) || '' === $raw ) {
			return '';
		}

		$term = \wp_unslash( $raw );
		$prev = '';
		$i    = 0;
		while ( $term !== $prev && $i < 3 ) {
			$prev = $term;
			$term = rawurldecode( $term );
			++$i;
		}

		return (string) \apply_filters( 'ngg_pro_frontend_search_term', trim( $term ), $raw );
	}

	// =========================================================================
	// Cache action
	// =========================================================================

	public function cache_action( $displayed_gallery ) : string {
		return $this->index_action( $displayed_gallery, true );
	}

	// =========================================================================
	// Index action
	// =========================================================================

	public function index_action( $displayed_gallery, $output = false ) : string {
		$gid = $displayed_gallery->id();

		if ( isset( self::$galleries_displayed[ $gid ] ) ) {
			return '';
		}
		self::$galleries_displayed[ $gid ] = true;

		$search_term = $this->resolve_nggsearch_term();

		if ( $search_term && Router::get_instance()->get_parameter( 'nggsearch-do-redirect' ) ) {
			\wp_safe_redirect(
				$this->set_parameter_value( 'nggsearch', $search_term, null, false, \get_page_link() )
			);
			exit;
		}

		if ( empty( self::$displayed_galleries_rendering[ $gid ] ) ) {
			$this->get_alternate_displayed_gallery( $displayed_gallery );
		}

		return self::$displayed_galleries_rendering[ $gid ];
	}

	// =========================================================================
	// get_alternate_displayed_gallery
	// =========================================================================

	public function get_alternate_displayed_gallery( DisplayedGallery $displayed_gallery ) : DisplayedGallery {
		$gid = $displayed_gallery->id();

		if ( ! empty( self::$alternate_displayed_galleries[ $gid ] ) ) {
			return self::$alternate_displayed_galleries[ $gid ];
		}

		$router      = Router::get_instance();
		$search_term = $this->resolve_nggsearch_term();

		$displayed_gallery->display_settings =
			$this->validate_displayed_gallery_settings( $displayed_gallery->display_settings );
		$ds = $displayed_gallery->display_settings;

		$gallery_ids = [];
		if ( 'galleries' === $displayed_gallery->source ) {
			$gallery_ids = $displayed_gallery->container_ids;
		} elseif ( 'albums' === $displayed_gallery->source ) {
			$gallery_ids = $this->get_album_children( $displayed_gallery );
		}

		$tag_limit = (int) ( \wp_is_mobile()
			? ( $ds['related_tag_maxcount_mobile'] ?? 10 )
			: ( $ds['related_tag_maxcount'] ?? 20 ) );

		$params = $ds;
		$params['i18n']               = $this->get_i18n();
		$params['search_term']        = $search_term;
		$params['form_submit_url']    = \get_page_link();
		$params['form_redirect_url']  = $router->get_routed_app()->set_parameter(
			'nggsearch', 'ngg-search-placeholder', null, false, \get_page_link()
		);
		$params['related_term_links'] = null;
		$params['gallery_display']    = '';

		$search_results        = [];
		$new_displayed_gallery = null;

		// ── Phase 1: required_container_ids (initial load OR tag-filter nav) ────
		$required_ids = trim( $ds['required_container_ids'] ?? '' );

		// Tag-filter navigation: clicking a filter button sets nggsearch=required_ids
		// in the URL to preserve context (see get_required_related_terms_links).
		// Detect this so the AND-intersection query runs instead of a text search.
		$is_tag_filter_nav = ( $required_ids !== '' && $search_term !== ''
			&& trim( $search_term ) === $required_ids );

		if ( $required_ids !== '' && ( $search_term === '' || $is_tag_filter_nav ) ) {
			$tagfilter = $this->get_tagfilter_slugs( $ds );

			// get_term_ids() generates "IN ()" SQL when the array is empty.
			$filter_term_ids = ! empty( $tagfilter ) ? $this->get_term_ids( $tagfilter, false ) : [];

			$search_results = $this->search_required_images(
				$required_ids,
				$gallery_ids,
				$filter_term_ids,
				$ds
			);

			if ( ! empty( $ds['enable_tag_filter'] ) && ! empty( $search_results ) ) {
				$params['related_term_links'] = $this->get_required_related_terms_links(
					$required_ids, $search_results, $tagfilter, $tag_limit
				);
			}
		}

		// ── Phase 2: genuine user text search (tagsearch page) ────────────────
		if ( $search_term !== '' && ! $is_tag_filter_nav ) {
			$tagfilter = $this->get_tagfilter_slugs( $ds );

			$filter_term_ids = ! empty( $tagfilter ) ? $this->get_term_ids( $tagfilter, false ) : [];

			$search_results = $this->search_images(
				$search_term,
				$gallery_ids,
				$filter_term_ids,
				$ds
			);

			$params['related_term_links'] = null;
			if ( ! empty( $ds['enable_tag_filter'] ) && ! empty( $search_results ) ) {
				$params['related_term_links'] = $this->get_related_terms_links(
					$search_term, $search_results, $tagfilter, $tag_limit
				);
			}
		}

		// ── Render child gallery ───────────────────────────────────────────────
		if ( empty( $search_results ) ) {
			if ( $search_term !== '' ) {
				$params['gallery_display'] = $this->render_no_images_found();
			}
		} else {
			$params['gallery_display'] = $this->render_child_gallery(
				$search_results,
				$ds,
				$gid,
				$new_displayed_gallery
			);
		}

		// ── Choose and render template ─────────────────────────────────────────
		// prepare_display_parameters() is inherited from Search and resets
		// 'gallery_display' with its own rendering logic, wiping our already-
		// rendered child gallery HTML.  Save and restore around the call.
		$gallery_display_html = $params['gallery_display'];
		$params               = $this->prepare_display_parameters( $displayed_gallery, $params );
		$params['gallery_display'] = $gallery_display_html;

		$this->log( 'gallery_display html length going to template: ' . strlen( $gallery_display_html ) );

		$template = ( false !== strpos( \get_page_link(), 'tagsearch' ) )
		            ? 'searchdefault' : 'default';

		self::$displayed_galleries_rendering[ $gid ] = $this->render_template( $template, $params );

		if ( ! empty( $new_displayed_gallery ) ) {
			// Cache so repeat calls (e.g. from DisplayManager's alternate-gallery
			// pre-enqueue during wp_enqueue_scripts) return immediately.
			self::$alternate_displayed_galleries[ $gid ] = $new_displayed_gallery;
			return $new_displayed_gallery;
		}

		return $displayed_gallery;
	}

	// =========================================================================
	// render_child_gallery
	//
	// HOW NGG'S MOSAIC PIPELINE ACTUALLY WORKS (confirmed by source audit):
	//
	//  • There is NO AJAX handler. Images are embedded server-side as JS.
	//  • ngg_common (a footer script) carries inline data via extra['data']:
	//      galleries.gallery_HASH = { ID: HASH, display_settings: {...}, ... }
	//      galleries.gallery_HASH.images_list = [ {image_id, image, ...}, ... ]
	//      galleries.gallery_HASH.mosaic_effect_code = "..."
	//  • Mosaic main.js (footer) reads galleries["gallery_"+mosaicId].images_list
	//    and renders DOM elements from it client-side.
	//  • The div in the page carries data-ngg-pro-mosaic-id="HASH" so the JS
	//    can find the right gallery entry via _.find(galleries, g => g.ID==HASH).
	//
	// Our approach mirrors the parent Search display type exactly:
	//   source='images', image_ids=<AND-filtered PIDs>
	//   → params_to_displayed_gallery maps this to source='galleries', entity_ids=PIDs
	//   → Galleria::enqueue_entities() queries those PIDs and populates images_list
	//     with exactly our AND-filtered set (no JS post-filter needed)
	//   → renderer->render() produces the ngg-pro-mosaic-container div and
	//     enqueues all required scripts via the standard NGG pipeline
	// =========================================================================

	private function render_child_gallery(
		array  $image_ids,
		array  $ds,
		string $gid,
		       &$new_displayed_gallery
	) : string {

		if ( empty( $image_ids ) ) {
			return '';
		}

		$int_ids      = array_values( array_map( 'intval', $image_ids ) );
		$display_type = $this->resolve_child_display_type( $ds );

		$this->log(
			'render_child_gallery: ' . count( $int_ids ) . ' PIDs, display_type=' . $display_type
		);

		$is_ecommerce_enabled = (int) ( $ds['is_ecommerce_enabled'] ?? 0 );

		// source='images' with image_ids is the same contract Search uses.
		// params_to_displayed_gallery() maps image_ids → source='galleries', entity_ids=PIDs.
		// Galleria then queries ngg_pictures.pid IN (PIDs) directly — guaranteed to match.
		$new_params = [
			'source'       => 'images',
			'image_ids'    => $int_ids,
			'order_by'        => 'sortorder',
			'sortorder'       => $int_ids,   // preserve our (possibly shuffled) PID order
			// NGG reverses the FIND_IN_SET direction relative to order_direction;
			// pin it to ASC so the global galSortOrder can't flip our order.
			'order_direction' => 'ASC',
			'display_type' => $display_type,
		];

		if ( $is_ecommerce_enabled ) {
			$new_params['is_ecommerce_enabled'] = $is_ecommerce_enabled;
			$triggers = ! empty( $ds['ngg_triggers_display'] ) && 'never' !== $ds['ngg_triggers_display']
				? $ds['ngg_triggers_display'] : 'hover';
			$new_params['ngg_triggers_display'] = $triggers;
		}

		$renderer    = GalleryRenderer::get_instance();
		$gallery_obj = $renderer->params_to_displayed_gallery( $new_params );

		if ( ! $gallery_obj || ! $gallery_obj->is_valid() ) {
			$this->log( 'gallery_obj invalid — cannot render child gallery' );
			return '';
		}

		// Assign a stable ID (md5 of entity) exactly as Search and Renderer do.
		if ( is_null( $gallery_obj->id() ) ) {
			$gallery_obj->id( md5( \wp_json_encode( $gallery_obj->get_entity() ) ) );
		}
		$this->log( 'child gallery ID: ' . $gallery_obj->id() );

		// Expose to caller so get_alternate_displayed_gallery() can cache it.
		$new_displayed_gallery = $gallery_obj;

		// renderer->render() handles enqueue_frontend_resources (ngg_common inline
		// data + Mosaic JS/CSS) AND calls Mosaic::index_action() which outputs the
		// ngg-pro-mosaic-container div with the correct data-ngg-pro-mosaic-id.
		return $renderer->render( $gallery_obj, true );
	}

	// =========================================================================
	// log  – writes to PHP error log only when WP_DEBUG_LOG is enabled
	// =========================================================================

	private function log( string $message ) : void {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[NGG TagCloud Pro] ' . $message );
		}
	}

	// =========================================================================
	// Asset enqueueing
	// =========================================================================

	public function enqueue_frontend_resources( $displayed_gallery ) {
		$version  = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? (string) time() : NGG_TAGCLOUD_VERSION;
		$css_file = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? 'style.css'  : 'style.min.css';
		$js_file  = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? 'search.js'  : 'search.min.js';

		\wp_enqueue_style(
			'ngg-tagcloud-pro-style',
			NGG_TAGCLOUD_PLUGIN_URL . 'static/' . $css_file,
			[ 'dashicons' ],
			$version
		);

		\wp_enqueue_script(
			'ngg-tagcloud-pro-script',
			NGG_TAGCLOUD_PLUGIN_URL . 'static/' . $js_file,
			[],
			$version,
			true
		);
	}

	// =========================================================================
	// search_required_images
	// =========================================================================

	public function search_required_images(
		string $required_terms,
		array  $gallery_ids = [],
		array  $term_ids    = [],
		array  $ds          = []
	) : array {

		$is_rand = ( 'rand' === ( $ds['order_by'] ?? '' ) );

		// Apply an explicit limit, or a safe default (100) when none is set.
		// Without a limit, 'required_container_ids' can match thousands of images
		// and cause the child gallery render to exhaust PHP memory or time out.
		// Users can raise this in NGG's display settings (Limit field).
		$explicit_limit  = intval( $ds['limit'] ?? 0 );
		$effective_limit = $explicit_limit > 0 ? $explicit_limit : 100;

		// For random order the cache holds the full matching PID set (no ORDER BY
		// RAND(), no LIMIT); it is shuffled and trimmed on every request so each
		// page load gets a fresh random selection instead of a cached one.
		$tm        = Transient::get_instance();
		$cache_key = $tm->generate_key( NGG_PRO_TAGCLOUD, [ $required_terms, $gallery_ids, $term_ids, $ds, $is_rand ? 'rand-set' : 'ordered' ] );

		try {
			$hit = $tm->get( $cache_key, null );
			if ( ! is_null( $hit ) ) {
				return $is_rand ? $this->shuffle_and_limit( (array) $hit, $effective_limit ) : $hit;
			}
		} catch ( \Exception $e ) {
			// Cache miss – continue.
		}

		global $wpdb;

		$where = 'WHERE `nggpictures`.`pid` IS NOT NULL';
		if ( ! empty( $gallery_ids ) ) {
			$ph    = rtrim( str_repeat( '%d,', count( $gallery_ids ) ), ',' );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$where .= $wpdb->prepare( " AND `nggpictures`.`galleryid` IN ({$ph})", $gallery_ids );
		}

		$select_extra = '';
		$having       = '';
		$ft_fields    = [];
		if ( ! empty( $ds['search_alttext'] ) )    { $ft_fields[] = 'alttext'; }
		if ( ! empty( $ds['search_description'] ) ) { $ft_fields[] = 'description'; }

		if ( ! empty( $ft_fields ) ) {
			$mode         = ( 'boolean' === ( $ds['search_mode'] ?? '' ) ) ? 'IN BOOLEAN MODE' : '';
			$flds         = implode( ',', $ft_fields );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$select_extra = $wpdb->prepare( ", MATCH({$flds}) AGAINST (%s {$mode}) AS `relevance`", $required_terms );
			$having       = 'HAVING `relevance` >= 1';
		}

		if ( ! empty( $ds['search_tags'] ) ) {
			$names   = $this->_split_text_comma( $required_terms );
			$slugs   = array_values( array_unique( array_map( 'sanitize_title', $names ) ) );
			$req_ids = ! empty( $slugs ) ? $this->get_term_ids( $slugs, false ) : [];

			if ( ! empty( $req_ids ) ) {
				$ph_t         = rtrim( str_repeat( '%d,', count( $req_ids ) ), ',' );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$count_having = $wpdb->prepare( 'HAVING COUNT(*) >= %d', count( $req_ids ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$sub = $wpdb->prepare(
					"SELECT tr.`object_id`
					 FROM `{$wpdb->term_relationships}` AS tr
					 INNER JOIN `{$wpdb->term_taxonomy}` AS tt
					        ON tr.`term_taxonomy_id` = tt.`term_taxonomy_id`
					 WHERE tt.`taxonomy` IN ('ngg_tag')
					 AND   tt.`term_id`  IN ({$ph_t})
					 GROUP BY tr.`object_id`
					 {$count_having}",
					$req_ids
				);
				$having .= ( '' !== $having ? ' OR ' : 'HAVING ' )
				           . "`nggpictures`.`pid` IN ({$sub})";
			}
		}

		if ( ! empty( $ds['enable_tag_filter'] ) && ! empty( $term_ids ) ) {
			$ph_f       = rtrim( str_repeat( '%d,', count( $term_ids ) ), ',' );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$having_f   = $wpdb->prepare( 'HAVING COUNT(*) >= %d', count( $term_ids ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$filter_sub = $wpdb->prepare(
				"SELECT tr.`object_id`
				 FROM `{$wpdb->term_relationships}` AS tr
				 INNER JOIN `{$wpdb->term_taxonomy}` AS tt
				        ON tr.`term_taxonomy_id` = tt.`term_taxonomy_id`
				 WHERE tt.`taxonomy` IN ('ngg_tag')
				 AND   tt.`term_id`  IN ({$ph_f})
				 GROUP BY tr.`object_id`
				 {$having_f}",
				$term_ids
			);
			$where .= " AND `nggpictures`.`pid` IN ({$filter_sub})";
		}

		if ( $is_rand ) {
			// Fetch the whole matching set; shuffled + limited in PHP below.
			$order = 'ORDER BY `nggpictures`.`pid` ASC';
			$limit = '';
		} else {
			$ob    = $ds['order_by'] ?? 'pid';
			$od    = ( 'DESC' === strtoupper( $ds['order_direction'] ?? 'ASC' ) ) ? 'DESC' : 'ASC';
			$order = 'ORDER BY ';
			if ( ! empty( $ds['order_by_relevance'] ) && ! empty( $ft_fields ) ) {
				$order .= '`relevance` DESC, ';
			}
			$order .= "`nggpictures`.`{$ob}` {$od}";
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$limit = $wpdb->prepare( ' LIMIT %d', $effective_limit );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql     = "SELECT `nggpictures`.`pid` {$select_extra}
		            FROM   `{$wpdb->nggpictures}` AS `nggpictures`
		            {$where} {$having} {$order} {$limit}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$results = array_map( 'intval', (array) $wpdb->get_col( $sql ) );

		$ttl = defined( 'NGG_DISPLAYED_GALLERY_CACHE_TTL' ) ? NGG_DISPLAYED_GALLERY_CACHE_TTL : 3600;
		$tm->set( $cache_key, $results, $ttl );

		return $is_rand ? $this->shuffle_and_limit( $results, $effective_limit ) : $results;
	}

	/**
	 * Shuffle a PID list and keep the first $limit entries.
	 */
	private function shuffle_and_limit( array $ids, int $limit ) : array {
		shuffle( $ids );
		return $limit > 0 ? array_slice( $ids, 0, $limit ) : $ids;
	}

	// =========================================================================
	// get_image_terms
	// =========================================================================

	public function get_image_terms( array $image_ids = [], int $limit = 0 ) : array {
		if ( empty( $image_ids ) ) {
			return [];
		}

		global $wpdb;

		$image_ids = array_map( 'intval', $image_ids );
		$excluded  = (array) \apply_filters( 'ngg_pro_tagcloud_excluded_tags', [] );

		$ph_ids  = rtrim( str_repeat( '%d,', count( $image_ids ) ), ',' );
		$exc_sql = '';
		if ( ! empty( $excluded ) ) {
			$ph_exc  = rtrim( str_repeat( '%s,', count( $excluded ) ), ',' );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$exc_sql = $wpdb->prepare( "AND t.`name` NOT IN ({$ph_exc})", $excluded );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$limit_sql = ( $limit > 0 ) ? $wpdb->prepare( 'LIMIT %d', $limit ) : '';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = $wpdb->prepare(
			"SELECT DISTINCT xx.`name`, xx.`slug`, xx.`term_id`, xx.`count`
			 FROM (
			     SELECT DISTINCT t.`name`, t.`slug`, t.`term_id`, tt.`count`
			     FROM   `{$wpdb->term_relationships}` tr
			     INNER JOIN `{$wpdb->term_taxonomy}` AS tt ON tr.`term_taxonomy_id` = tt.`term_taxonomy_id`
			     INNER JOIN `{$wpdb->terms}` AS t ON tt.`term_id` = t.`term_id`
			     WHERE  tr.`object_id` IN ({$ph_ids})
			     AND    tt.`taxonomy` = 'ngg_tag'
			     {$exc_sql}
			     ORDER BY tt.`count` DESC
			     {$limit_sql}
			 ) AS xx
			 ORDER BY xx.`name` ASC",
			$image_ids
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$results = $wpdb->get_results( $sql, ARRAY_A );
		return is_array( $results ) ? $results : [];
	}

	// =========================================================================
	// get_required_related_terms_links
	// =========================================================================

	public function get_required_related_terms_links(
		string $required_terms,
		array  $search_results = [],
		array  $tagfilter      = [],
		int    $limit          = 20
	) : array {
		$app     = Router::get_instance()->get_routed_app();
		$terms   = $this->get_image_terms( $search_results, $limit );
		$encoded = str_replace( ' ', '%20', $required_terms );
		$buttons = [];

		if ( ! empty( $tagfilter ) ) {
			$clear = $this->set_parameter_value( 'nggsearch', $encoded, null, false, \get_page_link() );
			$clear = $app->remove_parameter( 'tagfilter', null, $clear );
			$buttons['ngg-clear-tag-filter'] = [
				'name'  => __( 'Clear filters', 'ngg-tagcloud-pro' ),
				'slug'  => 'ngg-clear-tag-filter',
				'type'  => 'clearsearchfilters',
				'url'   => $clear,
				'count' => 0,
			];
		}

		foreach ( $terms as $term ) {
			if ( strtoupper( $term['name'] ) === strtoupper( $required_terms ) ) {
				continue;
			}
			$slug      = $term['slug'];
			$is_active = in_array( $slug, $tagfilter, true );

			if ( $is_active ) {
				$new = array_values( array_filter( $tagfilter, function( $s ) use ( $slug ) { return $s !== $slug; } ) );
				if ( ! empty( $new ) ) {
					$url = $this->set_parameter_value( 'nggsearch', $encoded, null, false, \get_page_link() );
					$url = $this->set_parameter_value( 'tagfilter', implode( ',', $new ), null, false, $url );
				} else {
					$url = $this->set_parameter_value( 'nggsearch', $encoded, null, false, \get_page_link() );
					$url = $app->remove_parameter( 'tagfilter', null, $url );
				}
				$buttons[ $slug ] = [ 'name' => $term['name'], 'slug' => $slug, 'type' => 'del', 'url' => $url, 'count' => $term['count'] ];
			} else {
				$new = array_merge( $tagfilter, [ $slug ] );
				$url = $this->set_parameter_value( 'nggsearch', $encoded, null, false, \get_page_link() );
				$url = $this->set_parameter_value( 'tagfilter', implode( ',', $new ), null, false, $url );
				$buttons[ $slug ] = [ 'name' => $term['name'], 'slug' => $slug, 'type' => 'add', 'url' => $url, 'count' => $term['count'] ];
			}
		}

		return $buttons;
	}

	// =========================================================================
	// get_related_terms_links
	// =========================================================================

	public function get_related_terms_links(
		string $search_term,
		array  $search_results  = [],
		array  $tagfilter_param = [],
		int    $limit           = 20
	) : array {
		$app     = Router::get_instance()->get_routed_app();
		$terms   = $this->get_image_terms( $search_results, $limit );
		$encoded = str_replace( ' ', '%20', $search_term );
		$buttons = [];

		if ( ! empty( $tagfilter_param ) ) {
			$clear = $this->set_parameter_value( 'nggsearch', $encoded, null, false, \get_page_link() );
			$clear = $app->remove_parameter( 'tagfilter', null, $clear );
			$buttons['ngg-clear-tag-filter'] = [
				'name'  => __( 'Clear filters', 'ngg-tagcloud-pro' ),
				'slug'  => 'ngg-clear-tag-filter',
				'type'  => 'clearsearchfilters',
				'url'   => $clear,
				'count' => 0,
			];
		}

		foreach ( $terms as $term ) {
			if ( strtoupper( $term['name'] ) === strtoupper( $search_term ) ) {
				continue;
			}
			$slug      = $term['slug'];
			$is_active = in_array( $slug, $tagfilter_param, true );

			if ( $is_active ) {
				$new = array_values( array_filter( $tagfilter_param, function( $s ) use ( $slug ) { return $s !== $slug; } ) );
				if ( ! empty( $new ) ) {
					$url = $this->set_parameter_value( 'nggsearch', $encoded, null, false, \get_page_link() );
					$url = $this->set_parameter_value( 'tagfilter', implode( ',', $new ), null, false, $url );
				} else {
					$url = $this->set_parameter_value( 'nggsearch', $encoded, null, false, \get_page_link() );
					$url = $app->remove_parameter( 'tagfilter', null, $url );
				}
				$buttons[ $slug ] = [ 'name' => $term['name'], 'slug' => $slug, 'type' => 'del', 'url' => $url, 'count' => $term['count'] ];
			} else {
				$new = array_merge( $tagfilter_param, [ $slug ] );
				$url = $this->set_parameter_value( 'nggsearch', $encoded, null, false, \get_page_link() );
				$url = $this->set_parameter_value( 'tagfilter', implode( ',', $new ), null, false, $url );
				$buttons[ $slug ] = [ 'name' => $term['name'], 'slug' => $slug, 'type' => 'add', 'url' => $url, 'count' => $term['count'] ];
			}
		}

		return $buttons;
	}

	// =========================================================================
	// URL helpers
	// =========================================================================

	public function set_search_page_parameter( $retval, $key, $value = null, $id = null, $use_prefix = null ) {
		$slug         = preg_quote( Settings::get_instance()->get( 'router_param_slug' ), '#' );
		$is_tagsearch = ( false !== strpos( \get_page_link(), 'tagsearch' ) );

		if ( preg_match( "#(/{$slug}/.*)nggsearch--(.*)#", $retval, $m ) ) {
			if ( $is_tagsearch ) {
				$retval = rtrim(
					str_replace( $m[0], rtrim( $m[1], '/' ) . '/search/' . ltrim( $m[2], '/' ) . '/#proTagSearch', $retval ),
					'/'
				);
			} else {
				$retval = rtrim( str_replace( $m[0], '', $retval ), '/' );
			}
		}

		if ( preg_match( "#(/{$slug}/.*)tagfilter--(.*)#", $retval, $m ) ) {
			$retval = rtrim(
				str_replace( $m[0], rtrim( $m[1], '/' ) . '/tagfilter/' . ltrim( $m[2], '/' ) . '/#proTagSearch', $retval ),
				'/'
			);
		}

		return $retval;
	}

	// =========================================================================
	// Private helpers
	// =========================================================================

	private function get_tagfilter_slugs( array $ds ) : array {
		if ( empty( $ds['enable_tag_filter'] ) ) {
			return [];
		}
		$raw = Router::get_instance()->get_parameter( 'tagfilter' );
		return $raw ? array_values( array_filter( explode( ',', (string) $raw ) ) ) : [];
	}

	private function resolve_child_display_type( array $ds ) : string {
		$mosaic = defined( 'NGG_PRO_MOSAIC' ) ? NGG_PRO_MOSAIC : 'photocrati-nextgen_pro_mosaic';
		$type   = $ds['gallery_display_type'] ?? $mosaic;
		if ( empty( $type ) || 'photocrati-nextgen_basic_thumbnails' === $type ) {
			$type = $mosaic;
		}
		return $type;
	}

	private function render_no_images_found() : string {
		if ( class_exists( '\\Imagely\\NGGPro\\Display\\View' ) ) {
			try {
				$view = new \Imagely\NGGPro\Display\View(
					'GalleryDisplay/NoImagesFound',
					[],
					'photocrati-nextgen_gallery_display#no_images_found'
				);
				return $view->render( true );
			} catch ( \Throwable $e ) {
				// Fall through.
			}
		}
		return '<p class="ngg-no-images-found">' . esc_html__( 'No images found.', 'ngg-tagcloud-pro' ) . '</p>';
	}

	private function render_template( string $template, array $params ) : string {
		$file = NGG_TAGCLOUD_PLUGIN_DIR . 'templates/' . $template . '.php';
		if ( ! file_exists( $file ) ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		extract( $params, EXTR_SKIP );
		ob_start();
		include $file;
		return (string) ob_get_clean();
	}

	// =========================================================================
	// Utility
	// =========================================================================

	public function _split_text_comma( string $str ) : array { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore
		return array_values( array_filter( array_map( 'trim', explode( ',', stripslashes( $str ) ) ) ) );
	}
}
