<?php
/**
 * Overwriting a created draft with the current order, at the workflow seam.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use LTTech\EinvoiceMatbao\Buyer\BuyerSnapshotter;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\DraftUpdater;
use LTTech\EinvoiceMatbao\Invoice\DraftUpdateRecorder;
use LTTech\EinvoiceMatbao\Invoice\DraftUpdateResult;
use LTTech\EinvoiceMatbao\Invoice\InvoiceErrorCode;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRecord;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRepository;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Invoice\OrderChangeWatcher;
use LTTech\EinvoiceMatbao\Invoice\OrderState;
use LTTech\EinvoiceMatbao\Invoice\Schema;
use LTTech\EinvoiceMatbao\Settings;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\FakeHttp;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use WC_Order;

/**
 * Real orders with Mat Bao faked at the HTTP boundary; the draft is created through the normal
 * workflow first, then DraftUpdater::update() runs as the admin button or queued action would.
 */
final class DraftUpdaterTest extends InvoiceWorkflowTestCase {

	/** `maSoHDon` the fake create call returns. */
	private const DRAFT_ID = 'ZmFrZS1pbnZvaWNlLWlk';

	/**
	 * Codes passed to the needs-attention hook, and records passed to the draft-updated hook.
	 *
	 * @var \stdClass
	 */
	private \stdClass $hooks;

	public function set_up(): void {
		parent::set_up();
		OrderChangeWatcher::reset();
		OrderChangeWatcher::register();
		$this->hooks          = new \stdClass();
		$this->hooks->codes   = array();
		$this->hooks->updated = array();
		add_action(
			DraftInvoiceWorkflow::NEEDS_ATTENTION_ACTION,
			function ( InvoiceRecord $invoice, InvoiceErrorCode $code ): void {
				$this->hooks->codes[] = $code->value;
			},
			10,
			2
		);
		add_action(
			DraftUpdateRecorder::DRAFT_UPDATED_HOOK,
			function ( InvoiceRecord $invoice ): void {
				$this->hooks->updated[] = $invoice;
			}
		);
	}

	public function tear_down(): void {
		OrderChangeWatcher::reset();
		parent::tear_down();
	}

	public function test_overwrites_when_matbao_returns_single_draft(): void {
		$order = $this->drafted_order();
		$this->fake_lookup_found( self::DRAFT_ID );

		$result = $this->update( $order );

		$this->assertSame( DraftUpdateResult::UPDATED, $result );
		$this->assertCount( 2, $this->sent_invoices(), 'Create, then one overwrite.' );
		$this->assertCount( 1, $this->http->requests_to( self::LOOKUP_ROUTE ) );
	}

	public function test_issued_invoice_is_not_overwritten(): void {
		$order = $this->drafted_order();
		$this->fake_lookup_rows(
			array(
				array(
					'maTThaiHDon'  => 4,
					'tenTThaiHDon' => 'Đã cấp mã',
					'shDon'        => 12,
				),
			)
		);

		$result = $this->update( $order );

		$this->assertSame( DraftUpdateResult::ISSUED, $result );
		$this->assertCount( 1, $this->sent_invoices(), 'No overwrite.' );
		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$this->assertSame( 'order_changed_after_issue', $invoice->error_code );
		$this->assertSame( array( 'order_changed_after_issue' ), $this->hooks->codes );
		$this->assertSame( array( DraftUpdateRecorder::OUTCOME_UPDATE_FAILED ), $this->update_outcomes( $invoice ) );
	}

	public function test_ambiguous_lookup_is_not_overwritten(): void {
		$order = $this->drafted_order();
		$this->fake_lookup_rows( array( array(), array() ) );

		$this->assertSame( DraftUpdateResult::ISSUED, $this->update( $order ) );
		$this->assertCount( 1, $this->sent_invoices() );
		$this->assertSame( 'order_changed_after_issue', $this->invoice_of( $order )?->error_code );

		$this->fake_lookup_rows( array( array( 'mtChieu' => 'OTHER-REF' ) ) );

		$this->assertSame( DraftUpdateResult::ISSUED, $this->update( $order ), 'Another MTChieu is not this draft.' );
		$this->assertCount( 1, $this->sent_invoices() );
		$this->assertSame( array( 'order_changed_after_issue', 'order_changed_after_issue' ), $this->hooks->codes );
	}

