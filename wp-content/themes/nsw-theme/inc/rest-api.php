<?php
/**
 * Headless content ingest: a single "upsert" REST endpoint that lets a trusted
 * integration push News / Pages / Documents / Events into the site by a stable
 * external id, without knowing WordPress post IDs.
 *
 * POST /wp-json/nsw-theme/v1/content
 *
 * The endpoint is identity-keyed on the `_nsw_api_external_id` post meta: the
 * caller owns an `external_id` string per (type, language) and the endpoint
 * decides create-vs-update from it. Everything else is a consequence of the
 * SAME capabilities the wp-admin UI enforces — this route grants no new powers:
 *
 *   - CREATE: publishes if the user may `publish_posts`, else saves `pending`
 *     for admin review. For News and Services this runs the theme's agency
 *     stamping (save_post in inc/agency-news.php): items from an Agency Officer
 *     account take the account's agency. The agency is never accepted as meta.
 *   - UPDATE of a draft/pending/future item: in place, if the user may edit it.
 *     A draft becomes `pending` again if the user may not publish. An item in the
 *     trash is not found, so the call creates a new one.
 *   - UPDATE of a PUBLISHED item: a full editor (`edit_post`) writes it live; a
 *     non-full editor who may `copy_post` (PublishPress Revisions' agency-scoped
 *     gate) submits a pending-revision into the approval queue instead. Repeat
 *     submissions by the same user fold into their existing pending revision.
 *
 * Translation grouping is handled with Polylang's proven programmatic path
 * (pll_set_post_language + pll_save_post_translations): pushing the same
 * external_id under a different language auto-links the sq/en pair.
 *
 * @package NSW_Theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** REST namespace/route and the identity meta key. */
const NSW_REST_NAMESPACE   = 'nsw-theme/v1';
const NSW_REST_ROUTE       = '/content';
const NSW_API_EXTERNAL_ID  = '_nsw_api_external_id';

/** Post types this endpoint accepts. */
function nsw_rest_supported_types(): array {
	return array( 'post', 'page', NSW_THEME_CPT_DOCUMENT, NSW_THEME_CPT_EVENT, NSW_THEME_CPT_SERVICE );
}

/* --------------------------------------------------------------------------
 * 1. Identity meta: `_nsw_api_external_id` on every supported type.
 *
 * Kept OUT of show_in_rest deliberately — it is the endpoint's private
 * matching key, not a field callers hand-edit through core wp/v2. auth is
 * gated at the same edit_posts level the theme uses elsewhere.
 * -------------------------------------------------------------------------- */

add_action(
	'init',
	function () {
		foreach ( nsw_rest_supported_types() as $type ) {
			register_post_meta(
				$type,
				NSW_API_EXTERNAL_ID,
				array(
					'show_in_rest'      => false,
					'single'            => true,
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
					'auth_callback'     => function () {
						return current_user_can( 'edit_posts' );
					},
				)
			);
		}
	}
);

/* --------------------------------------------------------------------------
 * 2. Exclude Revisionary revision rows from our lookup queries.
 *
 * A pending revision shares its parent's post_type and sits in post_status
 * 'pending', so a naive WP_Query for (type + external_id + pending) would match
 * it and corrupt the upsert. Revision rows carry a '*-revision' post_mime_type;
 * we filter them out for any query flagged with 'nsw_exclude_revisions'.
 * -------------------------------------------------------------------------- */

add_filter(
	'posts_where',
	function ( $where, $query ) {
		if ( $query->get( 'nsw_exclude_revisions' ) ) {
			global $wpdb;
			$where .= " AND {$wpdb->posts}.post_mime_type NOT LIKE '%-revision'";
		}
		return $where;
	},
	10,
	2
);

/* --------------------------------------------------------------------------
 * 3. Route registration.
 * -------------------------------------------------------------------------- */

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			NSW_REST_NAMESPACE,
			NSW_REST_ROUTE,
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => 'nsw_rest_content_upsert',
				'permission_callback' => 'nsw_rest_content_permission',
				'args'                => array(
					'type'        => array(
						'required'          => true,
						'type'              => 'string',
						'enum'              => nsw_rest_supported_types(),
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
					'external_id' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'lang'        => array(
						'type'              => 'string',
						'enum'              => array( 'sq', 'en' ),
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
					'title'       => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'content'     => array(
						'type'              => 'string',
						'sanitize_callback' => 'wp_kses_post',
					),
					'excerpt'     => array(
						'type'              => 'string',
						'sanitize_callback' => 'wp_kses_post',
					),
					'meta'        => array(
						'type' => 'object',
					),
				),
			)
		);
	}
);

