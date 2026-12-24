<?php
/**
 * Editorial workflow around PublishPress Revisions: emails to administrators, row actions of Agency
 * Officers, message after a restored revision.
 *
 * @package NSW_Theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* --------------------------------------------------------------------------
 * 1. Email to administrators when something waits for their approval
 *
 * An item that becomes pending, or a revision that is submitted, is noted when it
 * happens. The emails go out at the end of the same request: by then the title, the
 * language and the fields are saved, and an email that fails cannot stop the save.
 * Without a connection to the mail server only one email is tried per request.
 * -------------------------------------------------------------------------- */

/** Content types whose new items are approved by an administrator (TSD 2.2.2). */
const NSW_THEME_REVIEW_TYPES = array( 'post', 'page', 'nsw_document', 'nsw_event', 'nsw_service' );

/** Note an item or a revision for the emails sent at the end of the request, once each. */
function nsw_theme_review_note( int $post_id, bool $is_revision ): void {
	if ( wp_installing() || ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) ) {
		return;
	}
	$user = wp_get_current_user();
	$GLOBALS['nsw_theme_review_queue'][ $post_id ] = array(
		'is_revision'  => $is_revision,
		'submitted_by' => $user ? (string) $user->display_name : '',
	);
}

/**
 * A new item, an empty editor or a draft became pending.
 *
 * wp_after_insert_post is the last hook of a save. In the block editor (REST) it fires
 * after the terms, the language and the custom fields are stored, unlike save_post.
 */
function nsw_theme_review_item_saved( $post_id, $post, $update, $post_before ): void {
	if ( ! $post instanceof WP_Post || 'pending' !== $post->post_status || ! in_array( $post->post_type, NSW_THEME_REVIEW_TYPES, true ) ) {
		return;
	}
	if ( $post_before instanceof WP_Post && 'pending' === $post_before->post_status ) {
		return; // Already waiting for review.
	}
	// PublishPress Revisions stores its revisions as items of the same type.
	if ( str_ends_with( (string) $post->post_mime_type, '-revision' ) ) {
		return;
	}
	nsw_theme_review_note( (int) $post_id, false );
}
add_action( 'wp_after_insert_post', 'nsw_theme_review_item_saved', 10, 4 );

/** A revision was submitted in the editor, on its preview or in the revision list. */
function nsw_theme_review_revision_submitted( $published_id, $revision_id, $old_status ): void {
	if ( 'pending-revision' !== $old_status ) {
		nsw_theme_review_note( (int) $revision_id, true );
	}
}
add_action( 'revision_submitted', 'nsw_theme_review_revision_submitted', 10, 3 );

/** A revision was created. The content API creates it as pending, so it is never "submitted". */
function nsw_theme_review_revision_created( $revision_id, $status ): void {
	if ( 'pending-revision' === $status ) {
		nsw_theme_review_note( (int) $revision_id, true );
	}
}
add_action( 'revisionary_new_revision', 'nsw_theme_review_revision_created', 10, 2 );

/** True when PublishPress Revisions emails submitted revisions to the administrators itself. */
function nsw_theme_review_plugin_sends(): bool {
	return function_exists( 'rvy_get_option' )
		&& rvy_get_option( 'legacy_notifications' )       // "Enable legacy email notifications".
		&& rvy_get_option( 'pending_rev_notify_admin' );
}

/** One line of plain text: no tags, no entities, no line breaks (header injection). */
function nsw_theme_review_line( string $text ): string {
	$text = wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	return trim( (string) preg_replace( '/[\x00-\x20\x7F]+/', ' ', $text ) );
}

/** Log a failed approval email, without the email addresses a mail error can contain. */
function nsw_theme_review_log( int $post_id, string $error ): void {
	$error = (string) preg_replace( '/[^\s<>"\'(),:;]+@[^\s<>"\'(),:;]+/', '[address]', nsw_theme_review_line( $error ) );
	error_log( '[nsw-theme] approval email for item ' . $post_id . ' failed: ' . $error );
}

/**
 * True when an email failed because there is no working connection to the mail server, so
 * the next one would fail too. PHPMailer gives code 0 when it cannot connect, encrypt or
 * sign in, 1 for a refused recipient and 2 for a refused message. A server that stops
 * answering later can give any code, but only after the waiting time.
 */
