<?php
/**
 * Pending logs are flushed after the HTTP response is closed when the SAPI allows it.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use ArrayObject;
use LTTech\EinvoiceMatbao\Monitoring\Backend;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\MonitoringConfig;
use LTTech\EinvoiceMatbao\Monitoring\Scrubber;
use LTTech\EinvoiceMatbao\Monitoring\SendBudget;
use LTTech\EinvoiceMatbao\Monitoring\SentryBackend;
use LTTech\EinvoiceMatbao\Monitoring\WpHttpClient;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use WP_UnitTestCase;

/**
 * Order of finish-request and flush at shutdown.
 */
final class ShutdownFlushTest extends WP_UnitTestCase {

	use MonitoringFixture;

	public function tear_down(): void {
		$this->reset_monitoring();
		parent::tear_down();
	}

	public function test_pending_logs_finish_then_flush(): void {
		$calls = new ArrayObject();
		Monitor::reset_for_tests( $this->backend( $calls, true ), static fn() => $calls->append( 'finish' ) );

		Monitor::flush_at_shutdown();

		$this->assertSame( array( 'finish', 'budget', 'flush', 'send_deferred', 'budget' ), $calls->getArrayCopy() );
	}

	public function test_no_finish_function_flushes_synchronously(): void {
		$calls = new ArrayObject();
		Monitor::reset_for_tests( $this->backend( $calls, true ), false );

		Monitor::flush_at_shutdown();

		$this->assertSame( array( 'discard', 'budget', 'flush', 'send_deferred', 'budget' ), $calls->getArrayCopy() );
	}

	public function test_throwing_finish_still_flushes(): void {
		$calls = new ArrayObject();
		Monitor::reset_for_tests(
			$this->backend( $calls, true ),
			static function (): void {
				throw new \RuntimeException( 'finish failed' );
			}
		);

		$log = self::error_log_of( static fn() => Monitor::flush_at_shutdown() );

		$this->assertSame( array( 'discard', 'budget', 'flush', 'send_deferred', 'budget' ), $calls->getArrayCopy() );
		$this->assertStringContainsString( 'monitoring failed (RuntimeException)', $log );
	}

	public function test_nothing_pending_does_not_finish(): void {
		$calls = new ArrayObject();
		Monitor::reset_for_tests( $this->backend( $calls, false ), static fn() => $calls->append( 'finish' ) );

		Monitor::flush_at_shutdown();

		$this->assertNotContains( 'finish', $calls->getArrayCopy() );
	}

	public function test_slow_server_total_under_three_seconds(): void {
		$clock = 0.0;
		$now   = static function () use ( &$clock ): float {
			return $clock;
		};
		$http  = FakeHttp::install();
		$sink  = SentrySink::install( $http );
		$http->respond_with(
			'POST /api/3/envelope/',
			static function () use ( &$clock ): array {
				$clock += 2.0;

				return FakeHttp::json_response( 200, array() );
			}
		);
		$this->enable_monitoring( 1.0 );
		$budget  = new SendBudget( $now );
		$client  = new WpHttpClient( static fn(): int => 1_800_000_000, $budget );
		$backend = new SentryBackend( MonitoringConfig::current(), new Scrubber(), $client, $budget );
		Monitor::reset_for_tests( $backend, static fn() => null );

		Monitor::log( 'info', 'slow log' );
		Monitor::metric( 'counter', 'einvoice.slow', 1.0 );
		foreach ( array( 'one', 'two' ) as $name ) {
			Monitor::start_transaction( $name, 'function.wp_hook', true );
			Monitor::finish_transaction();
		}

		Monitor::flush_at_shutdown();
		$http->uninstall();

		// Budget 3.0: the first POST ends at 2.0, the second is capped at 1.0 and ends at 4.0, then the budget is exhausted.
		$this->assertSame( 2, $sink->request_count() );
		$this->assertSame( 4.0, $clock );
		$this->assertSame( 0, count( $sink->transactions() ) );
	}

	public function test_budget_cleared_after_shutdown_flush(): void {
		$this->enable_monitoring( 1.0 );
		$budget  = new SendBudget( static fn(): float => 100.0 );
		$backend = new SentryBackend( MonitoringConfig::current(), new Scrubber(), null, $budget );
		Monitor::reset_for_tests( $backend, static fn() => null );

		Monitor::flush_at_shutdown();

		$this->assertGreaterThan( 1_000_000.0, $budget->remaining() );
		$this->assertFalse( $budget->exhausted() );
	}