/* --------------------------------------------------------------------------
 * 4. Permission: logged in AND able to edit posts of the requested type.
 *    Per-item authority (publish / edit_post / copy_post) is enforced later.
 * -------------------------------------------------------------------------- */

function nsw_rest_content_permission( WP_REST_Request $request ) {
	if ( ! is_user_logged_in() ) {
		return new WP_Error(
			'nsw_rest_not_logged_in',
			__( 'You must be authenticated to use this endpoint.', 'nsw-theme' ),
			array( 'status' => 401 )
		);
	}
	$type = (string) $request['type'];
	if ( ! in_array( $type, nsw_rest_supported_types(), true ) ) {
		// Let argument validation surface the 400 for a bad type.
		return true;
	}
	$pto = get_post_type_object( $type );
	if ( ! $pto || ! current_user_can( $pto->cap->edit_posts ) ) {
		return new WP_Error(
			'nsw_rest_forbidden',
			__( 'You are not allowed to create or edit this content type.', 'nsw-theme' ),
			array( 'status' => 403 )
		);
	}
	return true;
}

/* --------------------------------------------------------------------------
 * 5. Helpers.
 * -------------------------------------------------------------------------- */

/**
 * The effective language for a request: explicit `lang`, else Polylang default.
 */
function nsw_rest_resolve_lang( WP_REST_Request $request ): string {
	$lang = (string) ( $request['lang'] ?? '' );
	if ( '' !== $lang ) {
		return $lang;
	}
	if ( function_exists( 'pll_default_language' ) ) {
		$default = (string) pll_default_language( 'slug' );
		if ( '' !== $default ) {
			return $default;
		}
	}
	return 'sq';
}

/**
 * Find a non-revision post of $type in $lang whose external id matches.
 * Returns the post ID or 0.
 */
function nsw_rest_find_post( string $type, string $external_id, string $lang ): int {
	$args = array(
		'post_type'              => $type,
		'post_status'            => array( 'publish', 'future', 'draft', 'pending' ),
		'posts_per_page'         => 1,
		'fields'                 => 'ids',
		'no_found_rows'          => true,
		'ignore_sticky_posts'    => true,
		'suppress_filters'       => false,
		'nsw_exclude_revisions'  => true,
		'meta_query'             => array(
			array(
				'key'   => NSW_API_EXTERNAL_ID,
				'value' => $external_id,
			),
		),
	);
	// Constrain by Polylang language when available.
	if ( function_exists( 'pll_languages_list' ) ) {
		$args['lang'] = $lang;
	}
	$found = get_posts( $args );
	return $found ? (int) $found[0] : 0;
}

/**
 * Allowed passthrough meta keys for a type: registered for that subtype AND
 * exposed via show_in_rest, excluding our private identity key and the agency
 * keys. The agency is never set through this endpoint: items from Agency
 * Officer accounts take the account's agency on save (inc/agency-news.php).
 */
function nsw_rest_allowed_meta_keys( string $type ): array {
	$never = array( NSW_API_EXTERNAL_ID );
	if ( function_exists( 'nsw_agency_scoped_types' ) ) {
		$never = array_merge( $never, array_column( nsw_agency_scoped_types(), 'meta' ) );
	}
	$keys       = array();
	$registered = get_registered_meta_keys( 'post', $type );
	foreach ( $registered as $key => $meta_args ) {
		if ( ! empty( $meta_args['show_in_rest'] ) && ! in_array( $key, $never, true ) ) {
			$keys[] = $key;
		}
	}
	return $keys;
}

/**
 * Validate a caller-supplied meta object against the allowlist. Returns a clean
 * [ key => value ] map, or a WP_Error listing the allowed keys on any unknown key.
 */
