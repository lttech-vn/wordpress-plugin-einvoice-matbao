<?php
/**
 * The tax total warning recorded when a draft is created or adopted.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\InvoiceErrorCode;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRecord;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Invoice\OrderChangeWatcher;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use WC_Order;

/**
 * Real orders with Mat Bao faked at the HTTP boundary.
 */
final class TaxTotalMismatchWarningTest extends InvoiceWorkflowTestCase {

	/**
	 * Codes passed to the needs-attention hook.
	 *
	 * @var \stdClass
	 */
	private \stdClass $attention;

	public function set_up(): void {
		parent::set_up();
		OrderChangeWatcher::reset();
		OrderChangeWatcher::register();
		$this->attention        = new \stdClass();
		$this->attention->codes = array();
		add_action(
			DraftInvoiceWorkflow::NEEDS_ATTENTION_ACTION,
			function ( InvoiceRecord $invoice, InvoiceErrorCode $code ): void {
				$this->attention->codes[] = $code->value;
			},
			10,
			2
		);
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->configure_matbao();
	}

	public function tear_down(): void {
		OrderChangeWatcher::reset();
		parent::tear_down();
	}

	private function mismatched_order( string $tax = '4445' ): WC_Order {
		$order = $this->create_order( array( array( $this->create_product( 'A', '60000', self::CLASS_EIGHT ), 1 ) ) );
		$order->set_cart_tax( $tax );
		$order->save();

		return $order;
	}

	private function notes_of( WC_Order $order ): string {
		return implode( ' ', array_map( static fn( $note ): string => $note->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
	}

	private function change_amounts( WC_Order $order ): void {
		$order = wc_get_order( $order->get_id() );
		$order->add_product( $this->create_product( 'B', '50000' ), 1 );
		$order->calculate_totals();
		$order->save();
	}

	public function test_tax_differs_total_matches_creates_draft_with_warning(): void {
		$this->fake_create_invoice_ok();
		$order = $this->mismatched_order();

		$this->complete_and_run( $order );

		$this->assertCount( 1, $this->http->requests_to( self::CREATE_ROUTE ) );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $record?->status );
		$this->assertSame( 'tax_total_mismatch', $record->error_code );
		$this->assertStringContainsString( '4444', $record->status_reason );
		$this->assertStringContainsString( '4445', $record->status_reason );
		$this->assertSame( array( 'tax_total_mismatch' ), $this->attention->codes );
		$notes = $this->notes_of( $order );
		$this->assertStringContainsString( 'Tiền thuế trên hóa đơn nháp khác', $notes );
		$this->assertStringNotContainsString( 'buyer@example.invalid', $notes );
	}

	public function test_tax_matches_has_no_warning(): void {
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '60000', self::CLASS_EIGHT ), 1 ) ) );

		$this->complete_and_run( $order );

		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $record?->status );
		$this->assertSame( '', $record->error_code );
		$this->assertSame( array(), $this->attention->codes );
		$this->assertStringNotContainsString( 'Tiền thuế trên hóa đơn nháp khác', $this->notes_of( $order ) );
	}

	public function test_create_fails_keeps_the_send_error(): void {
		$this->http->respond_json( self::CREATE_ROUTE, 400, array( 'message' => 'Dữ liệu không hợp lệ' ) );
		$order = $this->mismatched_order();

		$this->complete_and_run( $order );

		$record = $this->invoice_of( $order );
		$this->assertSame( 'matbao_http', $record?->error_code );
		$this->assertNotSame( InvoiceStatus::DRAFT_CREATED, $record->status );
	}

	public function test_adopted_draft_gets_the_warning(): void {
		$this->fake_create_invoice_timeout();
		$order = $this->mismatched_order();
		$this->complete_and_run( $order );

		$this->fake_lookup_found();
		$this->run_queued_draft_actions();

		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $record?->status );
		$this->assertSame( 'tax_total_mismatch', $record->error_code );
		$this->assertSame( array( 'tax_total_mismatch' ), $this->attention->codes );
	}

	public function test_later_order_change_replaces_the_warning(): void {
		$this->fake_create_invoice_ok();
		$order = $this->mismatched_order();
		$this->complete_and_run( $order );
		OrderChangeWatcher::flush();

		$this->change_amounts( $order );
		OrderChangeWatcher::flush();

		$record = $this->invoice_of( $order );
		$this->assertSame( 'order_amounts_changed', $record?->error_code );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $record->status );
		$this->assertSame( array( 'tax_total_mismatch', 'order_amounts_changed' ), $this->attention->codes );
		$this->assertStringContainsString( 'Tiền thuế trên hóa đơn nháp khác', $this->notes_of( $order ) );
	}

	public function test_order_change_during_create_replaces_the_warning(): void {
		$order = $this->mismatched_order();
		$this->http->respond_with(
			self::CREATE_ROUTE,
			function ( array $args ) use ( $order ): array {
				$this->change_amounts( $order );
				$sent = json_decode( (string) $args['body'], true );

				return FakeHttp::json_response(
					200,
					array(
						'errorCode' => 200,
						'success'   => true,
						'data'      => array(
							array(
								'errorCode' => 200,
								'success'   => true,
								'data'      => array(
									'mtChieu'  => $sent[0]['MTChieu'],
									'maSoHDon' => 'aWQ=',
									'nLap'     => $sent[0]['NLap'],
								),
							),
						),
					)
				);
			}
		);

		$this->complete_and_run( $order );
		OrderChangeWatcher::flush();

		$record = $this->invoice_of( $order );
		$this->assertSame( 'order_amounts_changed', $record?->error_code );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $record->status );
		$this->assertSame( array( 'tax_total_mismatch', 'order_amounts_changed' ), $this->attention->codes );
		$this->assertStringContainsString( 'Tiền thuế trên hóa đơn nháp khác', $this->notes_of( $order ) );
	}

	public function test_failing_order_note_keeps_the_alert(): void {
		$this->fake_create_invoice_ok();
		$order = $this->mismatched_order();
		$throw = static function (): never {
			throw new \RuntimeException( 'note failed' );
		};
		$order->update_status( 'completed' );
		add_filter( 'woocommerce_new_order_note_data', $throw );

		$this->run_queued_draft_actions();

		remove_filter( 'woocommerce_new_order_note_data', $throw );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $record?->status );
		$this->assertSame( 'tax_total_mismatch', $record->error_code );
		$this->assertSame( array( 'tax_total_mismatch' ), $this->attention->codes );
	}

	public function test_resend_clears_the_warning_and_starts_a_new_alert_cycle(): void {
		$this->fake_create_invoice_ok();
		$order = $this->mismatched_order();
		$this->complete_and_run( $order );
		$before = $this->invoice_of( $order );
		$this->assertSame( 'tax_total_mismatch', $before?->error_code );

		$this->assertTrue( DraftInvoiceWorkflow::restart( $order->get_id(), InvoiceStatus::DRAFT_CREATED ) );

		$after = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::PENDING, $after?->status );
		$this->assertSame( '', $after->error_code );
		$this->assertSame( $before->alert_cycle + 1, $after->alert_cycle );
	}
}