	public function test_missing_invoice_records_update_failed(): void {
		$order = $this->drafted_order();
		$this->fake_lookup_not_found();

		$result = $this->update( $order );

		$this->assertSame( DraftUpdateResult::FAILED, $result );
		$this->assertCount( 1, $this->sent_invoices() );
		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$this->assertSame( 'draft_update_failed', $invoice->error_code );
		$this->assertStringContainsString( 'không tìm thấy nháp', $invoice->status_reason );
		$this->assertStringContainsString( 'Kiểm tra trạng thái', $invoice->status_reason );
		$this->assertSame( array( 'draft_update_failed' ), $this->hooks->codes );
	}

	public function test_other_status_calls_nothing(): void {
		$order   = $this->drafted_order();
		$invoice = $this->invoice_of( $order );
		$this->assertNotNull( $invoice );
		( new InvoiceRepository() )->record_error( $invoice->id, InvoiceErrorCode::TEMPLATE_MISSING, 'Lỗi', InvoiceStatus::FAILED );
		$requests = count( $this->http->requests );

		$result = ( new DraftUpdater() )->update( $this->invoice_of( $order ) ?? $invoice );

		$this->assertSame( DraftUpdateResult::WRONG_STATUS, $result );
		$this->assertCount( $requests, $this->http->requests, 'No request to Mat Bao.' );
		$this->assertSame( array(), $this->update_outcomes( $invoice ) );
		$this->assertSame( array(), $this->hooks->codes );
	}

	public function test_payload_header_uses_overwrite_mode(): void {
		$order = $this->drafted_order();
		$this->set_columns( $order, array( 'issued_on' => '2026-10-14' ) );
		$this->fake_lookup_found( self::DRAFT_ID );

		$this->update( $order );

		$sent = $this->sent_invoices()[1];
		$this->assertSame( 2, $sent['KTraMTChieuTrung'] );
		$this->assertSame( $this->invoice_of( $order )?->reference, $sent['MTChieu'] );
		$this->assertSame( self::TEMPLATE_FORM, $sent['KHMSHDon'] );
		$this->assertSame( self::TEMPLATE_SERIES, $sent['KHHDon'] );
		$this->assertSame( '2026-10-14T00:00:00', $sent['NLap'] );
		$this->assertArrayNotHasKey( 'MaTraCuu', $sent );
		$this->assertSame( '2026-10-14', $this->invoice_of( $order )?->issued_on );
	}

	public function test_missing_issued_on_falls_back_to_today_in_vietnam(): void {
		$order = $this->drafted_order();
		$this->set_columns( $order, array( 'issued_on' => null ) );
		$this->fake_lookup_found( self::DRAFT_ID );

		$this->update( $order );

		$today = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Ho_Chi_Minh' ) ) )->format( 'Y-m-d' );
		$this->assertSame( $today . 'T00:00:00', $this->sent_invoices()[1]['NLap'] );
	}

