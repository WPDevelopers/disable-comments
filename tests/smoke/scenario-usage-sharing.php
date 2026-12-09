<?php
/**
 * Usage data sharing: the stored choice is visible and can be changed (#88).
 *
 * "No Thanks" on the opt-in notice used to dismiss it in silence, and nothing
 * afterwards showed whether this site shares usage data or let an
 * administrator change their mind. The Settings tab now shows the stored
 * choice and switches it, and "No Thanks" says what it saved.
 *
 * Consent lives in wpins_allow_tracking, an array shared by every plugin
 * built on the same tracker, keyed by plugin slug. Only this plugin's key may
 * ever change. Every outbound request is intercepted, so nothing is sent.
 *
 * @package Disable_Comments
 */

require_once __DIR__ . '/helpers.php';

$dc      = Disable_Comments::get_instance();
$tracker = $dc->tracker;
$slug    = 'disable-comments';

dc_check( 'usage tracker is loaded', $tracker instanceof DisableComments_Plugin_Tracker );
dc_check( 'tracker can read and change the stored choice', $tracker instanceof DisableComments_Plugin_Tracker && method_exists( $tracker, 'set_sharing' ) && method_exists( $tracker, 'is_sharing_enabled' ) );
dc_check( 'plugin exposes the setting to its settings screen', method_exists( $dc, 'usage_sharing_available' ) && method_exists( $dc, 'is_usage_sharing_enabled' ) );
if ( ! $tracker instanceof DisableComments_Plugin_Tracker || ! method_exists( $tracker, 'set_sharing' ) || ! method_exists( $dc, 'usage_sharing_available' ) ) {
	dc_smoke_finish( 'Usage data sharing' );
	return;
}

$GLOBALS['dc_usage_sent'] = array();
add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( false !== strpos( $url, 'wpinsight.com' ) ) {
			$GLOBALS['dc_usage_sent'][] = $url;
		}
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'siteId' => 'dc-smoke-usage' ) ),
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	},
	10,
	3
);

$saved_allow  = get_option( 'wpins_allow_tracking' );
$saved_block  = get_option( 'wpins_block_notice' );
$saved_dc     = get_option( 'disable_comments_options' );
$admin_id     = (int) current( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) ) );
$other_plugin = array( 'other-plugin' => 'other-plugin' );

/**
 * Forget the tracker's send history, so "is it time to report?" is always yes
 * and a report that should not go out cannot hide behind the daily limit.
 */
function dc_usage_reset_send_state( $slug ) {
	delete_option( 'wpins_last_track_time' );
	delete_option( "wpins_{$slug}_site_id" );
	delete_option( "wpins_{$slug}_original_url" );
	delete_option( "wpins_{$slug}_dc-smoke-usage" );
	delete_option( "wpins_{$slug}_dc-smoke-usage_send_failed" );
	$GLOBALS['dc_usage_sent'] = array();
}

/**
 * Render the Settings tab the way the settings screen does.
 *
 * @return string
 */
function dc_usage_render_settings_tab() {
	$render = Closure::bind(
		function () {
			ob_start();
			include DC_PLUGIN_VIEWS_PATH . 'partials/_settings.php';
			return ob_get_clean();
		},
		Disable_Comments::get_instance(),
		'Disable_Comments'
	);
	return (string) $render();
}

/**
 * Post a settings save through the real AJAX handler, as the settings screen
 * does: nonce in $_POST['nonce'], form in $_POST['data'], not as WP-CLI.
 *
 * @param array       $form  Form fields.
 * @param string|null $nonce Nonce to send; null for a valid one.
 * @return array|null Decoded JSON response, or null if none was sent.
 */
