<?php
/**
 * Plugin Name:       NGG TagCloud Pro
 * Plugin URI:        https://github.com/your-repo/ngg-tagcloud-pro
 * Description:       Adds a "NextGEN Pro TagCloud" display type to NextGEN Gallery Pro (NGG 4.2+). Standalone – no core file edits required.
 * Version:           1.0.2
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            Your Name
 * License:           GPL-2.0-or-later
 * Text Domain:       ngg-tagcloud-pro
 *
 * Requires Plugins:  nextgen-gallery, nextgen-gallery-pro
 */

defined( 'ABSPATH' ) || exit;

// ── Plugin constants ──────────────────────────────────────────────────────────

define( 'NGG_TAGCLOUD_VERSION',    '1.0.2' );
define( 'NGG_TAGCLOUD_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'NGG_TAGCLOUD_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// The display-type identifier string (must match what NGG Pro uses if ever
// the constant is declared there first – we guard with defined()).
if ( ! defined( 'NGG_PRO_TAGCLOUD' ) ) {
	define( 'NGG_PRO_TAGCLOUD', 'nextgen-pro-tagcloud' );
}

// ── Dependency check ──────────────────────────────────────────────────────────

add_action( 'admin_notices', 'ngg_tagcloud_dependency_notice' );
function ngg_tagcloud_dependency_notice() {
	$missing = [];

	if ( ! defined( 'NGG_PLUGIN_VERSION' ) && ! class_exists( 'C_NextGEN_Bootstrap' ) ) {
		$missing[] = 'NextGEN Gallery (nextgen-gallery)';
	}
	if ( ! defined( 'NGG_PRO_PLUGIN_VERSION' ) && ! class_exists( '\\Imagely\\NGGPro\\Bootloader' ) ) {
		$missing[] = 'NextGEN Gallery Pro (nextgen-gallery-pro)';
	}

	if ( ! empty( $missing ) ) {
		$list = implode( ', ', $missing );
		echo '<div class="notice notice-error"><p>';
		/* translators: %s: comma-separated plugin names */
		printf( esc_html__( 'NGG TagCloud Pro requires the following active plugins: %s', 'ngg-tagcloud-pro' ), esc_html( $list ) );
		echo '</p></div>';
	}
}

// ── Bootstrap ─────────────────────────────────────────────────────────────────

add_action( 'plugins_loaded', 'ngg_tagcloud_bootstrap', 20 );

function ngg_tagcloud_bootstrap() {
	// Bail if NGG Pro's core classes aren't available yet.
	if ( ! class_exists( '\\Imagely\\NGGPro\\DisplayTypes\\Search' ) ) {
		// NGG Pro may load via its own init hooks – try again on init.
		add_action( 'init', 'ngg_tagcloud_register', 5 );
		return;
	}
	ngg_tagcloud_register();
}

function ngg_tagcloud_register() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;

	// Safety: parent class must exist.
	if ( ! class_exists( '\\Imagely\\NGGPro\\DisplayTypes\\Search' ) ) {
		return;
	}

	require_once NGG_TAGCLOUD_PLUGIN_DIR . 'includes/class-display-type.php';

	// ── Register the display-type controller ──────────────────────────────────
	// NGG's ControllerFactory automatically calls install() on the controller
	// the first time it is registered and the display-type row doesn't exist
	// in the database yet — no manual activation hook needed.
	if ( class_exists( '\\Imagely\\NGG\\DisplayType\\ControllerFactory' ) ) {
		\Imagely\NGG\DisplayType\ControllerFactory::register_controller(
			NGG_PRO_TAGCLOUD,
			'\\Imagely\\NGGTagCloud\\DisplayType',
			[ 'nextgen-pro-tagcloud', 'nextgen_pro_tagcloud', 'ngg_pro_tagcloud' ]
		);
	}

	// ── Admin form ────────────────────────────────────────────────────────────
	if ( is_admin() || ( class_exists( '\\Imagely\\NGG\\IGW\\ATPManager' ) && \Imagely\NGG\IGW\ATPManager::is_atp_url() ) ) {
		require_once NGG_TAGCLOUD_PLUGIN_DIR . 'includes/class-admin-form.php';
		ngg_tagcloud_register_admin_form();
	}

	// ── Frontend routes ───────────────────────────────────────────────────────
	add_action( 'ngg_routes', 'ngg_tagcloud_register_routes' );

	// ── Cache flush hooks ─────────────────────────────────────────────────────
	$flush = 'ngg_tagcloud_flush_cache';
	foreach ( [
		'ngg_added_new_image', 'ngg_album_updated', 'ngg_delete_album',
		'ngg_delete_gallery', 'ngg_delete_image', 'ngg_delete_picture',
		'ngg_image_updated', 'ngg_manage_tags', 'ngg_recovered_image',
		'ngg_updated_image_meta',
	] as $hook ) {
		add_action( $hook, $flush );
	}

	// ── Widget protection (same as NGG Pro does for Search) ───────────────────
	add_action( 'widget_text', 'ngg_tagcloud_strip_from_widget' );
}

