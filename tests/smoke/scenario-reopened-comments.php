<?php
/**
 * Comments reopened by other code stay closed (issue #79).
 *
 * This plugin closes comments through the comments_open and pings_open
 * filters at priority 20. Any filter after that can return true again: a
 * forum or membership plugin on its own pages, or a two-line snippet. Core
 * then shows the form and saves whatever is submitted through it, and until
 * now Site Health and the theme scanner both kept saying comments were off.
 *
 * What is asserted here:
 *  - every entry point core gates with comments_open() / pings_open() refuses
 *    a submission to a post these settings close, reopened or not: the form,
 *    the REST API, XML-RPC wp.newComment, trackbacks and pingbacks;
 *  - each refusal is counted once;
 *  - what was never gated by comments_open() is untouched: an admin reply or
 *    a plugin adding a comment of its own, and block editor notes;
 *  - excluded roles, "enable" rules, allow-listed comment types and the
 *    disable_comments_allow_submission filter still let submissions through;
 *  - Site Health and the scanner name the code that reopened comments.
 *
 * The reopener is a real mu-plugin file, so the scanner's front-end request
 * loads it too. It is removed again when this scenario ends.
 *
 * Seeded with comments disabled everywhere, so the per-post filters are
 * registered when the plugin is constructed.
 *
 * @package Disable_Comments
 */

require_once __DIR__ . '/helpers.php';

$dc = Disable_Comments::get_instance();

// Let one process post many comments to one post in a row. Neither filter
// has anything to do with whether comments are open.
add_filter( 'comment_flood_filter', '__return_false', 99 );
add_filter( 'duplicate_comment_id', '__return_false', 99 );
add_filter( 'rest_allow_anonymous_comments', '__return_true' );

// ---------------------------------------------------------------------------
// The reopener: the same thing the external report used, as a class method
// so the source label can be checked.
$dc_reopener_file = trailingslashit( WPMU_PLUGIN_DIR ) . 'dc-smoke-reopener.php';
wp_mkdir_p( WPMU_PLUGIN_DIR );
file_put_contents(
	$dc_reopener_file,
	"<?php\n" .
	"// Written and removed by tests/smoke/scenario-reopened-comments.php.\n" .
	"if ( ! class_exists( 'DC_Smoke_Reopener' ) ) {\n" .
	"\tclass DC_Smoke_Reopener {\n" .
	"\t\tpublic static function open() { return true; }\n" .
	"\t}\n" .
	"}\n" .
	"add_filter( 'comments_open', array( 'DC_Smoke_Reopener', 'open' ), 99 );\n" .
	"add_filter( 'pings_open', array( 'DC_Smoke_Reopener', 'open' ), 99 );\n"
);
register_shutdown_function(
	function () use ( $dc_reopener_file ) {
		if ( file_exists( $dc_reopener_file ) ) {
			unlink( $dc_reopener_file );
		}
	}
);

function dc_reopener_on() {
	add_filter( 'comments_open', array( 'DC_Smoke_Reopener', 'open' ), 99 );
	add_filter( 'pings_open', array( 'DC_Smoke_Reopener', 'open' ), 99 );
}

function dc_reopener_off() {
	remove_filter( 'comments_open', array( 'DC_Smoke_Reopener', 'open' ), 99 );
	remove_filter( 'pings_open', array( 'DC_Smoke_Reopener', 'open' ), 99 );
}

require_once $dc_reopener_file;

function dc_reopen_count( $post_id ) {
	return (int) get_comments(
		array(
			'post_id' => $post_id,
			'count'   => true,
			'status'  => 'all',
			'type'    => 'all',
		)
	);
}

function dc_reopen_form_submit( $post_id ) {
	return wp_handle_comment_submission(
		array(
			'comment_post_ID' => $post_id,
			'author'          => 'Smoke Visitor',
			'email'           => 'visitor@example.com',
			'url'             => '',
			'comment'         => 'Form submission ' . uniqid(),
		)
	);
}

/**
 * Call a method this fix adds, or return $missing on a build without it, so
 * the scenario still runs end to end there and reports what fails.
 */
function dc_reopen_call( $dc, $method, $args, $missing ) {
	return method_exists( $dc, $method ) ? call_user_func_array( array( $dc, $method ), $args ) : $missing;
}

