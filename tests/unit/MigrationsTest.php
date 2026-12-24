<?php
/**
 * Unit tests for inc/migrations.php: the one-off data updates that a new release makes
 * to the existing content, the update that creates the Services page in Albanian
 * and English, and the update that gives the administrator role the permissions for
 * agencies, partners and FAQ items.
 *
 * Each update runs once, on the first administration page load by an administrator
 * after a release, under a short lock. A completed update is recorded so it never runs
 * again; a failed one is logged and tried again on the next load. WordPress, its
 * database and the language plugin (Polylang) are never used: their functions are
 * simulated in each test.
 *
 * Expected behaviour comes from the Information Portal Technical Specification (TSD),
 * sections 2.2.1 (Data migrations component), 2.3.2 (run once, under a 2-minute lock,
 * safe to run twice), 2.3.3 (the stored record and the lock), 2.6.1 (run on the next
 * administrator load), 2.6.2 (failed data migrations are logged) and 2.5.2 (who may
 * edit agencies, partners and FAQ items), and from the Software Development Package
 * (SDP), section 5.4, step 9 (the Services page in each language). Where today's
 * code differs from the TSD, the test expects the TSD and is in the group
 * "tsd-difference".
 *
 * Tests that run updates need the WordPress time constant MINUTE_IN_SECONDS, so they
 * run in a separate PHP process where it can be defined.
 */

declare(strict_types=1);

namespace NSW\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestDox;

final class MigrationsTest extends TestCase {

	private const SERVICES_UPDATE = 'create-services-page-2026-08';

	private const ADMIN_RIGHTS_UPDATE = 'admin-caps-agency-partner-faq-2026-11';

	private const API_ACCOUNTS_UPDATE = 'content-api-accounts-2026-12';

	private const ALBANIAN_TEXTS_UPDATE = 'albanian-texts-2026-12';

	/** Every permission of the agency, partner and FAQ content types that a role can hold. */
	private const AGENCY_PARTNER_FAQ_RIGHTS = array(
		'edit_nsw_agencies',
		'edit_others_nsw_agencies',
		'edit_private_nsw_agencies',
		'edit_published_nsw_agencies',
		'publish_nsw_agencies',
		'read_private_nsw_agencies',
		'delete_nsw_agencies',
		'delete_others_nsw_agencies',
		'delete_private_nsw_agencies',
		'delete_published_nsw_agencies',
		'edit_nsw_partners',
		'edit_others_nsw_partners',
		'edit_private_nsw_partners',
		'edit_published_nsw_partners',
		'publish_nsw_partners',
		'read_private_nsw_partners',
		'delete_nsw_partners',
		'delete_others_nsw_partners',
		'delete_private_nsw_partners',
		'delete_published_nsw_partners',
		'edit_nsw_faqs',
		'edit_others_nsw_faqs',
		'edit_private_nsw_faqs',
		'edit_published_nsw_faqs',
		'publish_nsw_faqs',
		'read_private_nsw_faqs',
		'delete_nsw_faqs',
		'delete_others_nsw_faqs',
		'delete_private_nsw_faqs',
		'delete_published_nsw_faqs',
	);

	/** Permissions an administrator role has before the update (a sample). */
	private const ADMIN_BEFORE = array( 'read' => true, 'manage_options' => true, 'edit_posts' => true, 'edit_nsw_services' => true );

	/** Permissions an Agency Officer role has (a sample). */
	private const OFFICER_BEFORE = array( 'read' => true, 'edit_posts' => true, 'edit_nsw_services' => true, 'upload_files' => true );

	/** @var array<int, string> role names the code asked for, in order */
	private array $roles_asked = array();

	/** @var array<string, mixed> simulated stored settings */
	private array $options = array();
	/** @var array<string, mixed> autoload flag passed with each saved setting */
	private array $autoload = array();
	/** @var array<string, array{value: mixed, expiration: int}> simulated transients */
	private array $transients = array();
	/** @var array<int, string> what happened, in order */
	private array $events = array();
	/** @var array<int, array{args: array, wp_error: bool}> pages created */
	private array $inserted = array();
	/** @var array<int, array{0: int, 1: string, 2: mixed}> page settings changed */
	private array $meta_updates = array();
	/** @var array<int, string> language recorded per page */
	private array $languages = array();
	/** @var array<int, array<string, int>> translation links saved */
	private array $linked = array();

	/** The update runner that inc/migrations.php registered on the administration start. */
	private function runner(): callable {
		return nsw_test_hook_callback(
			'admin_init',
			0,
			static fn( array $reg ): bool => $reg['callback'] instanceof \Closure
				&& str_ends_with( (string) ( new \ReflectionFunction( $reg['callback'] ) )->getFileName(), '/inc/migrations.php' )
		);
	}

	private function define_time_constants(): void {
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
	}

