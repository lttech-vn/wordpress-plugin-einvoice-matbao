<?php
/**
 * Acceptance tests for invoices of shops whose prices are entered including tax.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\InvoiceErrorCode;
use LTTech\EinvoiceMatbao\Invoice\InvoiceRepository;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use WC_Order;
use WP_REST_Request;

/**
 * Real WooCommerce orders (cart and Store API checkout where the criterion is about checkout),
 * Mat Bao faked at the HTTP boundary. Expected values are hand-computed literals:
 * TThue = round_half_up(gross × TS / (100 + TS)), ThTien = gross − TThue.
 */
final class TaxInclusiveInvoiceAcceptanceTest extends InvoiceWorkflowTestCase {

	public function set_up(): void {
		parent::set_up();
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
	}

	/** AC-3: an order placed through the Store API checkout with tax-inclusive prices. */
	public function test_store_api_checkout_order_is_invoiced_at_the_amount_paid(): void {
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		update_option( 'woocommerce_bacs_settings', array( 'enabled' => 'yes' ) );
		WC()->payment_gateways()->init();
		wp_set_current_user( 0 );
		wc_load_cart();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->create_product( 'Dịch vụ 55k', '55000', self::CLASS_EIGHT )->get_id(), 3 );
		WC()->cart->add_to_cart( $this->create_product( 'Địa chỉ IP', '60000', self::CLASS_EIGHT )->get_id(), 1 );

		$order = $this->checkout();
		WC()->cart->empty_cart();
		remove_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		delete_option( 'woocommerce_bacs_settings' );
		WC()->payment_gateways()->init();
		$this->login_as( 'administrator' );

		$this->assertSame( 225000.0, (float) $order->get_total() );
		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$this->assertSame( array( 12222, 4444 ), array_column( $invoice['DSHHDVu'], 'TThue' ) );
		$this->assertSame( array( 152778, 55556 ), array_column( $invoice['DSHHDVu'], 'ThTien' ) );
		$this->assertSame( array( 165000, 60000 ), array_column( $invoice['DSHHDVu'], 'TgTien' ) );
		$this->assertSame( array( 50925.925926, 55555.555556 ), array_column( $invoice['DSHHDVu'], 'DGia' ) );
		$this->assertSame( 16666, $invoice['TgTThue'] );
		$this->assertSame( 208334, $invoice['TgThTien'] );
		$this->assertSame( 225000, $invoice['TgTTTBSo'] );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $record?->status );
		$this->assertSame( '', $record->error_code );
	}

	/** AC-4: 10%, 5% and Other (3.5%) lines split the same way as 8%. */
	public function test_ten_five_and_other_rates_split_from_the_line_gross(): void {
		$order = $this->create_order(
			array(
				array( $this->create_product( 'Mười', '110000' ), 1 ),
				array( $this->create_product( 'Năm', '52500', self::CLASS_FIVE ), 1 ),
				array( $this->create_product( 'Khác', '100000', self::CLASS_OTHER ), 1 ),
			)
		);

		$this->complete_and_run( $order );

		$lines = $this->sent_invoices()[0]['DSHHDVu'];
		$this->assertSame( array( 10, 5, 3.5 ), array_column( $lines, 'TSuat' ) );
		$this->assertSame( array( 10000, 2500, 3382 ), array_column( $lines, 'TThue' ) );
		$this->assertSame( array( 100000, 50000, 96618 ), array_column( $lines, 'ThTien' ) );
		$this->assertSame( 96618.357488, $lines[2]['DGia'] );
		$this->assertSame( 262500, $this->sent_invoices()[0]['TgTTTBSo'] );
		$this->assertSame( '', $this->invoice_of( $order )?->error_code );
	}

	/**
	 * AC-5: two 8% lines of 1006 round their tax per line (74.52 → 75 each, 150 in total), not once on
	 * the sum (149); the order stores the same per-line tax, so there is no warning.
	 */
	public function test_lines_of_one_rate_round_their_tax_per_line(): void {
		$order = $this->create_order(
			array(
				array( $this->create_product( 'A', '1006', self::CLASS_EIGHT ), 1 ),
				array( $this->create_product( 'B', '1006', self::CLASS_EIGHT ), 1 ),
			)
		);

		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$this->assertSame( array( 75, 75 ), array_column( $invoice['DSHHDVu'], 'TThue' ) );
		$this->assertSame( array( 931, 931 ), array_column( $invoice['DSHHDVu'], 'ThTien' ) );
		$this->assertSame( 150, $invoice['TgTThue'] );
		$this->assertSame( 2012, $invoice['TgTTTBSo'] );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
		$this->assertSame( '', $this->invoice_of( $order )?->error_code );
	}

	/** AC-6: an order blocked before this change (like #936037) is invoiced on "Gửi lại". */
	public function test_order_blocked_as_not_whole_vnd_is_invoiced_on_resend(): void {
		$order = $this->create_order( array( array( $this->create_product( 'Địa chỉ IP VN Datacenter V4', '60000', self::CLASS_EIGHT ), 1 ) ) );
		$order->update_status( 'completed' );
		$repository = new InvoiceRepository();
		$record     = $this->invoice_of( $order );
		$this->assertNotNull( $record );
		$repository->record_error( $record->id, InvoiceErrorCode::AMOUNT_NOT_WHOLE_VND, 'Dòng "Địa chỉ IP VN Datacenter V4" có số tiền 55555,555556 không phải số nguyên đồng (VND).', InvoiceStatus::FAILED );
		$this->assertCount( 0, $this->sent_invoices() );

		$this->assertTrue( DraftInvoiceWorkflow::restart( $order->get_id(), InvoiceStatus::FAILED ) );
		$this->run_queued_draft_actions();

		$this->assertCount( 1, $this->sent_invoices() );
		$line = $this->sent_invoices()[0]['DSHHDVu'][0];
		$this->assertSame( 4444, $line['TThue'] );
		$this->assertSame( 55556, $line['ThTien'] );
		$this->assertSame( 60000, $this->sent_invoices()[0]['TgTTTBSo'] );
		$after = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $after?->status );
		$this->assertSame( '', $after->error_code );
	}

	/**
	 * Places the current cart through `POST /wc/store/v1/checkout` as a walk-in buyer.
	 */
	private function checkout(): WC_Order {
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'billing_address' => array(
						'first_name' => 'Nguyễn',
						'last_name'  => 'Văn Thuế',
						'address_1'  => '1 Đường Thử',
						'city'       => 'Hà Nội',
						'state'      => 'HANOI',
						'postcode'   => '100000',
						'country'    => 'VN',
						'email'      => 'buyer@example.invalid',
						'phone'      => '0900000001',
					),
					'payment_method'  => 'bacs',
				)
			)
		);
		$response = rest_do_request( $request );
		$data     = $response->get_data();
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $data ) );
		$order = wc_get_order( (int) $data['order_id'] );
		$this->assertInstanceOf( WC_Order::class, $order );

		return $order;
	}
}
