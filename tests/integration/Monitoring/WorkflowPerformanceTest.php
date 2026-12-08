<?php
/**
 * Workflow spans, queue latency and invoice metrics.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use ActionScheduler;
use LTTech\EinvoiceMatbao\Alert\ProgressNotifications;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRepository;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Settings;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\LarkFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use WC_Order;

/**
 * Real Action Scheduler runs with the Sentry endpoint faked at the HTTP boundary.
 */
final class WorkflowPerformanceTest extends InvoiceWorkflowTestCase {

	use LarkFixture;
	use MonitoringFixture;

	/**
	 * Fake Sentry endpoint.
	 *
	 * @var SentrySink
	 */
	private SentrySink $sink;

	/**
	 * The error_log destination before the test.
	 *
	 * @var string
	 */
	private string $previous_error_log = '';

	public function set_up(): void {
		parent::set_up();
		$this->sink               = SentrySink::install( $this->http );
		$this->previous_error_log = (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- keeps expected failure lines out of the test output.
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restoring.
		$this->reset_monitoring();
		parent::tear_down();
	}

	public function test_draft_run_has_internal_and_db_spans(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->fake_create_invoice_ok();

		$this->complete_and_run( $this->new_order() );

		$transactions = $this->sink->transactions();
		$this->assertCount( 1, $transactions );
		$spans = $transactions[0]['spans'];
		$this->assertContains( 'invoice.claim', array_column( $spans, 'description' ) );
		$this->assertContains( 'invoice.build_payload', array_column( $spans, 'description' ) );
		$this->assertContains( 'POST /api/invoice/create-invoice', array_column( $spans, 'description' ) );
		$this->assertContains( 'db.sql.query', array_column( $spans, 'op' ) );
	}

	public function test_lark_send_wraps_webhook_span(): void {
		$this->configure_matbao();
		$this->configure_lark();
		( new Settings() )->save_lark_notify( true, false );
		$this->enable_monitoring();
		$this->fake_create_invoice_ok();
		ProgressNotifications::register();

		$this->complete_and_run( $this->new_order() );
		$this->run_actions( ProgressNotifications::SEND_ACTION );

		$spans = array();
		foreach ( $this->sink->transactions() as $transaction ) {
			if ( ProgressNotifications::SEND_ACTION === $transaction['transaction'] ) {
				$spans = $transaction['spans'];
			}
		}
		$lark = array_values( array_filter( $spans, static fn( array $span ): bool => 'lark.send' === $span['description'] ) );
		$hook = array_values( array_filter( $spans, static fn( array $span ): bool => 'POST lark-webhook' === $span['description'] ) );
		$this->assertCount( 1, $lark );
		$this->assertCount( 1, $hook );
		$this->assertSame( $lark[0]['span_id'], $hook[0]['parent_span_id'] );
	}

	public function test_late_retry_has_latency_and_retry_count(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->fake_create_invoice_ok();
		$order = $this->new_order();
		$order->update_status( 'completed' );
		$invoice    = $this->invoice_of( $order );
		$repository = new InvoiceRepository();
		$this->assertNotNull( $invoice );
		foreach ( array( 1, 2 ) as $ignored ) {
			$repository->finish_attempt( $repository->start_attempt( $invoice->id ), 'failed', 'http', 503 );
		}
		as_unschedule_all_actions( DraftInvoiceWorkflow::ACTION );
		$id = as_schedule_single_action( time() - 4, DraftInvoiceWorkflow::ACTION, array( $order->get_id() ), DraftInvoiceWorkflow::GROUP );

		ActionScheduler::runner()->process_action( $id, 'einv-test' );

		$data = $this->sink->transactions()[0]['contexts']['trace']['data'];
		$this->assertGreaterThanOrEqual( 4000, $data['queue.latency_ms'] );
		$this->assertLessThan( 5500, $data['queue.latency_ms'] );
		$this->assertSame( 2, $data['queue.retry_count'] );
	}

	public function test_latency_metric_without_sampling(): void {
		$this->enable_monitoring( 0.0 );
		as_unschedule_all_actions( DraftInvoiceWorkflow::RECOVERY_ACTION );
		$id = as_schedule_single_action( time() - 1, DraftInvoiceWorkflow::RECOVERY_ACTION, array(), DraftInvoiceWorkflow::GROUP );

		ActionScheduler::runner()->process_action( $id, 'einv-test' );
		Monitor::flush();

		$this->assertSame( array(), $this->sink->transactions() );
		$metric = $this->metric( 'einvoice.queue.latency' );
		$this->assertSame( DraftInvoiceWorkflow::RECOVERY_ACTION, $metric['attributes']['hook']['value'] );
		$this->assertSame( 'distribution', $metric['type'] );
	}

	public function test_future_or_missing_schedule_latency_zero(): void {
		$this->enable_monitoring();
		$future  = as_schedule_single_action( time() + 3600, DraftInvoiceWorkflow::ACTION, array( 999998 ), DraftInvoiceWorkflow::GROUP );
		$missing = as_enqueue_async_action( DraftInvoiceWorkflow::ACTION, array( 999999 ), DraftInvoiceWorkflow::GROUP );

		ActionScheduler::runner()->process_action( $future, 'einv-test' );
		ActionScheduler::runner()->process_action( $missing, 'einv-test' );

		$transactions = $this->sink->transactions();
		$this->assertCount( 2, $transactions );
		foreach ( $transactions as $transaction ) {
			$this->assertSame( 0, $transaction['contexts']['trace']['data']['queue.latency_ms'] );
		}
	}

	public function test_draft_created_counted(): void {
		$this->configure_matbao();
		$this->enable_monitoring( 0.0 );
		$this->fake_create_invoice_ok();

		$this->complete_and_run( $this->new_order() );
		Monitor::flush();

		$this->assertEquals( 1.0, $this->metric( 'einvoice.invoice.created' )['value'] );
		$request = $this->metric( 'einvoice.matbao.request.duration', '/api/invoice/create-invoice' );
		$this->assertSame( '2xx', $request['attributes']['status_class']['value'] );
		$this->assertSame( 'millisecond', $request['unit'] );
	}

	public function test_failure_counted_by_error_code(): void {
		$this->configure_matbao();
		$this->enable_monitoring( 0.0 );
		$this->http->respond_json( self::CREATE_ROUTE, 400, array( 'message' => 'bad' ) );

		$this->complete_and_run( $this->new_order() );
		Monitor::flush();

		$this->assertSame( 'matbao_http', $this->metric( 'einvoice.invoice.failed' )['attributes']['error_code']['value'] );
	}

	public function test_transport_failure_latency(): void {
		$this->configure_matbao();
		$this->enable_monitoring( 0.0 );
		$this->fake_create_invoice_timeout();

		$this->complete_and_run( $this->new_order() );
		Monitor::flush();

		$request = $this->metric( 'einvoice.matbao.request.duration', '/api/invoice/create-invoice' );
		$this->assertSame( 'transport', $request['attributes']['status_class']['value'] );
	}

	public function test_metric_in_action_trace(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->fake_create_invoice_ok();

		$this->complete_and_run( $this->new_order() );
		Monitor::flush();

		$trace_id = $this->sink->transactions()[0]['contexts']['trace']['trace_id'];
		$this->assertSame( $trace_id, $this->metric( 'einvoice.invoice.created' )['trace_id'] );
	}

	/**
	 * Monitoring off: no SDK class is loaded and nothing is sent.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_metrics_while_off_load_no_sdk(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		Monitor::reset_for_tests();

		$this->complete_and_run( $this->new_order() );

		$this->assertFalse( class_exists( 'Sentry\\ClientBuilder', false ) );
		$this->assertSame( 0, $this->sink->request_count() );
	}

	/**
	 * The one metric of a name (and optional endpoint) sent so far.
	 *
	 * @param string      $name     Metric name.
	 * @param string|null $endpoint Endpoint attribute to match.
	 * @return array<string, mixed>
	 */
	private function metric( string $name, ?string $endpoint = null ): array {
		$found = array_values(
			array_filter(
				$this->sink->metrics(),
				static fn( array $metric ): bool => $name === $metric['name'] && ( null === $endpoint || ( $metric['attributes']['endpoint']['value'] ?? null ) === $endpoint )
			)
		);
		$this->assertCount( 1, $found, "Metric $name" );

		return $found[0];
	}

	/**
	 * A fresh order with one product.
	 */
	private function new_order(): WC_Order {
		return $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
	}
}