	public function test_no_finish_request_discards_deferred_but_sends_logs(): void {
		$http = FakeHttp::install();
		$sink = SentrySink::install( $http );
		$this->enable_monitoring( 1.0 );
		Monitor::reset_for_tests( new SentryBackend( MonitoringConfig::current(), new Scrubber() ), false );

		Monitor::log( 'info', 'kept log' );
		Monitor::start_transaction( 'request', 'http.server', true );
		Monitor::finish_transaction();
		Monitor::flush_at_shutdown();
		$http->uninstall();

		$this->assertCount( 0, $sink->transactions() );
		$this->assertNotEmpty( $sink->logs() );
	}

	public function test_throwing_finish_discards_deferred_and_flushes(): void {
		$http = FakeHttp::install();
		$sink = SentrySink::install( $http );
		$this->enable_monitoring( 1.0 );
		Monitor::reset_for_tests(
			new SentryBackend( MonitoringConfig::current(), new Scrubber() ),
			static function (): void {
				throw new \RuntimeException( 'finish failed' );
			}
		);

		Monitor::log( 'info', 'kept log' );
		Monitor::start_transaction( 'request', 'http.server', true );
		Monitor::finish_transaction();
		self::error_log_of( static fn() => Monitor::flush_at_shutdown() );
		$http->uninstall();

		$this->assertCount( 0, $sink->transactions() );
		$this->assertNotEmpty( $sink->logs() );
	}

	public function test_failing_has_pending_discards_deferred_before_sending(): void {
		$calls = new ArrayObject();
		Monitor::reset_for_tests( $this->backend( $calls, null ), static fn() => $calls->append( 'finish' ) );

		self::error_log_of( static fn() => Monitor::flush_at_shutdown() );

		$this->assertSame( array( 'discard', 'budget', 'flush', 'send_deferred', 'budget' ), $calls->getArrayCopy() );
	}

	public function test_registered_at_php_int_max(): void {
		$http = FakeHttp::install();
		SentrySink::install( $http );
		$this->enable_monitoring( 1.0 );

		Monitor::capture_message( 'registers hook', 'info' );

		$this->assertSame( PHP_INT_MAX, has_action( 'shutdown', array( Monitor::class, 'flush_at_shutdown' ) ) );
		$this->assertFalse( has_action( 'shutdown', array( Monitor::class, 'flush' ) ) );
	}

	/**
	 * Backend recording flush calls.
	 *
	 * @param ArrayObject $calls   Shared call list.
	 * @param bool|null   $pending Value of has_pending(); null makes it throw.
	 */
	private function backend( ArrayObject $calls, ?bool $pending ): Backend {
		return new class( $calls, $pending ) implements Backend {
			/**
			 * Records flush calls into the shared list.
			 *
			 * @param ArrayObject $calls   Shared call list.
			 * @param bool|null   $pending Value of has_pending(); null makes it throw.
			 */
			public function __construct( private ArrayObject $calls, private ?bool $pending ) {
			}

			public function capture_exception( \Throwable $e, array $tags, array $known, array $contexts, string $level, array $fingerprint ): ?string {
				return null;
			}

			public function capture_message( string $msg, string $level, array $tags, array $fingerprint, array $known, array $contexts ): ?string {
				return null;
			}

			public function start_transaction( string $name, string $op, array $known, bool $deferred = false ): void {
			}

			public function finish_transaction( string $status ): void {
			}

			public function finish_transaction_for_http_status( int $code ): void {
			}

			public function span( string $op, string $description, callable $callback, callable $data_of_result, array $known ): mixed {
				return $callback();
			}

			public function log( string $level, string $msg, array $attrs, array $known ): void {
			}

			public function check_in( string $slug, string $status, ?string $id, ?float $duration, array $schedule ): ?string {
				return null;
			}

			public function add_breadcrumb( string $category, string $message, array $data, string $level, array $known ): void {
			}

			public function clear_breadcrumbs(): void {
			}

			public function metric( string $type, string $name, float $value, string $unit, array $attrs, array $known ): void {
			}

			public function set_transaction_data( array $data ): void {
			}

			public function has_pending(): bool {
				if ( null === $this->pending ) {
					throw new \RuntimeException( 'has_pending failed' );
				}

				return $this->pending;
			}

			public function flush(): void {
				$this->calls->append( 'flush' );
			}

			public function discard_deferred(): void {
				$this->calls->append( 'discard' );
			}

			public function send_deferred(): void {
				$this->calls->append( 'send_deferred' );
			}

			public function begin_send_budget( float $seconds ): void {
				$this->calls->append( 'budget' );
			}
		};
	}
}