function dc_reopen_save( $dc, $args ) {
	$dc->disable_comments_settings(
		array_merge(
			array(
				'mode'                     => 'remove_everywhere',
				'disabled_types'           => array(),
				'enable_exclude_by_role'   => 0,
				'exclude_by_role'          => array(),
				'enable_conditional_rules' => 0,
				'conditional_rules'        => array(),
				'auto_close_days'          => 0,
				'allowed_comment_types'    => array(),
			),
			$args
		)
	);
}

$dc_seed = get_option( 'disable_comments_options' );
dc_check( 'the runner disabled comments everywhere before construct', ! empty( $dc_seed['remove_everywhere'] ) );

$post_id = dc_make_test_post( 'post' );
$dc->reset_blocked_stats();

// ---------------------------------------------------------------------------
echo "\n-- the fixture really reopens comments --\n";

dc_reopener_off();
dc_check( 'without the reopener comments_open() is false', false === comments_open( $post_id ) );
dc_reopener_on();
dc_check( 'with it, comments_open() is true', true === comments_open( $post_id ) );
dc_check( 'and pings_open() is true', true === pings_open( $post_id ) );

// ---------------------------------------------------------------------------
// Runs before any entry point is simulated: the guard tells entry points
// apart by actions core fires on the way in, and those stay fired for the
// rest of the process.
echo "\n-- what core never gated with comments_open() is untouched --\n";

wp_set_current_user( 1 );
$own = wp_new_comment(
	array(
		'comment_post_ID'      => $post_id,
		'comment_author'       => 'admin',
		'comment_author_email' => 'admin@example.com',
		'comment_author_url'   => '',
		'comment_content'      => 'Reply from the Comments screen ' . uniqid(),
		'comment_type'         => 'comment',
		'user_id'              => 1,
	),
	true
);
dc_check( 'an admin reply or a plugin adding its own comment is saved', is_int( $own ) && $own > 0 );

$note = dc_reopen_call(
	$dc,
	'refuse_reopened_rest_submission',
	array(
		array(
			'comment_post_ID' => $post_id,
			'comment_type'    => 'note',
		),
		null,
	),
	null
);
dc_check( 'a block editor note over REST is not refused', is_array( $note ) );

// ---------------------------------------------------------------------------
echo "\n-- the REST API --\n";

// With "everywhere" on, the comments route is removed and rest_pre_dispatch
// refuses every comment request before core asks comments_open(). Take both
// out so this exercises the case they do not cover: comments closed by post
// type or by a rule, with the REST toggle off. Runs before the form section:
// the guard tells entry points apart by actions that stay fired.
remove_filter( 'rest_endpoints', array( $dc, 'filter_rest_endpoints' ) );
remove_filter( 'rest_pre_dispatch', array( $dc, 'filter_rest_comment_dispatch' ), 10 );
wp_set_current_user( 0 );

$rows    = dc_reopen_count( $post_id );
$request = new WP_REST_Request( 'POST', '/wp/v2/comments' );
$request->set_param( 'post', $post_id );
$request->set_param( 'author_name', 'Smoke Visitor' );
$request->set_param( 'author_email', 'visitor@example.com' );
$request->set_param( 'content', 'REST submission ' . uniqid() );
$response = rest_do_request( $request );
$data     = $response->get_data();

dc_check( 'the request gets a 403 (got ' . $response->get_status() . ( isset( $data['code'] ) ? ' ' . $data['code'] : '' ) . ')', 403 === $response->get_status() );
dc_check( 'as rest_comment_closed, like core', isset( $data['code'] ) && 'rest_comment_closed' === $data['code'] );
dc_check( 'and nothing is saved', $rows === dc_reopen_count( $post_id ) );

add_filter( 'rest_endpoints', array( $dc, 'filter_rest_endpoints' ) );
add_filter( 'rest_pre_dispatch', array( $dc, 'filter_rest_comment_dispatch' ), 10, 3 );

// ---------------------------------------------------------------------------
echo "\n-- the comment form --\n";

wp_set_current_user( 0 );
$rows   = dc_reopen_count( $post_id );
$result = dc_reopen_form_submit( $post_id );

dc_check( 'the submission is refused', is_wp_error( $result ) );
dc_check( 'as comment_closed, like core', is_wp_error( $result ) && 'comment_closed' === $result->get_error_code() );
dc_check( 'with a 403 for wp-comments-post.php', is_wp_error( $result ) && 403 === $result->get_error_data() );
dc_check( 'and nothing is saved', $rows === dc_reopen_count( $post_id ) );