	public function test_stored_template_is_used(): void {
		$order = $this->drafted_order();
		( new Settings() )->save_default_template( '1', 'C26NEW' );
		$this->fake_lookup_found( self::DRAFT_ID );

		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ) );

		$sent = $this->sent_invoices()[1];
		$this->assertSame( self::TEMPLATE_SERIES, $sent['KHHDon'] );
		$lookup = $this->http->requests_to( self::LOOKUP_ROUTE )[0]['body'];
		$this->assertIsArray( $lookup );
		$this->assertSame( self::TEMPLATE_SERIES, $lookup['kiHieu'] );
		$this->assertSame( self::TEMPLATE_SERIES, $this->invoice_of( $order )?->template_series );
	}

	public function test_buyer_and_lines_come_from_current_order(): void {
		$order = $this->fresh( $this->drafted_order() );
		$order->set_billing_phone( '0900000002' );
		$order->add_product( $this->create_product( 'B', '50000' ), 1 );
		$order->calculate_totals();
		$order->save();
		$this->fake_lookup_found( self::DRAFT_ID );

		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ) );

		$sent = $this->sent_invoices()[1];
		$this->assertSame( '0900000002', $sent['NMua_SDThoai'] );
		$this->assertIsArray( $sent['DSHHDVu'] );
		$this->assertCount( 2, $sent['DSHHDVu'] );
		$this->assertSame( 165000, $sent['TgTTTBSo'] );
		$this->assertSame( '0900000002', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'] );
	}

	public function test_buyer_is_recaptured_after_an_attempt_that_may_have_reached_matbao(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$order = $this->individual_order();
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();
		$order = $this->fresh( $order );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		OrderChangeWatcher::flush();
		$this->fake_lookup_found( self::DRAFT_ID );
		$this->run_queued_draft_actions();
		$this->assertSame( '0900000001', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'], 'Kept while the draft did not exist.' );
		$this->fake_create_invoice_ok();

		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ) );

		$sent = $this->sent_invoices();
		$this->assertSame( '0900000002', end( $sent )['NMua_SDThoai'] );
		$this->assertSame( '0900000002', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'] );
	}

	public function test_invalid_buyer_keeps_draft_and_records_failure(): void {
		$order = $this->fresh( $this->drafted_order() );
		$order->set_billing_phone( '12345' );
		$order->save();
		$this->fake_lookup_found( self::DRAFT_ID );

		$result = $this->update( $order );

		$this->assertSame( DraftUpdateResult::FAILED, $result );
		$this->assertCount( 1, $this->sent_invoices() );
		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$this->assertSame( 'draft_update_failed', $invoice->error_code );
		$this->assertStringContainsString( 'số điện thoại', $invoice->status_reason );
		$this->assertStringNotContainsString( '12345', $invoice->status_reason );
		$this->assertSame( '0900000001', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'] );
		$this->assertSame( array( 'draft_update_failed' ), $this->hooks->codes );
	}

	public function test_data_error_keeps_draft(): void {
		$order = $this->fresh( $this->drafted_order() );
		foreach ( $order->get_items() as $item ) {
			$item->set_taxes(
				array(
					'total'    => array(),
					'subtotal' => array(),
				)
			);
		}
		$order->save();
		$this->fake_lookup_found( self::DRAFT_ID );

		$result = $this->update( $order );

		$this->assertSame( DraftUpdateResult::FAILED, $result );
		$this->assertCount( 1, $this->sent_invoices() );
		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$this->assertSame( 'line_tax_not_configured', $invoice->error_code );
		$this->assertSame( self::DRAFT_ID, $invoice->matbao_invoice_id );
		$this->assertSame( array( 'line_tax_not_configured' ), $this->hooks->codes );
	}

	public function test_refunded_order_is_not_overwritten(): void {
		$order = $this->drafted_order();
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '10000',
			)
		);
		OrderChangeWatcher::flush();
		$this->assertSame( 'order_refunded_after_draft', $this->invoice_of( $order )?->error_code );
		$requests = count( $this->http->requests );

		$result = $this->update( $order );

		$this->assertSame( DraftUpdateResult::REFUNDED, $result );
		$this->assertCount( $requests, $this->http->requests, 'No request to Mat Bao.' );
		$this->assertSame( 'order_refunded_after_draft', $this->invoice_of( $order )?->error_code );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_missing_credentials_record_update_failed_without_request(): void {
		$order = $this->drafted_order();
		delete_option( 'einvoice_matbao_credentials' );
		$requests = count( $this->http->requests );

		$this->assertSame( DraftUpdateResult::FAILED, $this->update( $order ) );

		$this->assertCount( $requests, $this->http->requests );
		$this->assertSame( 'draft_update_failed', $this->invoice_of( $order )?->error_code );
		$this->assertSame( array( 'draft_update_failed' ), $this->hooks->codes );
	}

	public function test_success_records_attempt_note_and_hook(): void {
		$order = $this->fresh( $this->drafted_order() );
		$order->add_product( $this->create_product( 'B', '50000' ), 1 );
		$order->calculate_totals();
		$order->save();
		OrderChangeWatcher::flush();
		$this->assertSame( 'order_amounts_changed', $this->invoice_of( $order )?->error_code );
		$this->hooks->codes = array();
		$this->fake_lookup_found( self::DRAFT_ID );

		$result = $this->update( $order );

		$this->assertSame( DraftUpdateResult::UPDATED, $result );
		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$this->assertSame( '', $invoice->error_code );
		$this->assertSame( '', $invoice->status_reason );
		$this->assertSame( self::DRAFT_ID, $invoice->matbao_invoice_id );
		$this->assertSame( array( DraftUpdateRecorder::OUTCOME_UPDATED ), $this->update_outcomes( $invoice ) );
		$this->assertCount( 1, $this->hooks->updated );
		$this->assertSame( $invoice->id, $this->hooks->updated[0]->id );
		$this->assertSame( array(), $this->hooks->codes );
		$notes = $this->notes( $order );
		$this->assertStringContainsString( 'cập nhật đè', $notes );
		$this->assertStringContainsString( 'thông tin hiện tại của đơn hàng', $notes );
		$this->assertStringNotContainsString( 'buyer@example.invalid', $notes );
		$this->assertStringNotContainsString( 'Nguyễn', $notes );
		$this->assertStringNotContainsString( '0900000001', $notes );
	}

	public function test_matbao_status_columns_survive_an_overwrite_with_the_same_id(): void {
		$order = $this->drafted_order();
		$this->set_columns(
			$order,
			array(
				'matbao_status'      => 1,
				'matbao_status_name' => 'Nháp',
				'matbao_synced_at'   => '2026-10-14 01:02:03',
			)
		);
		$this->fake_lookup_found( self::DRAFT_ID );

		$this->update( $order );

		$invoice = $this->invoice_of( $order );
		$this->assertSame( 1, $invoice?->matbao_status );
		$this->assertSame( 'Nháp', $invoice->matbao_status_name );
		$this->assertSame( '2026-10-14 01:02:03', $invoice->matbao_synced_at );
	}

	public function test_new_invoice_id_is_stored_and_resets_matbao_status(): void {
		$order = $this->drafted_order();
		$this->set_columns( $order, array( 'matbao_status' => 1 ) );
		$this->fake_lookup_found( self::DRAFT_ID );
		$this->fake_create_invoice_ok( 'bmV3LWlk' );

		$this->update( $order );

		$invoice = $this->invoice_of( $order );
		$this->assertSame( 'bmV3LWlk', $invoice?->matbao_invoice_id );
		$this->assertNull( $invoice->matbao_status );
	}

	public function test_order_state_moves_after_success(): void {
		$order = $this->fresh( $this->drafted_order() );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		$this->fake_lookup_found( self::DRAFT_ID );

		$this->update( $order );
		$order = $this->fresh( $order );
		$order->save();
		OrderChangeWatcher::flush();

		$this->assertSame( OrderState::encode( $order ), $this->invoice_of( $order )?->order_state );
		$this->assertSame( array(), $this->hooks->codes, 'A save that changes nothing more does not warn.' );
		$this->assertSame( '', $this->invoice_of( $order )?->error_code );
	}

	public function test_change_saved_during_the_overwrite_is_still_warned_about(): void {
		$order = $this->fresh( $this->drafted_order() );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		$this->fake_lookup_found( self::DRAFT_ID );
		$this->respond_to_create_after(
			function () use ( $order ): void {
				$during = $this->fresh( $order );
				$during->set_billing_phone( '0900000003' );
				$during->save();
			}
		);

		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ) );
		OrderChangeWatcher::flush();

		$this->assertSame( array( 'order_buyer_changed' ), $this->hooks->codes );
	}

	public function test_second_change_overwrites_again(): void {
		$order = $this->fresh( $this->drafted_order() );
		$this->fake_lookup_found( self::DRAFT_ID );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ) );

		$order = $this->fresh( $order );
		$order->set_billing_phone( '0900000003' );
		$order->save();
		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ) );

		$sent = $this->sent_invoices();
		$this->assertCount( 3, $sent );
		$this->assertSame( '0900000003', $sent[2]['NMua_SDThoai'] );
		$this->assertCount( 2, $this->hooks->updated );
		$this->assertSame( array( 'updated', 'updated' ), $this->update_outcomes( $this->invoice_of( $order ) ) );
	}

	public function test_rejection_records_draft_update_failed(): void {
		$order = $this->fresh( $this->drafted_order() );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		$before = $this->invoice_of( $order );
		$this->fake_lookup_found( self::DRAFT_ID );
		$this->fake_create_rejected( 304, 'Hóa đơn đã ký, không thể ghi đè' );

		$this->assertSame( DraftUpdateResult::FAILED, $this->update( $order ) );
		$this->assertSame( DraftUpdateResult::FAILED, $this->update( $order ) );

		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$this->assertSame( 'draft_update_failed', $invoice->error_code );
		$this->assertSame( self::DRAFT_ID, $invoice->matbao_invoice_id );
		$this->assertStringContainsString( 'nháp cũ được giữ nguyên', $invoice->status_reason );
		$this->assertStringContainsString( '(mã 304)', $invoice->status_reason );
		$this->assertStringNotContainsString( 'không thể ghi đè', $invoice->status_reason, 'Mat Bao free text is not stored.' );
		$this->assertSame( array( 'update_failed', 'update_failed' ), $this->update_outcomes( $invoice ) );
		$this->assertSame( ( $before?->alert_cycle ?? 0 ) + 2, $invoice->alert_cycle, 'Each failure starts an alert cycle.' );
		$this->assertSame( array( 'draft_update_failed', 'draft_update_failed' ), $this->hooks->codes );
		$this->assertCount( 0, $this->hooks->updated );
		// By design: stored before the call, so it stays ahead of the unchanged draft after a definite
		// rejection; the failure is visible and the order state was recorded.
		$this->assertSame( '0900000002', ( new BuyerSnapshotter() )->load( $this->fresh( $order ) )?->fields['NMua_SDThoai'] );
		$this->assertSame( OrderState::encode( $this->fresh( $order ) ), $this->invoice_of( $order )?->order_state );
	}

	public function test_matbao_message_with_personal_data_is_never_stored(): void {
		$order = $this->drafted_order();
		$this->fake_lookup_found( self::DRAFT_ID );
		$this->fake_create_rejected( 304, 'Email buyer@example.invalid hoặc MST 0312345678 không hợp lệ' );

		$this->assertSame( DraftUpdateResult::FAILED, $this->update( $order ) );

		$invoice  = $this->invoice_of( $order );
		$attempts = $this->attempts_of( $invoice );
		$stored   = (string) $invoice?->status_reason . ' ' . (string) end( $attempts )['message'];
		$this->assertStringNotContainsString( 'buyer@example.invalid', $stored );
		$this->assertStringNotContainsString( '0312345678', $stored );
		$this->assertSame( 304, (int) end( $attempts )['api_code'], 'The code columns stay filled.' );
		$this->assertStringContainsString( '(mã 304)', $invoice->status_reason );

		$this->http->respond_json( self::LOOKUP_ROUTE, 500, array( 'message' => 'Lỗi cho buyer@example.invalid 0312345678' ) );
		$this->assertSame( DraftUpdateResult::FAILED, $this->update( $order ) );
		$invoice  = $this->invoice_of( $order );
		$attempts = $this->attempts_of( $invoice );
		$stored   = (string) $invoice?->status_reason . ' ' . (string) end( $attempts )['message'];
		$this->assertStringNotContainsString( 'buyer@example.invalid', $stored );
		$this->assertStringNotContainsString( '0312345678', $stored );
	}

	public function test_queued_run_does_nothing_after_the_switch_is_turned_off(): void {
		$order = $this->fresh( $this->drafted_order() );
		( new Settings() )->save_auto_update_draft( true );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		OrderChangeWatcher::flush();
		( new Settings() )->save_auto_update_draft( false );
		$before = $this->invoice_of( $order );
		$this->fake_lookup_found( self::DRAFT_ID );

		DraftUpdater::run( $order->get_id() );

		$this->assertCount( 1, $this->sent_invoices(), 'No overwrite.' );
		$this->assertCount( 0, $this->http->requests_to( self::LOOKUP_ROUTE ) );
		$this->assertEquals( $before, $this->invoice_of( $order ) );
	}

	public function test_manual_update_works_with_the_switch_off(): void {
		$order = $this->fresh( $this->drafted_order() );
		$this->assertFalse( ( new Settings() )->auto_update_draft() );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		$this->fake_lookup_found( self::DRAFT_ID );

		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ) );
		$this->assertCount( 2, $this->sent_invoices() );
	}

	public function test_lookup_failure_records_update_failed_without_create(): void {
		$order = $this->drafted_order();
		$this->http->respond_json( self::LOOKUP_ROUTE, 500, array() );

		$this->assertSame( DraftUpdateResult::FAILED, $this->update( $order ) );

		$this->assertCount( 1, $this->sent_invoices(), 'No overwrite.' );
		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$this->assertSame( 'draft_update_failed', $invoice->error_code );
		$this->assertStringContainsString( 'không tra cứu được', $invoice->status_reason );
		$this->assertStringContainsString( '(HTTP 500)', $invoice->status_reason );
		$this->assertSame( array( 'update_failed' ), $this->update_outcomes( $invoice ) );
		$attempts = $this->attempts_of( $invoice );
		$this->assertSame( 500, (int) end( $attempts )['http_status'] );
		$this->assertSame( array( 'draft_update_failed' ), $this->hooks->codes );
	}

	public function test_tax_mismatch_on_overwrite_is_warned_with_a_new_alert_cycle(): void {
		$order = $this->drafted_order();
		$order = $this->fresh( $order );
		$order->set_cart_tax( (string) ( (float) $order->get_cart_tax() + 1 ) );
		$order->save();
		$before = $this->invoice_of( $order );
		$this->fake_lookup_found( self::DRAFT_ID );

		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ) );
		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ) );

		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$this->assertSame( 'tax_total_mismatch', $invoice->error_code );
		$this->assertSame( ( $before?->alert_cycle ?? 0 ) + 2, $invoice->alert_cycle, 'Each overwrite starts an alert cycle.' );
		$this->assertSame( array( 'tax_total_mismatch', 'tax_total_mismatch' ), $this->hooks->codes, 'Once per overwrite.' );
		$this->assertCount( 2, $this->hooks->updated );
	}

	public function test_timeout_records_draft_update_failed_without_retry(): void {
		$order = $this->drafted_order();
		$this->fake_lookup_found( self::DRAFT_ID );
		$this->fake_create_invoice_timeout();

		$this->assertSame( DraftUpdateResult::FAILED, $this->update( $order ) );

		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$this->assertSame( 'draft_update_failed', $invoice->error_code );
		$this->assertSame( array(), $this->queued_draft_action_ids(), 'No create retry.' );
		$this->assertFalse( as_has_scheduled_action( DraftUpdater::ACTION ), 'No update retry.' );
		$attempts = $this->attempts_of( $invoice );
		$this->assertSame( 'transport', end( $attempts )['error_kind'] );

		$this->fake_create_invoice_ok();
		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ), 'The admin can update again.' );
	}

	public function test_unexpected_error_closes_the_attempt_and_releases_the_lock(): void {
		$order = $this->drafted_order();
		$this->fake_lookup_found( self::DRAFT_ID );
		$this->http->respond_with(
			self::CREATE_ROUTE,
			static function (): array {
				throw new \RuntimeException( 'boom https://secret.example/token' );
			}
		);

		$this->assertSame( DraftUpdateResult::FAILED, $this->update( $order ) );

		$invoice = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $invoice?->status );
		$this->assertSame( 'draft_update_failed', $invoice->error_code );
		$this->assertStringNotContainsString( 'secret.example', $invoice->status_reason );
		$this->assertSame( array( 'update_failed' ), $this->update_outcomes( $invoice ) );
		$this->assertTrue( ( new InvoiceRepository() )->claim_update( $invoice->id ), 'The lock is released.' );
	}

	public function test_update_attempts_not_counted_in_retry_cycle(): void {
		$order  = $this->drafted_order();
		$before = $this->invoice_of( $order );
		$this->fake_lookup_found( self::DRAFT_ID );
		$this->update( $order );
		$this->fake_create_rejected( 500, 'Lỗi' );
		$this->update( $order );

		$invoice = $this->invoice_of( $order );
		$this->assertNotNull( $invoice );
		$this->assertSame( array( 'updated', 'update_failed' ), $this->update_outcomes( $invoice ) );
		$this->assertSame( 0, DraftInvoiceWorkflow::tries_in_cycle( new InvoiceRepository(), $invoice ) );
		$this->assertSame( $before?->retry_cycle_start, $invoice->retry_cycle_start );
	}

	public function test_concurrent_updates_send_one_request(): void {
		$order = $this->drafted_order();
		$this->fake_lookup_found( self::DRAFT_ID );
		$inner = new \stdClass();
		$this->respond_to_create_after(
			function () use ( $order, $inner ): void {
				$inner->result = $this->update( $order );
			}
		);

		$this->assertSame( DraftUpdateResult::UPDATED, $this->update( $order ) );

		$this->assertSame( DraftUpdateResult::BUSY, $inner->result );
		$this->assertCount( 2, $this->sent_invoices(), 'Create, then a single overwrite.' );
		$this->assertCount( 1, $this->hooks->updated );
		$this->assertTrue( ( new InvoiceRepository() )->claim_update( (int) $this->invoice_of( $order )?->id ), 'The lock is released.' );
	}

	public function test_run_updates_the_draft_of_an_order(): void {
		$order = $this->fresh( $this->drafted_order() );
		( new Settings() )->save_auto_update_draft( true );
		$order->set_billing_phone( '0900000002' );
		$order->save();
		$this->fake_lookup_found( self::DRAFT_ID );

		DraftUpdater::run( $order->get_id() );
		DraftUpdater::run( 999999 );

		$this->assertCount( 2, $this->sent_invoices() );
		$this->assertSame( '0900000002', $this->sent_invoices()[1]['NMua_SDThoai'] );
	}

	/**
	 * Creates, completes and drafts an individual-buyer order; hooks recorded so far are forgotten.
	 */
	private function drafted_order(): WC_Order {
		$this->configure_matbao();
		$this->fake_create_invoice_ok( self::DRAFT_ID );
		$order = $this->individual_order();
		$this->complete_and_run( $order );
		OrderChangeWatcher::flush();
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->hooks->codes   = array();
		$this->hooks->updated = array();

		return $order;
	}

	/**
	 * An order whose checkout stored an individual invoice request, so the snapshot has a phone.
	 */
	private function individual_order(): WC_Order {
		$_POST = array(
			'einv_request_invoice' => '1',
			'einv_buyer_type'      => 'individual',
			'einv_id_number'       => '000000001234',
		);
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->set_billing_phone( '0900000001' );
		$order->set_billing_address_1( 'Số 1 Đường Thử, Quận Thử' );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- fires a WooCommerce hook.
		do_action(
			'woocommerce_checkout_create_order',
			$order,
			array(
				'billing_first_name' => $order->get_billing_first_name(),
				'billing_last_name'  => $order->get_billing_last_name(),
				'billing_phone'      => '0900000001',
				'billing_email'      => $order->get_billing_email(),
				'billing_address_1'  => $order->get_billing_address_1(),
			)
		);
		// phpcs:enable
		$_POST = array();
		$order->save();

		return $order;
	}

	/**
	 * Runs the updater on the invoice of an order as read now.
	 *
	 * @param WC_Order $order Order.
	 */
	private function update( WC_Order $order ): DraftUpdateResult {
		$invoice = $this->invoice_of( $order );
		$this->assertNotNull( $invoice );

		return ( new DraftUpdater() )->update( $invoice );
	}

	/**
	 * The order read again from storage.
	 *
	 * @param WC_Order $order Order.
	 */
	private function fresh( WC_Order $order ): WC_Order {
		$fresh = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( WC_Order::class, $fresh );

		return $fresh;
	}

	/**
	 * Outcomes of the update attempts of an invoice, oldest first.
	 *
	 * @param InvoiceRecord|null $invoice Invoice.
	 * @return list<string>
	 */
	private function update_outcomes( ?InvoiceRecord $invoice ): array {
		$this->assertNotNull( $invoice );
		$outcomes = array_map( 'strval', array_column( $this->attempts_of( $invoice ), 'outcome' ) );

		return array_values( array_filter( $outcomes, static fn( string $outcome ): bool => in_array( $outcome, array( 'updated', 'update_failed' ), true ) ) );
	}

	/**
	 * Sets invoice columns directly.
	 *
	 * @param WC_Order             $order   Order.
	 * @param array<string, mixed> $columns Columns.
	 */
	private function set_columns( WC_Order $order, array $columns ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test manipulates raw storage on purpose.
		$wpdb->update( Schema::invoice_table(), $columns, array( 'order_id' => $order->get_id() ) );
	}

	/**
	 * Order notes, joined.
	 *
	 * @param WC_Order $order Order.
	 */
	private function notes( WC_Order $order ): string {
		return implode( ' ', array_map( static fn( $note ): string => $note->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) ) );
	}

	/**
	 * Makes create-invoice reject the invoice with a per-item error.
	 *
	 * @param int    $api_code Mat Bao `errorCode`.
	 * @param string $message  Mat Bao message.
	 */
	private function fake_create_rejected( int $api_code, string $message ): void {
		$this->http->respond_json(
			self::CREATE_ROUTE,
			200,
			array(
				'errorCode' => 200,
				'message'   => 'Thành công',
				'data'      => array(
					array(
						'errorCode' => $api_code,
						'message'   => $message,
						'data'      => null,
						'success'   => false,
					),
				),
				'success'   => true,
			)
		);
	}

	/**
	 * Makes create-invoice run $during (once) while the first request is in flight, then succeed with DRAFT_ID.
	 *
	 * @param callable(): void $during Runs inside the first fake call.
	 */
	private function respond_to_create_after( callable $during ): void {
		$ran = new \stdClass();
		$this->http->respond_with(
			self::CREATE_ROUTE,
			static function ( array $args ) use ( $during, $ran ): array {
				if ( ! isset( $ran->done ) ) {
					$ran->done = true;
					$during();
				}
				$sent    = json_decode( (string) $args['body'], true );
				$invoice = is_array( $sent ) && is_array( $sent[0] ?? null ) ? $sent[0] : array();

				return FakeHttp::json_response(
					200,
					array(
						'errorCode' => 200,
						'data'      => array(
							array(
								'errorCode' => 200,
								'data'      => array(
									'mtChieu'  => $invoice['MTChieu'] ?? '',
									'maSoHDon' => self::DRAFT_ID,
								),
								'success'   => true,
							),
						),
						'success'   => true,
					)
				);
			}
		);
	}
}
