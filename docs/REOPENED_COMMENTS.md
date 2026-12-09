# Comments Reopened by Other Code

Disable Comments closes comments through WordPress's `comments_open` and
`pings_open` filters, at priority 20. A filter that runs later can return `true`
again. Forum, membership and course plugins sometimes do this on their own
pages, and a two-line snippet can do it by accident.

Since 2.9.3, a later filter can still bring the comment form back, but it can no
longer get comments saved on posts these settings close.

## What is refused

Each entry point that WordPress gates with `comments_open()` or `pings_open()`
checks again just before saving. If these settings close the post, the
submission is refused, whatever the filters returned:

| Entry point | Refusal |
| ----------- | ------- |
| Comment form (`wp-comments-post.php`) | 403 page, "Sorry, comments are closed for this item." |
| REST API (`POST /wp/v2/comments`) | 403, `rest_comment_closed` |
| XML-RPC `wp.newComment` | 403 fault |
| Trackbacks (`wp-trackback.php`) | Trackback error response |
| Pingbacks (XML-RPC `pingback.ping`) | Pingback fault |

Each refusal is added to the blocked-attempt counter on the settings screen.

These still go through:

- users in an excluded role
- posts that a conditional "enable" rule keeps open
- comment types in the "Enable Certain Comment Types" allowlist
- block editor notes and reactions, which WordPress never gates with
  `comments_open()`
- replies an admin writes on the Comments screen, and comments a plugin adds
  with `wp_new_comment()` or `wp_insert_comment()` itself. Neither of these
  asks `comments_open()`, so this plugin has never closed them.

## Letting your code reopen comments on purpose

If your plugin reopens comments on its own pages and wants them accepted,
say so with the `disable_comments_allow_submission` filter:

```php
add_filter( 'disable_comments_allow_submission', function ( $allow, $post_id, $commentdata ) {
    if ( 'forum_topic' === get_post_type( $post_id ) ) {
        return true;
    }

    return $allow;
}, 10, 3 );
```

| Parameter | Type | Description |
| --------- | ---- | ----------- |
| `$allow` | `bool` | Whether to accept the submission. Default `false`. |
| `$post_id` | `int` | Post the submission is for. |
| `$commentdata` | `array` | Comment data on its way to the database, including `comment_type`. |

The filter runs only for posts these settings close, and only after
WordPress's own checks have passed.

## Finding the code that reopens comments

- **Site Health** (Tools › Site Health › Info › Disable Comments) has an
  **Overridden By** line. It lists every callback on `comments_open` or
  `pings_open` that runs after this plugin, with the plugin, mu-plugin or theme
  that defines it. When there are any, the Comment Status line says that other
  code can reopen comments. Site Health reads the callbacks registered on the
  admin screen, so code that only hooks in on the front end does not appear
  there.
- **The theme scanner** (Settings tab) loads a closed page on the front end.
  If comments come back open there, it reports that other code reopened them
  and names the callbacks registered on that page. It ranks this above every
  theme problem.