// ---------------------------------------------------------------------------
echo "\n-- trackbacks --\n";

// wp-trackback.php fires pre_trackback_post just before it saves. Core's own
// listener on it calls trackback_response(), which only exists inside that
// file, so it is set aside while the action is fired here.
$trackback_listeners = isset( $GLOBALS['wp_filter']['pre_trackback_post'] ) ? $GLOBALS['wp_filter']['pre_trackback_post'] : null;
remove_all_actions( 'pre_trackback_post' );
do_action( 'pre_trackback_post', $post_id, 'http://example.org/tb', '', 'Title', 'Excerpt', 'Blog' );
if ( $trackback_listeners ) {
	$GLOBALS['wp_filter']['pre_trackback_post'] = $trackback_listeners;
}

$rows   = dc_reopen_count( $post_id );
$result = wp_new_comment(
	array(
		'comment_post_ID'      => $post_id,
		'comment_author'       => 'Blog',
		'comment_author_email' => '',
		'comment_author_url'   => 'http://example.org/tb',
		'comment_content'      => 'Trackback ' . uniqid(),
		'comment_type'         => 'trackback',
	),
	true
);
dc_check( 'the trackback is refused', is_wp_error( $result ) && 'comment_closed' === $result->get_error_code() );
dc_check( 'and nothing is saved', $rows === dc_reopen_count( $post_id ) );

// ---------------------------------------------------------------------------
echo "\n-- XML-RPC: wp.newComment and pingbacks --\n";

require_once ABSPATH . WPINC . '/class-IXR.php';
require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';

$rows   = dc_reopen_count( $post_id );
$server = new wp_xmlrpc_server();
$result = $server->wp_newComment( array( 1, 'admin', 'password', $post_id, array( 'content' => 'XML-RPC ' . uniqid() ) ) );

dc_check( 'wp.newComment returns an error', $result instanceof IXR_Error );
dc_check( 'a 403 fault', $result instanceof IXR_Error && 403 === $result->code );
dc_check( 'and nothing is saved', $rows === dc_reopen_count( $post_id ) );

// pingback.ping fetches the source page over HTTP before it saves anything,
// which a smoke run cannot rely on. Its own xmlrpc_call has fired by the time
// it calls wp_new_comment(), and that is the state reproduced here.
do_action( 'xmlrpc_call', 'pingback.ping', array(), $server );
$rows   = dc_reopen_count( $post_id );
$result = wp_new_comment(
	array(
		'comment_post_ID'      => $post_id,
		'comment_author'       => 'Source',
		'comment_author_email' => '',
		'comment_author_url'   => 'http://example.org/source',
		'comment_content'      => '[...] pingback [...]',
		'comment_type'         => 'pingback',
	)
);
dc_check( 'the pingback is refused', is_wp_error( $result ) );
dc_check( 'and nothing is saved', $rows === dc_reopen_count( $post_id ) );

// ---------------------------------------------------------------------------
echo "\n-- each refusal is counted once --\n";

$dc->flush_blocked_stats();
$stats = $dc->get_blocked_stats();

dc_check( 'form + wp.newComment = 2 comment attempts (got ' . $stats['counts']['comment'] . ')', 2 === $stats['counts']['comment'] );
dc_check( 'trackback + pingback = 2 trackback attempts (got ' . $stats['counts']['trackback'] . ')', 2 === $stats['counts']['trackback'] );
dc_check( 'one REST attempt (got ' . $stats['counts']['rest'] . ')', 1 === $stats['counts']['rest'] );

// Without the reopener core refuses first and fires comment_closed. The
// guard must not add a second count on top of the existing one.
dc_reopener_off();
$dc->reset_blocked_stats();
$result = dc_reopen_form_submit( $post_id );
$dc->flush_blocked_stats();
$stats = $dc->get_blocked_stats();

dc_check( 'without the reopener core still refuses', is_wp_error( $result ) && 'comment_closed' === $result->get_error_code() );
dc_check( 'and the attempt is counted exactly once', 1 === $stats['total'] );
dc_reopener_on();

// ---------------------------------------------------------------------------
echo "\n-- what is allowed to reopen comments still can --\n";

