<?php
/**
 * Unit tests for inc/hardening.php: what visitors may not see, and which accounts are
 * content API accounts.
 *
 * Visitors get no user accounts: not from the REST user addresses, the author pages, the
 * users sitemap, the oEmbed answer or the feeds. An administrator marks a content API
 * account with a checkbox on the user screens; a one-time migration marks the accounts
 * that already work as one. WordPress is not running: requests, users and saved values
 * are simulated in each test.
 *
 * Expected behaviour comes from the Information Portal Technical Specification (TSD),
 * sections 2.5.1 (sign-in), 2.5.2 (authorisation) and 2.5.3 (production hardening).
 */

declare(strict_types=1);

namespace NSW\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

final class HardeningTest extends TestCase {

	private array $saved_post = array();

	/** @var array<int, array<int, mixed>> user values written: [action, id, key, value?] */
	private array $writes = array();

	protected function setUp(): void {
		parent::setUp();
		$this->saved_post = $_POST;
		$this->writes     = array();
	}

	protected function tearDown(): void {
		$_POST = $this->saved_post;
		parent::tearDown();
	}

	/* ------------------------------------------------------------------ helpers */

	/** The registration inc/hardening.php made on a hook. */
	private function registration( string $hook ): array {
		foreach ( nsw_test_hook_registrations( $hook ) as $reg ) {
			$file = (string) ( new \ReflectionFunction( \Closure::fromCallable( $reg['callback'] ) ) )->getFileName();
			if ( str_ends_with( $file, '/inc/hardening.php' ) ) {
				return $reg;
			}
		}
		$this->fail( "inc/hardening.php registers nothing on $hook." );
	}

	/** Runs the theme's callback on a hook with as many values as it asked for. */
	private function run_hook( string $hook, mixed ...$args ): mixed {
		$reg = $this->registration( $hook );
		return ( $reg['callback'] )( ...array_slice( $args, 0, $reg['accepted_args'] ) );
	}

	/** The answer of the REST check before a request is handled (null: WordPress goes on). */
	private function rest_answer( string $route, bool $signed_in, string $method = 'GET' ): mixed {
		Functions\when( 'is_user_logged_in' )->justReturn( $signed_in );
		return $this->run_hook( 'rest_pre_dispatch', null, new \stdClass(), new \WP_REST_Request( $method, $route ) );
	}

	/** What is left of the query of a public page after the author page check. */
	private function query_after_check( array $query_vars, bool $admin = false ): array {
		Functions\when( 'is_admin' )->justReturn( $admin );
		Functions\when( 'remove_action' )->justReturn( true );
		$wp = (object) array( 'query_vars' => $query_vars );
		$this->run_hook( 'parse_request', $wp );
		return $wp->query_vars;
	}

