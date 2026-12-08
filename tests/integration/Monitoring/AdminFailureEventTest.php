<?php
/**
 * Monitoring output of the failing Mat Bao and Lark calls of admin routes.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRecord;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRepository;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\AdminFailure;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use WC_Order;
use WP_REST_Response;

/**
 * The Sentry endpoint is faked at the HTTP boundary; routes run through rest_do_request.
 */
final class AdminFailureEventTest extends InvoiceWorkflowTestCase {

	use MonitoringFixture;

	private const ADDRESS = '12 Nguyen Trai Street';

	/**
	 * Fake Sentry endpoint.
	 *
	 * @var SentrySink
	 */
	private SentrySink $sink;

	public function set_up(): void {
		parent::set_up();
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}einvoice_matbao_invoice" ); // phpcs:ignore WordPress.DB -- rows committed by other tests would collide on order IDs.
		$this->configure_matbao();
		$this->sink = SentrySink::install( $this->http );
	}

	public function tear_down(): void {
		$this->reset_monitoring();
		parent::tear_down();
	}

	/**
	 * An invoice stopped for an admin, with a template, created through the real workflow.
	 *
	 * @param string $status Status to force.
	 * @param string $code   Error code to record.
	 */
	private function invoice( string $status = InvoiceStatus::NEEDS_ATTENTION, string $code = '' ): InvoiceRecord {
		$this->fake_create_invoice_timeout();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->set_billing_address_1( self::ADDRESS );
		$order->save();
		$this->complete_and_run( $order );
		as_unschedule_all_actions( DraftInvoiceWorkflow::ACTION );

		return $this->stopped( $order, $status, $code );
	}

	private function stopped( WC_Order $order, string $status, string $code ): InvoiceRecord {
		$repository = new InvoiceRepository();
		$record     = $this->invoice_of( $order );
		$this->assertNotNull( $record );
		$repository->update_status( $record->id, $status, '', '' === $code ? array() : array( 'error_code' => $code ) );
		$record = $repository->find( $record->id );
		$this->assertNotNull( $record );

		return $record;
	}

	/**
	 * A created draft.
	 */
	private function created_draft(): InvoiceRecord {
		$this->fake_create_invoice_ok( 'ZHJhZnQtMQ==' );
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$this->complete_and_run( $order );
		$record = $this->invoice_of( $order );
		$this->assertNotNull( $record );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $record->status );

		return $record;
	}

	private function save_lark(): void {
		$this->htmx(
			'POST',
			'/settings/lark',
			array(
				'webhook_url' => self::LARK_WEBHOOK,
				'secret'      => self::LARK_SECRET,
			)
		);
	}

	private function fail_lookup( int $status = 503, string $body = 'down' ): void {
		$this->http->respond_raw( self::LOOKUP_ROUTE, $status, $body );
	}

	/**
	 * Starts monitoring once the fixtures are in place, so their own events are not counted.
	 */
	private function monitor(): void {
		$this->enable_monitoring();
	}

	/**
	 * Events of the admin component.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function admin_events(): array {
		Monitor::flush();

		return array_values( array_filter( $this->sink->events(), static fn( array $e ): bool => 'admin' === ( $e['tags']['component'] ?? '' ) ) );
	}

	private function check( InvoiceRecord $invoice ): WP_REST_Response {
		return $this->htmx( 'POST', '/invoices/' . $invoice->id . '/check' );
	}

	public function test_status_check_http_failure(): void {
		$invoice = $this->invoice();
		$this->fail_lookup();
		$this->monitor();

		$this->check( $invoice );

		$events = $this->admin_events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'warning', $events[0]['level'] );
		$this->assertSame( 'invoices.check_status', $events[0]['tags']['route'] );
		$this->assertSame( 'http', $events[0]['tags']['error_kind'] );
	}

	public function test_same_failure_same_fingerprint(): void {
		$first  = $this->invoice();
		$second = $this->invoice();
		$this->fail_lookup();
		$this->monitor();

		$this->check( $first );
		$this->check( $second );

		$events = $this->admin_events();
		$this->assertCount( 2, $events );
		$this->assertSame( array( 'admin-matbao', 'invoices.check_status', 'http' ), $events[0]['fingerprint'] );
		$this->assertSame( $events[0]['fingerprint'], $events[1]['fingerprint'] );
	}

	public function test_buyer_address_redacted(): void {
		$invoice = $this->invoice();
		$this->http->respond_json(
			self::LOOKUP_ROUTE,
			400,
			array(
				'errorCode' => 400,
				'message'   => 'Dia chi ' . self::ADDRESS . ' khong hop le',
				'success'   => false,
			)
		);
		$this->monitor();

		$response = $this->check( $invoice );

		// The admin sees Mat Bao's message, so the exception message really carries the address.
		$this->assertStringContainsString( self::ADDRESS, $this->html( $response ) );
		$this->assertCount( 1, $this->admin_events() );
		foreach ( $this->sink->raw_bodies() as $body ) {
			$this->assertStringNotContainsString( self::ADDRESS, $body );
		}
	}

	public function test_lark_test_failure(): void {
		$this->save_lark();
		$this->http->respond_json(
			'POST ' . (string) wp_parse_url( self::LARK_WEBHOOK, PHP_URL_PATH ),
			200,
			array(
				'code' => 19021,
				'msg'  => self::lark_echo(),
			)
		);
		$this->monitor();

		$response = $this->htmx( 'POST', '/settings/lark/test' );

		// Lark's message reaches the exception, so the absence checks below can bite.
		$this->assertStringContainsString( self::LARK_SECRET, $this->html( $response ) );
		$events = $this->admin_events();
		$this->assertCount( 1, $events );
		$this->assertSame( 'settings.test_lark', $events[0]['tags']['route'] );
		$this->assertSame( 'lark', $events[0]['tags']['error_kind'] );
		foreach ( $this->sink->raw_bodies() as $body ) {
			$this->assertStringNotContainsString( 'open.larksuite.com', $body );
			$this->assertStringNotContainsString( '00000000-fake-hook', $body );
			$this->assertStringNotContainsString( self::LARK_SECRET, $body );
		}
	}

	/**
	 * A Lark rejection that echoes the webhook and its secret back.
	 */
	private static function lark_echo(): string {
		return 'bad hook ' . self::LARK_WEBHOOK . ' secret ' . self::LARK_SECRET;
	}

	/**
	 * The seven admin route keys.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function routes(): array {
		return array_combine( AdminFailure::ROUTES, array_map( static fn( string $route ): array => array( $route ), AdminFailure::ROUTES ) );
	}

	/**
	 * Fires the request of a route against a failing Mat Bao or Lark.
	 *
	 * @param string $route Route key.
	 * @throws \InvalidArgumentException For an unknown route.
	 */
	private function fire( string $route ): void {
		switch ( $route ) {
			case 'invoices.check_status':
				$invoice = $this->invoice();
				$this->fail_lookup();
				$this->monitor();
				$this->check( $invoice );
				return;
			case 'invoices.resend_lost_draft':
				$invoice = $this->created_draft();
				$this->fail_lookup();
				$this->monitor();
				$this->htmx(
					'POST',
					'/invoices/' . $invoice->id . '/resend',
					array(
						'confirm'      => '1',
						'confirm_lost' => '1',
					)
				);
				return;
			case 'invoices.resend_template_change':
				$invoice = $this->invoice( InvoiceStatus::NEEDS_ATTENTION, 'template_changed' );
				$this->fail_lookup();
				$this->monitor();
				$this->htmx(
					'POST',
					'/invoices/' . $invoice->id . '/resend',
					array(
						'confirm'            => '1',
						'confirm_no_invoice' => '1',
						'confirm_reference'  => $invoice->reference,
					)
				);
				return;
			case 'settings.test_matbao':
				$this->http->respond_raw( 'POST /api/auth/login', 503, 'down' );
				$this->monitor();
				$this->htmx( 'POST', '/settings/matbao/test' );
				return;
			case 'settings.list_templates':
				$this->http->respond_raw( 'POST /api/auth/login', 503, 'down' );
				$this->monitor();
				$this->htmx( 'GET', '/settings/templates' );
				return;
			case 'settings.save_template':
				$this->http->respond_raw( 'POST /api/auth/login', 503, 'down' );
				$this->monitor();
				$this->htmx( 'POST', '/settings/template', array( 'template' => '1|C26TAT' ) );
				return;
			case 'settings.test_lark':
				$this->save_lark();
				$this->http->respond_json(
					'POST ' . (string) wp_parse_url( self::LARK_WEBHOOK, PHP_URL_PATH ),
					200,
					array(
						'code' => 1,
						'msg'  => 'no',
					)
				);
				$this->monitor();
				$this->htmx( 'POST', '/settings/lark/test' );
				return;
			default:
				throw new \InvalidArgumentException( 'Unknown route ' . $route ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test.
		}
	}

	/**
	 * Every route reports under its own key.
	 *
	 * @dataProvider routes
	 *
	 * @param string $route Route key.
	 */
	public function test_each_route_key( string $route ): void {
		$this->fire( $route );

		$events = $this->admin_events();
		$this->assertCount( 1, $events );
		$this->assertSame( $route, $events[0]['tags']['route'] );
	}

	public function test_response_identical_on_and_off(): void {
		$invoice = $this->invoice();
		$this->fail_lookup();

		$off = $this->check( $invoice );
		$this->monitor();
		$on = $this->check( $invoice );

		$this->assertSame( $off->get_status(), $on->get_status() );
		$this->assertSame( $off->get_data(), $on->get_data() );
	}

	public function test_off_sends_nothing(): void {
		$this->http->respond_raw( 'POST /api/auth/login', 401, 'no' );
		Monitor::reset_for_tests();

		$this->htmx( 'POST', '/settings/matbao/test' );
		Monitor::flush();

		$this->assertSame( 0, $this->sink->request_count() );
	}
}
