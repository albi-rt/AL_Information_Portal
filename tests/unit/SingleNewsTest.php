<?php
/**
 * Unit tests for template-parts/single-news.php: the author line of a news article.
 *
 * WordPress is not running: the item and its related articles are simulated.
 *
 * Expected behaviour comes from the Information Portal Technical Specification (TSD),
 * section 2.5.2: "User accounts are not public".
 */

declare(strict_types=1);

namespace NSW\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestDox;

// Separate processes: the WP_Query stand-in must not reach the other test files.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class SingleNewsTest extends TestCase {

	/** The article page of a news item with this author text, as HTML. */
	private function article( string $author_text ): string {
		if ( ! class_exists( 'WP_Query', false ) ) {
			class_alias(
				get_class(
					new class() {
						public function __construct( array $args = array() ) {}
						public function have_posts(): bool {
							return false;
						}
					}
				),
				'WP_Query'
			);
		}
		Functions\when( 'get_the_ID' )->justReturn( 205 );
		Functions\when( 'get_the_terms' )->justReturn( false );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key = '', $single = false ) => '_nsw_theme_author_text' === $key ? $author_text : '' );
		Functions\when( 'get_bloginfo' )->alias( static fn( $show = '' ) => 'name' === $show ? 'NSW Albania' : '' );
		// Whatever WordPress gives for the account must not be shown.
		foreach ( array( 'get_the_author', 'get_the_author_meta' ) as $function ) {
			Functions\when( $function )->justReturn( 'officer_login' );
		}
		Functions\when( 'get_the_date' )->justReturn( '24/12/2026' );
		Functions\when( 'nsw_theme_path_url' )->alias( static fn( $path ) => 'https://nsw.test/en/' . $path . '/' );
		Functions\when( 'nsw_theme_t' )->alias( static fn( $key, $text = '' ) => $text );
		Functions\when( 'has_post_thumbnail' )->justReturn( false );
		foreach ( array( 'post_class', 'the_title', 'the_content' ) as $function ) {
			Functions\when( $function )->justReturn( null );
		}
		ob_start();
		require NSW_TEST_THEME_DIR . 'template-parts/single-news.php';
		return (string) ob_get_clean();
	}

	#[TestDox( 'TSD 2.5.2: a news article without an author text names the website, never the account' )]
	public function test_site_name_instead_of_account(): void {
		$html = $this->article( '' );
		$this->assertStringNotContainsString( 'officer_login', $html );
		$this->assertStringContainsString( 'NSW Albania', $html );
	}

	#[TestDox( 'A news article shows its author text' )]
	public function test_author_text_shown(): void {
		$html = $this->article( 'Press office' );
		$this->assertStringContainsString( 'Press office', $html );
		$this->assertStringNotContainsString( 'NSW Albania', $html );
		$this->assertStringNotContainsString( 'officer_login', $html );
	}
}
