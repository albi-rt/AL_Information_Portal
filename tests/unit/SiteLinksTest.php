<?php
/**
 * Unit tests for inc/site-links.php: the Login link of the header, its address under
 * "Settings", "General", the notice shown while the address is missing, and the footer
 * links to the End User Agreements and the privacy notice.
 *
 * WordPress and the language plugin are never loaded: their functions are simulated.
 * Expected behaviour comes from the Information Portal Technical Specification (TSD),
 * sections 2.1.2 and 2.2.3 (header "Login link to the trader application", footer "End
 * User Agreements and privacy notice links").
 */

declare(strict_types=1);

namespace NSW\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestDox;

final class SiteLinksTest extends TestCase {

	private const TRADER    = 'https://app.example.test/sign-in';
	private const TRADER_EN = 'https://app.example.test/en/sign-in';

	private const LEGAL_SLUGS = array( 'kushtet-e-perdorimit', 'njoftimi-i-privatesise', 'end-user-agreements', 'privacy-notice' );

	/** @var array<string, mixed> Stored settings. */
	private array $options = array();

	private string $locale = 'sq';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->options[ $name ] ?? $default );
		Functions\when( 'nsw_theme_current_locale' )->alias( fn() => $this->locale );
		Functions\when( 'nsw_theme_t' )->alias( static fn( $key, $fallback = '' ) => $fallback );
		Functions\when( 'esc_url_raw' )->alias( array( self::class, 'esc_url_raw_like_wordpress' ) );
		Functions\when( 'do_blocks' )->returnArg( 1 );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://nsw.test' . $path );
		$this->pages( array_fill_keys( self::LEGAL_SLUGS, array( 1, 'publish' ) ) );
		if ( function_exists( 'pll_home_url' ) ) {
			Functions\when( 'pll_home_url' )->justReturn( 'https://nsw.test/' );
		}
	}

	/** Refuses other protocols and adds http:// to a bare host name, as WordPress does. */
	public static function esc_url_raw_like_wordpress( $url, $protocols = null ): string {
		$url = str_replace( ' ', '%20', ltrim( (string) $url ) );
		$url = (string) preg_replace( '|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\x80-\xff]|i', '', $url );
		if ( '' === $url ) {
			return '';
		}
		if ( false === strpos( $url, ':' ) && ! in_array( $url[0], array( '/', '#', '?' ), true ) ) {
			$url = 'http://' . $url;
		}
		if ( '/' === $url[0] ) {
			return $url;
		}
		$scheme = strtolower( (string) strstr( $url, ':', true ) );
		return in_array( $scheme, $protocols ?? array( 'http', 'https', 'ftp', 'mailto' ), true ) ? $url : '';
	}

	/** The theme's callbacks on a hook that come from inc/site-links.php. */
	private function run_hook( string $hook ): void {
		$count = 0;
		foreach ( nsw_test_hook_registrations( $hook ) as $reg ) {
			$ref = new \ReflectionFunction( \Closure::fromCallable( $reg['callback'] ) );
			if ( str_ends_with( str_replace( '\\', '/', (string) $ref->getFileName() ), 'inc/site-links.php' ) ) {
				++$count;
				$reg['callback']();
			}
		}
		$this->assertGreaterThan( 0, $count, "inc/site-links.php has nothing on $hook" );
	}

	private function notice_on( string $screen, bool $administrator = true ): string {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => $administrator && 'manage_options' === $cap );
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => $screen ) );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://nsw.test/wp-admin/' . $path );
		ob_start();
		$this->run_hook( 'admin_notices' );
		return (string) ob_get_clean();
	}

	/* -------------------------------------------------------------- login address */

	/** Source: TSD 2.2.3, Header: "the Login link to the trader application". */
	#[TestDox('The Login address is the one entered in the settings, in both languages')]
	public function test_address_from_settings(): void {
		$this->options['nsw_theme_login_url'] = self::TRADER;

		$this->assertSame( self::TRADER, nsw_theme_login_url( 'sq' ) );
		$this->assertSame( self::TRADER, nsw_theme_login_url( 'en' ) );
	}

	/** Source: test case TC-UI-041, "a separate address for English pages". */
	#[TestDox('English pages can have their own Login address')]
	public function test_english_address(): void {
		$this->options = array( 'nsw_theme_login_url' => self::TRADER, 'nsw_theme_login_url_en' => self::TRADER_EN );

		$this->assertSame( self::TRADER, nsw_theme_login_url( 'sq' ) );
		$this->assertSame( self::TRADER_EN, nsw_theme_login_url( 'en' ) );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('An address set in wp-config.php comes before the one in the settings')]
	public function test_address_from_configuration(): void {
		$this->options = array( 'nsw_theme_login_url' => 'https://old.example.test/', 'nsw_theme_login_url_en' => 'https://old.example.test/en/' );
		define( 'NSW_THEME_LOGIN_URL', self::TRADER );
		$this->assertSame( self::TRADER, nsw_theme_login_url( 'sq' ) );

		define( 'NSW_THEME_LOGIN_URL_EN', self::TRADER_EN );
		$this->assertSame( self::TRADER_EN, nsw_theme_login_url( 'en' ) );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('Without an address there is no guess: the address is empty')]
	public function test_no_address(): void {
		$this->assertSame( '', nsw_theme_login_url( 'sq' ) );
		$this->assertSame( '', nsw_theme_login_url( 'en' ) );
	}

	/** Addresses typed in the settings and what is kept of them. */
	public static function typed_addresses(): array {
		return array(
			'https'          => array( ' https://app.example.test/sign-in ', 'https://app.example.test/sign-in' ),
			'with a query'   => array( 'https://app.example.test/?lang=sq&a=1', 'https://app.example.test/?lang=sq&a=1' ),
			'http'           => array( 'http://10.0.0.5:8080/login', 'http://10.0.0.5:8080/login' ),
			'script'         => array( 'javascript:alert(1)', '' ),
			'other protocol' => array( 'ftp://app.example.test/', '' ),
			'path only'      => array( '/wp-login.php', '' ),
			'other host'     => array( '//app.example.test/', '' ),
			'no host'        => array( 'https://', '' ),
			'empty'          => array( '', '' ),
			'a list'         => array( array( 'https://app.example.test/' ), '' ),
			'nothing'        => array( null, '' ),
		);
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[DataProvider( 'typed_addresses' )]
	#[TestDox('Only a full http or https address is accepted: $_dataName')]
	public function test_clean_address( $typed, string $kept ): void {
		$this->assertSame( $kept, nsw_theme_clean_login_url( $typed ) );
	}

	/* ----------------------------------------------------------------- login link */

	/** Source: TSD 2.2.3, Header; test case TC-UI-041, "no query parameters with data from the website". */
	#[TestDox('The Login button leads to the address exactly as entered, with nothing added')]
	public function test_login_link(): void {
		$this->options['nsw_theme_login_url'] = self::TRADER;

		$html = nsw_theme_block_login_link();

		$this->assertSame( 1, substr_count( $html, '<a ' ) );
		$this->assertStringContainsString(
			'<div class="wp-block-button site-header__login is-style-fill"><a class="wp-block-button__link wp-element-button" href="' . self::TRADER . '">Login</a></div>',
			$html
		);
	}

	/** Source: TSD 2.2.2, interface texts per language. */
	#[TestDox('On English pages the Login button uses the English address, and its text comes from the translations')]
	public function test_login_link_language(): void {
		$this->options = array( 'nsw_theme_login_url' => self::TRADER, 'nsw_theme_login_url_en' => self::TRADER_EN );
		$this->locale  = 'en';
		$this->assertStringContainsString( 'href="' . self::TRADER_EN . '">Login</a>', nsw_theme_block_login_link() );

		$this->locale = 'sq';
		Functions\when( 'nsw_theme_t' )->alias( static fn( $key ) => 'common.login' === $key ? 'Hyr <b>' : '' );
		$this->assertStringContainsString( 'href="' . self::TRADER . '">Hyr &lt;b&gt;</a>', nsw_theme_block_login_link() );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('Without an address the page has no Login button')]
	public function test_login_link_without_address(): void {
		$this->assertSame( '', nsw_theme_block_login_link() );
	}

	/* ------------------------------------------------------------------- settings */

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('The General settings screen has a field for the Login address and one for the English address')]
	public function test_settings_fields(): void {
		$settings = array();
		$fields   = array();
		Functions\when( 'register_setting' )->alias(
			static function ( $group, $name, $args ) use ( &$settings ) {
				$settings[ $name ] = array( $group, $args['type'], is_callable( $args['sanitize_callback'] ) );
			}
		);
		Functions\when( 'add_settings_field' )->alias(
			static function ( $id, $title, $callback, $page, $section = 'default', $args = array() ) use ( &$fields ) {
				$fields[ $id ] = array( $page, $callback, $args );
			}
		);

		$this->run_hook( 'admin_init' );

		$this->assertSame(
			array(
				'nsw_theme_login_url'    => array( 'general', 'string', true ),
				'nsw_theme_login_url_en' => array( 'general', 'string', true ),
			),
			$settings
		);
		$this->assertSame( array( 'nsw_theme_login_url', 'nsw_theme_login_url_en' ), array_keys( $fields ) );

		$this->options['nsw_theme_login_url'] = 'https://app.example.test/?a="b"';
		list( $page, $callback, $args )       = $fields['nsw_theme_login_url'];
		ob_start();
		$callback( $args );
		$html = (string) ob_get_clean();

		$this->assertSame( 'general', $page );
		$this->assertSame( 'nsw_theme_login_url', $args['label_for'] );
		$this->assertStringContainsString( 'type="url"', $html );
		$this->assertStringContainsString( 'id="nsw_theme_login_url"', $html );
		$this->assertStringContainsString( 'name="nsw_theme_login_url"', $html );
		$this->assertStringContainsString( 'value="https://app.example.test/?a=&quot;b&quot;"', $html );
		$this->assertStringNotContainsString( 'readonly', $html );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	#[TestDox('When wp-config.php sets the address, the field cannot be changed and says so')]
	public function test_settings_field_with_configuration(): void {
		define( 'NSW_THEME_LOGIN_URL', self::TRADER );
		ob_start();
		nsw_theme_login_url_field( array( 'label_for' => 'nsw_theme_login_url' ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( ' readonly', $html );
		$this->assertStringContainsString( 'NSW_THEME_LOGIN_URL', $html );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('A wrong address is refused with a message and the stored one is kept; an empty field removes it')]
	public function test_saving_the_address(): void {
		$this->options['nsw_theme_login_url'] = self::TRADER;
		$errors                               = array();
		Functions\when( 'add_settings_error' )->alias(
			static function ( $setting, $code, $message ) use ( &$errors ) {
				$errors[] = $setting;
			}
		);

		$this->assertSame( self::TRADER_EN, nsw_theme_sanitize_login_url( self::TRADER_EN, 'nsw_theme_login_url' ) );
		$this->assertSame( '', nsw_theme_sanitize_login_url( ' ', 'nsw_theme_login_url' ) );
		$this->assertSame( array(), $errors );

		$this->assertSame( self::TRADER, nsw_theme_sanitize_login_url( 'javascript:alert(1)', 'nsw_theme_login_url' ) );
		$this->assertSame( array( 'nsw_theme_login_url' ), $errors );
	}

	/* --------------------------------------------------------------------- notice */

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('Administrators see on the Dashboard and the General settings screen that the Login address is missing')]
	public function test_notice(): void {
		foreach ( array( 'dashboard', 'options-general' ) as $screen ) {
			$html = $this->notice_on( $screen );
			$this->assertStringContainsString( 'notice notice-warning', $html, $screen );
			$this->assertStringContainsString( 'https://nsw.test/wp-admin/options-general.php#nsw_theme_login_url', $html, $screen );
		}
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('There is no notice on other screens, for other users, or once the address is set')]
	public function test_no_notice(): void {
		$this->assertSame( '', $this->notice_on( 'edit-post' ) );
		$this->assertSame( '', $this->notice_on( 'dashboard', false ) );

		$this->options['nsw_theme_login_url'] = self::TRADER;
		$this->assertSame( '', $this->notice_on( 'dashboard' ) );
	}

	/** Source: TSD 2.2.3, Footer: "End User Agreements and privacy notice links"; the notice itself is theme behaviour. */
	#[TestDox('Administrators see which legal pages are missing, with the title and the address each one needs')]
	public function test_legal_pages_notice(): void {
		$this->options['nsw_theme_login_url'] = self::TRADER;
		$this->pages( array( 'kushtet-e-perdorimit' => array( 1, 'draft' ), 'end-user-agreements' => array( 3, 'publish' ) ) );
		Functions\when( 'pll_home_url' )->alias( static fn( $lang ) => 'en' === $lang ? 'https://nsw.test/en/' : 'https://nsw.test/' );

		foreach ( array( 'dashboard', 'options-general' ) as $screen ) {
			$html = $this->notice_on( $screen );
			$this->assertSame( 1, substr_count( $html, 'notice notice-warning' ), $screen );
			$this->assertSame( 3, substr_count( $html, '<li>' ), $screen );
			$this->assertStringContainsString( '<li>Kushtet e përdorimit (Albanian): <code>https://nsw.test/kushtet-e-perdorimit/</code></li>', $html );
			$this->assertStringContainsString( '<li>Njoftimi i privatësisë (Albanian): <code>https://nsw.test/njoftimi-i-privatesise/</code></li>', $html );
			$this->assertStringContainsString( '<li>Privacy notice (English): <code>https://nsw.test/en/privacy-notice/</code></li>', $html );
			$this->assertStringContainsString( 'https://nsw.test/wp-admin/post-new.php?post_type=page', $html );
		}
		$this->assertSame( '', $this->notice_on( 'edit-page' ) );
		$this->assertSame( '', $this->notice_on( 'dashboard', false ) );
	}

	/** Source: TSD 2.2.3, Footer; TSD 2.2.2, "Interface texts: English source in the theme, translated in Polylang". */
	#[TestDox('The title of each legal page is its footer text in that language and gives the address the footer looks for')]
	public function test_legal_titles_labels_and_addresses_agree(): void {
		$english  = require NSW_TEST_THEME_DIR . 'languages/content-en.php';
		$albanian = require NSW_TEST_THEME_DIR . 'languages/seed-sq.php';
		$labels   = array(
			'end-user-agreements' => $english['footer']['endUserAgreements'],
			'privacy-notice'      => $english['footer']['privacyNotice'],
		);
		$titles = nsw_theme_legal_page_titles();

		$this->assertSame( array_keys( $labels ), array_keys( $titles ) );
		foreach ( $labels as $key => $label ) {
			$this->assertSame( array( 'sq' => $albanian[ $label ], 'en' => $label ), $titles[ $key ] );
			foreach ( $titles[ $key ] as $locale => $title ) {
				// What sanitize_title() of WordPress does with these letters.
				$slug = str_replace( ' ', '-', strtolower( str_replace( 'ë', 'e', $title ) ) );
				$this->assertSame( $slug, nsw_theme_path_slugs()[ $key ][ $locale ] );
			}
		}
		$this->assertSame( 'Kushtet e përdorimit', $titles['end-user-agreements']['sq'] );
		$this->assertSame( 'Njoftimi i privatësisë', $titles['privacy-notice']['sq'] );
	}

	/* ---------------------------------------------------------------- legal links */

	/** Pages found by their address: slug => [id, status]. */
	private function pages( array $pages ): void {
		Functions\when( 'get_page_by_path' )->alias(
			static fn( $slug ) => isset( $pages[ $slug ] )
				? new \WP_Post( array( 'ID' => $pages[ $slug ][0], 'post_name' => $slug, 'post_status' => $pages[ $slug ][1], 'post_type' => 'page' ) )
				: null
		);
		Functions\when( 'get_permalink' )->alias( static fn( $page ) => 'https://nsw.test/p/' . $page->post_name . '/' );
	}

	/** Source: TSD 2.2.3, Footer: "End User Agreements and privacy notice links". */
	#[TestDox('The footer links to the published End User Agreements and privacy notice of the page language')]
	public function test_legal_links(): void {
		$this->pages(
			array(
				'kushtet-e-perdorimit'   => array( 1, 'publish' ),
				'njoftimi-i-privatesise' => array( 2, 'publish' ),
				'end-user-agreements'    => array( 3, 'publish' ),
				'privacy-notice'         => array( 4, 'publish' ),
			)
		);

		$this->assertSame(
			'<ul class="site-footer__legal">'
			. '<li><a href="https://nsw.test/p/kushtet-e-perdorimit/">End User Agreements</a></li>'
			. '<li><a href="https://nsw.test/p/njoftimi-i-privatesise/">Privacy notice</a></li>'
			. '</ul>',
			nsw_theme_block_legal_links()
		);

		$this->locale = 'en';
		$html         = nsw_theme_block_legal_links();
		$this->assertStringContainsString( 'href="https://nsw.test/p/end-user-agreements/"', $html );
		$this->assertStringContainsString( 'href="https://nsw.test/p/privacy-notice/"', $html );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('A page that is missing or not published has no footer link')]
	public function test_legal_links_unpublished(): void {
		$this->pages( array( 'kushtet-e-perdorimit' => array( 1, 'draft' ), 'njoftimi-i-privatesise' => array( 2, 'publish' ) ) );
		$html = nsw_theme_block_legal_links();
		$this->assertStringNotContainsString( 'kushtet-e-perdorimit', $html );
		$this->assertStringContainsString( 'njoftimi-i-privatesise', $html );

		$this->pages( array( 'kushtet-e-perdorimit' => array( 1, 'private' ) ) );
		$this->assertSame( '', nsw_theme_block_legal_links() );
	}

	/** Source: TSD 2.2.2, interface texts per language. */
	#[TestDox('The texts of the footer links come from the translations')]
	public function test_legal_links_translated(): void {
		$this->pages( array( 'kushtet-e-perdorimit' => array( 1, 'publish' ), 'njoftimi-i-privatesise' => array( 2, 'publish' ) ) );
		Functions\when( 'nsw_theme_t' )->alias(
			static fn( $key ) => array( 'footer.endUserAgreements' => 'Kushtet & <b>', 'footer.privacyNotice' => 'Njoftimi i privatësisë' )[ $key ]
		);

		$html = nsw_theme_block_legal_links();

		$this->assertStringContainsString( '>Kushtet &amp; &lt;b&gt;</a>', $html );
		$this->assertStringContainsString( '>Njoftimi i privatësisë</a>', $html );
	}
}