function nsw_rest_validate_meta( $meta, string $type ) {
	if ( empty( $meta ) ) {
		return array();
	}
	if ( ! is_array( $meta ) ) {
		return new WP_Error(
			'nsw_rest_bad_meta',
			__( 'The `meta` field must be an object.', 'nsw-theme' ),
			array( 'status' => 400 )
		);
	}
	$allowed = nsw_rest_allowed_meta_keys( $type );
	$unknown = array_diff( array_keys( $meta ), $allowed );
	if ( $unknown ) {
		return new WP_Error(
			'nsw_rest_unknown_meta',
			sprintf(
				/* translators: 1: comma-separated unknown keys, 2: comma-separated allowed keys. */
				__( 'Unknown meta key(s): %1$s. Allowed for this type: %2$s.', 'nsw-theme' ),
				implode( ', ', $unknown ),
				$allowed ? implode( ', ', $allowed ) : __( '(none)', 'nsw-theme' )
			),
			array( 'status' => 400 )
		);
	}
	return nsw_rest_invalid_meta_error( $meta ) ?? nsw_rest_meta_type_error( $meta, $type ) ?? $meta;
}

/** The error for a meta value that is not valid. */
function nsw_rest_meta_value_error( string $key, string $format ): WP_Error {
	return new WP_Error(
		'nsw_rest_invalid_meta',
		sprintf(
			/* translators: 1: meta key, 2: expected format. */
			__( 'Invalid value for meta key %1$s. Expected: %2$s, or an empty string to remove the value.', 'nsw-theme' ),
			$key,
			$format
		),
		array( 'status' => 400 )
	);
}

/**
 * The error for a list, an object, true, false or null in a text field, or for something
 * else than a whole number in a number field, or null. The sanitize callbacks turn such a
 * value into '', which would remove the stored one.
 */
function nsw_rest_meta_type_error( array $meta, string $type ): ?WP_Error {
	$registered = get_registered_meta_keys( 'post', $type );
	foreach ( $meta as $key => $value ) {
		if ( 'integer' === ( $registered[ $key ]['type'] ?? 'string' ) ) {
			if ( '' !== $value && ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
				return nsw_rest_meta_value_error( $key, __( 'a whole number', 'nsw-theme' ) );
			}
		} elseif ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return nsw_rest_meta_value_error( $key, __( 'a text', 'nsw-theme' ) );
		}
	}
	return null;
}

/**
 * The error for a "Visible until" date, an event date or an external address that is not
 * valid, or null. The sanitize callbacks of these keys (inc/post-types.php) turn such a value
 * into '', which would remove the stored one while the caller is told it was saved.
 * '' itself is valid: it removes the value.
 */
function nsw_rest_invalid_meta_error( array $meta ): ?WP_Error {
	$checks = array(
		'_nsw_theme_visible_until'    => array( 'nsw_theme_sanitize_visible_until', __( 'a date written as YYYY-MM-DD', 'nsw-theme' ) ),
		'_nsw_theme_event_date'       => array( 'nsw_theme_sanitize_visible_until', __( 'a date written as YYYY-MM-DD', 'nsw-theme' ) ),
		'_nsw_theme_doc_external_url' => array( 'nsw_theme_sanitize_doc_external_url', __( 'a full address starting with http:// or https://', 'nsw-theme' ) ),
	);
	foreach ( array_intersect_key( $checks, $meta ) as $key => list( $sanitize, $format ) ) {
		$value = $meta[ $key ];
		if ( '' === $value || ( is_string( $value ) && '' !== $sanitize( $value ) ) ) {
			continue;
		}
		return nsw_rest_meta_value_error( $key, $format );
	}
	return null;
}

// The same check for core /wp/v2, after the permission check and before anything is
// written. A schema on the registered meta would not do: WordPress checks it only after
// it has saved the post. null is left out: core resets the field with it.
add_filter(
	'rest_dispatch_request',
	function ( $result, $request, $route ) {
		if ( null !== $result || ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) || ! str_starts_with( $route, '/wp/v2/' ) ) {
			return $result;
		}
		$meta = $request['meta'];
		return is_array( $meta ) ? nsw_rest_invalid_meta_error( array_filter( $meta, static fn( $value ) => null !== $value ) ) : $result;
	},
	10,
	3
);

/**
 * Persist validated passthrough meta. Values are sanitized by the registered
 * sanitize callbacks through update_post_meta -> sanitize_meta.
 */
function nsw_rest_apply_meta( int $post_id, array $meta ): void {
	foreach ( $meta as $key => $value ) {
		update_post_meta( $post_id, $key, $value );
	}
}