function dc_usage_ajax_save( $form, $nonce = null ) {
	$dc = Disable_Comments::get_instance();

	$set_cli = Closure::bind(
		function ( $value ) {
			$was          = $this->is_CLI;
			$this->is_CLI = $value;
			return $was;
		},
		$dc,
		'Disable_Comments'
	);

	$_POST['nonce'] = null === $nonce ? wp_create_nonce( 'disable_comments_save_settings' ) : $nonce;
	$_POST['data']  = http_build_query( $form );

	$die = function () {
		return function () {
			throw new RuntimeException( 'dc-ajax-done' );
		};
	};
	add_filter( 'wp_die_ajax_handler', $die );
	add_filter( 'wp_doing_ajax', '__return_true' );

	$was_cli = $set_cli( false );
	ob_start();
	try {
		$dc->disable_comments_settings();
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	$out = ob_get_clean();
	$set_cli( $was_cli );

	remove_filter( 'wp_die_ajax_handler', $die );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	unset( $_POST['nonce'], $_POST['data'] );

	$json = json_decode( $out, true );
	return is_array( $json ) ? $json : null;
}

/**
 * The fields a settings-screen save posts, with the sharing switch set.
 *
 * @param string|null $sharing '1', '0', or null to leave the field out.
 * @return array
 */
function dc_usage_form( $sharing ) {
	$form = array(
		'mode'           => 'selected_types',
		'disabled_types' => array( 'post' ),
	);
	if ( null !== $sharing ) {
		$form['usage_data_sharing'] = $sharing;
	}
	return $form;
}

wp_set_current_user( $admin_id );

// ── Existing sites keep the choice they already made ────────────────────────
echo "\n-- existing consent maps onto the setting --\n";

delete_option( 'wpins_allow_tracking' );
dc_usage_reset_send_state( $slug );
dc_check( 'no consent saved: setting shows Off', false === $dc->is_usage_sharing_enabled() );
$html = dc_usage_render_settings_tab();
dc_check( 'Settings tab renders the Usage Data Sharing switch', false !== strpos( $html, 'id="usage_data_sharing"' ) );
dc_check( 'switch is unchecked with no consent', ! preg_match( '/id="usage_data_sharing"[^>]*checked/s', $html ) );
dc_check( 'opening Settings does not store a choice', false === get_option( 'wpins_allow_tracking' ) );

update_option( 'wpins_allow_tracking', $other_plugin );
dc_check( 'declined ("No Thanks", only other plugins listed): setting shows Off', false === $dc->is_usage_sharing_enabled() );

update_option( 'wpins_allow_tracking', $other_plugin + array( $slug => $slug ) );
dc_check( 'consent given earlier: setting shows On', true === $dc->is_usage_sharing_enabled() );
$html = dc_usage_render_settings_tab();
dc_check( 'switch is checked with consent', (bool) preg_match( '/id="usage_data_sharing"[^>]*checked/s', $html ) );
dc_check( 'opening Settings sends no report', array() === $GLOBALS['dc_usage_sent'] );
dc_check( 'opening Settings leaves consent as it was', $other_plugin + array( $slug => $slug ) === get_option( 'wpins_allow_tracking' ) );

// ── "No Thanks" says what it saved ──────────────────────────────────────────
echo "\n-- No Thanks --\n";

update_option( 'wpins_allow_tracking', $other_plugin );
update_option( 'wpins_block_notice', array( 'other-plugin' => 'other-plugin' ) );
$_REQUEST['_nonce'] = wp_create_nonce( 'wpins_notice' );
$_GET['plugin']        = $slug;
$_GET['plugin_action'] = 'no';
$tracker->clicked();
unset( $_REQUEST['_nonce'], $_GET['plugin'], $_GET['plugin_action'] );

dc_check( 'No Thanks keeps sharing off', false === $tracker->is_sharing_enabled() );
dc_check( 'No Thanks keeps the other plugin\'s consent', $other_plugin === get_option( 'wpins_allow_tracking' ) );
$blocked = get_option( 'wpins_block_notice' );
dc_check( 'No Thanks hides the opt-in notice for this plugin only', isset( $blocked[ $slug ], $blocked['other-plugin'] ) );

ob_start();
$tracker->notice();
$notice = ob_get_clean();
dc_check( 'the page after No Thanks confirms the saved choice', false !== strpos( $notice, 'Usage data sharing is off' ) );
dc_check( 'the confirmation links to where the choice can be changed', false !== strpos( $notice, '#advancedSettings' ) );
ob_start();
$tracker->notice();
dc_check( 'the confirmation is shown once, not on every page', '' === trim( ob_get_clean() ) );
dc_check( 'No Thanks sends no report', array() === $GLOBALS['dc_usage_sent'] );

// ── Switching it from the Settings tab ──────────────────────────────────────
echo "\n-- switching it on and off from Settings --\n";

dc_usage_reset_send_state( $slug );
$res = dc_usage_ajax_save( dc_usage_form( '1' ) );
dc_check( 'turning it on saves', is_array( $res ) && ! empty( $res['success'] ) );
dc_check( 'turning it on confirms the new state', is_array( $res ) && isset( $res['data']['message'] ) && false !== strpos( $res['data']['message'], 'sharing is on' ) );
dc_check( 'turning it on stores consent for this plugin', true === $tracker->is_sharing_enabled() );
dc_check( 'turning it on keeps the other plugin\'s consent', isset( get_option( 'wpins_allow_tracking' )['other-plugin'] ) );
dc_check( 'turning it on sends the first report, as "Sure, I\'d like to help" does', 1 === count( $GLOBALS['dc_usage_sent'] ) );

dc_usage_reset_send_state( $slug );
$res = dc_usage_ajax_save( dc_usage_form( '1' ) );
dc_check( 'saving again with it on changes nothing', true === $tracker->is_sharing_enabled() && array() === $GLOBALS['dc_usage_sent'] );
dc_check( 'a save that leaves it alone reports a plain save', is_array( $res ) && isset( $res['data']['message'] ) && 'Saved' === $res['data']['message'] );

$res = dc_usage_ajax_save( dc_usage_form( null ) );
dc_check( 'a save without the field (older screen) leaves consent alone', true === $tracker->is_sharing_enabled() );

dc_usage_reset_send_state( $slug );
$res = dc_usage_ajax_save( dc_usage_form( '0' ) );
dc_check( 'turning it off saves', is_array( $res ) && ! empty( $res['success'] ) );
dc_check( 'turning it off confirms the new state', is_array( $res ) && isset( $res['data']['message'] ) && false !== strpos( $res['data']['message'], 'sharing is off' ) );
dc_check( 'turning it off removes this plugin\'s consent', false === $tracker->is_sharing_enabled() );
dc_check( 'turning it off keeps the other plugin\'s consent', $other_plugin === get_option( 'wpins_allow_tracking' ) );
dc_check( 'turning it off sends nothing', array() === $GLOBALS['dc_usage_sent'] );

$blocked = get_option( 'wpins_block_notice' );
dc_check( 'the opt-in notice stays away after a choice in Settings', isset( $blocked[ $slug ] ) );

// ── Off means nothing is sent ───────────────────────────────────────────────
echo "\n-- nothing is sent while it is off --\n";

dc_usage_reset_send_state( $slug );
do_action( 'put_do_weekly_action' );
dc_check( 'the scheduled daily report sends nothing', array() === $GLOBALS['dc_usage_sent'] );
$tracker->deactivate_this_plugin();
dc_check( 'the deactivation report sends nothing', array() === $GLOBALS['dc_usage_sent'] );

// ── Only an administrator's explicit save changes it ────────────────────────
echo "\n-- who can change it --\n";

dc_usage_ajax_save( dc_usage_form( '1' ), 'not-a-nonce' );
dc_check( 'a save with a bad nonce cannot turn it on', false === $tracker->is_sharing_enabled() );

$sub_id = wp_insert_user(
	array(
		'user_login' => 'dc_usage_sub_' . wp_rand(),
		'user_pass'  => wp_generate_password(),
		'role'       => 'subscriber',
	)
);
wp_set_current_user( $sub_id );
$res = dc_usage_ajax_save( dc_usage_form( '1' ) );
dc_check( 'a subscriber is refused', is_array( $res ) && empty( $res['success'] ) );
dc_check( 'a subscriber cannot turn it on', false === $tracker->is_sharing_enabled() );
dc_check( 'a subscriber does not see the switch', false === $dc->usage_sharing_available() );
wp_set_current_user( $admin_id );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $sub_id );

$dc->apply_settings( dc_usage_form( '1' ), false, true );
dc_check( 'WP-CLI, import and Abilities saves (apply_settings) never change consent', false === $tracker->is_sharing_enabled() );
dc_check( 'the switch is not stored in the plugin\'s own settings', ! array_key_exists( 'usage_data_sharing', (array) get_option( 'disable_comments_options' ) ) );
dc_check( 'no report was sent by any refused change', array() === $GLOBALS['dc_usage_sent'] );

// ── Restore ─────────────────────────────────────────────────────────────────
false === $saved_allow ? delete_option( 'wpins_allow_tracking' ) : update_option( 'wpins_allow_tracking', $saved_allow );
false === $saved_block ? delete_option( 'wpins_block_notice' ) : update_option( 'wpins_block_notice', $saved_block );
update_option( 'disable_comments_options', $saved_dc );
dc_usage_reset_send_state( $slug );

dc_smoke_finish( 'Usage data sharing' );
