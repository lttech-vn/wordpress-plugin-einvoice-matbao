<?php
/**
 * Completed orders create one Mat Bao draft invoice for a walk-in buyer.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use DateTimeImmutable;
use LTTech\EinvoiceMatbao\Buyer\BuyerSnapshotter;
use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\DraftPayload;
use LTTech\EinvoiceMatbao\Invoice\DraftPayloadBuilder;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRepository;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Invoice\TaxRateMap;
use LTTech\EinvoiceMatbao\Settings;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use WC_Coupon;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Shipping;
use WC_Tax;

/**
 * The workflow seam: real WooCommerce orders and Action Scheduler, Mat Bao faked over HTTP.
 */
final class DraftInvoiceWorkflowTest extends InvoiceWorkflowTestCase {

	public function test_completed_order_creates_one_draft_for_the_walk_in_buyer(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok( 'ZmFrZS1pZC0x' );
		$order = $this->create_order( array( array( $this->create_product( 'Gói dịch vụ A', '100000', '', 'taxable', 'SKU-A' ), 1 ) ) );
		$order->set_billing_first_name( '' );
		$order->set_billing_last_name( '' );
		$order->set_billing_email( '' );
		$order->save();

		$this->complete_and_run( $order );

		$sent = $this->sent_invoices();
		$this->assertCount( 1, $sent );
		$invoice = $sent[0];
		$today   = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Asia/Ho_Chi_Minh' ) ) )->format( 'Y-m-d' );

		$this->assertSame( 0, $invoice['LoaiHDon'] );
		$this->assertSame( 1, $invoice['KTraMTChieuTrung'] );
		$this->assertSame( 0, $invoice['TCHDon'] );
		$this->assertSame( 704, $invoice['DVTTe'] );
		$this->assertSame( 1, $invoice['TGia'] );
		$this->assertSame( self::TEMPLATE_FORM, $invoice['KHMSHDon'] );
		$this->assertSame( self::TEMPLATE_SERIES, $invoice['KHHDon'] );
		$this->assertSame( $today . 'T00:00:00', $invoice['NLap'] );
		$this->assertSame( 'WC' . $order->get_id(), $invoice['MTChieu'] );
		$this->assertSame( 'Khách hàng không lấy hóa đơn', $invoice['NMua_Ten'] );
		$this->assertSame( array( 'NMua_Ten' ), array_values( array_filter( array_keys( $invoice ), static fn( string $key ): bool => str_starts_with( $key, 'NMua_' ) ) ) );
		$this->assertArrayNotHasKey( 'MaTraCuu', $invoice );

		$this->assertSame(
			array(
				array(
					'TChat'        => 1,
					'STT'          => 1,
					'MHHDVu'       => 'SKU-A',
					'THHDVu'       => 'Gói dịch vụ A',
					'DVTinh'       => 'Gói',
					'SLuong'       => 1,
					'DGia'         => 100000,
					'ThTienChuaCK' => 100000,
					'TLCKhau'      => 0,
					'STCKhau'      => 0,
					'ThTien'       => 100000,
					'TSuat'        => 10,
					'TThue'        => 10000,
					'TgTien'       => 110000,
				),
			),
			$invoice['DSHHDVu']
		);
		$this->assertSame( 100000, $invoice['TgThTien'] );
		$this->assertSame( 10000, $invoice['TgTThue'] );
		$this->assertSame( 110000, $invoice['TgTTTBSo'] );
		$this->assertSame( 0, $invoice['TTCKTMai'] );
		$this->assertSame( 0, $invoice['TGTKhac'] );
		$this->assertSame( 'Một trăm mười nghìn đồng', $invoice['TgTTTBChu'] );

		$record = $this->invoice_of( $order );
		$this->assertNotNull( $record );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $record->status );
		$this->assertSame( 'ZmFrZS1pZC0x', $record->matbao_invoice_id );
		$this->assertSame( 'WC' . $order->get_id(), $record->reference );
		$this->assertSame( $today, $record->issued_on );