/**
 * Link translations for a freshly created post: pull in any counterpart posts
 * sharing this external id in other languages and save the merged group.
 */
function nsw_rest_link_translations( int $post_id, string $type, string $external_id, string $lang ): void {
	if ( ! function_exists( 'pll_save_post_translations' ) || ! function_exists( 'pll_languages_list' ) ) {
		return;
	}
	$translations = array( $lang => $post_id );
	foreach ( pll_languages_list() as $other ) {
		if ( $other === $lang ) {
			continue;
		}
		$counterpart = nsw_rest_find_post( $type, $external_id, $other );
		if ( $counterpart ) {
			$translations = array_merge( pll_get_post_translations( $counterpart ), $translations );
			$translations[ $other ] = $counterpart;
		}
	}
	$translations[ $lang ] = $post_id;
	if ( count( $translations ) > 1 ) {
		pll_save_post_translations( $translations );
	}
}

/** Uniform success payload. */
function nsw_rest_response( string $result, int $post_id, string $status, string $lang, string $external_id, $revision_id = null, ?int $http = null ): WP_REST_Response {
	$body = array(
		'result'      => $result,
		'post_id'     => $post_id,
		'status'      => $status,
		'lang'        => $lang,
		'external_id' => $external_id,
		'link'        => get_permalink( $post_id ) ?: '',
	);
	if ( null !== $revision_id ) {
		$body['revision_id'] = (int) $revision_id;
	}
	return new WP_REST_Response( $body, $http ?? ( 'created_published' === $result || 'created_pending' === $result ? 201 : 200 ) );
}

/* --------------------------------------------------------------------------
 * 6. The upsert handler.
 * -------------------------------------------------------------------------- */

