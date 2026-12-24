<?php
/**
 * Unit tests for inc/visible-until.php: the task that takes service guides and
 * documents off the public website after their "Visible until" date.
 *
 * The file plans an hourly task and, when the task runs, returns every published
 * service guide and document whose last visible day has passed to draft.
 *
 * WordPress is not running: the plan, the database query and the status change are
 * simulated and recorded. Expected behaviour comes from the Information Portal
 * Technical Specification (TSD), sections 2.1, 2.2.2 and 2.3.3.
 */

declare(strict_types=1);

namespace NSW\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\TestDox;

final class VisibleUntilTest extends TestCase {

	private const HOOK = 'nsw_theme_unpublish_expired';

	/** @var array<int, array<string, mixed>> queries made */
	private array $queries = array();

	/** @var array<int, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> database updates */
	private array $updates = array();

	/** @var array<int, array{0: string, 1: string, 2: int, 3: string}> new status, old status, item, status on the item */
	private array $transitions = array();

	/** @var array<int, int> items whose cached copy was cleared */
	private array $cleaned = array();

	/** @var mixed */
	private $wpdb_before;

	private string $log = '';

	private string $log_setting = '';

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb_before = $GLOBALS['wpdb'] ?? null;
		$this->log         = (string) tempnam( sys_get_temp_dir(), 'nsw' );
		$this->log_setting = (string) ini_set( 'error_log', $this->log );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->log_setting );
		unlink( $this->log );
		$GLOBALS['wpdb'] = $this->wpdb_before;
		parent::tearDown();
	}

	/** Runs the steps this file registered on a hook. */
	private function run_hook( string $hook ): void {
		$found = 0;
		foreach ( nsw_test_hook_registrations( $hook ) as $reg ) {
			$file = (string) ( new \ReflectionFunction( \Closure::fromCallable( $reg['callback'] ) ) )->getFileName();
			if ( str_ends_with( $file, '/inc/visible-until.php' ) ) {
				( $reg['callback'] )();
				++$found;
			}
		}
		$this->assertSame( 1, $found, "Expected one step on $hook." );
	}

	/**
	 * The database returns these items for any query, and the updates are recorded.
	 *
	 * @param array<int, string> $dates  item => stored Visible until value
	 * @param array<int, mixed>  $result item => result of its update (1 when not given)
	 * @param array<int, string> $mime   item => MIME type field (pending revisions have one)
	 */
	private function given_items( array $dates, array $result = array(), array $mime = array() ): void {
		Functions\when( 'wp_date' )->alias( static fn( $format ) => 'Y-m-d' === $format ? '2026-12-24' : 'wrong format' );
		Functions\when( 'get_posts' )->alias(
			function ( $args ) use ( $dates ) {
				$this->queries[] = $args;
				return array_keys( $dates );
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key, $single ) => '_nsw_theme_visible_until' === $key && $single ? $dates[ $id ] : 'wrong field'
		);
		Functions\when( 'get_post_mime_type' )->alias( static fn( $id ) => $mime[ $id ] ?? '' );
		Functions\when( 'get_post' )->alias( static fn( $id ) => new \WP_Post( array( 'ID' => $id, 'post_type' => 'nsw_service' ) ) );
		Functions\when( 'clean_post_cache' )->alias(
			function ( $id ) {
				$this->cleaned[] = $id;
			}
		);
		Functions\when( 'wp_transition_post_status' )->alias(
			function ( $new, $old, $post ) {
				$this->transitions[] = array( $new, $old, $post->ID, $post->post_status );
			}
		);
		$record          = function ( $table, $data, $where ) use ( $result ) {
			$this->updates[] = array( $table, $data, $where );
			return $result[ $where['ID'] ] ?? 1;
		};
		$GLOBALS['wpdb'] = new class( $record ) {
			public string $posts      = 'wp_posts';
			public string $last_error = 'database gone';
			public function __construct( private \Closure $record ) {}
			public function update( $table, $data, $where ) {
				return ( $this->record )( $table, $data, $where );
			}
		};
	}

	/** @return array<int, int> items set to draft in the database */
	private function drafted(): array {
		return array_map( static fn( array $update ): int => $update[2]['ID'], $this->updates );
	}

	/* ------------------------------------------------------------------- the plan */

	/** Source: TSD 2.1, asynchronous tasks, "“Visible until” unpublishing run as WP-Cron tasks". */
	#[TestDox('The task is planned every hour when it is not planned yet, also after an update that only replaces the files')]
	public function test_task_planned_when_missing(): void {
		$planned = array();
		Functions\when( 'wp_next_scheduled' )->alias( static fn( $hook ) => self::HOOK === $hook ? false : 1 );
		Functions\when( 'wp_schedule_event' )->alias(
			static function ( ...$args ) use ( &$planned ) {
				$planned[] = $args;
				return true;
			}
		);
		$this->run_hook( 'init' );
		$this->assertCount( 1, $planned );
		$this->assertSame( array( 'hourly', self::HOOK ), array_slice( $planned[0], 1 ) );
		// The start of the current hour: due at once, and two visits at the same moment
		// plan the same entry instead of two.
		$this->assertSame( 0, $planned[0][0] % 3600 );
		$this->assertLessThanOrEqual( time(), $planned[0][0] );
		$this->assertGreaterThan( time() - 3700, $planned[0][0] );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('A task that is already planned is not planned again')]
	public function test_task_not_planned_twice(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( 1766570400 );
		Functions\expect( 'wp_schedule_event' )->never();
		$this->run_hook( 'init' );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('Changing to another theme removes the planned task')]
	public function test_task_removed_with_the_theme(): void {
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( self::HOOK );
		$this->run_hook( 'switch_theme' );
	}

	/* ------------------------------------------------------------------- the task */

	/** Source: TSD 2.3.3, "Last visible day of a document or service guide; then a scheduled task sets it to draft". */
	#[TestDox('An item whose last visible day has passed returns to draft, and nothing else on it changes')]
	public function test_expired_item_returns_to_draft(): void {
		$this->given_items( array( 42 => '2026-12-23' ) );
		$this->run_hook( self::HOOK );
		$this->assertSame(
			array( array( 'wp_posts', array( 'post_status' => 'draft' ), array( 'ID' => 42, 'post_status' => 'publish' ) ) ),
			$this->updates
		);
		$this->assertSame( array( 42 ), $this->cleaned );
		$this->assertSame( array( array( 'draft', 'publish', 42, 'draft' ) ), $this->transitions );
		$this->assertSame( '', file_get_contents( $this->log ) );
	}

	/** Source: TSD 2.3.3, "Last visible day". */
	#[TestDox('An item stays published on its last visible day, before it, and when it has no usable date')]
	public function test_other_items_stay_published(): void {
		$this->given_items( array( 1 => '2026-12-24', 2 => '2026-12-25', 3 => '', 4 => '0000-00-00', 5 => '1 janar' ) );
		$this->run_hook( self::HOOK );
		$this->assertSame( array(), $this->updates );
		$this->assertSame( array(), $this->transitions );
	}

	/** Source: TSD 2.2.2, "Service guides (procedures, fees) and documents"; TSD 2.2, "Each translation is a separate linked item". */
	#[TestDox('The task looks at all published service guides and documents, in every language and without a limit')]
	public function test_query_covers_all_items(): void {
		$this->given_items( array() );
		$this->run_hook( self::HOOK );
		$this->assertCount( 1, $this->queries );
		$query = $this->queries[0];
		$this->assertEqualsCanonicalizing( array( 'nsw_service', 'nsw_document' ), $query['post_type'] );
		$this->assertSame( 'publish', $query['post_status'] );
		$this->assertSame( -1, $query['posts_per_page'] );
		$this->assertSame( '', $query['lang'], 'An empty language switches the Polylang language filter off' );
		$this->assertSame(
			array( array( 'key' => '_nsw_theme_visible_until', 'value' => '2026-12-24', 'compare' => '<', 'type' => 'DATE' ) ),
			$query['meta_query']
		);
	}

	/** Source: TSD 2.3.1, "pending change: PublishPress Revisions copy (post_mime_type pending-revision)". */
	#[TestDox('Pending revisions are not touched')]
	public function test_pending_revisions_not_touched(): void {
		$this->given_items( array( 42 => '2026-12-01', 43 => '2026-12-01' ), array(), array( 42 => 'pending-revision' ) );
		$this->run_hook( self::HOOK );
		$this->assertSame( array( 43 ), $this->drafted() );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('An item that cannot be changed is written to the error log and the others are still processed')]
	public function test_failing_item_does_not_stop_the_others(): void {
		$this->given_items( array( 41 => '2026-12-01', 42 => '2026-12-01', 43 => '2026-12-01' ), array( 42 => false ) );
		$this->run_hook( self::HOOK );
		$this->assertSame( array( 41, 42, 43 ), $this->drafted() );
		$this->assertSame( array( 41, 43 ), array_column( $this->transitions, 2 ) );
		$log = (string) file_get_contents( $this->log );
		$this->assertStringContainsString( '42', $log );
		$this->assertStringContainsString( 'database gone', $log );
		$this->assertSame( 1, substr_count( $log, '[nsw-theme]' ) );
	}

	/** Source: theme behaviour, not specified in the TSD. */
	#[TestDox('An item that somebody unpublished in the meantime is left alone')]
	public function test_item_changed_meanwhile(): void {
		$this->given_items( array( 42 => '2026-12-01' ), array( 42 => 0 ) );
		$this->run_hook( self::HOOK );
		$this->assertSame( array(), $this->transitions );
		$this->assertSame( '', file_get_contents( $this->log ) );
	}
}