	/** Records every user value saved, with the form token and the input cleaning simulated. */
	private function given_user_form( bool $may_manage_users = true ): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => $may_manage_users && 'edit_users' === $cap );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => 'token-' . $action === $nonce );
		Functions\when( 'wp_nonce_field' )->alias(
			static function ( $action, $name ) {
				echo '<input type="hidden" name="' . $name . '" value="token-' . $action . '" />';
			}
		);
		Functions\when( 'checked' )->alias(
			static function ( $checked, $current = true ) {
				echo (string) $checked === (string) $current ? " checked='checked'" : '';
			}
		);
		$this->record_user_writes();
	}

	private function record_user_writes(): void {
		Functions\when( 'update_user_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->writes[] = array( 'set', (int) $id, $key, $value );
				return true;
			}
		);
		Functions\when( 'delete_user_meta' )->alias(
			function ( $id, $key ) {
				$this->writes[] = array( 'delete', (int) $id, $key );
				return true;
			}
		);
	}

	private function user( int $id ): \WP_User {
		return new \WP_User( array( 'ID' => $id, 'user_login' => 'example-' . $id, 'roles' => array( 'agency_officer' ) ) );
	}

	/* ------------------------------------------------------- REST user addresses */

	public static function user_routes(): array {
		return array(
			'list'                  => array( '/wp/v2/users' ),
			'one user'              => array( '/wp/v2/users/1' ),
			'own account'           => array( '/wp/v2/users/me' ),
			'application passwords' => array( '/wp/v2/users/1/application-passwords' ),
			'capital letters'       => array( '/WP/v2/Users/1' ),
		);
	}

	/** Source: TSD 2.5.2, "User accounts are not public: REST user endpoints require sign-in". */
	#[DataProvider( 'user_routes' )]
	#[TestDox('A visitor who is not signed in gets status 401 from the REST user address $route')]
	public function test_user_route_refused_for_visitor( string $route ): void {
		foreach ( array( 'GET', 'HEAD', 'OPTIONS', 'POST' ) as $method ) {
			$answer = $this->rest_answer( $route, false, $method );

			$this->assertInstanceOf( \WP_Error::class, $answer, $method );
			$this->assertSame( array( 'status' => 401 ), $answer->get_error_data(), $method );
		}
	}

	/** Source: TSD 2.5.2, "REST user endpoints require sign-in". */
	#[DataProvider( 'user_routes' )]
	#[TestDox('For a signed-in user WordPress itself decides about the REST user address $route')]
	public function test_user_route_left_to_wordpress_when_signed_in( string $route ): void {
		$this->assertNull( $this->rest_answer( $route, true ) );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('Other REST addresses stay open to visitors')]
	public function test_other_routes_stay_public(): void {
		foreach ( array( '/', '/wp/v2/posts', '/wp/v2/posts/12', '/wp/v2/users-guide', '/nsw-theme/v1/contact' ) as $route ) {
			$this->assertNull( $this->rest_answer( $route, false ), $route );
		}
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('An answer another part of the site already gave for another address is kept')]
	public function test_earlier_rest_answer_kept(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$this->assertSame(
			'earlier',
			$this->run_hook( 'rest_pre_dispatch', 'earlier', new \stdClass(), new \WP_REST_Request( 'GET', '/wp/v2/posts' ) )
		);
	}

	/* ------------------------------------------------------------- author pages */

	/** Source: TSD 2.5.2, "author archives ... are off". */
	#[TestDox('An author page, by number or by name, is the "page not found" page of the same language')]
	public function test_author_page_is_not_found(): void {
		$this->assertSame( array( 'error' => '404' ), $this->query_after_check( array( 'author' => '1' ) ) );
		$this->assertSame( array( 'error' => '404' ), $this->query_after_check( array( 'author_name' => 'example' ) ) );
		$this->assertSame( array( 'error' => '404' ), $this->query_after_check( array( 'author' => array( '1' ) ) ) );
		$this->assertSame(
			array( 'lang' => 'en', 'error' => '404' ),
			$this->query_after_check( array( 'lang' => 'en', 'author_name' => 'example', 'feed' => 'feed', 'paged' => '2' ) )
		);
	}

	/** Source: TSD 2.5.2, "author archives ... are off". */
	#[TestDox('WordPress does not redirect an author page to an address with the account name')]
	public function test_author_page_not_redirected(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\expect( 'remove_action' )->once()->with( 'template_redirect', 'redirect_canonical' );

		$this->run_hook( 'parse_request', (object) array( 'query_vars' => array( 'author' => '1' ) ) );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('Other pages, and an empty author in the address, are left alone')]
	public function test_other_pages_left_alone(): void {
		foreach ( array( array(), array( 'pagename' => 'kontakt' ), array( 'name' => 'x', 'author' => '', 'author_name' => '' ) ) as $vars ) {
			$this->assertSame( $vars, $this->query_after_check( $vars ) );
		}
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('The lists in wp-admin can still be filtered by author')]
	public function test_admin_author_filter_kept(): void {
		$this->assertSame( array( 'author' => '1' ), $this->query_after_check( array( 'author' => '1' ), true ) );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('The author page check runs after WordPress has answered REST requests, whose own author filter it must not touch')]
	public function test_author_check_runs_after_rest(): void {
		$this->assertGreaterThan( 10, $this->registration( 'parse_request' )['priority'] );
	}

	/* ----------------------------------------------------- sitemap, oEmbed, feeds */

	/** Source: TSD 2.5.2, "the users sitemap [is] off". */
	#[TestDox('The sitemap has no users part, and keeps its other parts')]
	public function test_no_users_sitemap(): void {
		$provider = new \stdClass();
		$this->assertFalse( $this->run_hook( 'wp_sitemaps_add_provider', $provider, 'users' ) );
		$this->assertSame( $provider, $this->run_hook( 'wp_sitemaps_add_provider', $provider, 'posts' ) );
		$this->assertSame( $provider, $this->run_hook( 'wp_sitemaps_add_provider', $provider, 'taxonomies' ) );
	}

	/** Source: TSD 2.5.2, "User accounts are not public". */
	#[TestDox('The oEmbed answer for an item does not name its author')]
	public function test_oembed_without_author(): void {
		$this->assertSame(
			array( 'version' => '1.0', 'title' => 'Hello' ),
			$this->run_hook(
				'oembed_response_data',
				array( 'version' => '1.0', 'author_name' => 'example', 'author_url' => 'https://nsw.test/author/example/', 'title' => 'Hello' )
			)
		);
	}

	/** Source: TSD 2.5.2, "User accounts are not public". */
	#[TestDox('The feeds give the site name as the author, and other pages keep the author')]
	public function test_feed_author_is_site_name(): void {
		Functions\when( 'get_bloginfo' )->alias( static fn( $show = '' ) => 'name' === $show ? 'NSW Albania' : '' );

		Functions\when( 'is_feed' )->justReturn( true );
		$this->assertSame( 'NSW Albania', $this->run_hook( 'the_author', 'example' ) );
		Functions\when( 'is_feed' )->justReturn( false );
		$this->assertSame( 'example', $this->run_hook( 'the_author', 'example' ) );
	}

	/* -------------------------------------------------- the content API checkbox */

	/** Source: TSD 2.5.1, "only these accounts can have one". */
	#[TestDox('The "Content API account" checkbox is on the edit user and add user screens and not on a user\'s own profile')]
	public function test_checkbox_screens(): void {
		$on = static fn( string $hook ) => array_column( nsw_test_hook_registrations( $hook ), 'callback' );

		foreach ( array( 'edit_user_profile', 'user_new_form' ) as $screen ) {
			$this->assertContains( 'nsw_render_content_api_field', $on( $screen ), $screen );
		}
		foreach ( array( 'edit_user_profile_update', 'user_register' ) as $save ) {
			$this->assertContains( 'nsw_save_content_api_field', $on( $save ), $save );
		}
		$this->assertNotContains( 'nsw_render_content_api_field', $on( 'show_user_profile' ) );
		$this->assertNotContains( 'nsw_save_content_api_field', $on( 'personal_options_update' ) );
	}

	/** Source: TSD 2.5.1. */
	#[TestDox('An administrator sees whether an account is a content API account')]
	public function test_checkbox_shows_current_state(): void {
		$this->given_user_form();
		Functions\when( 'get_user_meta' )->alias( static fn( $id, $key = '', $single = false ) => ( 12 === (int) $id && '_nsw_content_api' === $key ) ? '1' : '' );
		$html = array();
		foreach ( array( 'marked' => $this->user( 12 ), 'other' => $this->user( 13 ), 'new' => 'add-new-user' ) as $label => $context ) {
			ob_start();
			nsw_render_content_api_field( $context );
			$html[ $label ] = (string) ob_get_clean();
			$this->assertStringContainsString( 'type="checkbox" id="nsw_content_api" name="nsw_content_api" value="1"', $html[ $label ], $label );
			$this->assertStringContainsString( 'name="nsw_content_api_nonce" value="token-nsw_content_api"', $html[ $label ], $label );
		}

		$this->assertStringContainsString( "checked='checked'", $html['marked'] );
		$this->assertStringNotContainsString( "checked='checked'", $html['other'] );
		$this->assertStringNotContainsString( "checked='checked'", $html['new'] );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('The checkbox is not shown to a user who may not manage users, nor when an existing user is added to a site of a network')]
	public function test_checkbox_hidden(): void {
		$this->expectOutputString( '' );
		$this->given_user_form( false );
		nsw_render_content_api_field( $this->user( 12 ) );
		$this->given_user_form();
		nsw_render_content_api_field( 'add-existing-user' );
	}

	/** Source: TSD 2.5.1. */
	#[TestDox('An administrator can mark an account as a content API account and take the mark away')]
	public function test_admin_sets_and_clears_mark(): void {
		$this->given_user_form();
		$_POST['nsw_content_api_nonce'] = 'token-nsw_content_api';
		$_POST['nsw_content_api']       = '1';
		nsw_save_content_api_field( 12 );
		unset( $_POST['nsw_content_api'] );
		nsw_save_content_api_field( 12 );

		$this->assertSame( array( array( 'set', 12, '_nsw_content_api', '1' ), array( 'delete', 12, '_nsw_content_api' ) ), $this->writes );
	}

	/** Source: TSD 2.5.1, "only these accounts can have one"; 2.5.2. */
	#[TestDox('The mark is not changed by a user who may not manage users, on one\'s own account, or without a valid form token')]
	public function test_mark_not_changed_without_right_or_token(): void {
		$_POST['nsw_content_api_nonce'] = 'token-nsw_content_api';
		$_POST['nsw_content_api']       = '1';
		$this->given_user_form( false );
		nsw_save_content_api_field( 12 );

		$this->given_user_form();
		nsw_save_content_api_field( 1 ); // The signed-in user's own account.

		$_POST['nsw_content_api_nonce'] = 'token-nsw_user_agency'; // The token of another form.
		nsw_save_content_api_field( 12 );
		unset( $_POST['nsw_content_api_nonce'] );
		nsw_save_content_api_field( 12 );

		$this->assertSame( array(), $this->writes );
	}

	/** Source: TSD 2.5.1, "only these accounts can have one"; 2.5.2, administrators manage users. */
	#[TestDox('The Users list shows administrators which accounts are content API accounts')]
	public function test_users_list_column(): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'edit_users' === $cap );
		Functions\when( 'get_user_meta' )->alias( static fn( $id, $key = '', $single = false ) => ( 12 === (int) $id && '_nsw_content_api' === $key ) ? '1' : '' );

		$this->assertSame( array( 'username' => 'Username', 'nsw_content_api' => 'Content API' ), $this->run_hook( 'manage_users_columns', array( 'username' => 'Username' ) ) );
		$this->assertSame( 'Yes', $this->run_hook( 'manage_users_custom_column', '', 'nsw_content_api', 12 ) );
		$this->assertSame( '', $this->run_hook( 'manage_users_custom_column', '', 'nsw_content_api', 13 ) );
		$this->assertSame( 'other', $this->run_hook( 'manage_users_custom_column', 'other', 'other_column', 12 ), 'The column of another plugin.' );
	}

	/** Source: TSD 2.5.2. */
	#[TestDox('A user who may see the Users list but not manage users does not get the column')]
	public function test_users_list_column_administrators_only(): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'list_users' === $cap );
		$this->assertSame( array( 'username' => 'Username' ), $this->run_hook( 'manage_users_columns', array( 'username' => 'Username' ) ) );
	}

	/* ------------------------------------------------------------ the migration */

	/** Source: TSD 2.5.1, "Content API accounts send an Application Password ... only these accounts can have one". */
	#[TestDox('The update marks only the accounts that hold an Application Password and have the rights of a content API account')]
	public function test_migration_marks_working_accounts_only(): void {
		$users = array( 5 => $this->user( 5 ), 6 => $this->user( 6 ), 7 => $this->user( 7 ) );
		Functions\when( 'get_users' )->alias(
			function ( array $args ) use ( $users ) {
				$this->assertSame( '_application_passwords', $args['meta_key'] );
				$this->assertSame( 'EXISTS', $args['meta_compare'] );
				return array_values( $users );
			}
		);
		$passwords = array( 5 => array( array( 'name' => 'x' ) ), 6 => array(), 7 => array( array( 'name' => 'y' ) ) );
		Functions\when( 'get_user_meta' )->alias( static fn( $id, $key = '', $single = false ) => '_application_passwords' === $key ? $passwords[ $id ] : '' );
		// 5: a calling system. 6: every password was revoked. 7: lacks the rights.
		Functions\when( 'nsw_rest_has_content_api_rights' )->alias( static fn( $user ) => 7 !== $user->ID );
		$this->record_user_writes();

		nsw_theme_migrate_mark_content_api_accounts();
		$this->assertSame( array( array( 'set', 5, '_nsw_content_api', '1' ) ), $this->writes );

		nsw_theme_migrate_mark_content_api_accounts();
		$this->assertSame( $this->writes[0], $this->writes[1], 'A second run changes nothing else.' );
	}
}