	/** Simulates the settings and transients tables. */
	private function simulate_database(): void {
		Functions\when( 'get_option' )->alias(
			fn( $name, $default = false ) => array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value, $autoload = null ) {
				$this->options[ $name ]  = $value;
				$this->autoload[ $name ] = $autoload;
				$this->events[]          = 'record';
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			fn( $name ) => $this->transients[ $name ]['value'] ?? false
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value, $expiration = 0 ) {
				$this->transients[ $name ] = array( 'value' => $value, 'expiration' => $expiration );
				$this->events[]            = "lock $name $expiration";
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $name ) {
				unset( $this->transients[ $name ] );
				$this->events[] = "unlock $name";
				return true;
			}
		);
	}

	private function signed_in_as_administrator( bool $administrator = true ): void {
		Functions\when( 'current_user_can' )->alias( static fn( $capability ) => $administrator && 'manage_options' === $capability );
	}

	/** The updates that ran with earlier releases or are not looked at by the test: only the first two are left to run. */
	private function first_two_updates_only(): void {
		$this->with_updates( array_slice( nsw_theme_migrations(), 0, 2, true ) );
	}

	/** Replaces the release's list of updates. */
	private function with_updates( array $updates ): void {
		Functions\when( 'nsw_theme_migrations' )->justReturn( $updates );
	}

	/** An update that only notes that it ran. */
	private function update_named( string $slug ): \Closure {
		return function () use ( $slug ) {
			$this->events[] = "run $slug";
		};
	}

	/**
	 * Simulates the site's pages for the Services page update.
	 *
	 * @param array<string, \WP_Post> $existing       page address => page that already exists
	 * @param array<int, mixed>       $insert_results result of each page creation, in order
	 * @param array<int, string>      $templates      page number => page template already set
	 */
	private function simulate_pages( array $existing, array $insert_results, array $templates = array() ): void {
		// A page that was created exists at its address from then on.
		Functions\when( 'get_page_by_path' )->alias(
			function ( $slug ) use ( &$existing ) {
				return $existing[ $slug ] ?? null;
			}
		);
		Functions\when( 'wp_insert_post' )->alias(
			function ( $args, $wp_error = false ) use ( &$insert_results, &$existing ) {
				$this->inserted[] = array( 'args' => $args, 'wp_error' => $wp_error );
				$result           = array_shift( $insert_results );
				if ( is_int( $result ) && $result > 0 ) {
					$existing[ $args['post_name'] ] = new \WP_Post( array( 'ID' => $result, 'post_name' => $args['post_name'], 'post_type' => 'page' ) );
				}
				return $result;
			}
		);
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ) => $thing instanceof \WP_Error );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key = '', $single = false ) => '_wp_page_template' === $key ? ( $templates[ $id ] ?? '' ) : ''
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta_updates[] = array( $id, $key, $value );
				return true;
			}
		);
	}

	/** Simulates the language plugin's functions for page language and translations. */
	private function simulate_language_plugin(): void {
		Functions\when( 'pll_set_post_language' )->alias(
			function ( $id, $lang ) {
				$this->languages[ $id ] = $lang;
			}
		);
		Functions\when( 'pll_save_post_translations' )->alias(
			function ( $ids ) {
				$this->linked[] = $ids;
				return $ids;
			}
		);
	}

	/** The fields sent to create the page at the given position (0 = first page created). */
	private function created( int $index ): array {
		return $this->inserted[ $index ]['args'];
	}

	/**
	 * A role as WordPress keeps it: its permissions (true = granted, false = refused),
	 * and the permissions that were added to it, in order.
	 *
	 * @param array<string, bool> $capabilities
	 */
	private function role_with( array $capabilities ): object {
		return new class( $capabilities ) {
			/** @var array<string, bool> */
			public array $capabilities;
			/** @var array<int, string> */
			public array $added = array();

			public function __construct( array $capabilities ) {
				$this->capabilities = $capabilities;
			}

			public function add_cap( $cap, $grant = true ): void {
				$this->capabilities[ $cap ] = (bool) $grant;
				$this->added[]              = $cap;
			}
		};
	}

	/**
	 * Simulates the site's roles. A role that is not listed does not exist.
	 *
	 * @param array<string, object> $roles role name => role
	 */
	private function simulate_roles( array $roles ): void {
		Functions\when( 'get_role' )->alias(
			function ( $name ) use ( $roles ) {
				$this->roles_asked[] = $name;
				return $roles[ $name ] ?? null;
			}
		);
	}

	/* ---------------------------------------------------------- list of updates */

	/** Source: SDP 5.4, step 9, data migrations create the "Services page in each language". */
	#[TestDox('This release\'s data updates include creating the Services page')]
	public function test_release_updates(): void {
		$this->assertSame(
			array(
				self::SERVICES_UPDATE       => 'nsw_theme_migrate_create_services_page',
				self::ADMIN_RIGHTS_UPDATE   => 'nsw_theme_migrate_admin_caps_agency_partner_faq',
				self::API_ACCOUNTS_UPDATE   => 'nsw_theme_migrate_mark_content_api_accounts',
				self::ALBANIAN_TEXTS_UPDATE => 'nsw_theme_migrate_seed_albanian_texts',
			),
			nsw_theme_migrations()
		);
		foreach ( nsw_theme_migrations() as $slug => $callback ) {
			$this->assertTrue( is_callable( $callback ), "The code of the update $slug is missing" );
		}
	}

	/** Source: TSD 2.5.2, "Agency Officers have no access to ... agencies, partners or FAQ items"; TSD 2.2.1, "Run-once data updates per release". */
	#[TestDox('This release\'s data updates include giving the administrator role the new permissions for agencies, partners and FAQ items')]
	public function test_admin_rights_update_listed(): void {
		$updates = nsw_theme_migrations();
		$this->assertArrayHasKey( self::ADMIN_RIGHTS_UPDATE, $updates );
		$this->assertSame( 'nsw_theme_migrate_admin_caps_agency_partner_faq', $updates[ self::ADMIN_RIGHTS_UPDATE ] );
		$this->assertTrue( is_callable( $updates[ self::ADMIN_RIGHTS_UPDATE ] ) );
	}

	/* ------------------------------------------- administrator permissions update */

	/** Source: TSD 2.5.2, Administrator "All content". */
	#[TestDox('The administrator role is given every permission for agencies, partners and FAQ items, and keeps the permissions it had')]
	public function test_admin_given_every_right(): void {
		$admin = $this->role_with( self::ADMIN_BEFORE );
		$this->simulate_roles( array( 'administrator' => $admin ) );

		nsw_theme_migrate_admin_caps_agency_partner_faq();

		$this->assertSame( self::AGENCY_PARTNER_FAQ_RIGHTS, nsw_theme_agency_partner_faq_caps() );
		$this->assertSame( self::AGENCY_PARTNER_FAQ_RIGHTS, $admin->added );
		foreach ( self::AGENCY_PARTNER_FAQ_RIGHTS as $right ) {
			$this->assertTrue( $admin->capabilities[ $right ], "The administrator role is not given $right" );
		}
		foreach ( self::ADMIN_BEFORE as $right => $granted ) {
			$this->assertSame( $granted, $admin->capabilities[ $right ], "The administrator role lost $right" );
		}
		$this->assertCount( count( self::ADMIN_BEFORE ) + 30, $admin->capabilities );
	}

	/** Source: TSD 2.5.2, "Agency Officers have no access to pages, events, documents, agencies, partners or FAQ items" and "Other default roles are unused". */
	#[TestDox('The Agency Officer role and the other roles are given none of these permissions')]
	public function test_officer_given_no_rights(): void {
		$others = array(
			'agency_officer' => $this->role_with( self::OFFICER_BEFORE ),
			'editor'         => $this->role_with( array( 'read' => true, 'edit_posts' => true, 'edit_others_posts' => true ) ),
			'author'         => $this->role_with( array( 'read' => true, 'edit_posts' => true ) ),
			'contributor'    => $this->role_with( array( 'read' => true, 'edit_posts' => true ) ),
			'subscriber'     => $this->role_with( array( 'read' => true ) ),
		);
		$before = array_map( static fn( object $role ): array => $role->capabilities, $others );
		$this->simulate_roles( array( 'administrator' => $this->role_with( self::ADMIN_BEFORE ) ) + $others );

		nsw_theme_migrate_admin_caps_agency_partner_faq();

		$this->assertSame( array( 'administrator' ), $this->roles_asked, 'Only the administrator role may be changed' );
		foreach ( $others as $name => $role ) {
			$this->assertSame( array(), $role->added, "The $name role was given permissions" );
			$this->assertSame( $before[ $name ], $role->capabilities, "The $name role was changed" );
		}
		$this->assertSame( array(), array_intersect( self::AGENCY_PARTNER_FAQ_RIGHTS, array_keys( $others['agency_officer']->capabilities ) ) );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('If the site has no administrator role, the update ends without an error and gives the permissions to no other role')]
	public function test_admin_rights_without_admin_role(): void {
		$officer = $this->role_with( self::OFFICER_BEFORE );
		$editor  = $this->role_with( array( 'read' => true, 'edit_posts' => true ) );
		$this->simulate_roles( array( 'agency_officer' => $officer, 'editor' => $editor ) );

		nsw_theme_migrate_admin_caps_agency_partner_faq();

		$this->assertSame( array( 'administrator' ), $this->roles_asked );
		$this->assertSame( array(), $officer->added );
		$this->assertSame( self::OFFICER_BEFORE, $officer->capabilities );
		$this->assertSame( array(), $editor->added );
	}

	/** Source: TSD 2.3.2, "Migrations run once ... and are safe to run twice". */
	#[TestDox('Running the administrator permissions update again changes nothing')]
	public function test_admin_rights_update_safe_to_repeat(): void {
		$admin = $this->role_with( self::ADMIN_BEFORE );
		$this->simulate_roles( array( 'administrator' => $admin ) );

		nsw_theme_migrate_admin_caps_agency_partner_faq();
		$after_first = $admin->capabilities;
		nsw_theme_migrate_admin_caps_agency_partner_faq();

		$this->assertSame( $after_first, $admin->capabilities );
		$this->assertSame( self::AGENCY_PARTNER_FAQ_RIGHTS, $admin->added, 'The second run must add nothing' );
	}

	/** Source: TSD 2.5.2, "capabilities are Members configuration". */
	#[TestDox('A permission the administrator role already has, or that was refused to it in the role settings, is left as it is')]
	public function test_admin_rights_existing_settings_kept(): void {
		$admin = $this->role_with( self::ADMIN_BEFORE + array( 'edit_nsw_agencies' => true, 'delete_nsw_faqs' => false ) );
		$this->simulate_roles( array( 'administrator' => $admin ) );

		nsw_theme_migrate_admin_caps_agency_partner_faq();

		$this->assertTrue( $admin->capabilities['edit_nsw_agencies'] );
		$this->assertFalse( $admin->capabilities['delete_nsw_faqs'], 'A refused permission must stay refused' );
		$this->assertSame( array_values( array_diff( self::AGENCY_PARTNER_FAQ_RIGHTS, array( 'edit_nsw_agencies', 'delete_nsw_faqs' ) ) ), $admin->added );
	}

	/* ------------------------------------------------------- Services page update */

	/** Source: SDP 5.4, step 9, "Services page in each language (/sherbime/, /en/services/)"; TSD 2.2.1, "versions linked as translations". */
	#[TestDox('The Services page is created in Albanian at "sherbime" and in English at "services", and the two are linked as translations')]
	public function test_services_pages_created(): void {
		$this->simulate_pages( array(), array( 101, 102 ) );
		$this->simulate_language_plugin();

		nsw_theme_migrate_create_services_page();

		$this->assertCount( 2, $this->inserted );
		$this->assertSame( 'sherbime', $this->created( 0 )['post_name'] );
		$this->assertSame( 'Shërbimet', $this->created( 0 )['post_title'] );
		$this->assertSame( 'services', $this->created( 1 )['post_name'] );
		$this->assertSame( 'Services', $this->created( 1 )['post_title'] );
		$this->assertSame( array( 101 => 'sq', 102 => 'en' ), $this->languages );
		$this->assertSame( array( array( 'sq' => 101, 'en' => 102 ) ), $this->linked );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('Each new Services page is a published page that shows the list of services, with no second page hero')]
	public function test_services_page_content(): void {
		$this->simulate_pages( array(), array( 101, 102 ) );
		$this->simulate_language_plugin();

		nsw_theme_migrate_create_services_page();

		foreach ( array( 0, 1 ) as $index ) {
			$page = $this->created( $index );
			$this->assertSame( 'page', $page['post_type'] );
			$this->assertSame( 'publish', $page['post_status'] );
			$this->assertSame( '<!-- wp:nsw-theme/services /-->', $page['post_content'] );
			$this->assertSame( 'page-plain', $page['page_template'] );
			$this->assertNotSame( '', $page['post_excerpt'] );
			$this->assertTrue( $this->inserted[ $index ]['wp_error'] );
		}
		$this->assertSame( 'Find the steps, documents and fees for any import, export or transit operation.', $this->created( 1 )['post_excerpt'] );
	}

	/** Source: TSD 2.3.2, "Migrations run once ... and are safe to run twice". */
	#[TestDox('Running the Services page update again reuses the existing pages and creates no copies')]
	public function test_services_update_safe_to_repeat(): void {
		$this->simulate_pages(
			array(
				'sherbime' => new \WP_Post( array( 'ID' => 7, 'post_name' => 'sherbime', 'post_type' => 'page' ) ),
				'services' => new \WP_Post( array( 'ID' => 8, 'post_name' => 'services', 'post_type' => 'page' ) ),
			),
			array(),
			array( 7 => 'page-plain', 8 => 'page-plain' )
		);
		$this->simulate_language_plugin();

		nsw_theme_migrate_create_services_page();

		$this->assertSame( array(), $this->inserted );
		$this->assertSame( array(), $this->meta_updates );
		$this->assertSame( array( 7 => 'sq', 8 => 'en' ), $this->languages );
		$this->assertSame( array( array( 'sq' => 7, 'en' => 8 ) ), $this->linked );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('An existing Services page without the plain page layout is switched to it')]
	public function test_existing_page_gets_plain_layout(): void {
		$this->simulate_pages(
			array(
				'sherbime' => new \WP_Post( array( 'ID' => 7 ) ),
				'services' => new \WP_Post( array( 'ID' => 8 ) ),
			),
			array(),
			array( 7 => '', 8 => 'page-plain' )
		);
		$this->simulate_language_plugin();

		nsw_theme_migrate_create_services_page();

		$this->assertSame( array( array( 7, '_wp_page_template', 'page-plain' ) ), $this->meta_updates );
	}

	/**
	 * Source: theme behaviour, not specified in the TSD.
	 *
	 * Only the outcome on the pages is checked. Whether the update then carries on silently
	 * (today) or reports the failure (what the TSD asks, see the "tsd-difference" test below)
	 * is left open here, so an error raised by the update is allowed.
	 */
	#[TestDox('If the English Services page cannot be created, the Albanian page keeps its language and no translation link is made')]
	public function test_one_page_fails(): void {
		$this->simulate_pages( array(), array( 101, new \WP_Error( 'db_insert_error', 'Could not insert post into the database.' ) ) );
		$this->simulate_language_plugin();

		try {
			nsw_theme_migrate_create_services_page();
		} catch ( \Exception $e ) {
			// Reporting the failure with an error is allowed.
		}

		$this->assertSame( array( 'sherbime', 'services' ), array_column( array_column( $this->inserted, 'args' ), 'post_name' ) );
		$this->assertSame( array( 101 => 'sq' ), $this->languages );
		$this->assertSame( array(), $this->linked );
	}

	/** Source: theme behaviour, not specified in the TSD. Same open point as the test above. */
	#[TestDox('A page creation that gives back no page number is not treated as a created page')]
	public function test_page_without_number(): void {
		$this->simulate_pages( array(), array( 0, 102 ) );
		$this->simulate_language_plugin();

		try {
			nsw_theme_migrate_create_services_page();
		} catch ( \Exception $e ) {
			// Reporting the failure with an error is allowed.
		}

		$this->assertArrayNotHasKey( 0, $this->languages );
		$this->assertSame( array(), $this->linked );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('Without the language plugin, the Services pages are still created')]
	public function test_services_pages_without_plugin(): void {
		$this->simulate_pages( array(), array( 101, 102 ) );

		nsw_theme_migrate_create_services_page();

		$this->assertSame( array( 'sherbime', 'services' ), array_column( array_column( $this->inserted, 'args' ), 'post_name' ) );
		$this->assertFalse( function_exists( 'pll_set_post_language' ) );
	}

	/* ------------------------------------------------------ Albanian texts update */

	/**
	 * Simulates the language plugin's store of translated texts.
	 *
	 * @param array<string, string> $stored English text => stored Albanian text
	 */
	private function simulate_translation_store( array $stored, bool $albanian_exists = true ): void {
		class_alias( FakeTranslationStore::class, 'PLL_MO' );
		FakeTranslationStore::$stored = $stored;
		$model                        = new class( $albanian_exists ) {
			public function __construct( private bool $albanian_exists ) {}
			public function get_language( $slug ) {
				return 'sq' === $slug && $this->albanian_exists ? (object) array( 'slug' => 'sq', 'term_id' => 10 ) : false;
			}
		};
		Functions\when( 'PLL' )->justReturn( (object) array( 'model' => $model ) );
	}

	/** Source: TSD 2.2.2, "Interface texts: English source in the theme, translated in Polylang"; TSD 2.2.3, Albanian and English for all interface texts. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('Interface texts without an Albanian translation get the one delivered with the theme; a text an administrator translated is not changed')]
	public function test_albanian_texts_added_where_missing(): void {
		$delivered = require NSW_TEST_THEME_DIR . 'languages/seed-sq.php';
		$this->simulate_translation_store(
			array(
				'Filter by operation'   => 'Filtro operacionet', // Translated by an administrator.
				'Read the guide'        => 'Read the guide',     // Saved untranslated.
				'A text of a plugin'    => 'Tekst i një shtojce',
			)
		);

		nsw_theme_migrate_seed_albanian_texts();

		$this->assertSame( 1, FakeTranslationStore::$saves );
		$this->assertSame( 'Filtro operacionet', FakeTranslationStore::$stored['Filter by operation'] );
		$this->assertSame( 'Tekst i një shtojce', FakeTranslationStore::$stored['A text of a plugin'] );
		$this->assertSame( $delivered['Read the guide'], FakeTranslationStore::$stored['Read the guide'] );
		$this->assertSame( $delivered['Message sent.'], FakeTranslationStore::$stored['Message sent.'] );
		$this->assertCount( count( $delivered ) + 1, FakeTranslationStore::$stored );
	}

	/** Source: TSD 2.3.2, "Migrations run once ... and are safe to run twice". */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('Running the Albanian texts update again changes nothing')]
	public function test_albanian_texts_safe_to_repeat(): void {
		$this->simulate_translation_store( array() );

		nsw_theme_migrate_seed_albanian_texts();
		$after_first = FakeTranslationStore::$stored;
		nsw_theme_migrate_seed_albanian_texts();

		$this->assertSame( $after_first, FakeTranslationStore::$stored );
		$this->assertSame( 1, FakeTranslationStore::$saves );
	}

	/** Source: TSD 2.2.1, data migrations "failures logged and retried". */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('Without the language plugin or its Albanian language, the Albanian texts update is logged as failed and stays pending')]
	public function test_albanian_texts_wait_for_language_plugin(): void {
		$this->define_time_constants();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		$this->with_updates( array( self::ALBANIAN_TEXTS_UPDATE => 'nsw_theme_migrate_seed_albanian_texts' ) );
		$logged = array();
		Functions\when( 'error_log' )->alias(
			static function ( $message ) use ( &$logged ) {
				$logged[] = $message;
				return true;
			}
		);

		$this->runner()();
		$this->simulate_translation_store( array(), false );
		$this->runner()();

		$this->assertCount( 2, $logged );
		$this->assertStringContainsString( self::ALBANIAN_TEXTS_UPDATE, $logged[0] );
		$this->assertArrayNotHasKey( 'nsw_theme_migrations_done', $this->options );
		$this->assertSame( 0, FakeTranslationStore::$saves );
	}

	/* ------------------------------------------------------------- update runner */

	/** Source: TSD 2.2.1, data migrations on the "First administrator wp-admin page load after a release". */
	#[TestDox('A user who is not an administrator does not start the data updates')]
	public function test_non_administrator_runs_nothing(): void {
		$this->simulate_database();
		$this->signed_in_as_administrator( false );
		$this->with_updates( array( 'example-update' => $this->update_named( 'example-update' ) ) );

		$this->runner()();

		$this->assertSame( array(), $this->events );
		$this->assertSame( array(), $this->options );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('When a release has no data updates, nothing is locked or recorded')]
	public function test_no_updates(): void {
		$this->simulate_database();
		$this->signed_in_as_administrator();
		$this->with_updates( array() );

		$this->runner()();

		$this->assertSame( array(), $this->events );
		$this->assertSame( array(), $this->options );
	}

	/** Source: TSD 2.3.2, "Migrations run once, under a 2-minute lock". */
	#[TestDox('While another administrator\'s page load holds the lock, no data update runs')]
	public function test_lock_held_runs_nothing(): void {
		$this->simulate_database();
		$this->signed_in_as_administrator();
		$this->with_updates( array( 'example-update' => $this->update_named( 'example-update' ) ) );
		$this->transients['nsw_theme_migrating'] = array( 'value' => 1, 'expiration' => 120 );

		$this->runner()();

		$this->assertSame( array(), $this->events );
		$this->assertSame( array(), $this->options );
		$this->assertArrayHasKey( 'nsw_theme_migrating', $this->transients );
	}

	/** Source: TSD 2.2.1, "Run-once data updates per release ... recorded in the database". */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('A new data update runs on the administrator\'s page load and is recorded next to the earlier ones')]
	public function test_pending_update_runs_and_is_recorded(): void {
		$this->define_time_constants();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		$this->options['nsw_theme_migrations_done'] = array( 'older-update' );
		$this->with_updates(
			array(
				'older-update' => $this->update_named( 'older-update' ),
				'new-update'   => $this->update_named( 'new-update' ),
			)
		);

		$this->runner()();

		$this->assertContains( 'run new-update', $this->events );
		$this->assertNotContains( 'run older-update', $this->events );
		$this->assertSame( array( 'older-update', 'new-update' ), $this->options['nsw_theme_migrations_done'] );
		$this->assertFalse( $this->autoload['nsw_theme_migrations_done'] );
	}

	/** Source: TSD 2.3.2, "Migrations run once". */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('A data update that has already run is not run again')]
	public function test_done_update_not_run_again(): void {
		$this->define_time_constants();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		$this->options['nsw_theme_migrations_done'] = array( 'example-update' );
		$this->with_updates( array( 'example-update' => $this->update_named( 'example-update' ) ) );

		$this->runner()();
		$this->runner()();

		$this->assertNotContains( 'run example-update', $this->events );
		$this->assertNotContains( 'record', $this->events );
		$this->assertSame( array( 'example-update' ), $this->options['nsw_theme_migrations_done'] );
	}

	/** Source: TSD 2.2.1, "2-minute lock"; TSD 2.3.3, transient nsw_theme_migrating, "2 min". */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('While the data updates run, a two-minute lock is held, and it is released afterwards')]
	public function test_lock_held_for_two_minutes_and_released(): void {
		$this->define_time_constants();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		$this->with_updates( array( 'example-update' => $this->update_named( 'example-update' ) ) );

		$this->runner()();

		$this->assertSame(
			array( 'lock nsw_theme_migrating 120', 'run example-update', 'record', 'unlock nsw_theme_migrating' ),
			$this->events
		);
		$this->assertSame( array(), $this->transients );
	}

	/** Source: TSD 2.2.1, "failures logged and retried"; TSD 2.6.2, the theme logs "failed data migrations". */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('A data update that fails is logged and not recorded, and the next update still runs')]
	public function test_failure_logged_and_not_recorded(): void {
		$this->define_time_constants();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		$logged = array();
		Functions\when( 'error_log' )->alias(
			static function ( $message ) use ( &$logged ) {
				$logged[] = $message;
				return true;
			}
		);
		$this->with_updates(
			array(
				'broken-update' => static function () {
					throw new \RuntimeException( 'disk full' );
				},
				'faulty-update' => static function () {
					throw new \Error( 'unexpected value' );
				},
				'next-update'   => $this->update_named( 'next-update' ),
			)
		);

		$this->runner()();

		$this->assertSame(
			array(
				'[nsw-theme] migration "broken-update" failed: disk full',
				'[nsw-theme] migration "faulty-update" failed: unexpected value',
			),
			$logged
		);
		$this->assertContains( 'run next-update', $this->events );
		$this->assertSame( array( 'next-update' ), $this->options['nsw_theme_migrations_done'] );
		$this->assertSame( array(), $this->transients );
	}

	/** Source: TSD 2.2.1, "failures logged and retried". */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('A data update that failed is tried again on the next administrator page load')]
	public function test_failure_retried_on_next_load(): void {
		$this->define_time_constants();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		Functions\when( 'error_log' )->justReturn( true );
		$attempts = 0;
		$this->with_updates(
			array(
				'flaky-update' => function () use ( &$attempts ) {
					if ( 1 === ++$attempts ) {
						throw new \RuntimeException( 'database busy' );
					}
					$this->events[] = 'run flaky-update';
				},
			)
		);

		$this->runner()();
		$this->assertArrayNotHasKey( 'nsw_theme_migrations_done', $this->options );

		$this->runner()();
		$this->assertSame( 2, $attempts );
		$this->assertSame( array( 'flaky-update' ), $this->options['nsw_theme_migrations_done'] );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('A listed data update whose code is not available is not recorded as done')]
	public function test_unavailable_update_not_recorded(): void {
		$this->define_time_constants();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		$this->with_updates(
			array(
				'unavailable-update' => 'nsw_theme_migrate_example_that_does_not_exist',
				'next-update'        => $this->update_named( 'next-update' ),
			)
		);

		$this->runner()();

		$this->assertSame( array( 'next-update' ), $this->options['nsw_theme_migrations_done'] );
	}

	/** Source: TSD 2.6.1, "Data migrations run once on the next administrator wp-admin load"; SDP 5.4, step 9. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('On the first administrator page load after the release, the Services pages are created and the update is recorded')]
	public function test_release_update_runs_on_first_load(): void {
		$this->define_time_constants();
		$this->first_two_updates_only();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		$this->simulate_pages( array(), array( 101, 102 ) );
		$this->simulate_language_plugin();
		$this->simulate_roles( array( 'administrator' => $this->role_with( self::ADMIN_BEFORE ) ) );

		$this->runner()();

		$this->assertSame( array( 'sherbime', 'services' ), array_column( array_column( $this->inserted, 'args' ), 'post_name' ) );
		$this->assertSame( array( array( 'sq' => 101, 'en' => 102 ) ), $this->linked );
		$this->assertSame( array( self::SERVICES_UPDATE, self::ADMIN_RIGHTS_UPDATE ), $this->options['nsw_theme_migrations_done'] );
		$this->assertSame( array(), $this->transients );
	}

	/** Source: TSD 2.6.1, "Data migrations run once on the next administrator wp-admin load"; TSD 2.5.2, Administrator "All content". */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('On the first administrator page load after the release, the administrator role is given the new permissions once and the update is recorded')]
	public function test_admin_rights_given_on_first_load(): void {
		$this->define_time_constants();
		$this->first_two_updates_only();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		// The Services page update ran with an earlier release.
		$this->options['nsw_theme_migrations_done'] = array( self::SERVICES_UPDATE );
		$admin   = $this->role_with( self::ADMIN_BEFORE );
		$officer = $this->role_with( self::OFFICER_BEFORE );
		$this->simulate_roles( array( 'administrator' => $admin, 'agency_officer' => $officer ) );

		$this->runner()();
		$this->runner()();

		$this->assertSame( self::AGENCY_PARTNER_FAQ_RIGHTS, $admin->added );
		$this->assertSame( array(), $officer->added );
		$this->assertSame( array( self::SERVICES_UPDATE, self::ADMIN_RIGHTS_UPDATE ), $this->options['nsw_theme_migrations_done'] );
		$this->assertSame( array(), $this->inserted, 'The Services page update must not run again' );
		$this->assertSame( array(), $this->transients );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('If the site has no administrator role, the administrator permissions update ends without an error and is recorded, so it does not run again')]
	public function test_admin_rights_without_admin_role_recorded(): void {
		$this->define_time_constants();
		$this->first_two_updates_only();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		$this->options['nsw_theme_migrations_done'] = array( self::SERVICES_UPDATE );
		$officer = $this->role_with( self::OFFICER_BEFORE );
		$this->simulate_roles( array( 'agency_officer' => $officer ) );
		$logged = array();
		Functions\when( 'error_log' )->alias(
			static function ( $message ) use ( &$logged ) {
				$logged[] = $message;
				return true;
			}
		);

		$this->runner()();
		$this->runner()();

		$this->assertSame( array(), $logged, 'A missing administrator role is not a failure' );
		$this->assertSame( array( self::SERVICES_UPDATE, self::ADMIN_RIGHTS_UPDATE ), $this->options['nsw_theme_migrations_done'] );
		$this->assertSame( array( 'administrator' ), $this->roles_asked, 'The update must run once and look only for the administrator role' );
		$this->assertSame( array(), $officer->added );
		$this->assertSame( self::OFFICER_BEFORE, $officer->capabilities );
		$this->assertSame( array(), $this->transients );
	}

	/** Source: TSD 2.2.1, data migrations "failures logged and retried"; TSD 2.6.2, the theme logs "failed data migrations". */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('If a Services page cannot be created, the failure is logged and the page is created on the next administrator page load')]
	public function test_services_page_failure_logged_and_retried(): void {
		$this->define_time_constants();
		$this->first_two_updates_only();
		$this->simulate_database();
		$this->signed_in_as_administrator();
		// First load: the Albanian page is created, the English one fails. Second load: it works.
		$this->simulate_pages( array(), array( 101, new \WP_Error( 'db_insert_error', 'Could not insert post into the database.' ), 102 ) );
		$this->simulate_language_plugin();
		$this->simulate_roles( array( 'administrator' => $this->role_with( self::ADMIN_BEFORE ) ) );
		$logged = array();
		Functions\when( 'error_log' )->alias(
			static function ( $message ) use ( &$logged ) {
				$logged[] = $message;
				return true;
			}
		);

		$this->runner()();

		$this->assertNotContains(
			self::SERVICES_UPDATE,
			(array) ( $this->options['nsw_theme_migrations_done'] ?? array() ),
			'The update must stay pending so that it is tried again'
		);
		$this->assertCount( 1, $logged, 'The failure must be logged' );
		$this->assertStringContainsString( '"services"', $logged[0] );
		$this->assertStringContainsString( 'Could not insert post into the database.', $logged[0] );

		$this->runner()();

		$this->assertSame(
			array( 'sherbime', 'services', 'services' ),
			array_column( array_column( $this->inserted, 'args' ), 'post_name' ),
			'The Albanian page must not be created a second time'
		);

		$this->assertSame( array( 101 => 'sq', 102 => 'en' ), $this->languages, 'The English page must be created on the next load' );
		$this->assertSame( array( 'sq' => 101, 'en' => 102 ), end( $this->linked ) );
		// The administrator permissions update succeeds on the first load, the Services page update on the second.
		$this->assertSame( array( self::ADMIN_RIGHTS_UPDATE, self::SERVICES_UPDATE ), $this->options['nsw_theme_migrations_done'] );
	}
}

/** Stand-in for Polylang's PLL_MO: translated texts read from and written to one store. */
final class FakeTranslationStore {

	/** @var array<string, string> what the database holds: English text => Albanian text */
	public static array $stored = array();
	public static int $saves = 0;

	/** @var array<string, string> */
	private array $entries = array();

	public function import_from_db( object $language ): void {
		$this->entries = self::$stored;
	}

	public function export_to_db( object $language ): void {
		self::$stored = $this->entries;
		++self::$saves;
	}

	public function translate( $singular ) {
		return $this->entries[ $singular ] ?? $singular;
	}

	public function make_entry( $original, $translation ): object {
		return (object) array( 'singular' => $original, 'translations' => array( $translation ) );
	}

	public function add_entry( $entry ): bool {
		$this->entries[ $entry->singular ] = $entry->translations[0];
		return true;
	}
}
