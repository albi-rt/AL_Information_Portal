<?php
/**
 * Unit tests for inc/editorial.php: the email to administrators when something waits for
 * their approval, and the list rows of items a user may not edit.
 *
 * WordPress is not running: items, users and the mail function are simulated. Expected
 * behaviour comes from the Information Portal Technical Specification (TSD), sections
 * 2.2.2 (workflow), 2.4.2 IF-TP-03 (emails) and 2.5.2 (authorisation). The last test
 * covers tests/contact-mantis-integration.php of the theme (test case TC-S2S-031).
 */

declare(strict_types=1);

namespace NSW\Tests\Unit;

use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestDox;

final class EditorialTest extends TestCase {

	/** @var array<int, \WP_Post> */
	private array $posts = array();

	/** @var array<int, array{to: mixed, subject: string, message: string}> */
	private array $mails = array();

	/** @var array<int, \WP_User> */
	private array $admins = array();

	private string $error_log_before = '';
	private string $log_file         = '';

	protected function setUp(): void {
		parent::setUp();
		$this->posts                          = array();
		$this->mails                          = array();
		$this->admins                         = array(
			$this->user( 1, 'admin.one@example.com', 'Admin One' ),
			$this->user( 2, 'admin.two@example.com', 'Admin Two' ),
		);
		$GLOBALS['nsw_theme_review_queue']    = array();
		$GLOBALS['nsw_test_hooks']['wp_mail_failed'] = array();

		$this->log_file         = (string) tempnam( sys_get_temp_dir(), 'nsw-editorial' );
		$this->error_log_before = (string) ini_set( 'error_log', $this->log_file );

		Functions\when( 'wp_installing' )->justReturn( false );
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ is_object( $id ) ? $id->ID : (int) $id ] ?? null );
		Functions\when( 'get_users' )->alias( fn( $args ) => 'administrator' === ( $args['role'] ?? '' ) ? $this->admins : array() );
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'wp_get_current_user' )->justReturn( $this->user( 7, 'officer@example.com', 'Officer One' ) );
		Functions\when( 'get_option' )->alias( static fn( $name, $default = false ) => 'blogname' === $name ? 'NSW &amp; Test' : $default );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://nsw.test/wp-admin/' . $path );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $text ) => trim( strip_tags( (string) $text ) ) );
		Functions\when( 'remove_action' )->justReturn( true );
		Functions\when( 'get_post_type_object' )->alias(
			static fn( $type ) => (object) array( 'labels' => (object) array( 'singular_name' => 'nsw_service' === $type ? 'Service' : 'Post' ) )
		);
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $message ) {
				$this->mails[] = compact( 'to', 'subject', 'message' );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->error_log_before );
		if ( is_file( $this->log_file ) ) {
			unlink( $this->log_file );
		}
		unset( $GLOBALS['nsw_theme_review_queue'] );
		parent::tearDown();
	}

	/* ------------------------------------------------------------------ helpers */

	private function user( int $id, string $email, string $name ): \WP_User {
		return new \WP_User(
			array(
				'ID'           => $id,
				'user_login'   => 'user' . $id,
				'user_email'   => $email,
				'display_name' => $name,
			)
		);
	}

	/** @param array<string, mixed> $fields */
	private function item( int $id, string $status, array $fields = array() ): \WP_Post {
		$fields += array(
			'ID'          => $id,
			'post_status' => $status,
			'post_type'   => 'post',
			'post_title'  => 'Customs notice',
			'post_author' => 7,
		);
		$post = new class( $fields ) extends \WP_Post {
			public $post_mime_type = '';
		};
		$this->posts[ $id ] = $post;
		return $post;
	}

	/** WordPress has saved an item with its fields; $before is its status before the save, null for a new item. */
	private function saved( \WP_Post $post, ?string $before ): void {
		$old = null;
		if ( null !== $before ) {
			$old              = clone $post;
			$old->post_status = $before;
		}
		nsw_test_hook_callback( 'wp_after_insert_post', 0, $this->from_editorial() )( $post->ID, $post, null !== $before, $old );
	}

	/** The hook callbacks of inc/editorial.php only; other theme files may use the same hook. */
	private function from_editorial(): callable {
		return static fn( array $reg ): bool => str_starts_with( is_string( $reg['callback'] ) ? $reg['callback'] : '', 'nsw_theme_review_' );
	}

	private function end_of_request(): void {
		nsw_test_hook_callback( 'shutdown', 0, $this->from_editorial() )();
	}

	private function log(): string {
		return (string) file_get_contents( $this->log_file );
	}

	/* -------------------------------------------------- new items (TSD 2.2.2, IF-TP-03) */

	/** @return array<string, array{0: ?string}> */
	public static function statuses_before(): array {
		return array(
			'a new item'      => array( null ),
			'an empty editor' => array( 'auto-draft' ),
			'a draft'         => array( 'draft' ),
		);
	}

	#[DataProvider( 'statuses_before' )]
	#[TestDox( 'TSD 2.2.2: an item submitted for review sends every administrator one email with the title and a wp-admin link' )]
	public function test_submitted_item_emails_every_administrator( ?string $before ): void {
		$this->saved( $this->item( 41, 'pending' ), $before );
		$this->end_of_request();

		$this->assertSame( array( 'admin.one@example.com', 'admin.two@example.com' ), array_column( $this->mails, 'to' ) );
		$this->assertSame( '[NSW & Test] Waiting for review: Customs notice', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'NSW & Test', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Title: Customs notice', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Type: Post', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Submitted by: Officer One', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'https://nsw.test/wp-admin/post.php?post=41&action=edit', $this->mails[0]['message'] );
	}

	#[TestDox( 'Each of the five content types sends the email' )]
	public function test_all_five_types_send_the_email(): void {
		foreach ( array( 'post', 'page', 'nsw_document', 'nsw_event', 'nsw_service' ) as $n => $type ) {
			$this->saved( $this->item( 50 + $n, 'pending', array( 'post_type' => $type ) ), 'auto-draft' );
		}
		$this->saved( $this->item( 60, 'pending', array( 'post_type' => 'nsw_partner' ) ), 'auto-draft' );
		$this->end_of_request();
		$this->assertCount( 5 * 2, $this->mails );
	}

	#[TestDox( 'Saving an item that is already pending, a draft or a published item sends no email' )]
	public function test_other_saves_send_nothing(): void {
		$this->saved( $this->item( 41, 'pending' ), 'pending' );
		$this->saved( $this->item( 42, 'draft' ), 'auto-draft' );
		$this->saved( $this->item( 43, 'publish' ), 'auto-draft' );
		$this->end_of_request();
		$this->assertSame( array(), $this->mails );
	}

	#[TestDox( 'An item saved twice in one request, or published before the request ends, does not send an extra email' )]
	public function test_one_email_per_submission(): void {
		$post = $this->item( 41, 'pending' );
		$this->saved( $post, 'draft' );
		$this->saved( $post, 'draft' );
		$this->saved( $this->item( 42, 'pending' ), 'draft' );
		$this->item( 42, 'publish' );
		$this->end_of_request();
		$this->end_of_request();
		$this->assertCount( 2, $this->mails );
	}

	#[TestDox( 'The copies PublishPress Revisions keeps are not new items' )]
	public function test_revision_copies_are_not_new_items(): void {
		foreach ( array( 'draft-revision', 'pending-revision', 'future-revision' ) as $n => $mime ) {
			$this->saved( $this->item( 70 + $n, 'pending', array( 'post_mime_type' => $mime ) ), null );
		}
		$this->end_of_request();
		$this->assertSame( array(), $this->mails );
	}

	#[TestDox( 'WordPress installation sends no email' )]
	public function test_installation_sends_nothing(): void {
		Functions\when( 'wp_installing' )->justReturn( true );
		$this->saved( $this->item( 41, 'pending' ), null );
		$this->end_of_request();
		$this->assertSame( array(), $this->mails );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[TestDox( 'An import sends no email' )]
	public function test_import_sends_nothing(): void {
		define( 'WP_IMPORTING', true );
		$this->saved( $this->item( 41, 'pending' ), null );
		$this->end_of_request();
		$this->assertSame( array(), $this->mails );
	}

	#[TestDox( 'A title or a name with markup and line breaks stays on one line, without tags' )]
	public function test_title_cannot_add_headers_or_markup(): void {
		Functions\when( 'wp_get_current_user' )->justReturn( $this->user( 7, 'officer@example.com', "Officer\r\nOne" ) );
		$this->saved( $this->item( 41, 'pending', array( 'post_title' => "Fees &amp; <b>forms</b>\r\nBcc: other@example.com" ) ), 'draft' );
		$this->end_of_request();
		$this->assertSame( '[NSW & Test] Waiting for review: Fees & forms Bcc: other@example.com', $this->mails[0]['subject'] );
		$this->assertStringContainsString( "Title: Fees & forms Bcc: other@example.com\n", $this->mails[0]['message'] );
		$this->assertStringContainsString( "Submitted by: Officer One\n", $this->mails[0]['message'] );
	}

	/* ------------------------------------------------ changes to published items (TSD 2.2.2) */

	/** PublishPress Revisions calls this when a revision is submitted in the editor or the queue. */
	private function revision_submitted( int $published, int $revision, string $before ): void {
		nsw_test_hook_callback( 'revision_submitted' )( $published, $revision, $before );
	}

	/** PublishPress Revisions calls this when a revision is created, also by the content API. */
	private function revision_created( int $revision, string $status ): void {
		nsw_test_hook_callback( 'revisionary_new_revision' )( $revision, $status );
	}

	private function published_guide_with_revision(): void {
		$this->item( 80, 'publish', array( 'post_type' => 'nsw_service', 'post_title' => 'Import guide' ) );
		$this->item( 81, 'pending', array( 'post_type' => 'nsw_service', 'post_title' => 'Import guide', 'post_mime_type' => 'pending-revision' ) );
	}

	#[TestDox( 'TSD 2.2.2: a change submitted in the editor sends one email with the link of the compare screen' )]
	public function test_submitted_revision_emails_administrators(): void {
		$this->published_guide_with_revision();
		$this->revision_created( 81, 'draft-revision' );
		$this->revision_submitted( 80, 81, 'draft-revision' );
		$this->end_of_request();

		$this->assertSame( array( 'admin.one@example.com', 'admin.two@example.com' ), array_column( $this->mails, 'to' ) );
		$this->assertStringContainsString( 'change to a published item', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Title: Import guide', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'Type: Service', $this->mails[0]['message'] );
		$this->assertStringContainsString( 'https://nsw.test/wp-admin/revision.php?revision=81', $this->mails[0]['message'] );
	}

	#[TestDox( 'A change the content API creates as pending sends one email' )]
	public function test_revision_created_as_pending_emails_administrators(): void {
		$this->published_guide_with_revision();
		$this->revision_created( 81, 'pending-revision' );
		$this->end_of_request();
		$this->assertCount( 2, $this->mails );
	}

	#[TestDox( 'A draft revision, a scheduled revision and a revision that was already submitted send no email' )]
	public function test_other_revisions_send_nothing(): void {
		$this->published_guide_with_revision();
		$this->revision_created( 81, 'draft-revision' );
		$this->revision_created( 81, 'future-revision' );
		$this->revision_submitted( 80, 81, 'pending-revision' );
		$this->end_of_request();
		$this->assertSame( array(), $this->mails );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[TestDox( 'The link is the one PublishPress Revisions gives for its compare screen' )]
	public function test_link_of_the_plugin_compare_screen(): void {
		Functions\when( 'rvy_compare_url' )->alias( static fn( $id ) => 'https://nsw.test/wp-admin/admin.php?page=rvy-visual-compare&revision=' . $id );
		$this->published_guide_with_revision();
		$this->revision_created( 81, 'pending-revision' );
		$this->end_of_request();
		$this->assertStringContainsString( 'https://nsw.test/wp-admin/admin.php?page=rvy-visual-compare&revision=81', $this->mails[0]['message'] );
	}

	/** @return array<string, array{0: mixed, 1: mixed, 2: int}> */
	public static function plugin_options(): array {
		return array(
			'plugin emails off'                       => array( '', '1', 2 ),
			'plugin emails administrators'            => array( '1', '1', 0 ),
			'plugin emails on, administrators unticked' => array( '1', '0', 2 ),
		);
	}

	#[DataProvider( 'plugin_options' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[TestDox( 'No second email when PublishPress Revisions already emails the administrators itself' )]
	public function test_plugin_notification_replaces_ours( mixed $legacy, mixed $to_admins, int $expected ): void {
		Functions\when( 'rvy_get_option' )->alias(
			static fn( $name ) => array( 'legacy_notifications' => $legacy, 'pending_rev_notify_admin' => $to_admins )[ $name ] ?? ''
		);
		$this->published_guide_with_revision();
		$this->revision_created( 81, 'pending-revision' );
		$this->end_of_request();
		$this->assertCount( $expected, $this->mails );
	}

	/* --------------------------------------------------------- failed emails (TSD 2.2.2) */

	#[TestDox( 'TSD 2.2.2: a failed email is logged with the mail error, without addresses, and the others are still sent' )]
	public function test_failed_email_is_logged(): void {
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $message ) {
				if ( 'admin.one@example.com' === $to ) {
					$hooks = nsw_test_hook_registrations( 'wp_mail_failed' );
					end( $hooks )['callback']( new \WP_Error( 'wp_mail_failed', "SMTP Error: recipient failed:\nadmin.one@example.com" ) );
					return false;
				}
				$this->mails[] = compact( 'to', 'subject', 'message' );
				return true;
			}
		);
		$this->saved( $this->item( 41, 'pending' ), 'draft' );
		$this->end_of_request();

		$this->assertSame( array( 'admin.two@example.com' ), array_column( $this->mails, 'to' ) );
		$this->assertStringContainsString( '[nsw-theme] approval email for item 41 failed: SMTP Error: recipient failed:', $this->log() );
		$this->assertStringNotContainsString( '@example.com', $this->log() );
	}

	/** wp_mail() fails for every address with the PHPMailer code of that failure; the tried addresses are kept. */
	private function mail_fails_with( mixed $code, string $message ): void {
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject ) use ( $code, $message ) {
				$this->mails[] = compact( 'to', 'subject' );
				$hooks         = nsw_test_hook_registrations( 'wp_mail_failed' );
				end( $hooks )['callback']( new \WP_Error( 'wp_mail_failed', $message, array( 'to' => array( $to ), 'phpmailer_exception_code' => $code ) ) );
				return false;
			}
		);
	}

	#[TestDox( 'TSD 2.2.2: without a connection to the mail server one email is tried in the whole request, and every item is logged once' )]
	public function test_no_connection_stops_the_other_emails(): void {
		$this->mail_fails_with( 0, 'SMTP Error: Could not connect to SMTP host.' );
		$this->saved( $this->item( 41, 'pending' ), 'draft' );
		$this->saved( $this->item( 42, 'pending' ), 'draft' );
		$this->end_of_request();

		$this->assertSame( array( 'admin.one@example.com' ), array_column( $this->mails, 'to' ) );
		$this->assertSame( 1, substr_count( $this->log(), 'approval email for item 41 failed: SMTP Error: Could not connect to SMTP host.' ) );
		$this->assertSame( 1, substr_count( $this->log(), 'approval email for item 42 failed: ' ) );
		$this->assertSame( 2, substr_count( $this->log(), '[nsw-theme]' ) );
	}

	/** @return array<string, array{0: int, 1: string}> */
	public static function refusals(): array {
		return array(
			'recipient refused by the mail server' => array( 1, 'SMTP Error: The following recipients failed' ),
			'address of the account is not valid'  => array( 2, 'You must provide at least one recipient email address.' ),
		);
	}

	#[DataProvider( 'refusals' )]
	#[TestDox( 'TSD 2.2.2: an email the mail server refuses does not stop the emails to the other administrators' )]
	public function test_refused_recipient_does_not_stop_the_others( int $code, string $message ): void {
		$this->mail_fails_with( $code, $message );
		$this->saved( $this->item( 41, 'pending' ), 'draft' );
		$this->saved( $this->item( 42, 'pending' ), 'draft' );
		$this->end_of_request();
		$this->assertCount( 4, $this->mails );
	}

	#[TestDox( 'A mail server that stops answering counts as no connection, whatever the error is' )]
	public function test_waiting_time_counts_as_no_connection(): void {
		$refused = new \WP_Error( 'wp_mail_failed', 'x', array( 'phpmailer_exception_code' => 1 ) );
		$this->assertFalse( nsw_theme_review_no_connection( $refused, 0.4 ) );
		$this->assertTrue( nsw_theme_review_no_connection( $refused, 10.0 ) );
		$this->assertFalse( nsw_theme_review_no_connection( null, 0.4 ), 'wp_mail() returned false without an error.' );
		$this->assertFalse( nsw_theme_review_no_connection( new \WP_Error( 'wp_mail_failed', 'x' ), 0.4 ), 'The error of a mail plugin.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[TestDox( 'TSD 2.2.2: under PHP-FPM the browser gets its answer before the first email is tried' )]
	public function test_answer_sent_before_the_emails(): void {
		$order = array();
		Functions\when( 'fastcgi_finish_request' )->alias(
			static function () use ( &$order ) {
				$order[] = 'answer';
				return true;
			}
		);
		Functions\when( 'wp_mail' )->alias(
			static function () use ( &$order ) {
				$order[] = 'email';
				return true;
			}
		);
		$this->end_of_request();
		$this->assertSame( array(), $order, 'Nothing to send: the request ends as usual.' );
		$this->assertSame( 0, ignore_user_abort() );

		$this->saved( $this->item( 41, 'pending' ), 'draft' );
		$this->end_of_request();
		$this->assertSame( array( 'answer', 'email', 'email' ), $order );
		$this->assertSame( 1, ignore_user_abort(), 'Output after the answer must not end the script.' );
		$this->assertSame( $this->log_file, ini_get( 'error_log' ), 'The log file of the site is kept.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[TestDox( 'Without a log file PHP-FPM logs through the closed connection, so a failure goes to the system log' )]
	public function test_failure_logged_after_the_answer(): void {
		Functions\when( 'fastcgi_finish_request' )->justReturn( true );
		ini_set( 'error_log', '' );
		$this->saved( $this->item( 41, 'pending' ), 'draft' );
		$this->end_of_request();
		$this->assertSame( 'syslog', ini_get( 'error_log' ) );
	}

	#[TestDox( 'The emails are sent after everything else that runs at the end of a request' )]
	public function test_emails_are_the_last_step(): void {
		$regs = array_values( array_filter( nsw_test_hook_registrations( 'shutdown' ), $this->from_editorial() ) );
		$this->assertSame( PHP_INT_MAX, $regs[0]['priority'] );
	}

	#[TestDox( 'TSD 2.2.2: an exception while an email is sent is logged and stops nothing' )]
	public function test_exception_is_logged(): void {
		Functions\when( 'wp_mail' )->alias(
			static function (): bool {
				throw new \RuntimeException( 'mail broke for admin.one@example.com' );
			}
		);
		$this->saved( $this->item( 41, 'pending' ), 'draft' );
		$this->end_of_request();
		$this->assertStringContainsString( '[nsw-theme] approval email for item 41 failed: mail broke for', $this->log() );
		$this->assertStringNotContainsString( '@example.com', $this->log() );
	}

	#[TestDox( 'An exception while the email is prepared is logged and stops nothing' )]
	public function test_exception_before_the_mail_is_logged(): void {
		Functions\when( 'get_users' )->alias( static fn() => throw new \RuntimeException( 'no users' ) );
		$this->saved( $this->item( 41, 'pending' ), 'draft' );
		$this->end_of_request();
		$this->assertStringContainsString( '[nsw-theme] approval email for item 41 failed: no users', $this->log() );
	}

	/* ------------------------------------------------ rows of the item lists (TSD 2.5.2) */

	#[TestDox( 'TSD 2.5.2: PublishPress Revisions may not show edit links for items the user may not edit' )]
	public function test_lists_follow_the_real_rights(): void {
		$this->assertTrue( defined( 'REVISIONARY_NO_REVISOR_POSTS_CAPS_WORKAROUND' ) );
	}

	/* --------------------------------------------------- Help Desk integration script */

	/** @return array<string, array{0: array<string, string>}> */
	public static function missing_tokens(): array {
		return array(
			'MANTIS_TOKEN not set' => array( array() ),
			'MANTIS_TOKEN empty'   => array( array( 'MANTIS_TOKEN' => '' ) ),
		);
	}

	/** @param array<string, string> $env */
	#[DataProvider( 'missing_tokens' )]
	#[TestDox( 'SDP 6.2: without a token the Help Desk integration test prints SKIP and sends nothing' )]
	public function test_integration_script_skips_without_a_token( array $env ): void {
		$server = stream_socket_server( 'tcp://127.0.0.1:0' );
		$this->assertIsResource( $server );
		$env    += array( 'MANTIS_URL' => 'http://' . stream_socket_get_name( $server, false ) . '/' );
		$process = proc_open(
			array( PHP_BINARY, NSW_TEST_THEME_DIR . 'tests/contact-mantis-integration.php' ),
			array( 1 => array( 'pipe', 'w' ) ),
			$pipes,
			null,
			$env
		);
		$this->assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		$this->assertSame( 0, proc_close( $process ) );
		$this->assertStringStartsWith( 'SKIP: MANTIS_TOKEN', $output );

		$read = array( $server );
		$none = null;
		$this->assertSame( 0, stream_select( $read, $none, $none, 0 ), 'The script must not connect to the Help Desk.' );
	}

	/* ------------------------------------------------------------------ restored revision */

	private function stub_restore( bool $block_editor = true ): void {
		$this->posts[40] = new \WP_Post( (object) array( 'ID' => 40, 'post_type' => 'post' ) );
		Functions\when( 'use_block_editor_for_post' )->justReturn( $block_editor );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $part = -1 ) => parse_url( $url, $part ) );
		Functions\when( 'remove_query_arg' )->alias( static fn( $keys, $url ) => rtrim( (string) preg_replace( '/(?<=[?&])(' . implode( '|', $keys ) . ')=[^&]*&?/', '', $url ), '&?' ) );
		Functions\when( 'add_query_arg' )->alias( static fn( $key, $value, $url ) => $url . '&' . $key . '=' . $value );
	}

	/** Source: TSD 2.2.2, revisions; test case TC-FT-258 step 8. */
	#[TestDox('After a restore the block editor gets the revision under a name that does not open the revisions screen')]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_restored_redirect(): void {
		$this->stub_restore();
		$url                = 'https://nsw.test/wp-admin/post.php?post=40&action=edit&message=5&revision=41';
		$GLOBALS['pagenow'] = 'revision.php';
		$this->assertSame( 'https://nsw.test/wp-admin/post.php?post=40&action=edit&nsw_restored=41', nsw_theme_restored_redirect( $url ) );
		$other = 'https://nsw.test/wp-admin/edit.php?post_type=page';
		$this->assertSame( $other, nsw_theme_restored_redirect( $other ) );
		$GLOBALS['pagenow'] = 'post.php';
		$this->assertSame( $url, nsw_theme_restored_redirect( $url ) );
	}

	#[TestDox('The classic editor keeps the WordPress address and its own message')]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_restored_redirect_classic_editor(): void {
		$this->stub_restore( false );
		$GLOBALS['pagenow'] = 'revision.php';
		$url                = 'https://nsw.test/wp-admin/post.php?post=40&action=edit&message=5&revision=41';
		$this->assertSame( $url, nsw_theme_restored_redirect( $url ) );
	}

	/** Source: TC-FT-258 step 8, a message says that the revision is restored. */
	#[TestDox('The editor says from which revision the text was restored, only for a revision of the item on the screen')]
	public function test_restored_notice(): void {
		$scripts = array();
		$parent  = 40;
		Functions\when( 'get_post' )->alias( static fn() => new \WP_Post( (object) array( 'ID' => 40, 'post_type' => 'post' ) ) );
		Functions\when( 'wp_get_post_revision' )->alias( static function ( $id ) use ( &$parent ) { return 41 === $id ? (object) array( 'ID' => 41, 'post_parent' => $parent ) : null; } );
		Functions\when( 'wp_post_revision_title' )->justReturn( '24 December 2026 @ 10:28:01</script>' );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( static fn( $value, $flags = 0 ) => json_encode( $value, $flags ) );
		Functions\when( 'wp_add_inline_script' )->alias( static function ( $handle, $script ) use ( &$scripts ) { $scripts[] = array( $handle, $script ); return true; } );

		nsw_theme_restored_notice();
		$this->assertSame( array(), $scripts );

		$_GET['nsw_restored'] = '41';
		nsw_theme_restored_notice();
		$this->assertCount( 1, $scripts );
		$this->assertSame( 'wp-edit-post', $scripts[0][0] );
		$this->assertStringContainsString( 'Restored to revision from 24 December 2026 @ 10:28:01.', $scripts[0][1] );
		$this->assertStringNotContainsString( '</script>', $scripts[0][1] );

		$parent = 99;
		nsw_theme_restored_notice();
		$this->assertCount( 1, $scripts );
		unset( $_GET['nsw_restored'] );
	}
}