function nsw_rest_content_upsert( WP_REST_Request $request ) {
	$type        = (string) $request['type'];
	$external_id = trim( (string) $request['external_id'] );
	$lang        = nsw_rest_resolve_lang( $request );
	$pto         = get_post_type_object( $type );

	if ( '' === $external_id ) {
		return new WP_Error(
			'nsw_rest_missing_external_id',
			__( 'A non-empty `external_id` is required.', 'nsw-theme' ),
			array( 'status' => 400 )
		);
	}

	// Validate passthrough meta up front so we never half-write a post.
	$meta = nsw_rest_validate_meta( $request['meta'], $type );
	if ( is_wp_error( $meta ) ) {
		return $meta;
	}

	$has_title   = null !== $request['title'];
	$has_content = null !== $request['content'];
	$has_excerpt = null !== $request['excerpt'];
	$title       = (string) $request['title'];
	$content     = (string) $request['content'];
	$excerpt     = (string) $request['excerpt'];

	$existing = nsw_rest_find_post( $type, $external_id, $lang );

	/* ---------- CREATE ---------- */
	if ( ! $existing ) {
		if ( ! $has_title || '' === trim( $title ) ) {
			return new WP_Error(
				'nsw_rest_missing_title',
				__( 'A `title` is required when creating new content.', 'nsw-theme' ),
				array( 'status' => 400 )
			);
		}
		$publish  = current_user_can( $pto->cap->publish_posts );
		$postarr  = array(
			'post_type'    => $type,
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => $excerpt,
			'post_status'  => $publish ? 'publish' : 'pending',
		);
		$new_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $new_id ) ) {
			$new_id->add_data( array( 'status' => 500 ) );
			return $new_id;
		}
		update_post_meta( $new_id, NSW_API_EXTERNAL_ID, $external_id );
		if ( function_exists( 'pll_set_post_language' ) ) {
			pll_set_post_language( $new_id, $lang );
		}
		nsw_rest_apply_meta( $new_id, $meta );
		nsw_rest_link_translations( $new_id, $type, $external_id, $lang );

		$status = get_post_status( $new_id );
		return nsw_rest_response(
			$publish ? 'created_published' : 'created_pending',
			$new_id,
			$status,
			$lang,
			$external_id
		);
	}

	/* ---------- UPDATE of an existing item ---------- */
	$post_status = get_post_status( $existing );

	// Draft / pending / future: update in place if the user may edit it.
	if ( in_array( $post_status, array( 'draft', 'pending', 'future' ), true ) ) {
		if ( ! current_user_can( 'edit_post', $existing ) ) {
			return new WP_Error(
				'nsw_rest_cannot_edit',
				__( 'You are not allowed to edit this content.', 'nsw-theme' ),
				array( 'status' => 403 )
			);
		}
		$update = array( 'ID' => $existing );
		if ( $has_title && '' !== trim( $title ) ) {
			$update['post_title'] = $title;
		}
		if ( $has_content ) {
			$update['post_content'] = $content;
		}
		if ( $has_excerpt ) {
			$update['post_excerpt'] = $excerpt;
		}
		// This endpoint never creates drafts: the "Visible until" task or an administrator
		// returned the item. Sent again, it needs approval again, and the change to pending
		// sends the administrators the email (inc/editorial.php).
		if ( 'draft' === $post_status && ! current_user_can( $pto->cap->publish_posts ) ) {
			$update['post_status'] = 'pending';
		}
		$res = wp_update_post( wp_slash( $update ), true );
		if ( is_wp_error( $res ) ) {
			$res->add_data( array( 'status' => 500 ) );
			return $res;
		}
		nsw_rest_apply_meta( $existing, $meta );
		return nsw_rest_response(
			'future' === $post_status ? 'updated' : 'updated_pending',
			$existing,
			get_post_status( $existing ),
			$lang,
			$external_id
		);
	}

	/* ---------- UPDATE of a PUBLISHED item ---------- */

	// (a) Full editor for this post: write it live.
	if ( current_user_can( 'edit_post', $existing ) ) {
		$update = array( 'ID' => $existing );
		if ( $has_title && '' !== trim( $title ) ) {
			$update['post_title'] = $title;
		}
		if ( $has_content ) {
			$update['post_content'] = $content;
		}
		if ( $has_excerpt ) {
			$update['post_excerpt'] = $excerpt;
		}
		$res = wp_update_post( wp_slash( $update ), true );
		if ( is_wp_error( $res ) ) {
			$res->add_data( array( 'status' => 500 ) );
			return $res;
		}
		nsw_rest_apply_meta( $existing, $meta );
		return nsw_rest_response( 'updated', $existing, get_post_status( $existing ), $lang, $external_id );
	}

	// (b) Not a full editor: the change needs the pending-revision workflow of the
	// Revisions plugin. Checked before `copy_post`, a right only that plugin gives:
	// without the plugin everyone would get 403 instead of 501. The
	// RevisionCreation class is loaded lazily below, so gate on the plugin's
	// always-present entry symbols rather than the not-yet-required class.
	if ( ! function_exists( 'rvy_create_revision' ) || ! defined( 'REVISIONARY_FILE' ) ) {
		return new WP_Error(
			'nsw_rest_revisions_unavailable',
			__( 'The revision workflow is unavailable on this site.', 'nsw-theme' ),
			array( 'status' => 501 )
		);
	}

	// May they submit a revision at all?
	if ( ! current_user_can( 'copy_post', $existing ) ) {
		return new WP_Error(
			'nsw_rest_cannot_revise',
			__( 'You are not allowed to revise this published content.', 'nsw-theme' ),
			array( 'status' => 403 )
		);
	}

	$parent      = get_post( $existing );
	$rev_title   = ( $has_title && '' !== trim( $title ) ) ? $title : $parent->post_title;
	$rev_content = $has_content ? $content : $parent->post_content;
	$rev_excerpt = $has_excerpt ? $excerpt : $parent->post_excerpt;
	$user_id     = get_current_user_id();

	// DEDUP: reuse this user's existing pending revision of this parent.
	global $wpdb;
	$existing_rev = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts}
			 WHERE post_type = %s
			   AND post_mime_type = 'pending-revision'
			   AND comment_count = %d
			   AND post_author = %d
			 ORDER BY ID DESC LIMIT 1",
			$type,
			$existing,
			$user_id
		)
	);

	if ( $existing_rev ) {
		$res = wp_update_post(
			wp_slash(
				array(
					'ID'           => $existing_rev,
					'post_title'   => $rev_title,
					'post_content' => $rev_content,
					'post_excerpt' => $rev_excerpt,
				)
			),
			true
		);
		if ( is_wp_error( $res ) ) {
			$res->add_data( array( 'status' => 500 ) );
			return $res;
		}
		nsw_rest_apply_meta( $existing_rev, $meta );
		return nsw_rest_response( 'revision_updated', $existing, 'pending-revision', $lang, $external_id, $existing_rev );
	}

	// Otherwise create a fresh pending revision, suppressing the plugin's redirect.
	require_once dirname( REVISIONARY_FILE ) . '/revision-creation_rvy.php';
	$creator     = new \PublishPress\Revisions\RevisionCreation();
	$revision_id = $creator->createRevision(
		$existing,
		'pending-revision',
		array( 'suppress_redirect' => true ),
		array(
			'post_title'   => $rev_title,
			'post_content' => $rev_content,
			'post_excerpt' => $rev_excerpt,
		)
	);
	if ( is_wp_error( $revision_id ) ) {
		$revision_id->add_data( array( 'status' => 500 ) );
		return $revision_id;
	}
	if ( ! $revision_id ) {
		return new WP_Error(
			'nsw_rest_revision_failed',
			__( 'The revision could not be created.', 'nsw-theme' ),
			array( 'status' => 500 )
		);
	}
	nsw_rest_apply_meta( (int) $revision_id, $meta );
	return nsw_rest_response( 'revision_submitted', $existing, 'pending-revision', $lang, $external_id, (int) $revision_id );
}