// ── Route registration ────────────────────────────────────────────────────────

function ngg_tagcloud_register_routes( $router ) {
	if ( ! class_exists( '\\Imagely\\NGG\\Settings\\Settings' ) ) {
		return;
	}
	$slug = '/' . \Imagely\NGG\Settings\Settings::get_instance()->get( 'router_param_slug' );

	// tagfilter combined with nggsearch.
	$router->rewrite( "{*}{$slug}{*}/search/{*}/tagfilter/{*}", "{1}{$slug}{2}/nggsearch--{3}/tagfilter--{4}" );
	$router->rewrite( "{*}{$slug}{*}/search/{*}", "{1}{$slug}{2}/nggsearch--{3}" );
	// tagfilter without search term.
	$router->rewrite( "{*}{$slug}{*}/tagfilter/{*}", "{1}{$slug}{2}/tagfilter--{3}" );
}

// ── Cache flush ───────────────────────────────────────────────────────────────

function ngg_tagcloud_flush_cache() {
	if ( class_exists( '\\Imagely\\NGG\\Util\\Transient' ) ) {
		$tm = \Imagely\NGG\Util\Transient::get_instance();
		$tm->clear( 'frontend_image_search' );
		$tm->clear( NGG_PRO_TAGCLOUD );
	}
}

// ── Widget protection ─────────────────────────────────────────────────────────

function ngg_tagcloud_strip_from_widget( $text ) {
	preg_match_all( '/' . get_shortcode_regex() . '/', $text, $matches, PREG_SET_ORDER );
	foreach ( $matches as $shortcode ) {
		if ( 'ngg' !== $shortcode[2] ) {
			continue;
		}
		if ( preg_match( "/display=['\"]nextgen-pro-tagcloud[\"']/i", $shortcode[3] ) ) {
			$text = str_replace( $shortcode[0], '', $text );
		}
	}
	return $text;
}

// ── Admin form registration ───────────────────────────────────────────────────

function ngg_tagcloud_register_admin_form() {
	// FormManager approach (NGG 4.x).
	if ( class_exists( '\\Imagely\\NGG\\Admin\\FormManager' ) ) {
		$forms = \Imagely\NGG\Admin\FormManager::get_instance();
		if ( defined( 'NGG_DISPLAY_SETTINGS_SLUG' ) ) {
			$forms->add_form( NGG_DISPLAY_SETTINGS_SLUG, NGG_PRO_TAGCLOUD );
		}
	}

	// Pope component-registry approach (NGG 3.x / 4.x compat).
	if ( class_exists( 'C_Component_Registry' ) ) {
		$registry = C_Component_Registry::get_instance();
		$registry->add_adapter( 'I_Form', 'A_ProTagCloud_Form', NGG_PRO_TAGCLOUD );
	}
}

// ── No activation/deactivation hooks ─────────────────────────────────────────
//
// NGG's ControllerFactory::register_controller() automatically calls install()
// on first run when the display-type row is absent from the database.
// Running install() inside register_activation_hook() fires before NGG Pro is
// bootstrapped, causing NGG to emit its entire admin page as unexpected output
// and triggering WordPress's "headers already sent" / unexpected output error.
