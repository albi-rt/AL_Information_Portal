<?php
/**
 * "Visible until" date of service guides and documents: a WP-Cron task returns expired items to draft (TSD 2.2.2, 2.3.3).
 *
 * @package NSW_Theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The WP-Cron event. */
const NSW_THEME_UNPUBLISH_HOOK = 'nsw_theme_unpublish_expired';

/**
 * Schedule the event when it is missing. On init and not on theme activation,
 * because a deploy with git pull does not activate the theme. The start of the
 * current hour makes the first run due at once, and two requests at the same moment
 * write the same event instead of two.
 */
add_action(
	'init',
	function () {
		if ( ! wp_next_scheduled( NSW_THEME_UNPUBLISH_HOOK ) ) {
			$now = time();
			wp_schedule_event( $now - $now % 3600, 'hourly', NSW_THEME_UNPUBLISH_HOOK );
		}
	}
);

add_action(
	'switch_theme',
	function () {
		wp_clear_scheduled_hook( NSW_THEME_UNPUBLISH_HOOK );
	}
);

add_action( NSW_THEME_UNPUBLISH_HOOK, 'nsw_theme_unpublish_expired' );

/**
 * Return every published service guide and document to draft whose last visible day
 * is before today, in the time zone of the site.
 */
function nsw_theme_unpublish_expired(): void {
	$today = wp_date( 'Y-m-d' );
	$ids   = get_posts(
		array(
			'post_type'      => array( NSW_THEME_CPT_SERVICE, NSW_THEME_CPT_DOCUMENT ),
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'lang'           => '', // All languages: switches the Polylang filter off.
			'meta_query'     => array(
				array(
					'key'     => '_nsw_theme_visible_until',
					'value'   => $today,
					'compare' => '<',
					'type'    => 'DATE',
				),
			),
		)
	);

	foreach ( $ids as $id ) {
		try {
			nsw_theme_unpublish_if_expired( (int) $id, $today );
		} catch ( \Throwable $e ) {
			error_log( '[nsw-theme] "Visible until": item ' . $id . ' could not be unpublished: ' . $e->getMessage() );
		}
	}
}

/**
 * Set one item to draft if its date has passed. Changes the status the way
 * wp_publish_post() does in WordPress, not with wp_update_post(): a WP-Cron run has
 * no user, so wp_update_post() would filter the content (kses) and could remove
 * markup from it.
 *
 * @throws \RuntimeException When the database update fails.
 */
function nsw_theme_unpublish_if_expired( int $id, string $today ): void {
	global $wpdb;

	$until = nsw_theme_sanitize_visible_until( get_post_meta( $id, '_nsw_theme_visible_until', true ) );
	if ( '' === $until || $until >= $today ) {
		return;
	}
	// PublishPress Revisions keeps its copies in the same post type.
	if ( str_ends_with( (string) get_post_mime_type( $id ), '-revision' ) ) {
		return;
	}
	$post = get_post( $id );
	if ( ! $post ) {
		return;
	}

	$updated = $wpdb->update( $wpdb->posts, array( 'post_status' => 'draft' ), array( 'ID' => $id, 'post_status' => 'publish' ) );
	if ( false === $updated ) {
		throw new \RuntimeException( $wpdb->last_error );
	}
	if ( 0 === $updated ) {
		return; // Unpublished by somebody else since the query.
	}
	clean_post_cache( $id );
	$post->post_status = 'draft';
	wp_transition_post_status( 'draft', 'publish', $post );
}
