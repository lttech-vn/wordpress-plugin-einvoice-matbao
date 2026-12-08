<?php
/**
 * Monitoring output of schema installation and uninstall failures.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use LTTech\EinvoiceMatbao\Invoice\Schema;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\SchemaGuard;
use LTTech\EinvoiceMatbao\Monitoring\UninstallReporter;
use LTTech\EinvoiceMatbao\Plugin;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use LTTech\EinvoiceMatbao\Uninstall\UninstallEntry;
use LTTech\EinvoiceMatbao\Uninstall\Uninstaller;
use RuntimeException;
use WP_UnitTestCase;

/**
 * The Sentry endpoint is faked at the HTTP boundary.
 */
final class LifecycleEventTest extends WP_UnitTestCase {

	use MonitoringFixture;

	/**
	 * HTTP fake.
	 *
	 * @var FakeHttp
	 */
	private FakeHttp $http;

	/**
	 * Fake Sentry endpoint.
	 *
	 * @var SentrySink
	 */
	private SentrySink $sink;

	public function set_up(): void {
		parent::set_up();
		$this->http = FakeHttp::install();
		$this->sink = SentrySink::install( $this->http );
	}

	public function tear_down(): void {
		remove_all_filters( 'dbdelta_create_queries' );
		update_option( Schema::VERSION_OPTION, Schema::VERSION );
		$this->reset_monitoring();
		$this->http->uninstall();
		parent::tear_down();
	}

	public function test_missing_table_after_upgrade(): void {
		$this->enable_monitoring();

		SchemaGuard::install( 'upgrade', static fn( string $table ): bool => ! str_ends_with( $table, 'einvoice_matbao_attempt' ) );

		$events = $this->sink->events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'error', $events[0]['level'] );
		$this->assertSame( 'lifecycle', $events[0]['tags']['component'] );
		$this->assertSame( 'upgrade', $events[0]['tags']['hook'] );
		$this->assertSame( array( 'einvoice_matbao_attempt' ), $events[0]['contexts']['schema']['missing'] );
		$this->assertSame( array( 'lifecycle', 'schema_missing' ), $events[0]['fingerprint'] );
	}

	public function test_all_tables_present_sends_nothing(): void {
		$this->enable_monitoring();

		SchemaGuard::install( 'upgrade', static fn(): bool => true );

		$this->assertSame( array(), $this->sink->events() );
	}

	public function test_install_throws_on_activate(): void {
		$this->enable_monitoring();
		$this->throw_from_dbdelta();

		$thrown = self::thrown_by( static fn() => Plugin::activate() );

		$this->assertSame( 'dbdelta boom', $thrown->getMessage() );
		$events = $this->sink->events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'lifecycle', $events[0]['tags']['component'] );
		$this->assertSame( 'activate', $events[0]['tags']['hook'] );
	}

	public function test_install_throws_on_upgrade(): void {
		$this->enable_monitoring();
		update_option( Schema::VERSION_OPTION, 'stale' );
		$this->throw_from_dbdelta();

		$thrown = self::thrown_by( static fn() => SchemaGuard::maybe_upgrade() );

		$this->assertSame( 'dbdelta boom', $thrown->getMessage() );
		$this->assertSame( 'upgrade', $this->sink->events()[0]['tags']['hook'] );
	}

	public function test_upgrade_off_runs_no_table_check(): void {
		Monitor::reset_for_tests();
		delete_option( Schema::VERSION_OPTION );
		$calls = 0;

		SchemaGuard::install(
			'upgrade',
			static function () use ( &$calls ): bool {
				++$calls;
				return false;
			}
		);

		$this->assertSame( 0, $calls );
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_OPTION ) );
		$this->assertSame( array(), $this->http->raw_requests() );
	}

	public function test_uninstall_failure_reported_after_dsn_deleted(): void {
		$this->enable_monitoring();

		$thrown = self::thrown_by(
			static function (): void {
				UninstallReporter::run(
					static function (): void {
						Uninstaller::run();
						throw new RuntimeException( 'x' );
					}
				);
			}
		);

		$this->assertSame( 'x', $thrown->getMessage() );
		$this->assertFalse( get_option( Uninstaller::CREDENTIALS_OPTION ) );
		$events = $this->sink->events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'uninstall', $events[0]['tags']['hook'] );
		$this->assertSame( 'lifecycle', $events[0]['tags']['component'] );
	}

	public function test_backoff_option_removed_after_failed_send(): void {
		$this->enable_monitoring();
		$this->sink->respond_with( 503 );

		self::thrown_by(
			static function (): void {
				UninstallReporter::run(
					static function (): void {
						Uninstaller::run();
						throw new RuntimeException( 'x' );
					}
				);
			}
		);

		$this->assertGreaterThan( 0, $this->sink->request_count() );
		$this->assertFalse( get_option( Uninstaller::SENTRY_BACKOFF_OPTION ) );
	}

	/**
	 * Monitoring off: uninstall loads no SDK and sends nothing.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uninstall_off_loads_no_sdk(): void {
		Monitor::reset_for_tests();

		UninstallReporter::run( array( Uninstaller::class, 'run' ) );

		$this->assertSame( array(), $this->http->raw_requests() );
		$this->assertFalse( class_exists( 'Sentry\\ClientBuilder', false ) );
		$this->assertFalse( class_exists( 'Sentry\\State\\Hub', false ) );
	}

	public function test_version_from_header_matches_constant(): void {
		$this->assertSame( EINVOICE_MATBAO_VERSION, UninstallEntry::version_from_header( dirname( __DIR__, 3 ) . '/einvoice-matbao.php' ) );
	}

	/**
	 * Makes dbDelta fail with an exception.
	 */
	private function throw_from_dbdelta(): void {
		add_filter(
			'dbdelta_create_queries',
			static function (): array {
				throw new RuntimeException( 'dbdelta boom' );
			}
		);
	}

	/**
	 * The exception thrown by $callback.
	 *
	 * @param callable $callback Code under test.
	 */
	private static function thrown_by( callable $callback ): \Throwable {
		try {
			$callback();
		} catch ( \Throwable $thrown ) {
			return $thrown;
		}

		self::fail( 'Expected an exception.' );
	}
}