add_filter(
	'disable_comments_allow_submission',
	$dc_allow = function ( $allow, $id ) use ( $post_id ) {
		return $id === $post_id ? true : $allow;
	},
	10,
	2
);
$rows   = dc_reopen_count( $post_id );
$result = dc_reopen_form_submit( $post_id );
dc_check( 'disable_comments_allow_submission lets a submission through', is_int( $result ) || $result instanceof WP_Comment );
dc_check( 'and it is saved', $rows + 1 === dc_reopen_count( $post_id ) );
remove_filter( 'disable_comments_allow_submission', $dc_allow, 10 );

dc_reopen_save(
	$dc,
	array(
		'enable_exclude_by_role' => 1,
		'exclude_by_role'        => array( 'editor' ),
	)
);
$editor = wp_insert_user(
	array(
		'user_login' => 'dc_reopen_editor_' . uniqid(),
		'user_pass'  => wp_generate_password(),
		'user_email' => 'editor-' . uniqid() . '@example.com',
		'role'       => 'editor',
	)
);
wp_set_current_user( $editor );
$rows   = dc_reopen_count( $post_id );
$result = dc_reopen_form_submit( $post_id );
dc_check( 'an excluded role can still comment', ! is_wp_error( $result ) && $rows + 1 === dc_reopen_count( $post_id ) );
wp_set_current_user( 0 );
$result = dc_reopen_form_submit( $post_id );
dc_check( 'while a visitor on the same post is still refused', is_wp_error( $result ) );

$open_cat = wp_create_category( 'dc-reopen-open-' . uniqid() );
$rule_post = dc_make_test_post( 'post' );
wp_set_post_categories( $rule_post, array( $open_cat ) );
dc_reopen_save(
	$dc,
	array(
		'enable_conditional_rules' => 1,
		'conditional_rules'        => array(
			array(
				'type'     => 'taxonomy',
				'action'   => 'enable',
				'taxonomy' => 'category',
				'terms'    => array( $open_cat ),
			),
		),
	)
);
$rows   = dc_reopen_count( $rule_post );
$result = dc_reopen_form_submit( $rule_post );
dc_check( 'a post an "enable" rule keeps open still takes comments', ! is_wp_error( $result ) && $rows + 1 === dc_reopen_count( $rule_post ) );

dc_reopen_save( $dc, array( 'allowed_comment_types' => array( 'dc_smoke_type' ) ) );
$kept = dc_reopen_call(
	$dc,
	'refuse_reopened_submission',
	array(
		1,
		array(
			'comment_post_ID' => $post_id,
			'comment_type'    => 'dc_smoke_type',
		),
	),
	null
);
dc_check( 'an allow-listed comment type is not refused', 1 === $kept );
$refused = dc_reopen_call(
	$dc,
	'refuse_reopened_submission',
	array(
		1,
		array(
			'comment_post_ID' => $post_id,
			'comment_type'    => 'comment',
		),
	),
	null
);
dc_check( 'while an ordinary comment on the same post is', is_wp_error( $refused ) );

dc_reopen_save( $dc, array() );

// ---------------------------------------------------------------------------
echo "\n-- Site Health names the code --\n";

$overrides = dc_reopen_call( $dc, 'get_comment_status_overrides', array(), array() );
dc_check( 'the reopener is listed', in_array( 'DC_Smoke_Reopener::open (mu-plugin: dc-smoke-reopener.php)', $overrides, true ) );
dc_check( 'and listed once, though it is on both hooks', 1 === count( array_keys( $overrides, 'DC_Smoke_Reopener::open (mu-plugin: dc-smoke-reopener.php)', true ) ) );

add_filter( 'comments_open', '__return_false', 5 );
dc_check( 'a callback that runs before this plugin is not listed', ! in_array( '__return_false', dc_reopen_call( $dc, 'get_comment_status_overrides', array(), array() ), true ) );
remove_filter( 'comments_open', '__return_false', 5 );

$info   = $dc->add_site_health_info( array() );
$fields = $info['disable-comments']['fields'];
dc_check( 'there is an Overridden By line', isset( $fields['overridden_by'] ) );
dc_check( 'it names the reopener', isset( $fields['overridden_by'] ) && false !== strpos( $fields['overridden_by']['value'], 'DC_Smoke_Reopener::open' ) );
dc_check( 'and the status no longer reads as unqualified', false !== strpos( $fields['status']['value'], 'other code can reopen them' ) );

