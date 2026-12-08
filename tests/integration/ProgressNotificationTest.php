<?php
/**
 * Lark progress messages for new drafts and completed invoices, at the workflow seam.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use LTTech\EinvoiceMatbao\Alert\AdminAlertNotice;
use LTTech\EinvoiceMatbao\Alert\AlertStore;
use LTTech\EinvoiceMatbao\Alert\InvoiceAlerts;
use LTTech\EinvoiceMatbao\Alert\ProgressNotifications;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRecord;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Invoice\MatbaoStatusSync;
use LTTech\EinvoiceMatbao\Invoice\SyncOutcome;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Plugin;
use LTTech\EinvoiceMatbao\Settings;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\LarkFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use WC_Order;

/**
 * Real orders go through the workflow and the status sync with Mat Bao, Lark and Sentry faked at
 * the HTTP boundary.
 */
final class ProgressNotificationTest extends InvoiceWorkflowTestCase {

	use LarkFixture;
	use MonitoringFixture;

	private const SECRET_NOTE = 'GhiChuBiMat-079012345678';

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
		ProgressNotifications::register();
		$this->sink               = SentrySink::install( $this->http );
		$this->previous_error_log = (string) ini_set( 'error_log', '/dev/null' ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- keeps expected failure lines out of the test output.
		$this->configure_matbao();
		$this->configure_lark();
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_error_log ); // phpcs:ignore WordPress.PHP.IniSet.Risky -- restoring.
		$this->reset_monitoring();
		parent::tear_down();
	}

	public function test_new_draft_sends_one_message(): void {
		$this->notify( true, false );
		$this->fake_create_invoice_ok();

		$order = $this->completed_order();

		$this->assertCount( 0, $this->http->requests_to( $this->lark_route() ), 'Nothing is sent before the queue runs.' );
		$this->assertSame( 1, $this->run_progress() );
		$texts = $this->texts();
		$this->assertCount( 1, $texts );
		$this->assertStringContainsString( 'Đã tạo hóa đơn nháp', $texts[0] );
		$this->assertStringContainsString( '#' . $order->get_id(), $texts[0] );
		$this->assertStringContainsString( $order->get_edit_order_url(), $texts[0] );
	}

	public function test_adopted_draft_sends_one_message(): void {
		$this->notify( true, false );
		$this->fake_create_invoice_timeout();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();
		$this->assertSame( 0, $this->run_progress() );

		$this->fake_lookup_found( 'ZXhpc3Rpbmc=' );
		$this->run_queued_draft_actions();
		$this->run_progress();

		$this->assertSame( 'ZXhpc3Rpbmc=', $this->invoice_of( $order )?->matbao_invoice_id );
		$texts = $this->texts();
		$this->assertCount( 1, $texts );
		$this->assertStringContainsString( 'Đã tạo hóa đơn nháp', $texts[0] );
	}

	public function test_recreated_draft_sends_another_message(): void {
		$this->notify( true, false );
		$this->fake_create_invoice_ok( 'Zmlyc3Q=' );
		$order = $this->completed_order();
		$this->run_progress();
		$this->assertCount( 1, $this->texts() );

		// The draft is deleted on Mat Bao: the sync marks it, then the admin confirms the resend.
		$this->fake_lookup_not_found();
		( new MatbaoStatusSync() )->sync_one( $this->invoice( $order ) );
		$this->assertSame( 0, $this->invoice( $order )->matbao_status );
		$this->fake_create_invoice_ok( 'c2Vjb25k' );
		$this->assertTrue( DraftInvoiceWorkflow::restart( $order->get_id(), InvoiceStatus::DRAFT_CREATED ) );
		$this->run_queued_draft_actions();
		$this->run_progress();

		$this->assertSame( 'c2Vjb25k', $this->invoice( $order )->matbao_invoice_id );
		$this->assertCount( 2, $this->texts() );
	}

	public function test_draft_with_tax_warning_still_notifies(): void {
		$this->notify( true, false );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '60000', self::CLASS_EIGHT ), 1 ) ) );
		$order->set_cart_tax( '4445' );
		$order->save();

		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();
		$this->run_progress();

		$this->assertSame( 'tax_total_mismatch', $this->invoice( $order )->error_code );
		$this->assertCount( 1, $this->texts() );
		$this->assertContains( 'tax_total_mismatch', $this->alert_codes( $order ) );
	}

	public function test_failed_create_sends_no_progress_message(): void {
		$this->notify( true, true );
		$this->http->respond_json( self::CREATE_ROUTE, 400, array( 'message' => 'Sai dữ liệu' ) );

		$this->completed_order();

		$this->assertSame( 0, $this->run_progress() );
		$this->assertCount( 0, $this->texts() );
	}

	public function test_issued_by_sync_sends_one_message(): void {
		$this->notify( false, true );
		$order = $this->draft_order();
		$this->sync_status( $order, 1 );

		$this->sync_status( $order, 4 );
		$this->run_progress();

		$texts = $this->texts();
		$this->assertCount( 1, $texts );
		$this->assertStringContainsString( 'Hóa đơn đã hoàn tất', $texts[0] );
		$this->assertStringContainsString( '#' . $order->get_id(), $texts[0] );
		$this->assertStringContainsString( 'Đã cấp mã/tiếp nhận', $texts[0] );
		$this->assertStringContainsString( $order->get_edit_order_url(), $texts[0] );
	}

	public function test_form04_approved_sends_message(): void {
		$this->notify( false, true );
		$order = $this->draft_order();

		$this->sync_status( $order, 9 );
		$this->run_progress();

		$this->assertCount( 1, $this->texts() );
		$this->assertStringContainsString( '[Mẫu 04/SS] CQT đã phê duyệt', $this->texts()[0] );
	}

	public function test_first_lookup_already_issued_sends_message(): void {
		$this->notify( false, true );
		$order = $this->draft_order();
		$this->assertNull( $this->invoice( $order )->matbao_status );

		$this->sync_status( $order, 4 );
		$this->run_progress();

		$this->assertCount( 1, $this->texts() );
		$this->assertStringContainsString( 'Hóa đơn đã hoàn tất', $this->texts()[0] );
	}

	public function test_same_status_next_time_sends_nothing(): void {
		$this->notify( false, true );
		$order = $this->draft_order();
		$this->sync_status( $order, 9 );
		$this->sync_status( $order, 9 );
		$this->run_progress();

		$this->assertCount( 1, $this->texts() );
	}

	public function test_manual_check_sends_message(): void {
		$this->notify( false, true );
		$order = $this->draft_order();

		$this->assertSame( SyncOutcome::UPDATED, $this->sync_status( $order, 4 ) );
		$this->run_progress();

		$this->assertCount( 1, $this->texts() );
	}

	public function test_concurrent_detection_on_the_same_stale_read_sends_one_message(): void {
		$this->notify( false, true );
		$order   = $this->draft_order();
		$invoice = $this->invoice( $order );
		$this->lookup_returns( $invoice, 4 );

		$this->assertSame( SyncOutcome::UPDATED, ( new MatbaoStatusSync() )->sync_one( $invoice ) );
		$this->assertSame( SyncOutcome::UNCHANGED, ( new MatbaoStatusSync() )->sync_one( $invoice ), 'The second writer lost the race.' );
		$this->run_progress();

		$this->assertCount( 1, $this->texts() );
	}

	public function test_intermediate_status_sends_nothing(): void {
		$this->notify( true, true );
		$order = $this->draft_order();
		$this->run_progress();
		$before = count( $this->texts() );

		$this->sync_status( $order, 3 );
		$this->sync_status( $order, 5 );

		$this->assertSame( 0, $this->run_progress() );
		$this->assertCount( $before, $this->texts() );
	}

	public function test_abnormal_status_sends_no_progress_but_alerts(): void {
		$this->notify( false, true );
		$order = $this->draft_order();

		$this->sync_status( $order, 2 );

		$this->assertSame( 0, $this->run_progress() );
		$this->assertCount( 0, $this->texts() );
		$this->assertContains( 'matbao_sign_failed', $this->alert_codes( $order ) );
	}

	public function test_deleted_status_fires_hook_without_progress_message(): void {
		$this->notify( true, true );
		$order = $this->draft_order();
		$this->run_progress();
		$before = count( $this->texts() );
		$calls  = array();
		add_action(
			MatbaoStatusSync::STATUS_CHANGED_HOOK,
			static function ( InvoiceRecord $invoice, ?int $from, int $to ) use ( &$calls ): void {
				$calls[] = $to;
			},
			10,
			3
		);

		$this->fake_lookup_not_found();
		( new MatbaoStatusSync() )->sync_one( $this->invoice( $order ) );

		$this->assertSame( array( 0 ), $calls );
		$this->assertSame( 0, $this->run_progress() );
		$this->assertCount( $before, $this->texts() );
	}

	public function test_messages_contain_no_personal_data(): void {
		$this->notify( true, true );
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '123450' ), 1 ) ) );
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();
		$order->set_billing_address_1( '12 Đường Lê Lợi' );
		$order->set_billing_company( 'Công ty Người Mua' );
		$order->save();
		$this->lookup_returns( $this->invoice( $order ), 4, array( 'ghiChuCQT' => self::SECRET_NOTE ) );
		( new MatbaoStatusSync() )->sync_one( $this->invoice( $order ) );
		$this->run_progress();

		$bodies = (string) wp_json_encode( array_column( $this->http->requests_to( $this->lark_route() ), 'body' ) );
		$this->assertCount( 2, $this->texts() );
		foreach ( array( 'Nguyễn', 'Văn A', 'buyer@example.invalid', 'Lê Lợi', 'Công ty Người Mua', self::SECRET_NOTE, '123450', '135795', basename( (string) wp_parse_url( self::LARK_WEBHOOK, PHP_URL_PATH ) ), self::LARK_SECRET ) as $forbidden ) {
			$this->assertStringNotContainsString( $forbidden, $bodies, $forbidden );
			$this->assertStringNotContainsString( (string) wp_json_encode( $forbidden ), $bodies );
		}
	}

	public function test_lark_400_leaves_invoice_and_reports_monitoring(): void {
		$this->enable_monitoring();
		$this->notify( true, false );
		$this->fake_create_invoice_ok();
		$this->http->respond_json( $this->lark_route(), 400, array( 'msg' => 'bad ' . self::LARK_WEBHOOK ) );
		$order  = $this->completed_order();
		$before = $this->invoice( $order );

		$log = self::error_log_of( fn() => $this->run_progress() );
		Monitor::flush();

		$after = $this->invoice( $order );
		$this->assertSame( $before->status, $after->status );
		$this->assertSame( '', $after->error_code );
		$this->assertCount( 1, $this->http->requests_to( self::CREATE_ROUTE ) );
		$this->assertSame( '', trim( $this->notice_html() ) );
		$this->assertFalse( as_next_scheduled_action( ProgressNotifications::SEND_ACTION ), 'A 400 is not retried.' );
		$events = array_values( array_filter( $this->sink->events(), static fn( array $event ): bool => 'progress_notifications' === ( $event['tags']['component'] ?? '' ) ) );
		$this->assertCount( 1, $events );
		$this->assertStringContainsString( 'Lark progress message failed', $log );
		$this->assertStringNotContainsString( basename( (string) wp_parse_url( self::LARK_WEBHOOK, PHP_URL_PATH ) ), $log );
		$this->assertStringNotContainsString( basename( (string) wp_parse_url( self::LARK_WEBHOOK, PHP_URL_PATH ) ), (string) wp_json_encode( $events ) );
	}

	public function test_lark_failure_echoing_secret_is_masked_everywhere(): void {
		$this->enable_monitoring();
		$this->notify( true, false );
		$this->fake_create_invoice_ok();
		$hook_id = basename( (string) wp_parse_url( self::LARK_WEBHOOK, PHP_URL_PATH ) );
		$this->http->respond_json( $this->lark_route(), 400, array( 'msg' => 'bad ' . $hook_id . ' secret=' . self::LARK_SECRET ) );
		$this->completed_order();

		self::error_log_of( fn() => $this->run_progress() );
		Monitor::flush();

		$this->assertNotEmpty( $this->sink->events() );
		foreach ( $this->sink->raw_bodies() as $body ) {
			$this->assertStringNotContainsString( self::LARK_SECRET, $body );
			$this->assertStringNotContainsString( $hook_id, $body );
		}
	}

	public function test_queue_failure_keeps_draft(): void {
		$this->notify( true, false );
		$this->fake_create_invoice_ok();
		add_filter(
			'pre_as_enqueue_async_action',
			static function ( $pre, string $hook ) {
				if ( ProgressNotifications::SEND_ACTION === $hook ) {
					throw new \RuntimeException( 'queue down' );
				}
				return $pre;
			},
			10,
			2
		);

		$order = $this->completed_order();

		$invoice = $this->invoice( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice->status );
		$this->assertSame( '', $invoice->error_code );
	}

	public function test_queue_returning_zero_keeps_draft(): void {
		$this->notify( true, false );
		$this->fake_create_invoice_ok();
		add_filter(
			'pre_as_enqueue_async_action',
			static fn( $pre, string $hook ) => ProgressNotifications::SEND_ACTION === $hook ? 0 : $pre,
			10,
			2
		);

		$order = $this->completed_order();

		$invoice = $this->invoice( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice->status );
		$this->assertSame( '', $invoice->error_code );
		$this->assertSame( 0, $this->run_progress() );
		$this->assertCount( 0, $this->texts() );
	}

	public function test_503_then_success_retries_after_one_minute(): void {
		$this->notify( true, false );
		$this->fake_create_invoice_ok();
		$calls = 0;
		$this->http->respond_with(
			$this->lark_route(),
			static function () use ( &$calls ): array {
				++$calls;
				return 1 === $calls ? FakeHttp::json_response( 503, array( 'msg' => 'busy' ) ) : FakeHttp::json_response(
					200,
					array(
						'code' => 0,
						'msg'  => 'success',
					)
				);
			}
		);
		$this->completed_order();

		$this->run_progress();
		$wait = (int) as_next_scheduled_action( ProgressNotifications::SEND_ACTION ) - time();
		$this->assertGreaterThanOrEqual( 55, $wait );
		$this->assertLessThanOrEqual( 65, $wait );
		$this->run_progress();

		$this->assertSame( 2, $calls );
		$this->assertFalse( as_next_scheduled_action( ProgressNotifications::SEND_ACTION ) );
	}

	public function test_persistent_502_stops_after_three_retries(): void {
		$this->enable_monitoring();
		$this->notify( true, false );
		$this->fake_create_invoice_ok();
		$this->http->respond_json( $this->lark_route(), 502, array( 'msg' => 'bad gateway' ) );
		$this->completed_order();

		$runs = 0;
		while ( $runs < 8 && $this->run_progress() > 0 ) {
			++$runs;
		}

		Monitor::flush();
		$events = array_values( array_filter( $this->sink->events(), static fn( array $event ): bool => 'progress_notifications' === ( $event['tags']['component'] ?? '' ) ) );
		$this->assertCount( 4, $this->http->requests_to( $this->lark_route() ) );
		$this->assertFalse( as_next_scheduled_action( ProgressNotifications::SEND_ACTION ) );
		$this->assertCount( 1, $events, 'Only the final failure is reported.' );
		$this->assertSame( '', trim( $this->notice_html() ) );
	}

	public function test_event_while_switched_off_is_never_sent(): void {
		$this->notify( false, false );
		$this->fake_create_invoice_ok();
		$this->completed_order();

		$this->notify( true, true );

		$this->assertSame( 0, $this->run_progress() );
		$this->assertCount( 0, $this->texts() );
	}

	public function test_switched_off_before_delivery_drops_message(): void {
		$this->notify( true, false );
		$this->fake_create_invoice_ok();
		$this->completed_order();

		$this->notify( false, false );
		$this->run_progress();

		$this->assertCount( 0, $this->http->requests_to( $this->lark_route() ) );
		$this->assertFalse( as_next_scheduled_action( ProgressNotifications::SEND_ACTION ) );
	}

	public function test_deactivation_cancels_pending_progress(): void {
		$this->notify( true, false );
		$this->fake_create_invoice_ok();
		$this->http->respond_json( $this->lark_route(), 503, array( 'msg' => 'busy' ) );
		$this->completed_order();
		$this->run_progress();
		$this->assertNotFalse( as_next_scheduled_action( ProgressNotifications::SEND_ACTION ) );

		Plugin::deactivate();

		$this->assertFalse( as_next_scheduled_action( ProgressNotifications::SEND_ACTION ) );
	}

	public function test_alerts_off_progress_on(): void {
		( new Settings() )->save_lark_enabled( false );
		$this->notify( true, false );
		$this->fake_create_invoice_ok();
		$draft = $this->completed_order();
		$this->http->respond_json( self::CREATE_ROUTE, 400, array( 'message' => 'Sai dữ liệu' ) );
		$failed = $this->completed_order();

		$this->run_progress();
		$this->run_actions( InvoiceAlerts::SEND_ACTION );

		$texts = $this->texts();
		$this->assertCount( 1, $texts );
		$this->assertStringContainsString( 'Đã tạo hóa đơn nháp', $texts[0] );
		$this->assertStringContainsString( '#' . $draft->get_id(), $texts[0] );
		$keys = AlertStore::keys_of_order( $failed->get_id() );
		$this->assertNotEmpty( $keys );
		$this->assertSame( 'disabled', AlertStore::get( $keys[0] )['lark'] ?? '' );
	}

	public function test_successful_send_creates_no_monitoring_event(): void {
		$this->enable_monitoring();
		$this->notify( true, false );
		$this->fake_create_invoice_ok();
		$this->completed_order();

		$this->run_progress();
		Monitor::flush();

		$this->assertCount( 1, $this->texts() );
		$this->assertSame( array(), $this->sink->events() );
	}

	/**
	 * Stores the two progress switches.
	 *
	 * @param bool $draft  Notify on draft creation.
	 * @param bool $issued Notify on issue/approval.
	 */
	private function notify( bool $draft, bool $issued ): void {
		( new Settings() )->save_lark_notify( $draft, $issued );
	}

	private function run_progress(): int {
		return $this->run_actions( ProgressNotifications::SEND_ACTION );
	}

	/**
	 * Plain text of every Lark message sent so far.
	 *
	 * @return list<string>
	 */
	private function texts(): array {
		return array_map( static fn( array $request ): string => (string) $request['body']['content']['text'], $this->http->requests_to( $this->lark_route() ) );
	}

	private function completed_order(): WC_Order {
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$this->complete_and_run( $order );

		return $order;
	}

	/**
	 * A completed order whose draft exists, with the draft-created message not counted.
	 */
	private function draft_order(): WC_Order {
		$this->fake_create_invoice_ok();

		return $this->completed_order();
	}

	private function invoice( WC_Order $order ): InvoiceRecord {
		$invoice = $this->invoice_of( $order );
		$this->assertNotNull( $invoice );

		return $invoice;
	}

	/**
	 * Fakes the lookup of one invoice so it reports the given Mat Bao status.
	 *
	 * @param InvoiceRecord        $invoice Stored invoice.
	 * @param int                  $code    `maTThaiHDon`.
	 * @param array<string, mixed> $extra   Extra row fields.
	 */
	private function lookup_returns( InvoiceRecord $invoice, int $code, array $extra = array() ): void {
		$this->fake_lookup_rows(
			array(
				array_merge(
					array(
						'maSoHDon'    => $invoice->matbao_invoice_id,
						'maTThaiHDon' => $code,
						'maLoaiHDon'  => 2,
					),
					$extra
				),
			)
		);
	}

	private function sync_status( WC_Order $order, int $code ): SyncOutcome {
		$invoice = $this->invoice( $order );
		$this->lookup_returns( $invoice, $code );

		return ( new MatbaoStatusSync() )->sync_one( $invoice );
	}

	/**
	 * Alert codes recorded for an order.
	 *
	 * @param WC_Order $order Order.
	 * @return list<string>
	 */
	private function alert_codes( WC_Order $order ): array {
		return array_values( array_map( static fn( string $key ): string => (string) ( AlertStore::get( $key )['code'] ?? '' ), AlertStore::keys_of_order( $order->get_id() ) ) );
	}

	private function notice_html(): string {
		$this->login_as( 'administrator' );
		ob_start();
		AdminAlertNotice::render();

		return (string) ob_get_clean();
	}
}
