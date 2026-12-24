<?php
/**
 * What visitors may not see (accounts, software version) and which accounts are content API accounts (TSD 2.5).
 *
 * @package NSW_Theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** User meta that marks a content API account ('1'). Not registered, so no REST API reads or writes it. */
const NSW_CONTENT_API_META = '_nsw_content_api';

/* --------------------------------------------------------------------------
 * 1. No generator tag, in pages and feeds
 * -------------------------------------------------------------------------- */

add_filter( 'the_generator', '__return_empty_string' );

/* --------------------------------------------------------------------------
 * 2. User accounts are not public
 * -------------------------------------------------------------------------- */

// REST user addresses need a sign-in (cookie with nonce, or Application Password).
// The filter also runs for ?rest_route=, batch requests and _embed.
add_filter(
	'rest_pre_dispatch',
	function ( $result, $server, $request ) {
		// WordPress matches routes without regard to case.
		if ( ! preg_match( '#^/wp/v2/users(?:/|$)#i', (string) $request->get_route() ) || is_user_logged_in() ) {
			return $result;
		}
		return new WP_Error(
			'rest_not_logged_in',
			__( 'You must be authenticated to use this endpoint.', 'nsw-theme' ),
			array( 'status' => 401 )
		);
	},
	10,
	3
);

// Author pages (/?author=N, /author/<name>/) are "not found", for existing and
// unknown accounts alike. Priority 11: WordPress has then answered any REST
// request, where "author" is a normal filter.
add_action(
	'parse_request',
	function ( $wp ) {
		if ( is_admin() ) {
			return; // the wp-admin lists filter by author
		}
		$vars = $wp->query_vars;
		if ( '' === ( $vars['author'] ?? '' ) && '' === ( $vars['author_name'] ?? '' ) ) {
			return;
		}
		// Keep the language, so the 404 page is in the language of the address.
		$wp->query_vars = array_intersect_key( $vars, array( 'lang' => true ) ) + array( 'error' => '404' );
		// It would redirect /?author=N to /author/<name>/ and /author/<name> to the same with a slash.
		remove_action( 'template_redirect', 'redirect_canonical' );
	},
	11
);

add_filter(
	'wp_sitemaps_add_provider',
	function ( $provider, $name ) {
		return 'users' === $name ? false : $provider;
	},
	10,
	2
);

add_filter(
	'oembed_response_data',
	function ( $data ) {
		unset( $data['author_name'], $data['author_url'] );
		return $data;
	}
);

add_filter(
	'the_author',
	function ( $name ) {
		return is_feed() ? get_bloginfo( 'name' ) : $name;
	}
);

/* --------------------------------------------------------------------------
 * 3. "Content API account" mark on the user screens
 *
 * Only an administrator sets it, on another user's account: the field is not on
 * one's own profile. The rights such an account also needs are checked in
 * nsw_rest_is_content_api_account() (inc/rest-api.php, section 7).
 * -------------------------------------------------------------------------- */

function nsw_render_content_api_field( $context = null ): void {
	if ( ! current_user_can( 'edit_users' ) ) {
		return;
	}
	// Edit User passes a WP_User; Add New User passes a context string. Skip the
	// multisite "add existing user" variant.
	if ( is_string( $context ) && 'add-new-user' !== $context ) {
		return;
	}
	$marked = $context instanceof WP_User && '1' === (string) get_user_meta( $context->ID, NSW_CONTENT_API_META, true );
	wp_nonce_field( 'nsw_content_api', 'nsw_content_api_nonce' );
	?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><?php esc_html_e( 'Content API', 'nsw-theme' ); ?></th>
			<td>
				<label for="nsw_content_api">
					<input type="checkbox" id="nsw_content_api" name="nsw_content_api" value="1"<?php checked( $marked ); ?> />
					<?php esc_html_e( 'Content API account', 'nsw-theme' ); ?>
				</label>
				<p class="description"><?php esc_html_e( 'For the account of another system that sends content, not for a person. Only these accounts can have an Application Password.', 'nsw-theme' ); ?></p>
			</td>
		</tr>
	</table>
	<?php
}
add_action( 'edit_user_profile', 'nsw_render_content_api_field' );
add_action( 'user_new_form', 'nsw_render_content_api_field' );

function nsw_save_content_api_field( int $user_id ): void {
	if ( ! current_user_can( 'edit_users' ) || get_current_user_id() === $user_id ) {
		return;
	}
	if ( ! isset( $_POST['nsw_content_api_nonce'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nsw_content_api_nonce'] ) ), 'nsw_content_api' ) ) {
		return;
	}
	if ( isset( $_POST['nsw_content_api'] ) ) {
		update_user_meta( $user_id, NSW_CONTENT_API_META, '1' );
	} else {
		delete_user_meta( $user_id, NSW_CONTENT_API_META );
	}
}
add_action( 'edit_user_profile_update', 'nsw_save_content_api_field' );
add_action( 'user_register', 'nsw_save_content_api_field' );

// Users list: which accounts carry the mark, for administrators.
add_filter(
	'manage_users_columns',
	function ( $columns ) {
		if ( current_user_can( 'edit_users' ) ) {
			$columns['nsw_content_api'] = __( 'Content API', 'nsw-theme' );
		}
		return $columns;
	}
);

add_filter(
	'manage_users_custom_column',
	function ( $output, $column, $user_id ) {
		if ( 'nsw_content_api' !== $column ) {
			return $output;
		}
		return '1' === (string) get_user_meta( (int) $user_id, NSW_CONTENT_API_META, true ) ? esc_html__( 'Yes', 'nsw-theme' ) : '';
	},
	10,
	3
);

/**
 * Migration (inc/migrations.php): mark the accounts that already work as content
 * API accounts, so their Application Passwords go on working. These hold at least
 * one Application Password and have the rights of a content API account.
 */
function nsw_theme_migrate_mark_content_api_accounts(): void {
	$users = get_users(
		array(
			'meta_key'     => '_application_passwords',
			'meta_compare' => 'EXISTS',
		)
	);
	foreach ( $users as $user ) {
		// The meta stays, as an empty list, when every password is revoked.
		if ( get_user_meta( $user->ID, '_application_passwords', true ) && nsw_rest_has_content_api_rights( $user ) ) {
			update_user_meta( $user->ID, NSW_CONTENT_API_META, '1' );
		}
	}
}
