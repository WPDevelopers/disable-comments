<?php
/**
 * Note reactions follow notes (public issue #172).
 *
 * WordPress 7.2 stores emoji reactions on block editor notes as comments of
 * type "reaction", each a child of a "note". The settings only offer "note",
 * so with comments disabled and notes allowed every reaction was refused over
 * REST, an existing one could not be taken back, the delete tool listed
 * reactions as deletable, and "delete everywhere" removed them from the notes
 * it kept. A resolved note also showed visitors "1 Comment" on a post with no
 * public comments.
 *
 * Seeded with comments disabled everywhere and "note" allowed, so the REST
 * filters are registered when the plugin is constructed.
 *
 * @package Disable_Comments
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/delete-seed.php';

$dc = Disable_Comments::get_instance();

function dc_reactions_save( $dc, $args ) {
	$dc->disable_comments_settings(
		array_merge(
			array(
				'mode'                  => 'remove_everywhere',
				'disabled_types'        => array(),
				'allowed_comment_types' => array( 'note' ),
				'blocked_comment_types' => array(),
			),
			$args
		)
	);
}

function dc_reactions_rest( $method, $route, $params = array() ) {
	$request = new WP_REST_Request( $method, $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	$response = rest_do_request( $request );
	$data     = $response->get_data();

	return array(
		'status' => $response->get_status(),
		'code'   => is_array( $data ) && isset( $data['code'] ) ? $data['code'] : '',
		'data'   => $data,
	);
}

function dc_reactions_open_note( $post_id, $user_id ) {
	// An open note is held; an approved note is a resolved one, and core
	// refuses reactions to those.
	return wp_insert_comment(
		array(
			'comment_post_ID'  => $post_id,
			'comment_type'     => 'note',
			'comment_content'  => 'A note ' . uniqid(),
			'comment_approved' => 0,
			'user_id'          => $user_id,
		)
	);
}

$stored = get_option( 'disable_comments_options' );
dc_check( 'the runner disabled comments everywhere and allowed notes', ! empty( $stored['remove_everywhere'] ) && array( 'note' ) === array_values( (array) $stored['allowed_comment_types'] ) );

// ---------------------------------------------------------------------------
echo "\n-- reactions are allowed with notes --\n";

$allowed = (array) $dc->get_allowed_comment_types_list();
dc_check( 'note is allowed', in_array( 'note', $allowed, true ) );
dc_check( 'and so is reaction', in_array( 'reaction', $allowed, true ) );
$stored = get_option( 'disable_comments_options' );
dc_check( 'the stored setting is left as saved', ! in_array( 'reaction', (array) $stored['allowed_comment_types'], true ) );

$options = $dc->get_available_comment_type_options();
dc_check( 'the settings screen says reactions come with notes', isset( $options['note'] ) && false !== strpos( $options['note'], 'reaction' ) );

// ---------------------------------------------------------------------------
echo "\n-- over REST, as the editor does it --\n";

wp_set_current_user( 1 );
$post_id = dc_make_test_post( 'post' );

$note = dc_reactions_rest(
	'POST',
	'/wp/v2/comments',
	array(
		'post'    => $post_id,
		'type'    => 'note',
		'status'  => 'hold',
		'content' => 'Please check this paragraph',
	)
);
dc_check( 'a note is created (' . $note['status'] . ')', 201 === $note['status'] );
$note_id = isset( $note['data']['id'] ) ? (int) $note['data']['id'] : 0;

$reaction = dc_reactions_rest(
	'POST',
	'/wp/v2/comments',
	array(
		'post'    => $post_id,
		'type'    => 'reaction',
		'parent'  => $note_id,
		'content' => '1f44d',
	)
);
dc_check( 'a reaction to it is created (got ' . $reaction['status'] . ' ' . $reaction['code'] . ')', 201 === $reaction['status'] );
$reaction_id = isset( $reaction['data']['id'] ) ? (int) $reaction['data']['id'] : 0;

$list = dc_reactions_rest(
	'GET',
	'/wp/v2/comments',
	array(
		'post' => $post_id,
		'type' => 'reaction',
	)
);
dc_check( 'reactions can be read (got ' . $list['status'] . ')', 200 === $list['status'] && 1 === count( (array) $list['data'] ) );

$removed = dc_reactions_rest( 'DELETE', '/wp/v2/comments/' . $reaction_id, array( 'force' => true ) );
dc_check( 'and taken back (got ' . $removed['status'] . ' ' . $removed['code'] . ')', 200 === $removed['status'] );

$comment = dc_reactions_rest(
	'POST',
	'/wp/v2/comments',
	array(
		'post'    => $post_id,
		'content' => 'An ordinary comment',
	)
);
dc_check( 'an ordinary comment is still refused (got ' . $comment['status'] . ' ' . $comment['code'] . ')', 403 === $comment['status'] );

// ---------------------------------------------------------------------------
echo "\n-- the delete tool keeps reactions with the notes it keeps --\n";

dc_seed_comments();
$seed_post = dc_make_test_post( 'post' );
$kept_note = dc_reactions_open_note( $seed_post, 1 );
wp_insert_comment(
	array(
		'comment_post_ID'  => $seed_post,
		'comment_type'     => 'reaction',
		'comment_parent'   => $kept_note,
		'comment_content'  => '1f389',
		'comment_approved' => 1,
		'user_id'          => 1,
	)
);

dc_check( 'reaction is not offered as a deletable type', ! array_key_exists( 'reaction', (array) $dc->get_all_comment_types( true ) ) );

$reactions_before = dc_comment_count( "comments.comment_type = 'reaction'" );
dc_run_delete( $dc, array( 'delete_mode' => 'delete_everywhere' ) );
dc_check( 'delete everywhere leaves the reaction on the note it keeps', $reactions_before === dc_comment_count( "comments.comment_type = 'reaction'" ) );
dc_check( 'the note itself is kept, as before', dc_comment_count( "comments.comment_type = 'note'" ) > 0 );
dc_check( 'and ordinary comments are gone, as before', 0 === dc_comment_count( "comments.comment_type IN ('comment', '')" ) );

// ---------------------------------------------------------------------------
echo "\n-- editor notes never count as public comments --\n";

$count_post = dc_make_test_post( 'post' );
$resolved   = wp_insert_comment(
	array(
		'comment_post_ID'  => $count_post,
		'comment_type'     => 'note',
		'comment_content'  => 'Resolved',
		'comment_approved' => 1,
		'user_id'          => 1,
	)
);
wp_insert_comment(
	array(
		'comment_post_ID'  => $count_post,
		'comment_type'     => 'reaction',
		'comment_parent'   => $resolved,
		'comment_content'  => '1f44d',
		'comment_approved' => 1,
		'user_id'          => 1,
	)
);
clean_post_cache( $count_post );
dc_check( 'a resolved note and its reaction count as 0 comments (got ' . get_comments_number( $count_post ) . ')', 0 === (int) get_comments_number( $count_post ) );

dc_reactions_save( $dc, array( 'allowed_comment_types' => array( 'note', 'dc_smoke_type' ) ) );
wp_insert_comment(
	array(
		'comment_post_ID'  => $count_post,
		'comment_type'     => 'dc_smoke_type',
		'comment_content'  => 'Public, allow-listed',
		'comment_approved' => 1,
	)
);
clean_post_cache( $count_post );
dc_check( 'while another allow-listed type still counts (got ' . get_comments_number( $count_post ) . ')', 1 === (int) get_comments_number( $count_post ) );

// ---------------------------------------------------------------------------
echo "\n-- nothing allowed: notes and reactions stay closed --\n";

dc_reactions_save( $dc, array( 'allowed_comment_types' => array() ) );
dc_check( 'reaction is not allowed on its own', ! in_array( 'reaction', (array) $dc->get_allowed_comment_types_list(), true ) );

$orphan_note = dc_reactions_open_note( $post_id, 1 );
$reaction    = dc_reactions_rest(
	'POST',
	'/wp/v2/comments',
	array(
		'post'    => $post_id,
		'type'    => 'reaction',
		'parent'  => $orphan_note,
		'content' => '1f44d',
	)
);
dc_check( 'a reaction is refused (got ' . $reaction['status'] . ' ' . $reaction['code'] . ')', 403 === $reaction['status'] );

// ---------------------------------------------------------------------------
echo "\n-- closing notes closes their reactions --\n";

// The blocklist applies where comments are open, and moderators are exempt
// from it, so this runs as an author on their own post.
dc_reactions_save(
	$dc,
	array(
		'mode'                  => 'selected_types',
		'disabled_types'        => array(),
		'allowed_comment_types' => array(),
		'blocked_comment_types' => array( 'note' ),
	)
);
dc_check( 'blocking note blocks reaction too', in_array( 'reaction', (array) $dc->get_blocked_comment_types_list(), true ) );
dc_check( 'and reaction is not left in the allowlist', ! in_array( 'reaction', (array) $dc->get_allowed_comment_types_list(), true ) );

// "Everywhere" registered the REST lock at construct. This half is about the
// blocklist on a site where comments are open, so the lock is set aside.
remove_filter( 'rest_endpoints', array( $dc, 'filter_rest_endpoints' ) );
remove_filter( 'rest_pre_dispatch', array( $dc, 'filter_rest_comment_dispatch' ), 10 );
remove_filter( 'rest_comment_query', array( $dc, 'filter_rest_comment_query' ), 10 );

// The blocklist's REST guard is registered at construct, and this process
// started with nothing blocked. Register it as init_filters() would.
add_filter( 'rest_pre_insert_comment', array( $dc, 'reject_blocked_comment_type_rest' ), 20, 2 );

$author = wp_insert_user(
	array(
		'user_login' => 'dc_reactions_author_' . uniqid(),
		'user_pass'  => wp_generate_password(),
		'user_email' => 'author-' . uniqid() . '@example.com',
		'role'       => 'author',
	)
);
$own_post = wp_insert_post(
	array(
		'post_title'  => 'Author post ' . uniqid(),
		'post_status' => 'publish',
		'post_author' => $author,
	)
);
$author_note = dc_reactions_open_note( $own_post, $author );
wp_set_current_user( $author );

$reaction = dc_reactions_rest(
	'POST',
	'/wp/v2/comments',
	array(
		'post'    => $own_post,
		'type'    => 'reaction',
		'parent'  => $author_note,
		'content' => '1f44d',
	)
);
dc_check( 'a reaction to a note is refused (got ' . $reaction['status'] . ' ' . $reaction['code'] . ')', 403 === $reaction['status'] && 'disable_comments_type_closed' === $reaction['code'] );

wp_set_current_user( 1 );
dc_reactions_save( $dc, array() );

dc_smoke_finish( 'note-reactions' );