function nsw_theme_review_no_connection( $error, float $seconds ): bool {
	$data = $error instanceof WP_Error ? $error->get_error_data() : null;
	return $seconds >= NSW_THEME_MAIL_TIMEOUT
		|| ( is_array( $data ) && 0 === ( $data['phpmailer_exception_code'] ?? null ) );
}

/**
 * Send the emails for one item or revision, one message per administrator. False when
 * there is no connection to the mail server.
 */
function nsw_theme_review_send( int $post_id, bool $is_revision, string $submitted_by ): bool {
	$post = get_post( $post_id );
	if ( ! $post ) {
		return true;
	}
	if ( $is_revision ) {
		if ( nsw_theme_review_plugin_sends() ) {
			return true;
		}
		// The compare screen, where an administrator can also approve the revision.
		$link  = function_exists( 'rvy_compare_url' ) ? rvy_compare_url( $post_id ) : admin_url( 'revision.php?revision=' . $post_id );
		/* translators: %s: site name. */
		$intro = __( 'A change to a published item on %s is waiting for your approval.', 'nsw-theme' );
	} else {
		if ( 'pending' !== $post->post_status ) {
			return true; // Published or taken back in the same request.
		}
		// Not get_edit_post_link(): it depends on the rights of the user who submits.
		$link  = admin_url( 'post.php?post=' . $post_id . '&action=edit' );
		/* translators: %s: site name. */
		$intro = __( 'A new item on %s is waiting for your approval.', 'nsw-theme' );
	}

	if ( '' === $submitted_by ) {
		$author       = get_userdata( (int) $post->post_author );
		$submitted_by = $author ? (string) $author->display_name : '';
	}
	$site    = nsw_theme_review_line( (string) get_option( 'blogname' ) );
	$title   = nsw_theme_review_line( (string) $post->post_title );
	$type    = get_post_type_object( $post->post_type );
	/* translators: 1: site name, 2: title of the item. */
	$subject = sprintf( __( '[%1$s] Waiting for review: %2$s', 'nsw-theme' ), $site, $title );
	$body    = sprintf( $intro, $site ) . "\n\n"
		. __( 'Title:', 'nsw-theme' ) . ' ' . $title . "\n"
		. __( 'Type:', 'nsw-theme' ) . ' ' . nsw_theme_review_line( $type ? (string) $type->labels->singular_name : $post->post_type ) . "\n"
		. __( 'Submitted by:', 'nsw-theme' ) . ' ' . nsw_theme_review_line( $submitted_by ) . "\n\n"
		. __( 'Open it in wp-admin:', 'nsw-theme' ) . "\n" . $link . "\n";

	$emails = array();
	foreach ( get_users( array( 'role' => 'administrator' ) ) as $admin ) {
		if ( '' !== (string) $admin->user_email ) {
			$emails[] = (string) $admin->user_email;
		}
	}

	$connected = true;
	$failure   = null;
	$listen    = static function ( $wp_error ) use ( &$failure ) {
		$failure = $wp_error;
	};
	add_action( 'wp_mail_failed', $listen );
	foreach ( array_unique( $emails ) as $email ) {
		$failure = null;
		$start   = microtime( true );
		$error   = '';
		try {
			$sent = wp_mail( $email, $subject, $body );
		} catch ( \Throwable $e ) {
			$sent  = false;
			$error = $e->getMessage();
		}
		if ( $sent ) {
			continue;
		}
		if ( '' === $error && $failure instanceof WP_Error ) {
			$error = $failure->get_error_message();
		}
		nsw_theme_review_log( $post_id, '' !== $error ? $error : 'wp_mail() returned false' );
		if ( nsw_theme_review_no_connection( $failure, microtime( true ) - $start ) ) {
			$connected = false;
			break;
		}
	}
	remove_action( 'wp_mail_failed', $listen );
	return $connected;
}

