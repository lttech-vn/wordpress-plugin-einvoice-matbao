<?php
/**
 * Issues, status logs and HTTP spans reported from the invoice workflow.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use LTTech\EinvoiceMatbao\Alert\InvoiceAlerts;
use LTTech\EinvoiceMatbao\CredentialStore;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\InvoiceErrorCode;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRepository;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Invoice\OrderChangeWatcher;
use LTTech\EinvoiceMatbao\Lark\LarkWebhook;
use LTTech\EinvoiceMatbao\Matbao\MatbaoClient;
use LTTech\EinvoiceMatbao\Matbao\MatbaoError;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\LarkFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use RuntimeException;
use WC_Order;

/**
 * Real orders go through the workflow with Mat Bao, Lark and the Sentry endpoint faked at the
 * HTTP boundary.
 */
final class WorkflowMonitoringTest extends InvoiceWorkflowTestCase {

	use LarkFixture;
	use MonitoringFixture;

	private const ADDRESS = '12 Nguyen Trai Street';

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
		InvoiceAlerts::register();
		$this->sink               = SentrySink::install( $this->http );
		$this->previous_error_log = (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- keeps expected failure lines out of the test output.
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restoring.
		OrderChangeWatcher::reset();
		$this->reset_monitoring();
		parent::tear_down();
	}

	public function test_unexpected_error_reported(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$token = str_repeat( 'aB3', 12 );
		$this->http->respond_with(
			self::CREATE_ROUTE,
			static function () use ( $token ): never {
				throw new RuntimeException( 'token ' . $token . ' at https://internal.example/path' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test fixture, never rendered.
			}
		);
		$order = $this->new_order();

		$this->complete_and_run( $order );

		$errors = $this->events_of_level( 'error' );
		$this->assertCount( 1, $errors );
		$event = $errors[0];
		$this->assertNotEmpty( $event['exception']['values'][0]['stacktrace']['frames'] ?? array() );
		$this->assertSame( (string) $order->get_id(), $event['tags']['order_id'] );
		$this->assertSame( 'draft_workflow', $event['tags']['component'] );
		$this->assertSame( $order->get_id(), $event['contexts']['invoice']['order_id'] );
		$value = (string) $event['exception']['values'][0]['value'];
		$this->assertStringNotContainsString( $token, $value );
		$this->assertStringNotContainsString( 'internal.example', $value );
		$this->assertCount( 1, $this->events_of_level( 'warning' ), 'The needs-attention event is separate.' );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$this->assertSame( 'unexpected', $record->error_code );
	}

	public function test_needs_attention_once_per_alert(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->fake_create_invoice_timeout();
		$this->fake_lookup_not_found();
		$order = $this->new_order();
		$order->update_status( 'completed' );

		for ( $run = 0; $run < 6; $run++ ) {
			$this->run_queued_draft_actions();
		}

		$this->assertSame( InvoiceStatus::NEEDS_ATTENTION, $this->invoice_of( $order )?->status );
		$warnings = $this->events_of_level( 'warning' );
		$this->assertCount( 1, $warnings, 'Both hooks fire, the alert store dedupes.' );
		$this->assertSame( array( 'needs-attention', 'matbao_transport' ), $warnings[0]['fingerprint'] );
		$this->assertSame( 'matbao_transport', $warnings[0]['tags']['error_code'] );
		$this->assertSame( 'matbao', $warnings[0]['tags']['error_kind'] );
		$this->assertSame( InvoiceStatus::NEEDS_ATTENTION, $warnings[0]['tags']['invoice.status'] );
		$this->assertSame( (string) $order->get_id(), $warnings[0]['tags']['order_id'] );
	}

	public function test_same_code_two_orders_same_fingerprint(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->http->respond_json( self::CREATE_ROUTE, 400, array( 'message' => 'Sai dữ liệu' ) );

		$first  = $this->new_order();
		$second = $this->new_order();
		$this->complete_and_run( $first );
		$this->complete_and_run( $second );

		$warnings = $this->events_of_level( 'warning' );
		$this->assertCount( 2, $warnings );
		$this->assertSame( array( 'needs-attention', 'matbao_http' ), $warnings[0]['fingerprint'] );
		$this->assertSame( $warnings[0]['fingerprint'], $warnings[1]['fingerprint'] );
		$this->assertNotSame( $warnings[0]['tags']['order_id'], $warnings[1]['tags']['order_id'] );
	}

	public function test_status_changes_logged(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->fake_create_invoice_ok();
		$order = $this->new_order();

		$this->complete_and_run( $order );
		Monitor::flush();

		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$changes = array_values(
			array_map(
				static fn( array $log ): string => $log['attributes']['from']['value'] . '→' . $log['attributes']['to']['value'],
				array_filter( $this->sink->logs(), static fn( array $log ): bool => 'invoice status changed' === $log['body'] )
			)
		);
		$this->assertSame( array( 'pending→sending', 'sending→draft_created' ), $changes );
		$logs = array_values( array_filter( $this->sink->logs(), static fn( array $log ): bool => 'invoice status changed' === $log['body'] ) );
		$this->assertSame( 'info', $logs[0]['level'] );
		$this->assertSame( $invoice->id, $logs[0]['attributes']['invoice.id']['value'] );
		$this->assertArrayHasKey( 'error_code', $logs[1]['attributes'] );
	}

	public function test_matbao_spans(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->fake_create_invoice_ok();
		$credentials = ( new CredentialStore() )->matbao();
		$this->assertNotNull( $credentials );
		( new MatbaoClient( $credentials ) )->forget_token();
		$order = $this->new_order();

		Monitor::start_transaction( 't', 'queue.task' );
		$this->complete_and_run( $order );
		Monitor::finish_transaction();

		$transactions = $this->sink->transactions();
		$this->assertCount( 1, $transactions );
		$spans = array();
		foreach ( $transactions[0]['spans'] as $span ) {
			$spans[ $span['description'] ] = $span;
		}
		$this->assertArrayHasKey( 'POST /api/auth/login', $spans );
		$this->assertArrayHasKey( 'POST /api/invoice/create-invoice', $spans );
		$this->assertSame( 'http.client', $spans['POST /api/invoice/create-invoice']['op'] );
		$this->assertSame( 200, $spans['POST /api/auth/login']['data']['http.response.status_code'] );
		$this->assertSame( 200, $spans['POST /api/invoice/create-invoice']['data']['http.response.status_code'] );
		$encoded = (string) wp_json_encode( $transactions[0]['spans'] );
		foreach ( array( 'Authorization', 'Bearer', 'fake-token-1', self::PASSWORD, self::USERNAME, 'MTChieu', 'KHMSHDon' ) as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, $encoded, $forbidden );
		}
	}

