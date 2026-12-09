<?php
/**
 * The settings screen closes every element it opens.
 *
 * WordPress prints the closing tags for #wpbody-content, #wpbody and
 * #wpcontent after the page callback returns. A <div> left open in our
 * view swallows one of them, every later close lands one level off, and
 * #wpfooter ends up inside #wpbody next to the floated content. From
 * WordPress 7.2 the footer is shown at 782px and narrower with
 * position: relative, so it is painted over the whole screen and takes
 * every tap: no tab, option or Save button can be used on a phone.
 *
 * Run: bin/wp eval-file tests/smoke/scenario-admin-markup.php
 *
 * @package Disable_Comments
 */

require_once __DIR__ . '/helpers.php';

Disable_Comments::get_instance();

/**
 * Walk the <div> tags in $html in order.
 *
 * @param string $html Rendered markup.
 * @return array{depth:int, lowest:int} Final depth (0 = balanced) and the
 *                                      lowest depth reached (below 0 = a
 *                                      close with nothing open to close).
 */
function dc_markup_div_depth( $html ) {
	$depth  = 0;
	$lowest = 0;
	preg_match_all( '#<(/?)div\b#i', $html, $tags );
	foreach ( $tags[1] as $slash ) {
		$depth += '' === $slash ? 1 : -1;
		$lowest = min( $lowest, $depth );
	}
	return array(
		'depth'  => $depth,
		'lowest' => $lowest,
	);
}

/**
 * Render views/settings.php exactly as settings_page() does, as the plugin
 * object (the partials use $this), but with a plain include: settings_page()
 * uses include_once, which would print the screen only once per process.
 *
 * The plugin reads its options once, at construct time, so the stored
 * value is loaded into the instance before each render.
 *
 * @return string
 */
function dc_markup_render_settings_page() {
	$render = Closure::bind(
		function () {
			$this->options = get_option( 'disable_comments_options' );
			$avatar_status = '-1';
			include DC_PLUGIN_VIEWS_PATH . 'settings.php';
		},
		Disable_Comments::get_instance(),
		'Disable_Comments'
	);
	ob_start();
	$render();
	return (string) ob_get_clean();
}

wp_set_current_user( 1 );
if ( is_multisite() ) {
	grant_super_admin( 1 );
}

$configs = array(
	'nothing disabled' => array(
		'remove_everywhere'   => false,
		'disabled_post_types' => array(),
	),
	'disabled everywhere' => array(
		'remove_everywhere'   => true,
		'disabled_post_types' => array( 'post', 'page', 'attachment' ),
	),
	'every option on'  => array(
		'remove_everywhere'           => true,
		'disabled_post_types'         => array( 'post', 'page', 'attachment' ),
		'show_existing_comments'      => true,
		'enable_exclude_by_role'      => '1',
		'exclude_by_role'             => array( 'editor' ),
		'remove_xmlrpc_comments'      => 1,
		'remove_rest_API_comments'    => 1,
		'enable_allowed_comment_types' => '1',
		'allowed_comment_types'       => array( 'note' ),
	),
);

$saved = get_option( 'disable_comments_options' );

foreach ( $configs as $label => $config ) {
	// The shape a save through the screen stores.
	$config['sitewide_settings'] = false;
	$config['db_version']        = 8;
	update_option( 'disable_comments_options', $config );

	$html = dc_markup_render_settings_page();

	echo "\n-- settings screen, {$label} --\n";
	dc_check( 'the screen renders', false !== strpos( $html, 'id="disablecommentswrap"' ) );
	$walk = dc_markup_div_depth( $html );
	dc_check( "every <div> is closed (left open: {$walk['depth']})", 0 === $walk['depth'] );
	dc_check( 'no </div> closes an element WordPress opened', 0 <= $walk['lowest'] );
}

if ( is_multisite() ) {
	set_current_screen( 'settings_page_disable_comments_settings-network' );
	$html = dc_markup_render_settings_page();
	echo "\n-- network settings screen --\n";
	dc_check( 'the network screen renders', false !== strpos( $html, 'id="disablecommentswrap"' ) );
	$walk = dc_markup_div_depth( $html );
	dc_check( "every <div> is closed (left open: {$walk['depth']})", 0 === $walk['depth'] );
	dc_check( 'no </div> closes an element WordPress opened', 0 <= $walk['lowest'] );
}

update_option( 'disable_comments_options', $saved );

dc_smoke_finish( 'admin-markup' );