/** Send what was noted during the request. Nothing that goes wrong here may reach the user. */
function nsw_theme_review_send_all(): void {
	$queue = $GLOBALS['nsw_theme_review_queue'] ?? array();
	$GLOBALS['nsw_theme_review_queue'] = array();
	if ( ! $queue ) {
		return;
	}
	// PHP-FPM: give the browser its answer now, so nobody waits for the mail server.
	if ( function_exists( 'fastcgi_finish_request' ) ) {
		ignore_user_abort( true ); // Any output from here on would end the script.
		fastcgi_finish_request();
		if ( '' === (string) ini_get( 'error_log' ) ) {
			// Without a log file PHP logs through the connection just closed, and a failure would leave no trace.
			ini_set( 'error_log', 'syslog' );
		}
	}
	$connected = true;
	foreach ( $queue as $post_id => $note ) {
		if ( ! $connected ) {
			nsw_theme_review_log( (int) $post_id, 'not tried, no connection to the mail server' );
			continue;
		}
		try {
			$connected = nsw_theme_review_send( (int) $post_id, $note['is_revision'], $note['submitted_by'] );
		} catch ( \Throwable $e ) {
			nsw_theme_review_log( (int) $post_id, $e->getMessage() );
		}
	}
}
// Last: WordPress has sent its output buffers (priority 1) and the plugins have saved their data.
add_action( 'shutdown', 'nsw_theme_review_send_all', PHP_INT_MAX );

/* --------------------------------------------------------------------------
 * 2. Lists of items: links only for what the user may really do
 *
 * On edit.php PublishPress Revisions pretends that the user may edit every listed
 * item, and then hides "Edit", "Quick Edit" and the title link again with a script
 * that looks for td.column-title. WordPress 7.1 prints that cell as <th>, so the
 * links stayed visible to Agency Officers on published items. With the plugin's own
 * switch below, WordPress checks the real rights and leaves out the links, the
 * checkbox for bulk actions and the Quick Edit data. "New Revision" is not affected.
 * -------------------------------------------------------------------------- */

if ( ! defined( 'REVISIONARY_NO_REVISOR_POSTS_CAPS_WORKAROUND' ) ) {
	define( 'REVISIONARY_NO_REVISOR_POSTS_CAPS_WORKAROUND', true );
}

/* --------------------------------------------------------------------------
 * 3. "Restore This Revision": back to the editor, with a message
 *
 * WordPress sends the administrator back to post.php?message=5&revision=<ID>. In 7.1 the
 * block editor reads "revision" as "show this revision", and with custom field boxes on
 * the page it opens the revisions screen again. Only the classic editor knows message 5.
 * So nobody saw that the text was restored. For the block editor the argument gets
 * another name here, and the editor shows the message.
 * -------------------------------------------------------------------------- */

/** Rename the "revision" argument of the address after a restore, for the block editor. */
function nsw_theme_restored_redirect( $location ) {
	global $pagenow;
	if ( 'revision.php' !== $pagenow || ! is_string( $location ) ) {
		return $location;
	}
	parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $args );
	$post = get_post( (int) ( $args['post'] ?? 0 ) );
	if ( '5' !== ( $args['message'] ?? '' ) || empty( $args['revision'] ) || ! $post || ! use_block_editor_for_post( $post ) ) {
		return $location;
	}
	return add_query_arg( 'nsw_restored', (int) $args['revision'], remove_query_arg( array( 'message', 'revision' ), $location ) );
}
add_filter( 'wp_redirect', 'nsw_theme_restored_redirect' );

/** Show "Restored to revision from ..." in the block editor after a restore. */
function nsw_theme_restored_notice(): void {
	$id       = (int) ( $_GET['nsw_restored'] ?? 0 );
	$revision = $id ? wp_get_post_revision( $id ) : null; // Takes its argument by reference.
	$post     = get_post();
	if ( ! $revision || ! $post || (int) $revision->post_parent !== (int) $post->ID || ! current_user_can( 'edit_post', $post->ID ) ) {
		return;
	}
	/* translators: %s: date and time of the revision. */
	$text = sprintf( __( 'Restored to revision from %s.', 'nsw-theme' ), wp_strip_all_tags( (string) wp_post_revision_title( $revision, false ) ) );
	wp_add_inline_script(
		'wp-edit-post',
		'wp.domReady( function () { wp.data.dispatch( "core/notices" ).createSuccessNotice( ' . wp_json_encode( $text, JSON_HEX_TAG | JSON_HEX_AMP ) . ', { id: "nsw-restored" } ); } );'
	);
}
add_action( 'enqueue_block_editor_assets', 'nsw_theme_restored_notice' );