	public function test_matbao_transport_failure_marks_span_error(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->http->respond_with( self::CREATE_ROUTE, static fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'cURL error 6: could not resolve host' ) );
		$credentials = ( new CredentialStore() )->matbao();
		$this->assertNotNull( $credentials );
		( new MatbaoClient( $credentials ) )->forget_token();

		Monitor::start_transaction( 't', 'queue.task' );
		$this->complete_and_run( $this->new_order() );
		Monitor::finish_transaction();

		$spans = array_values( array_filter( $this->sink->transactions()[0]['spans'], static fn( array $span ): bool => 'POST /api/invoice/create-invoice' === $span['description'] ) );
		$this->assertNotEmpty( $spans );
		$this->assertSame( 'http_request_failed', $spans[0]['data']['error.type'] );
		$this->assertSame( 'internal_error', $spans[0]['status'] );
	}

	public function test_matbao_timeout_marks_span_deadline_exceeded(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->http->respond_with( self::CREATE_ROUTE, static fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 15001 milliseconds' ) );
		$credentials = ( new CredentialStore() )->matbao();
		$this->assertNotNull( $credentials );
		( new MatbaoClient( $credentials ) )->forget_token();

		Monitor::start_transaction( 't', 'queue.task' );
		$this->complete_and_run( $this->new_order() );
		Monitor::finish_transaction();

		$spans = array_values( array_filter( $this->sink->transactions()[0]['spans'], static fn( array $span ): bool => 'POST /api/invoice/create-invoice' === $span['description'] ) );
		$this->assertNotEmpty( $spans );
		$this->assertSame( 'deadline_exceeded', $spans[0]['status'] );
	}

	public function test_lark_failure_has_no_webhook(): void {
		$this->enable_monitoring();
		$this->with_encryption_key();
		( new CredentialStore() )->save_lark( new LarkWebhook( self::LARK_WEBHOOK, self::LARK_SECRET ) );
		$lark_route = 'POST ' . (string) wp_parse_url( self::LARK_WEBHOOK, PHP_URL_PATH );
		$this->http->respond_json( $lark_route, 500, array( 'msg' => 'boom ' . self::LARK_WEBHOOK . ' secret=' . self::LARK_SECRET . ' hook=' . basename( (string) wp_parse_url( self::LARK_WEBHOOK, PHP_URL_PATH ) ) ) );
		$this->configure_matbao();
		$this->http->respond_json( self::CREATE_ROUTE, 400, array( 'message' => 'Sai dữ liệu' ) );
		$this->complete_and_run( $this->new_order() );

		Monitor::start_transaction( 'alerts', 'queue.task' );
		$runs = 0;
		while ( $runs < 6 && $this->run_actions( InvoiceAlerts::SEND_ACTION ) > 0 ) {
			++$runs;
		}
		Monitor::finish_transaction();

		$lark_errors = array_values( array_filter( $this->events_of_level( 'error' ), static fn( array $event ): bool => 'invoice_alerts' === ( $event['tags']['component'] ?? '' ) ) );
		$this->assertCount( 1, $lark_errors, 'The final Lark failure is reported once.' );
		// Plugin actions are traced too, so the earlier draft run is its own transaction: take the alerts one.
		$alerts = array_values( array_filter( $this->sink->transactions(), static fn( array $transaction ): bool => 'alerts' === $transaction['transaction'] ) );
		$this->assertCount( 1, $alerts );
		$spans = array_values( array_filter( $alerts[0]['spans'], static fn( array $span ): bool => ! str_starts_with( (string) $span['op'], 'db' ) ) );
		$this->assertNotEmpty( $spans );
		foreach ( $spans as $span ) {
			$this->assertSame( 'POST lark-webhook', $span['description'] );
			$this->assertSame( 500, $span['data']['http.response.status_code'] );
			$this->assertSame( 'internal_error', $span['status'] );
		}
		$path = (string) wp_parse_url( self::LARK_WEBHOOK, PHP_URL_PATH );
		foreach ( $this->sink->raw_bodies() as $body ) {
			$this->assertStringNotContainsString( 'open.larksuite.com', $body );
			$this->assertStringNotContainsString( $path, $body );
			$this->assertStringNotContainsString( '00000000-fake-hook', $body );
			$this->assertStringNotContainsString( self::LARK_SECRET, $body );
		}
	}

	public function test_address_echoed_by_matbao_is_redacted(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->http->respond_json( self::CREATE_ROUTE, 400, array( 'message' => 'Địa chỉ ' . self::ADDRESS . ' không hợp lệ' ) );
		$rejected = $this->new_order( self::ADDRESS );
		$this->complete_and_run( $rejected );

		$this->http->respond_with(
			self::CREATE_ROUTE,
			static function (): never {
				throw new RuntimeException( 'Mat Bao echoed ' . self::ADDRESS ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test fixture, never rendered.
			}
		);
		$crashed = $this->new_order( self::ADDRESS );
		$this->complete_and_run( $crashed );
		Monitor::flush();

		$attempts = $this->attempts_of( $this->invoice_of( $rejected ) ?? $this->fail( 'No invoice.' ) );
		$this->assertStringContainsString( self::ADDRESS, (string) $attempts[0]['message'], 'Mat Bao did echo the address.' );
		$this->assertCount( 1, $this->events_of_level( 'error' ) );
		$this->assertStringContainsString( '[filtered]', (string) $this->events_of_level( 'error' )[0]['exception']['values'][0]['value'] );
		$this->assertNotEmpty( $this->sink->logs() );
		foreach ( $this->sink->raw_bodies() as $body ) {
			$this->assertStringNotContainsString( self::ADDRESS, $body );
		}
	}

	public function test_order_watcher_failure_reported(): void {
		$this->enable_monitoring();
		$order = $this->new_order();
		OrderChangeWatcher::queue( $order->get_id() );
		$this->fail_invoice_reads();

		$written = self::error_log_of( array( OrderChangeWatcher::class, 'flush' ) );
		Monitor::flush();

		$this->assertStringContainsString( 'einvoice-matbao: order change check failed (RuntimeException).', $written );
		$errors = $this->events_of_level( 'error' );
		$this->assertCount( 1, $errors );
		$this->assertSame( 'order_watcher', $errors[0]['tags']['component'] );
		$this->assertSame( (string) $order->get_id(), $errors[0]['tags']['order_id'] );
		$error_logs = array_values( array_filter( $this->sink->logs(), static fn( array $log ): bool => 'error' === $log['level'] ) );
		$this->assertCount( 1, $error_logs );
		$this->assertSame( 'RuntimeException', $error_logs[0]['attributes']['exception.type']['value'] );
	}

	public function test_disabled_behaviour_unchanged(): void {
		Monitor::reset_for_tests();
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$this->complete_and_run( $this->new_order() );

		$order = $this->new_order();
		OrderChangeWatcher::queue( $order->get_id() );
		$this->fail_invoice_reads();
		$written = self::error_log_of( array( OrderChangeWatcher::class, 'flush' ) );
		Monitor::flush();

		$this->assertStringContainsString( 'einvoice-matbao: order change check failed (RuntimeException).', $written );
		$this->assertSame( 0, $this->sink->request_count() );
	}

	public function test_server_down_keeps_invoice_flow(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->sink->fail_transport();
		$this->http->respond_json( self::CREATE_ROUTE, 503, array( 'message' => 'busy' ) );
		$order = $this->new_order();

		// The transaction forces an envelope send, so the failing transport is really hit.
		Monitor::start_transaction( 't', 'queue.task' );
		$this->complete_and_run( $order );
		Monitor::finish_transaction();
		Monitor::flush();

		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::PENDING, $invoice?->status );
		$this->assertSame( 'matbao_http_temporary', $invoice->error_code );
		$this->assertEqualsWithDelta( 60, (int) $this->seconds_until_next_draft_action(), 5 );
		$this->assertSame( 1, $this->sink->request_count(), 'One attempt; the backoff drops the rest.' );
	}

	public function test_status_write_adds_no_query_when_monitoring_is_off(): void {
		global $wpdb;
		Monitor::reset_for_tests();
		Monitor::log( 'info', 'resolves the (disabled) backend before counting' );
		$repository = new InvoiceRepository();
		$repository->reserve( 9001, 'REF9001', 'Buyer', InvoiceStatus::PENDING );
		$invoice = $repository->find_by_order( 9001 );
		$this->assertNotNull( $invoice );

		$before = $wpdb->num_queries;
		$repository->update_status( $invoice->id, InvoiceStatus::FAILED, 'x' );

		$this->assertSame( 1, $wpdb->num_queries - $before, 'Only the UPDATE runs.' );
	}

	public function test_status_log_uses_the_caller_known_from_when_another_writer_interleaves(): void {
		global $wpdb;
		$this->enable_monitoring();
		$repository = new InvoiceRepository();
		$repository->reserve( 9002, 'REF9002', 'Buyer', InvoiceStatus::PENDING );
		$invoice = $repository->find_by_order( 9002 );
		$this->assertNotNull( $invoice );
		$this->assertTrue( $repository->claim( $invoice->id, InvoiceStatus::PENDING, InvoiceStatus::SENDING ) );
		// Another writer moves the row before this runner records its outcome.
		$wpdb->update( $wpdb->prefix . 'einvoice_matbao_invoice', array( 'status' => InvoiceStatus::DRAFT_CREATED ), array( 'id' => $invoice->id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- simulates a concurrent writer.

		$repository->update_status( $invoice->id, InvoiceStatus::DRAFT_CREATED, '', array(), InvoiceStatus::SENDING );
		$repository->record_error( $invoice->id, InvoiceErrorCode::UNEXPECTED, 'x' );
		Monitor::flush();

		$changes = array_map(
			static fn( array $log ): string => $log['attributes']['from']['value'] . '→' . $log['attributes']['to']['value'],
			array_values( array_filter( $this->sink->logs(), static fn( array $log ): bool => 'invoice status changed' === $log['body'] ) )
		);
		$this->assertSame( array( 'pending→sending', 'sending→draft_created', 'unknown→failed' ), $changes );
	}

	public function test_slow_sink_success_keeps_invoice_flow(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$sink = $this->sink;
		$this->http->respond_with(
			'POST /api/3/envelope/',
			static function () use ( $sink ) {
				usleep( 1_500_000 );

				return $sink->respond();
			}
		);
		$this->fake_create_invoice_ok();
		$order = $this->new_order();

		Monitor::start_transaction( 't', 'queue.task' );
		$this->complete_and_run( $order );
		Monitor::finish_transaction();
		Monitor::flush();

		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->assertSame( array( 't' ), array_column( $this->sink->transactions(), 'transaction' ) );
		foreach ( $this->http->raw_requests() as $request ) {
			if ( 'sentry.test' === wp_parse_url( $request['url'], PHP_URL_HOST ) ) {
				$this->assertSame( 3.0, $request['args']['timeout'] );
			}
		}
	}

	public function test_needs_attention_carries_last_run_steps(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->http->respond_json( self::CREATE_ROUTE, 503, array( 'message' => 'busy' ) );
		$this->fake_lookup_not_found();
		$order = $this->new_order();
		$order->update_status( 'completed' );

		// Attempts 1-5 retry; the 6th exhausts the retries (tries > backoff count).
		for ( $run = 0; $run < 5; $run++ ) {
			$this->run_queued_draft_actions();
		}
		$this->assertSame( InvoiceStatus::PENDING, $this->invoice_of( $order )?->status );
		$this->assertCount( 0, $this->events_of_level( 'warning' ) );

		$this->run_queued_draft_actions();

		$this->assertSame( InvoiceStatus::NEEDS_ATTENTION, $this->invoice_of( $order )?->status );
		$warnings = $this->events_of_level( 'warning' );
		$this->assertCount( 1, $warnings );
		$crumbs = array_values( (array) ( $warnings[0]['breadcrumbs']['values'] ?? array() ) );
		$labels = array_map( static fn( array $b ): string => ( $b['category'] ?? '' ) . '/' . ( $b['message'] ?? '' ), $crumbs );
		$this->assertSame( 1, count( array_keys( $labels, 'invoice.workflow/claim', true ) ), 'Only the last run.' );
		$this->assertContains( 'invoice.workflow/payload', $labels );
		$this->assertContains( 'matbao/POST /api/invoice/create-invoice', $labels );
		$this->assertContains( 'log/invoice status changed', $labels );
		$this->assertNotContains( 'invoice.workflow/retry', $labels, 'The final run schedules no retry.' );
		$payload = $crumbs[ array_search( 'invoice.workflow/payload', $labels, true ) ];
		$this->assertSame( 1, $payload['data']['lines'] );
		$matbao = $crumbs[ array_search( 'matbao/POST /api/invoice/create-invoice', $labels, true ) ];
		$this->assertSame( 503, $matbao['data']['status'] );
		$this->assertSame( 'http', $matbao['data']['error_kind'] );
	}

	public function test_status_change_breadcrumb_before_unexpected_error(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->http->respond_with(
			self::CREATE_ROUTE,
			static function (): never {
				throw new RuntimeException( 'boom' );
			}
		);
		$this->complete_and_run( $this->new_order() );

		$errors = $this->events_of_level( 'error' );
		$this->assertCount( 1, $errors );
		$changes = array_values( array_filter( (array) $errors[0]['breadcrumbs']['values'], static fn( array $b ): bool => 'invoice status changed' === $b['message'] ) );
		$this->assertNotEmpty( $changes );
		$this->assertSame( 'pending', $changes[0]['data']['from'] );
		$this->assertSame( 'sending', $changes[0]['data']['to'] );
	}

	public function test_retry_breadcrumb(): void {
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->http->respond_json( self::CREATE_ROUTE, 503, array( 'message' => 'busy' ) );

		$this->complete_and_run( $this->new_order() );
		Monitor::capture_message( 'probe', 'info' );

		$probe = array_values( array_filter( $this->sink->events(), static fn( array $e ): bool => 'probe' === ( $e['message'] ?? $e['logentry']['message'] ?? '' ) ) );
		$this->assertCount( 1, $probe );
		$retry = array_values( array_filter( (array) $probe[0]['breadcrumbs']['values'], static fn( array $b ): bool => 'retry' === $b['message'] ) );
		$this->assertCount( 1, $retry );
		$this->assertSame( 'invoice.workflow', $retry[0]['category'] );
		$this->assertSame( 1, $retry[0]['data']['attempt'] );
		$this->assertSame( DraftInvoiceWorkflow::BACKOFF_SECONDS[0], $retry[0]['data']['delay'] );
	}

	public function test_breadcrumbs_carry_no_body_or_token(): void {
		$lookup_code = 'LOOKUP-SECRET-7788';
		$this->configure_matbao();
		$this->enable_monitoring();
		$this->http->respond_json( self::CREATE_ROUTE, 503, array( 'message' => 'busy' ) );
		$this->http->respond_json( 'POST /api/invoice/download-invoice', 503, array( 'message' => 'busy' ) );
		$this->complete_and_run( $this->new_order() );
		$credentials = ( new CredentialStore() )->matbao();
		$this->assertNotNull( $credentials );
		$failure = null;
		try {
			( new MatbaoClient( $credentials ) )->download_invoice_pdf( 'invoice-id-secret', $lookup_code );
		} catch ( MatbaoError $error ) {
			$failure = $error;
		}
		$this->assertInstanceOf( MatbaoError::class, $failure, 'The failed request leaves a breadcrumb.' );
		Monitor::capture_message( 'probe', 'info' );

		$probe = array_values( array_filter( $this->sink->events(), static fn( array $e ): bool => 'probe' === ( $e['message'] ?? $e['logentry']['message'] ?? '' ) ) );
		$this->assertCount( 1, $probe );
		$crumbs = (array) $probe[0]['breadcrumbs']['values'];
		$matbao = array_values( array_filter( $crumbs, static fn( array $c ): bool => 'matbao' === $c['category'] ) );
		$this->assertContains( 'POST /api/invoice/download-invoice', array_column( $matbao, 'message' ) );
		foreach ( $matbao as $crumb ) {
			$this->assertSame( array(), array_diff( array_keys( (array) $crumb['data'] ), array( 'status', 'api_code', 'error_kind' ) ) );
		}

		$sent      = $this->sent_invoices()[0];
		$forbidden = array( 'Bearer', 'Authorization', 'fake-token-1', $lookup_code, 'invoice-id-secret', 'DSHHDVu', 'KHMSHDon', 'MTChieu', (string) $sent['MTChieu'], self::PASSWORD, self::USERNAME );
		$bodies    = $this->sink->raw_bodies();
		$this->assertNotEmpty( $bodies );
		foreach ( $bodies as $body ) {
			foreach ( $forbidden as $value ) {
				$this->assertStringNotContainsString( $value, $body, $value );
			}
		}
	}

	/**
	 * A pending order with one line, optionally with a billing address.
	 *
	 * @param string $address Billing address line 1.
	 */
	private function new_order( string $address = '' ): WC_Order {
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		if ( '' !== $address ) {
			$order->set_billing_address_1( $address );
			$order->save();
		}

		return $order;
	}

	/**
	 * Events of one level. The SDK leaves `level` out of exception events, which the Sentry
	 * protocol reads as `error`.
	 *
	 * @param string $level Sentry level.
	 * @return list<array<string, mixed>>
	 */
	private function events_of_level( string $level ): array {
		return array_values( array_filter( $this->sink->events(), static fn( array $event ): bool => ( $event['level'] ?? 'error' ) === $level ) );
	}

	/**
	 * Makes every read of the invoice table throw, so the order change check fails.
	 */
	private function fail_invoice_reads(): void {
		add_filter(
			'query',
			static function ( string $query ): string {
				if ( str_starts_with( ltrim( $query ), 'SELECT' ) && str_contains( $query, 'einvoice_matbao_invoice' ) ) {
					throw new RuntimeException( 'invoice table unavailable' );
				}

				return $query;
			}
		);
	}
}