/* --------------------------------------------------------------------------
 * 7. Application Passwords: content API accounts only.
 *
 * The content API signs in with an Application Password, and only content API
 * accounts may hold one. An administrator marks such an account on the user
 * screens (inc/hardening.php). It is also not an administrator itself, may
 * edit at least one of this endpoint's content types, and may neither publish
 * nor edit published items of any of them, so everything it sends goes through
 * approval. An account that may edit news items or service guides must also be
 * an Agency Officer with an assigned agency, so its items take that agency.
 * Every other account (administrators, ordinary Agency Officers, any role that
 * can publish, any other role that edits news items or service guides) cannot
 * create an Application Password, and one it already has stops working: WordPress
 * applies this filter both when a password is created and on every sign-in with
 * one.
 * -------------------------------------------------------------------------- */

/** True if $user is marked as a content API account and has the rights of one. */
function nsw_rest_is_content_api_account( WP_User $user ): bool {
	return nsw_rest_has_content_api_mark( (int) $user->ID ) && nsw_rest_has_content_api_rights( $user );
}

/**
 * True if the user is marked as a content API account. The migration that marks the
 * accounts already in use runs when an administrator opens wp-admin; from the deploy
 * until then an account that already holds an Application Password counts as marked.
 */
function nsw_rest_has_content_api_mark( int $user_id ): bool {
	if ( '1' === (string) get_user_meta( $user_id, NSW_CONTENT_API_META, true ) ) {
		return true;
	}
	return ! in_array( 'content-api-accounts-2026-12', (array) get_option( 'nsw_theme_migrations_done', array() ), true )
		&& (bool) get_user_meta( $user_id, '_application_passwords', true );
}

/** True if $user has the rights of a content API account (see above), marked or not. */
function nsw_rest_has_content_api_rights( WP_User $user ): bool {
	if ( user_can( $user, 'manage_options' ) ) {
		return false;
	}
	$scoped   = function_exists( 'nsw_agency_scoped_types' ) ? nsw_agency_scoped_types() : array();
	$can_edit = false;
	foreach ( nsw_rest_supported_types() as $type ) {
		$pto = get_post_type_object( $type );
		if ( ! $pto ) {
			continue;
		}
		$cap = $pto->cap;
		if ( user_can( $user, $cap->publish_posts )
			|| ( isset( $cap->edit_published_posts ) && user_can( $user, $cap->edit_published_posts ) ) ) {
			return false;
		}
		if ( ! user_can( $user, $cap->edit_posts ) ) {
			continue;
		}
		// News items and service guides: Agency Officer role with one agency.
		if ( isset( $scoped[ $type ] )
			&& ( ! nsw_is_agency_officer( $user ) || '' === nsw_user_agency( (int) $user->ID ) ) ) {
			return false;
		}
		$can_edit = true;
	}
	return $can_edit;
}

add_filter(
	'wp_is_application_passwords_available_for_user',
	function ( $available, $user ) {
		if ( ! $available || ! ( $user instanceof WP_User ) ) {
			return false;
		}
		return nsw_rest_is_content_api_account( $user );
	},
	10,
	2
);