dc_reopener_off();
$info   = $dc->add_site_health_info( array() );
$fields = $info['disable-comments']['fields'];
dc_check( 'without a reopener the line says None', isset( $fields['overridden_by'] ) && 'None' === $fields['overridden_by']['value'] );
dc_check( 'and the status is the plain sentence again', false === strpos( $fields['status']['value'], 'other code' ) );
dc_reopener_on();

// ---------------------------------------------------------------------------
echo "\n-- the scanner's verdict --\n";

$fixture = array(
	'url'                => 'http://example.test/hello-world/',
	'reached'            => true,
	'template_called'    => true,
	'comments_template'  => '/themes/x/comments.php',
	'dummy_used'         => false,
	'comments_open'      => true,
	'disabled_here'      => true,
	'overrides'          => array( 'My_Forum::open (plugin: my-forum)' ),
	'markup_found'       => array( 'comment_form' ),
	'preserved'          => false,
	'theme'              => 'Test Theme',
	'theme_comments_php' => '/themes/x/comments.php',
	'x_cache'            => '',
	'http_code'          => 200,
);

$scan = $dc->interpret_theme_scan( $fixture );
dc_check( 'a closed page that came back open is reopened_by_other_code', 'reopened_by_other_code' === $scan['verdict'] );
dc_check( 'the message names the code', false !== strpos( $scan['message'], 'My_Forum::open (plugin: my-forum)' ) );
dc_check( 'and does not send the admin to the settings', false === strpos( $scan['message'], 'Check the settings above' ) );

$scan = $dc->interpret_theme_scan( array_merge( $fixture, array( 'preserved' => true ) ) );
dc_check( '"Show Existing Comments" does not hide a reopened form', 'reopened_by_other_code' === $scan['verdict'] );

$scan = $dc->interpret_theme_scan( array_merge( $fixture, array( 'overrides' => array() ) ) );
dc_check( 'with nothing named, it still says where to look', 'reopened_by_other_code' === $scan['verdict'] && false !== strpos( $scan['message'], 'comments_open' ) );

$scan = $dc->interpret_theme_scan( array_merge( $fixture, array( 'disabled_here' => false ) ) );
dc_check( 'a page these settings leave open is still not_disabled', 'not_disabled' === $scan['verdict'] );

unset( $fixture['disabled_here'] );
$dc_notices = array();
set_error_handler(
	function ( $errno, $errstr ) use ( &$dc_notices ) {
		$dc_notices[] = $errstr;
		return true;
	}
);
$scan = $dc->interpret_theme_scan( $fixture );
restore_error_handler();
dc_check( 'a report from an older probe keeps its old verdict', 'not_disabled' === $scan['verdict'] );
dc_check( 'and reading it raises no notice (' . implode( '; ', $dc_notices ) . ')', empty( $dc_notices ) );

$rank = new ReflectionMethod( $dc, 'scan_verdict_rank' );
$rank->setAccessible( true );
dc_check(
	'reopened outranks every theme verdict',
	$rank->invoke( $dc, 'reopened_by_other_code' ) > $rank->invoke( $dc, 'theme_ignores_template' )
);

// ---------------------------------------------------------------------------
echo "\n-- the scanner end to end --\n";

$probe = wp_remote_get( home_url( '/' ), array( 'timeout' => 5 ) );

if ( is_wp_error( $probe ) || 200 !== (int) wp_remote_retrieve_response_code( $probe ) ) {
	echo "  SKIP  the front end is not reachable from here\n";
} else {
	$result = $dc->run_theme_scan( get_permalink( $post_id ) );
	dc_check( 'the scan reached the front end', ! is_wp_error( $result ) );

	if ( ! is_wp_error( $result ) ) {
		$scan = $dc->interpret_theme_scan( $result );
		dc_check( 'the live scan reports reopened_by_other_code (got ' . $scan['verdict'] . ')', 'reopened_by_other_code' === $scan['verdict'] );
		dc_check( 'and names the mu-plugin that did it', false !== strpos( $scan['message'], 'DC_Smoke_Reopener::open (mu-plugin: dc-smoke-reopener.php)' ) );
	}
}

unlink( $dc_reopener_file );

dc_smoke_finish( 'reopened-comments' );
