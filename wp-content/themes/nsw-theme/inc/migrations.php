<?php
/**
 * Run-once, idempotent data migrations.
 *
 * Definition changes (post types, taxonomies, meta registration, capability
 * names, hooks, block behavior) are pure code and need NO migration — they take
 * effect the moment the theme deploys. This runner is only for reshaping EXISTING
 * data (backfills, one-time conversions, granting a new capability to an existing
 * role, since roles are stored in the database), so such changes ride along with
 * a git deploy and self-apply on production without any DB export/import.
 *
 * How to add a migration:
 *   1. Add an entry to nsw_theme_migrations() keyed by a unique, stable slug.
 *   2. Make the callback IDEMPOTENT (safe to run twice).
 *   3. Test it on local.
 *   4. On deploy it runs once per site — recorded in the
 *      'nsw_theme_migrations_done' option — on the next admin page load.
 *   5. Once it has run everywhere, you may remove the entry; the recorded slug
 *      keeps it from re-running even if the code returns later.
 *
 * @package NSW_Theme
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The migration registry: [ 'slug' => callable ]. Runs in array order.
 * Empty by default — add an entry here only when EXISTING data must be reshaped.
 *
 * @return array<string, callable|string>
 */
function nsw_theme_migrations(): array {
	return array(
		'create-services-page-2026-08'          => 'nsw_theme_migrate_create_services_page',
		'admin-caps-agency-partner-faq-2026-11' => 'nsw_theme_migrate_admin_caps_agency_partner_faq',
		'content-api-accounts-2026-12'          => 'nsw_theme_migrate_mark_content_api_accounts', // inc/hardening.php
		'albanian-texts-2026-12'                => 'nsw_theme_migrate_seed_albanian_texts',
	);
}

/**
 * The primitive capabilities of the agency, partner and FAQ content types, which
 * have their own capability types (nsw_agencies, nsw_partners, nsw_faqs; see
 * inc/post-types.php). These are the names WordPress derives for a capability
 * type with map_meta_cap, except 'read', which every role already has. The meta
 * capabilities (edit_nsw_agency, ...) are never granted to a role; WordPress maps
 * them onto these.
 *
 * @return array<int, string>
 */
function nsw_theme_agency_partner_faq_caps(): array {
	$caps = array();
	foreach ( array( 'nsw_agencies', 'nsw_partners', 'nsw_faqs' ) as $plural ) {
		foreach ( array( 'edit', 'edit_others', 'edit_private', 'edit_published', 'publish', 'read_private', 'delete', 'delete_others', 'delete_private', 'delete_published' ) as $action ) {
			$caps[] = $action . '_' . $plural;
		}
	}
	return $caps;
}

/**
 * Grant the new agency, partner and FAQ capabilities to the administrator role.
 *
 * Until this release these types used the news item ('post') capabilities, so
 * Agency Officers could edit them (TSD 2.5.2 says they have no access). With
 * their own capability types nobody holds the new capabilities yet, and without
 * this grant administrators would lose the Agencies, Partners and FAQ menus.
 *
 * Only the administrator role is changed: the Agency Officer role and every other
 * role are left as they are (roles are Members configuration). Idempotent: a
 * capability the role already lists, granted or explicitly denied in Members, is
 * left untouched, so running it again writes nothing. Without an administrator
 * role there is nothing to grant and it returns quietly.
 */
function nsw_theme_migrate_admin_caps_agency_partner_faq(): void {
	$role = get_role( 'administrator' );
	if ( ! $role ) {
		return;
	}
	$current = (array) $role->capabilities;
	foreach ( nsw_theme_agency_partner_faq_caps() as $cap ) {
		if ( ! array_key_exists( $cap, $current ) ) {
			$role->add_cap( $cap );
		}
	}
}

/**
 * Create the Services list ("wizard") page in each language and link the pair as
 * Polylang translations. The page body is a single nsw-theme/services block, and
 * the page uses the "page-plain" template — like every other data page (FAQ,
 * Documents, Events, Agencies) — because the default page.html already renders
 * nsw-theme/page-hero and the services block prepends its own data hero, so the
 * default template would show the hero twice. Titles and subtitles are hardcoded
 * per language (the block itself is language-agnostic; it queries the active
 * language's services). Idempotent: an existing page at the slug is reused, never
 * duplicated (and self-healed onto the page-plain template if it lacks it), and
 * the translation link is re-saved harmlessly. A page that cannot be created is
 * reported at the end, so that the runner logs it and tries again on the next load.
 *
 * @throws RuntimeException When a page could not be created.
 */