		$attempts = $this->attempts_of( $record );
		$this->assertCount( 1, $attempts );
		$this->assertSame( 'success', $attempts[0]['outcome'] );
	}

	public function test_reference_uses_the_prefix_saved_when_the_order_completed(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		( new Settings() )->save_invoicing( 'SHOP', '' );
		$order = $this->create_order( array( array( $this->create_product( 'A', '50000' ), 2 ) ) );

		$order->update_status( 'completed' );
		( new Settings() )->save_invoicing( 'OTHER', '' );
		$this->run_queued_draft_actions();

		$this->assertSame( 'SHOPWC' . $order->get_id(), $this->sent_invoices()[0]['MTChieu'] );
		$this->assertSame( 'SHOPWC' . $order->get_id(), $this->invoice_of( $order )?->reference );
	}

	public function test_completing_the_order_again_does_not_create_another_invoice(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );
		$order->update_status( 'processing' );
		$this->complete_and_run( $order );

		$this->assertCount( 1, $this->http->requests_to( self::CREATE_ROUTE ) );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_two_completion_hooks_for_one_order_reserve_once_and_queue_one_action(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->set_status( 'completed' );
		$order->save();
		$this->run_queued_draft_actions();
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test resets the reservation on purpose.
		$wpdb->delete( $wpdb->prefix . 'einvoice_matbao_invoice', array( 'order_id' => $order->get_id() ) );

		DraftInvoiceWorkflow::on_order_completed( $order->get_id(), $order );
		DraftInvoiceWorkflow::on_order_completed( $order->get_id(), $order );

		$this->assertCount( 1, $this->queued_draft_action_ids() );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- test inspects raw storage on purpose.
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}einvoice_matbao_invoice WHERE order_id = %d", $order->get_id() ) ) );
	}

	/**
	 * Builds the payload straight from the builder, with the saved template and the order's buyer.
	 *
	 * @param WC_Order $order          Order with stored tax lines.
	 * @param int      $duplicate_mode Duplicate mode, default skip.
	 */
	private function build_payload( WC_Order $order, int $duplicate_mode = DraftPayloadBuilder::DUPLICATE_SKIP ): DraftPayload {
		$settings = new Settings();
		$template = $settings->default_template();
		$this->assertNotNull( $template );
		$snapshot = ( new BuyerSnapshotter() )->build( $order, $settings->walk_in_buyer_name() );

		return ( new DraftPayloadBuilder() )->build( $order, 'WC' . $order->get_id(), $snapshot->payload_fields(), $template, new DateTimeImmutable( 'today', new \DateTimeZone( 'Asia/Ho_Chi_Minh' ) ), $duplicate_mode );
	}

	public function test_default_duplicate_mode_sends_skip_header_without_matra_cuu(): void {
		$this->configure_matbao();
		$order   = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$payload = $this->build_payload( $order );

		$this->assertSame( DraftPayloadBuilder::DUPLICATE_SKIP, $payload->fields['KTraMTChieuTrung'] );
		$this->assertSame( 1, $payload->fields['KTraMTChieuTrung'] );
		$this->assertArrayNotHasKey( 'MaTraCuu', $payload->fields );
	}

	public function test_overwrite_duplicate_mode_sends_overwrite_header_without_matra_cuu(): void {
		$this->configure_matbao();
		$order   = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$payload = $this->build_payload( $order, DraftPayloadBuilder::DUPLICATE_OVERWRITE );

		$this->assertSame( 2, $payload->fields['KTraMTChieuTrung'] );
		$this->assertArrayNotHasKey( 'MaTraCuu', $payload->fields );
	}

	public function test_running_the_draft_action_twice_sends_once(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->update_status( 'completed' );

		do_action( 'einvoice_matbao_create_draft', $order->get_id() );
		do_action( 'einvoice_matbao_create_draft', $order->get_id() );

		$this->assertCount( 1, $this->http->requests_to( self::CREATE_ROUTE ) );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_zero_total_order_is_skipped_with_a_reason_and_nothing_is_sent(): void {
		$this->configure_matbao();
		$order = $this->create_order( array( array( $this->create_product( 'Miễn phí', '0' ), 1 ) ) );

		$order->update_status( 'completed' );

		$this->assertSame( array(), $this->queued_draft_action_ids() );
		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$record = $this->invoice_of( $order );
		$this->assertNotNull( $record );
		$this->assertSame( InvoiceStatus::SKIPPED, $record->status );
		$this->assertStringContainsString( '0 đồng', $record->status_reason );
	}

	public function test_coupon_lines_are_sent_at_the_discounted_price_without_discount_lines(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$coupon = new WC_Coupon();
		$coupon->set_code( 'einv10' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		$order = $this->create_order( array( array( $this->create_product( 'A', '200000' ), 3 ) ) );
		$order->apply_coupon( 'einv10' );
		$order->save();

		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$this->assertCount( 1, $invoice['DSHHDVu'] );
		$line = $invoice['DSHHDVu'][0];
		$this->assertSame( 3, $line['SLuong'] );
		$this->assertSame( 180000, $line['DGia'] );
		$this->assertSame( 540000, $line['ThTienChuaCK'] );
		$this->assertSame( 540000, $line['ThTien'] );
		$this->assertSame( 0, $line['TLCKhau'] );
		$this->assertSame( 0, $line['STCKhau'] );
		$this->assertSame( 54000, $line['TThue'] );
		$this->assertSame( 594000, $invoice['TgTTTBSo'] );
		$this->assertSame( (float) $order->get_total(), (float) $invoice['TgTTTBSo'] );
	}

	public function test_mapped_rates_send_their_tsuat(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order(
			array(
				array( $this->create_product( 'Mười', '100000' ), 1 ),
				array( $this->create_product( 'Tám', '100000', self::CLASS_EIGHT ), 1 ),
				array( $this->create_product( 'Năm', '100000', self::CLASS_FIVE ), 1 ),
				array( $this->create_product( 'Không', '100000', self::CLASS_ZERO ), 1 ),
				array( $this->create_product( 'KCT', '100000', self::CLASS_KCT ), 1 ),
				array( $this->create_product( 'KKKNT', '100000', self::CLASS_KKKNT ), 1 ),
				array( $this->create_product( 'Khác', '100000', self::CLASS_OTHER ), 1 ),
			)
		);

		$this->complete_and_run( $order );

		$lines = $this->sent_invoices()[0]['DSHHDVu'];
		$this->assertSame( array( 10, 8, 5, 0, -1, -2, 3.5 ), array_column( $lines, 'TSuat' ) );
		$this->assertSame( array( 10000, 8000, 5000, 0, 0, 0, 3500 ), array_column( $lines, 'TThue' ) );
		$this->assertSame( array( 1, 2, 3, 4, 5, 6, 7 ), array_column( $lines, 'STT' ) );
		$this->assertSame( 26500, $this->sent_invoices()[0]['TgTThue'] );
	}

	public function test_several_rates_in_one_group(): void {
		$this->create_tax_rate( 'einv-ten2', 10 );
		$this->map_rates(
			array(
				TaxRateMap::GROUP_VAT10 => array( $this->rate_id_of( '' ), $this->rate_id_of( 'einv-ten2' ) ),
			)
		);
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order(
			array(
				array( $this->create_product( 'Chuẩn', '100000' ), 1 ),
				array( $this->create_product( 'Lớp bổ sung', '100000', 'einv-ten2' ), 1 ),
			)
		);

		$this->complete_and_run( $order );

		$this->assertSame( array( 10, 10 ), array_column( $this->sent_invoices()[0]['DSHHDVu'], 'TSuat' ) );
	}

	public function test_empty_mapping_blocks_every_taxed_line(): void {
		$this->map_rates( array() );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'Mười', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$this->assertSame( 'tax_rate_mismatch', $record?->error_code );
		$this->assertStringContainsString( 'chưa được ánh xạ', (string) $record?->status_reason );
	}

	public function test_mapping_read_when_sending(): void {
		$this->map_rates( array() );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'Mười', '100000' ), 1 ) ) );
		$order->update_status( 'completed' );

		$this->map_rates( array( TaxRateMap::GROUP_VAT10 => array( $this->rate_id_of( '' ) ) ) );
		$this->run_queued_draft_actions();

		$this->assertSame( array( 10 ), array_column( $this->sent_invoices()[0]['DSHHDVu'], 'TSuat' ) );
	}

	public function test_added_rate_reaches_the_invoice(): void {
		$this->map_rates( array() );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$response = $this->htmx(
			'POST',
			'/settings/tax-rate-map/add',
			array(
				'group'   => 'vat10',
				'rate_id' => (string) $this->rate_id_of( '' ),
			)
		);
		$this->assertSame( 200, $response->get_status() );

		$this->complete_and_run( $this->create_order( array( array( $this->create_product( 'Mười', '100000' ), 1 ) ) ) );

		$this->assertSame( array( 10 ), array_column( $this->sent_invoices()[0]['DSHHDVu'], 'TSuat' ) );
	}

	public function test_deleted_rate_keeps_mapping_old_orders(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'KCT', '100000', self::CLASS_KCT ), 1 ) ) );
		WC_Tax::_delete_tax_rate( $this->rate_id_of( self::CLASS_KCT ) );

		$this->complete_and_run( $order );

		$this->assertSame( array( -1 ), array_column( $this->sent_invoices()[0]['DSHHDVu'], 'TSuat' ) );
	}

	public function test_fees_and_shipping_are_separate_lines_and_totals_match_the_order_total(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$fee   = new WC_Order_Item_Fee();
		$fee->set_name( 'Phí xử lý' );
		$fee->set_amount( '20000' );
		$fee->set_total( '20000' );
		$fee->set_tax_status( 'taxable' );
		$order->add_item( $fee );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Giao hàng' );
		$shipping->set_total( '30000' );
		$order->add_item( $shipping );
		$order->calculate_totals();
		$order->save();

		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$this->assertSame( array( 'A', 'Phí xử lý', 'Giao hàng' ), array_column( $invoice['DSHHDVu'], 'THHDVu' ) );
		$this->assertSame( array( 100000, 20000, 30000 ), array_column( $invoice['DSHHDVu'], 'ThTien' ) );
		$this->assertSame( array( 10, 10, 10 ), array_column( $invoice['DSHHDVu'], 'TSuat' ) );
		$this->assertSame( 150000, $invoice['TgThTien'] );
		$this->assertSame( 15000, $invoice['TgTThue'] );
		$this->assertSame( 165000, $invoice['TgTTTBSo'] );
		$this->assertSame( (float) $order->get_total(), (float) $invoice['TgTTTBSo'] );
	}

	public function test_unusual_tax_rate_is_not_sent_and_marks_the_invoice_failed(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'Bảy', '100000', self::CLASS_SEVEN ), 1 ) ) );

		$this->complete_and_run( $order );

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$this->assertSame( 'tax_rate_mismatch', $record?->error_code );
		$this->assertStringContainsString( 'VAT 7', (string) $record?->status_reason );
		$this->assertSame( array(), $this->attempts_of( $record ) );
	}

	public function test_line_totals_that_do_not_match_the_order_total_are_not_sent(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->set_total( '120000' );
		$order->save();

		$this->complete_and_run( $order );

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$this->assertSame( InvoiceStatus::FAILED, $this->invoice_of( $order )?->status );
	}

	public function test_non_vnd_order_is_not_sent(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->set_currency( 'USD' );
		$order->save();

		$this->complete_and_run( $order );

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$this->assertSame( InvoiceStatus::FAILED, $this->invoice_of( $order )?->status );
	}

	public function test_without_credentials_nothing_is_sent_and_status_is_not_configured(): void {
		$this->with_encryption_key();
		( new Settings() )->save_default_template( self::TEMPLATE_FORM, self::TEMPLATE_SERIES );
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$this->assertSame( array(), $this->http->requests );
		$this->assertSame( InvoiceStatus::NOT_CONFIGURED, $this->invoice_of( $order )?->status );
	}

	public function test_without_a_default_template_nothing_is_sent_and_status_is_not_configured(): void {
		$this->login_as( 'administrator' );
		$this->with_encryption_key();
		$this->save_matbao_credentials();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$this->assertSame( array(), $this->http->requests );
		$this->assertSame( InvoiceStatus::NOT_CONFIGURED, $this->invoice_of( $order )?->status );
	}

	/**
	 * Records every draft_created hook call.
	 *
	 * @param array<int, array<int, mixed>> $calls Receives the hook arguments.
	 */
	private function record_draft_created( array &$calls ): void {
		add_action(
			DraftInvoiceWorkflow::DRAFT_CREATED_HOOK,
			static function ( ...$args ) use ( &$calls ): void {
				$calls[] = $args;
			},
			10,
			2
		);
	}

	public function test_draft_created_hook_fires_once_with_stored_draft(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok( 'ZmFrZS1pZC0x' );
		$calls = array();
		$this->record_draft_created( $calls );
		$seen = array();
		add_action(
			DraftInvoiceWorkflow::DRAFT_CREATED_HOOK,
			static function ( $invoice ) use ( &$seen ): void {
				$seen = array( $invoice->status, $invoice->matbao_invoice_id );
			}
		);
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$this->assertCount( 1, $calls );
		$this->assertSame( array( InvoiceStatus::DRAFT_CREATED, 'ZmFrZS1pZC0x' ), $seen );
	}

	public function test_draft_created_hook_fires_for_adopted_draft(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$calls = array();
		$this->record_draft_created( $calls );
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->update_status( 'completed' );
		$this->run_queued_draft_actions();
		$this->assertCount( 0, $calls );

		$this->fake_lookup_found( 'ZXhpc3Rpbmc=', '2026-10-14T00:00:00' );
		$this->run_queued_draft_actions();

		$this->assertCount( 1, $calls );
		$this->assertSame( 'ZXhpc3Rpbmc=', $this->invoice_of( $order )?->matbao_invoice_id );
	}

	public function test_draft_created_hook_not_fired_when_create_fails(): void {
		$this->configure_matbao();
		$this->http->respond_json( self::CREATE_ROUTE, 400, array( 'message' => 'Dữ liệu không hợp lệ' ) );
		$calls = array();
		$this->record_draft_created( $calls );
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$this->assertCount( 0, $calls );
	}

	public function test_throwing_draft_created_listener_keeps_the_draft(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		add_action(
			DraftInvoiceWorkflow::DRAFT_CREATED_HOOK,
			static function (): never {
				throw new \RuntimeException( 'listener down' );
			}
		);
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $record?->status );
		$this->assertSame( '', $record->error_code );
	}

	public function test_http_error_records_a_failed_attempt_and_is_not_retried(): void {
		$this->configure_matbao();
		$this->http->respond_json( self::CREATE_ROUTE, 400, array( 'message' => 'Dữ liệu không hợp lệ' ) );
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$this->assertCount( 1, $this->http->requests_to( self::CREATE_ROUTE ) );
		$this->assertSame( array(), $this->queued_draft_action_ids() );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$attempts = $this->attempts_of( $record );
		$this->assertCount( 1, $attempts );
		$this->assertSame( 'failed', $attempts[0]['outcome'] );
		$this->assertSame( 'http', $attempts[0]['error_kind'] );
		$this->assertSame( '400', (string) $attempts[0]['http_status'] );
	}

	public function test_timeout_records_a_failed_attempt_with_unknown_outcome_kind(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_timeout();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::PENDING, $record?->status, 'An unanswered create is retried, not final.' );
		$attempts = $this->attempts_of( $record );
		$this->assertCount( 1, $attempts );
		$this->assertSame( 'failed', $attempts[0]['outcome'] );
		$this->assertSame( 'transport', $attempts[0]['error_kind'] );
	}

	public function test_rejected_invoice_in_a_successful_envelope_is_a_failure(): void {
		$this->configure_matbao();
		$this->http->respond_json(
			self::CREATE_ROUTE,
			200,
			array(
				'errorCode' => 200,
				'message'   => 'Thành công',
				'data'      => array(
					array(
						'errorCode' => 306,
						'message'   => 'Trùng mã tham chiếu',
						'data'      => null,
						'success'   => false,
					),
				),
				'success'   => true,
			)
		);
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$this->assertStringContainsString( 'Trùng mã tham chiếu', (string) $record?->status_reason );
		$this->assertSame( '306', (string) $this->attempts_of( $record )[0]['api_code'] );
	}

	public function test_order_that_left_completed_before_sending_is_stopped(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$order->update_status( 'completed' );
		$order->update_status( 'cancelled' );
		$this->run_queued_draft_actions();

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::STOPPED, $record?->status );
		$this->assertNotSame( '', $record?->status_reason );
	}

	public function test_refunded_order_is_stopped_before_sending(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$order->update_status( 'completed' );
		wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '10000',
			)
		);
		$this->run_queued_draft_actions();

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$this->assertSame( InvoiceStatus::STOPPED, $this->invoice_of( $order )?->status );
	}

	public function test_orders_completed_before_activation_are_not_scanned(): void {
		remove_action( 'woocommerce_order_status_completed', array( DraftInvoiceWorkflow::class, 'on_order_completed' ) );
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->update_status( 'completed' );
		add_action( 'woocommerce_order_status_completed', array( DraftInvoiceWorkflow::class, 'on_order_completed' ), 10, 2 );

		deactivate_plugins( 'einvoice-matbao/einvoice-matbao.php', true );
		activate_plugin( 'einvoice-matbao/einvoice-matbao.php' );

		$this->assertNull( $this->invoice_of( $order ) );
		$this->assertSame( array(), $this->queued_draft_action_ids() );
	}

	public function test_free_shipping_in_a_paid_order_is_left_off_the_invoice(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order    = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Miễn phí vận chuyển' );
		$shipping->set_total( '0' );
		$order->add_item( $shipping );
		$order->calculate_totals();
		$order->save();

		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$this->assertSame( array( 'A' ), array_column( $invoice['DSHHDVu'], 'THHDVu' ) );
		$this->assertSame( 110000, $invoice['TgTTTBSo'] );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_zero_fee_in_a_paid_order_is_left_off_the_invoice(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$fee   = new WC_Order_Item_Fee();
		$fee->set_name( 'Phí 0 đồng' );
		$fee->set_total( '0' );
		$fee->set_tax_status( 'taxable' );
		$order->add_item( $fee );
		$order->calculate_totals();
		$order->save();

		$this->complete_and_run( $order );

		$this->assertSame( array( 'A' ), array_column( $this->sent_invoices()[0]['DSHHDVu'], 'THHDVu' ) );
	}

	public function test_free_product_is_sent_with_its_stored_rate(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order(
			array(
				array( $this->create_product( 'A', '100000' ), 1 ),
				array( $this->create_product( 'Tặng kèm', '0' ), 1 ),
			)
		);

		$this->complete_and_run( $order );

		$lines = $this->sent_invoices()[0]['DSHHDVu'];
		$this->assertSame( array( 'A', 'Tặng kèm' ), array_column( $lines, 'THHDVu' ) );
		$this->assertSame( array( 10, 10 ), array_column( $lines, 'TSuat' ) );
		$this->assertSame( array( 10000, 0 ), array_column( $lines, 'TThue' ) );
		$this->assertSame( 110000, $this->sent_invoices()[0]['TgTTTBSo'] );
	}

	public function test_free_product_without_a_stored_rate_is_blocked(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order(
			array(
				array( $this->create_product( 'A', '100000' ), 1 ),
				array( $this->create_product( 'Tặng kèm', '0' ), 1 ),
			)
		);
		foreach ( $order->get_items() as $item ) {
			if ( 'A' !== $item->get_name() ) {
				$item->set_taxes(
					array(
						'total'    => array(),
						'subtotal' => array(),
					)
				);
			}
		}
		$order->save();

		$this->complete_and_run( $order );

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$this->assertSame( 'line_tax_not_configured', $record?->error_code );
	}

	public function test_shop_without_tax_calculation_is_failed_instead_of_guessing_a_rate(): void {
		update_option( 'woocommerce_calc_taxes', 'no' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$this->assertSame( 'line_tax_not_configured', $record?->error_code );
		$this->assertStringContainsString( 'chưa có thuế GTGT', (string) $record?->status_reason );
	}

	public function test_stored_taxes_are_kept_after_tax_calculation_is_turned_off(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		update_option( 'woocommerce_calc_taxes', 'no' );

		$this->complete_and_run( $order );

		$line = $this->sent_invoices()[0]['DSHHDVu'][0];
		$this->assertSame( 10, $line['TSuat'] );
		$this->assertSame( 10000, $line['TThue'] );
	}

	public function test_vat_exempt_order_is_blocked(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->update_meta_data( 'is_vat_exempt', 'yes' );
		$order->calculate_totals();
		$order->save();

		$this->complete_and_run( $order );

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$this->assertSame( 'line_tax_not_configured', $record?->error_code );
	}

	public function test_fractional_money_is_refused_whatever_the_price_decimals_setting(): void {
		update_option( 'woocommerce_price_num_decimals', '2' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$net_order = $this->create_order( array( array( $this->create_product( 'Lẻ', '100.5', self::CLASS_ZERO ), 1 ) ) );
		$tax_order = $this->create_order( array( array( $this->create_product( 'Thuế lẻ', '1005' ), 1 ) ) );

		$this->complete_and_run( $net_order );
		$this->complete_and_run( $tax_order );

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		foreach ( array( $net_order, $tax_order ) as $order ) {
			$record = $this->invoice_of( $order );
			$this->assertSame( InvoiceStatus::FAILED, $record?->status );
			$this->assertStringContainsString( 'số nguyên', (string) $record?->status_reason );
		}
	}

	public function test_whole_money_with_price_decimals_enabled_is_sent_as_integers(): void {
		update_option( 'woocommerce_price_num_decimals', '2' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$this->assertSame( 110000, $invoice['TgTTTBSo'] );
		$this->assertSame( 'Một trăm mười nghìn đồng', $invoice['TgTTTBChu'] );
	}

	public function test_rounding_at_subtotal_with_fractional_line_tax_never_sends_a_wrong_invoice(): void {
		update_option( 'woocommerce_tax_round_at_subtotal', 'yes' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order(
			array(
				array( $this->create_product( 'A', '105' ), 1 ),
				array( $this->create_product( 'B', '105' ), 1 ),
			)
		);

		$this->complete_and_run( $order );

		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$this->assertStringContainsString( 'số nguyên', (string) $record?->status_reason );
	}

	public function test_invoice_already_sending_is_not_sent_again_by_the_action(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );
		$order->update_status( 'completed' );
		$record = $this->invoice_of( $order );
		$this->assertNotNull( $record );
		( new InvoiceRepository() )->update_status( $record->id, InvoiceStatus::SENDING );

		do_action( 'einvoice_matbao_create_draft', $order->get_id() );

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$this->assertSame( InvoiceStatus::SENDING, $this->invoice_of( $order )?->status );
	}

	public function test_failing_to_queue_the_action_leaves_the_invoice_pending_with_a_reason(): void {
		$this->configure_matbao();
		add_filter( 'pre_as_enqueue_async_action', static fn(): int => 0 );
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$order->update_status( 'completed' );

		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::PENDING, $record?->status, 'Left for the recovery sweep.' );
		$this->assertNotSame( '', $record?->status_reason );
	}

	public function test_unexpected_error_after_claiming_marks_the_invoice_failed_without_leaking_details(): void {
		$this->configure_matbao();
		$this->http->respond_with(
			self::CREATE_ROUTE,
			static function (): never {
				throw new \RuntimeException( 'secret-token https://internal.example/path' );
			}
		);
		$order = $this->create_order( array( array( $this->create_product( 'A', '100000' ), 1 ) ) );

		$this->complete_and_run( $order );

		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$this->assertNotSame( '', $record?->status_reason );
		$this->assertStringNotContainsString( 'secret-token', (string) $record?->status_reason );
		$this->assertStringNotContainsString( 'internal.example', (string) $record?->status_reason );
	}
}
