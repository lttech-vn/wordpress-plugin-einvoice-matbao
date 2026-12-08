<?php
/**
 * Trace metrics and deferred transactions of the plugin's own Sentry hub.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use LTTech\EinvoiceMatbao\Monitoring\Backend;
use LTTech\EinvoiceMatbao\Monitoring\MonitoringConfig;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\Scrubber;
use LTTech\EinvoiceMatbao\Monitoring\SentryBackend;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use WC_Order;
use WP_UnitTestCase;

/**
 * Drives a real SentryBackend with the Sentry endpoint faked at the HTTP boundary.
 */
final class MetricsTest extends WP_UnitTestCase {

	use MonitoringFixture;

	private const EMAIL = 'buyer.secret@example.vn';
	private const NAME  = 'Tran Thi Lan';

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
		$this->reset_monitoring();
		$this->http->uninstall();
		parent::tear_down();
	}

	/**
	 * Enables monitoring and installs a real backend the test can call directly.
	 *
	 * @param float $traces_sample_rate Transaction sample rate.
	 */
	private function backend( float $traces_sample_rate = 1.0 ): SentryBackend {
		$this->enable_monitoring( $traces_sample_rate );
		$backend = new SentryBackend( MonitoringConfig::current(), new Scrubber() );
		Monitor::reset_for_tests( $backend );

		return $backend;
	}

	/**
	 * Opens and closes a deferred transaction through the facade.
	 *
	 * @param string $name Transaction name.
	 */
	private static function deferred( string $name = 'hook' ): void {
		Monitor::start_transaction( $name, 'function.wp_hook', true );
		Monitor::finish_transaction();
	}

	public function test_counter_and_distribution_sent_as_trace_metric(): void {
		$backend = $this->backend();

		Monitor::metric( 'counter', 'einvoice.invoice.created', 1.0 );
		Monitor::metric( 'distribution', 'einvoice.matbao.request.duration', 12.5, 'millisecond', array( 'status_class' => '2xx' ) );
		$backend->flush();

		$metrics = $this->sink->metrics();
		$this->assertCount( 2, $metrics );
		$this->assertSame( 'application/vnd.sentry.items.trace-metric+json', $this->sink->items_headers( 'trace_metric' )[0]['content_type'] );
		$this->assertSame( 'einvoice.invoice.created', $metrics[0]['name'] );
		$this->assertSame( 'counter', $metrics[0]['type'] );
		$this->assertSame( 1, (int) $metrics[0]['value'] );
		$this->assertNull( $metrics[0]['unit'] );
		$this->assertSame( 'distribution', $metrics[1]['type'] );
		$this->assertSame( 12.5, (float) $metrics[1]['value'] );
		$this->assertSame( 'millisecond', $metrics[1]['unit'] );
		$this->assertSame( '2xx', $metrics[1]['attributes']['status_class']['value'] );
		$this->assertSame( MonitoringConfig::current()->environment, $metrics[0]['attributes']['sentry.environment']['value'] );
		$this->assertSame( MonitoringConfig::current()->release, $metrics[0]['attributes']['sentry.release']['value'] );
		$this->assertSame( MonitoringConfig::current()->site, $metrics[0]['attributes']['site']['value'] );
	}

	public function test_metric_has_no_user_or_server_address(): void {
		$backend = $this->backend();

		Monitor::metric( 'counter', 'einvoice.invoice.created', 1.0 );
		$backend->flush();

		$keys = array_keys( $this->sink->metrics()[0]['attributes'] );
		foreach ( $keys as $key ) {
			$this->assertStringNotContainsString( 'user', $key );
			$this->assertStringNotContainsString( 'address', $key );
		}
		$this->assertStringNotContainsString( 'server_name', $this->sink->raw_bodies()[0] );
	}

	public function test_metric_in_order_context_masks_buyer_value(): void {
		$backend = $this->backend();
		$order   = self::order();

		Monitor::with_order_context(
			$order->get_id(),
			static fn() => Monitor::metric( 'counter', 'einvoice.invoice.failed', 1.0, '', array( 'error_code' => self::EMAIL ) )
		);
		$backend->flush();

		$this->assertSame( 'other', $this->sink->metrics()[0]['attributes']['error_code']['value'] );
		foreach ( $this->sink->raw_bodies() as $body ) {
			$this->assertStringNotContainsStringIgnoringCase( self::EMAIL, $body );
		}
	}

	public function test_metric_while_off_loads_no_sdk(): void {
		Monitor::reset_for_tests();
		$before = array_filter( get_declared_classes(), static fn( string $name ): bool => str_starts_with( $name, 'Sentry\\' ) );

		Monitor::metric( 'counter', 'einvoice.invoice.created', 1.0 );
		Monitor::set_transaction_data( array( 'queue.latency_ms' => 1 ) );
		Monitor::flush();

		$after = array_filter( get_declared_classes(), static fn( string $name ): bool => str_starts_with( $name, 'Sentry\\' ) );
		$this->assertSame( array(), array_values( array_diff( $after, $before ) ) );
		$this->assertSame( 0, $this->sink->request_count() );
	}

	public function test_metric_carries_open_transaction_trace_id(): void {
		$this->backend();

		Monitor::start_transaction( 'queue', 'queue.task' );
		Monitor::metric( 'counter', 'einvoice.invoice.created', 1.0 );
		Monitor::finish_transaction();

		$this->assertCount( 1, $this->sink->transactions() );
		$this->assertSame( $this->sink->transactions()[0]['contexts']['trace']['trace_id'], $this->sink->metrics()[0]['trace_id'] );
	}

	public function test_buffer_keeps_last_100_metrics(): void {
		$backend = $this->backend();

		for ( $i = 1; $i <= 105; $i++ ) {
			Monitor::metric( 'counter', 'einvoice.invoice.created', (float) $i );
		}
		$backend->flush();

		$metrics = $this->sink->metrics();
		$this->assertCount( 100, $metrics );
		$this->assertSame( 6, (int) $metrics[0]['value'] );
		$this->assertSame( 105, (int) $metrics[99]['value'] );
	}

	public function test_reconfigure_drops_pending_metrics_and_deferred_transaction(): void {
		$this->backend();
		self::deferred();
		Monitor::metric( 'counter', 'einvoice.invoice.created', 1.0 );

		Monitor::reconfigure();
		Monitor::warm_up();
		Monitor::flush();
		Monitor::flush_at_shutdown();

		$this->assertSame( 0, $this->sink->request_count() );
	}

	public function test_reconfigure_discards_deferred_of_the_old_backend(): void {
		$calls = new \ArrayObject();
		Monitor::reset_for_tests( $this->spy( $calls ) );

		Monitor::reconfigure();

		$this->assertSame( array( 'discard_deferred' ), $calls->getArrayCopy() );
	}

	public function test_deferred_transaction_not_sent_on_finish(): void {
		$backend = $this->backend( 0.0 );

		self::deferred();
		$this->assertCount( 0, $this->sink->transactions() );

		$backend->flush();
		$this->assertCount( 0, $this->sink->transactions() );
		$this->assertTrue( $backend->has_pending() );

		$backend->send_deferred();
		$transactions = $this->sink->transactions();
		$this->assertCount( 1, $transactions );
		$this->assertSame( 'function.wp_hook', $transactions[0]['contexts']['trace']['op'] );
		$this->assertFalse( $backend->has_pending() );
	}

	public function test_deferred_held_while_another_transaction_closes(): void {
		$backend = $this->backend();

		self::deferred( 'request path' );
		Monitor::start_transaction( 'queue', 'queue.task' );
		Monitor::finish_transaction();

		$this->assertSame( array( 'queue' ), array_column( $this->sink->transactions(), 'transaction' ) );

		$backend->send_deferred();
		$this->assertSame( array( 'queue', 'request path' ), array_column( $this->sink->transactions(), 'transaction' ) );
	}

	public function test_deferred_keeps_its_end_time_and_trace_header(): void {
		$backend = $this->backend();

		self::deferred();
		$closed = microtime( true );
		usleep( 300000 );
		$backend->send_deferred();

		$transaction = $this->sink->transactions()[0];
		$this->assertLessThan( $closed + 0.1, (float) $transaction['timestamp'] );
		$this->assertLessThan( microtime( true ) - 0.25, (float) $transaction['timestamp'] );
		$this->assertSame( $transaction['contexts']['trace']['trace_id'], $this->sink->envelope_headers()[0]['trace']['trace_id'] );
	}

	public function test_deferred_spans_masked_with_known_values_of_their_order(): void {
		$backend = $this->backend();
		$order   = self::order();

		Monitor::start_transaction( 'hook', 'function.wp_hook', true );
		Monitor::with_order_context(
			$order->get_id(),
			static fn() => Monitor::span( 'function', 'sync ' . self::NAME, static fn(): int => 1 )
		);
		Monitor::finish_transaction();
		$backend->send_deferred();

		$transaction = $this->sink->transactions()[0];
		$this->assertContains( 'sync [filtered]', array_column( $transaction['spans'], 'description' ) );
		foreach ( $this->sink->raw_bodies() as $body ) {
			$this->assertStringNotContainsStringIgnoringCase( self::NAME, $body );
		}
	}

	public function test_at_most_ten_deferred_transactions_held(): void {
		$backend = $this->backend();

		for ( $i = 0; $i < 12; $i++ ) {
			self::deferred( 'hook ' . $i );
		}
		$backend->send_deferred();

		$this->assertCount( 10, $this->sink->transactions() );
	}

	public function test_discard_deferred_drops_transactions_and_their_metrics(): void {
		$backend = $this->backend();

		Monitor::start_transaction( 'hook', 'function.wp_hook', true );
		Monitor::metric( 'counter', 'inside.deferred', 1.0 );
		Monitor::finish_transaction();
		Monitor::metric( 'counter', 'outside', 1.0 );

		$backend->discard_deferred();
		$backend->flush();
		$backend->send_deferred();

		$this->assertSame( array( 'outside' ), array_column( $this->sink->metrics(), 'name' ) );
		$this->assertCount( 0, $this->sink->transactions() );
	}

	public function test_deferred_metric_only_sent_by_send_deferred(): void {
		$backend = $this->backend();

		Monitor::start_transaction( 'hook', 'function.wp_hook', true );
		Monitor::metric( 'counter', 'inside.deferred', 1.0 );
		Monitor::finish_transaction();

		$backend->flush();
		$this->assertCount( 0, $this->sink->metrics() );

		$backend->send_deferred();
		$this->assertSame( array( 'inside.deferred' ), array_column( $this->sink->metrics(), 'name' ) );
	}

	public function test_set_transaction_data_lands_in_trace_context(): void {
		$this->backend();

		Monitor::start_transaction( 'queue', 'queue.task' );
		Monitor::set_transaction_data( array( 'queue.latency_ms' => 120 ) );
		Monitor::finish_transaction();

		$this->assertSame( 120, $this->sink->transactions()[0]['contexts']['trace']['data']['queue.latency_ms'] );
	}

	public function test_has_open_transaction_follows_depth(): void {
		$this->backend();

		$this->assertFalse( Monitor::has_open_transaction() );
		Monitor::start_transaction( 'queue', 'queue.task' );
		$this->assertTrue( Monitor::has_open_transaction() );
		Monitor::finish_transaction();
		$this->assertFalse( Monitor::has_open_transaction() );
	}

	/**
	 * Order with the buyer constants as billing data.
	 */
	private static function order(): WC_Order {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Tran Thi' );
		$order->set_billing_last_name( 'Lan' );
		$order->set_billing_email( self::EMAIL );
		$order->save();

		return $order;
	}

	/**
	 * Backend that records discard_deferred() calls.
	 *
	 * @param \ArrayObject $calls Shared call list.
	 */
	private function spy( \ArrayObject $calls ): Backend {
		return new class( $calls ) implements Backend {
			public function __construct( private \ArrayObject $calls ) {}

			public function capture_exception( \Throwable $e, array $tags, array $known, array $contexts, string $level, array $fingerprint ): ?string {
				return null;
			}

			public function capture_message( string $msg, string $level, array $tags, array $fingerprint, array $known, array $contexts ): ?string {
				return null;
			}

			public function start_transaction( string $name, string $op, array $known, bool $deferred = false ): void {}

			public function finish_transaction( string $status ): void {}

			public function finish_transaction_for_http_status( int $code ): void {}

			public function span( string $op, string $description, callable $callback, callable $data_of_result, array $known ): mixed {
				return $callback();
			}

			public function log( string $level, string $msg, array $attrs, array $known ): void {}

			public function metric( string $type, string $name, float $value, string $unit, array $attrs, array $known ): void {}

			public function set_transaction_data( array $data ): void {}

			public function discard_deferred(): void {
				$this->calls->append( 'discard_deferred' );
			}

			public function send_deferred(): void {}

			public function begin_send_budget( float $seconds ): void {}

			public function check_in( string $slug, string $status, ?string $id, ?float $duration, array $schedule ): ?string {
				return null;
			}

			public function add_breadcrumb( string $category, string $message, array $data, string $level, array $known ): void {}

			public function clear_breadcrumbs(): void {}

			public function has_pending(): bool {
				return false;
			}

			public function flush(): void {}
		};
	}
}