function nsw_theme_migrate_create_services_page(): void {
	$pages = array(
		'sq' => array(
			'slug'     => 'sherbime',
			'title'    => 'Shërbimet',
			'subtitle' => 'Gjeni hapat, dokumentet dhe tarifat për çdo operacion importi, eksporti ose tranziti.',
		),
		'en' => array(
			'slug'     => 'services',
			'title'    => 'Services',
			'subtitle' => 'Find the steps, documents and fees for any import, export or transit operation.',
		),
	);

	$ids    = array();
	$failed = array();
	foreach ( $pages as $lang => $def ) {
		$existing = get_page_by_path( $def['slug'] );
		if ( $existing instanceof WP_Post ) {
			$page_id = (int) $existing->ID;
			// Self-heal: an already-existing page must also use the plain
			// template, or the hero renders twice (page-hero + the block's own).
			if ( 'page-plain' !== get_post_meta( $page_id, '_wp_page_template', true ) ) {
				update_post_meta( $page_id, '_wp_page_template', 'page-plain' );
			}
		} else {
			$page_id = wp_insert_post(
				array(
					'post_type'     => 'page',
					'post_name'     => $def['slug'],
					'post_title'    => $def['title'],
					'post_excerpt'  => $def['subtitle'],
					'post_status'   => 'publish',
					'post_content'  => '<!-- wp:nsw-theme/services /-->',
					'page_template' => 'page-plain',
				),
				true
			);
			if ( is_wp_error( $page_id ) || ! $page_id ) {
				$failed[] = '"' . $def['slug'] . '"' . ( is_wp_error( $page_id ) ? ' (' . $page_id->get_error_message() . ')' : '' );
				continue;
			}
			$page_id = (int) $page_id;
		}
		if ( function_exists( 'pll_set_post_language' ) ) {
			pll_set_post_language( $page_id, $lang );
		}
		$ids[ $lang ] = $page_id;
	}

	if ( count( $ids ) === count( $pages ) && function_exists( 'pll_save_post_translations' ) ) {
		pll_save_post_translations( $ids );
	}
	if ( $failed ) {
		throw new RuntimeException( 'could not create the page ' . implode( ' and ', $failed ) );
	}
}

/**
 * Store the Albanian translations delivered with the theme (languages/seed-sq.php) in
 * Polylang. Only a text without a translation, or stored with the English text as its
 * translation, gets one: what an administrator translated under Languages →
 * Translations is never changed. Idempotent: a second run finds nothing to add.
 *
 * @throws RuntimeException When Polylang or its Albanian language is not available.
 */
function nsw_theme_migrate_seed_albanian_texts(): void {
	$polylang = ( function_exists( 'PLL' ) && class_exists( 'PLL_MO' ) ) ? PLL() : null;
	$albanian = $polylang ? $polylang->model->get_language( 'sq' ) : null;
	if ( ! $albanian ) {
		throw new RuntimeException( 'Polylang or its Albanian language (sq) is not available' );
	}

	$mo = new PLL_MO();
	$mo->import_from_db( $albanian );
	$added = false;
	foreach ( require NSW_THEME_DIR . 'languages/seed-sq.php' as $english => $text ) {
		if ( ! in_array( $mo->translate( $english ), array( '', $english ), true ) ) {
			continue;
		}
		$mo->add_entry( $mo->make_entry( $english, $text ) );
		$added = true;
	}
	if ( $added ) {
		$mo->export_to_db( $albanian );
	}
}

/**
 * Run any pending migrations, once per site. Fires on admin page loads by an
 * administrator; each migration slug is recorded so it never runs twice, and a
 * short transient lock prevents two concurrent admins from double-running.
 */
add_action(
	'admin_init',
	function () {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$migrations = nsw_theme_migrations();
		if ( empty( $migrations ) ) {
			return;
		}
		if ( get_transient( 'nsw_theme_migrating' ) ) {
			return;
		}
		set_transient( 'nsw_theme_migrating', 1, 2 * MINUTE_IN_SECONDS );

		$done    = (array) get_option( 'nsw_theme_migrations_done', array() );
		$changed = false;
		foreach ( $migrations as $slug => $callback ) {
			if ( in_array( $slug, $done, true ) || ! is_callable( $callback ) ) {
				continue;
			}
			try {
				call_user_func( $callback );
				$done[]  = $slug;
				$changed = true;
			} catch ( \Throwable $e ) {
				// Leave it unrecorded so it retries on the next load.
				error_log( '[nsw-theme] migration "' . $slug . '" failed: ' . $e->getMessage() );
			}
		}
		if ( $changed ) {
			update_option( 'nsw_theme_migrations_done', array_values( array_unique( $done ) ), false );
		}
		delete_transient( 'nsw_theme_migrating' );
	}
);
