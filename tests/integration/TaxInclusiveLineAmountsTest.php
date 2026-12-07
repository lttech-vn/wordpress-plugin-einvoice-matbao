<?php
/**
 * Line amounts split the tax from the line gross, for prices entered with or without tax.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use LTTech\EinvoiceMatbao\Invoice\DraftPayload;
use LTTech\EinvoiceMatbao\Invoice\DraftPayloadBuilder;
use LTTech\EinvoiceMatbao\Invoice\InvoiceErrorCode;
use LTTech\EinvoiceMatbao\Invoice\InvoiceStatus;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use WC_Coupon;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;

/**
 * The workflow seam: real WooCommerce orders and Action Scheduler, Mat Bao faked over HTTP.
 */
final class TaxInclusiveLineAmountsTest extends InvoiceWorkflowTestCase {

	public function test_tax_inclusive_line_one_unit(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '60000', self::CLASS_EIGHT ), 1 ) ) );

		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$line    = $invoice['DSHHDVu'][0];
		$this->assertSame( 4444, $line['TThue'] );
		$this->assertSame( 55556, $line['ThTien'] );
		$this->assertSame( 55556, $line['ThTienChuaCK'] );
		$this->assertSame( 55555.555556, $line['DGia'] );
		$this->assertSame( 60000, $line['TgTien'] );
		$this->assertSame( 8, $line['TSuat'] );
		$this->assertSame( 60000, $invoice['TgTTTBSo'] );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_tax_inclusive_line_several_units(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->stored_tax_inclusive_line( '55000', 3, '50925.925926', '4074.074074' );

		$this->complete_and_run( $order );

		$line = $this->sent_invoices()[0]['DSHHDVu'][0];
		$this->assertSame( 4074, $line['TThue'] );
		$this->assertSame( 50926, $line['ThTien'] );
		$this->assertSame( 16975.308642, $line['DGia'] );
		$this->assertSame( 55000, $line['TgTien'] );
	}

	public function test_tax_inclusive_tax_rounded_down(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->stored_tax_inclusive_line( '89900', 4, '83240.740741', '6659.259259' );

		$this->complete_and_run( $order );

		$line = $this->sent_invoices()[0]['DSHHDVu'][0];
		$this->assertSame( 6659, $line['TThue'] );
		$this->assertSame( 83241, $line['ThTien'] );
		$this->assertSame( 20810.185185, $line['DGia'] );
		$this->assertSame( 89900, $line['TgTien'] );
	}

	public function test_tax_exclusive_line_unchanged(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$product = $this->create_product( 'A', '50000', self::CLASS_EIGHT );
		$order   = $this->create_order( array( array( $product, 1 ) ) );
		$this->restate_line( $order, 3, '50000', '4000' );

		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$line    = $invoice['DSHHDVu'][0];
		$this->assertSame( 4000, $line['TThue'] );
		$this->assertSame( 50000, $line['ThTien'] );
		$this->assertSame( 16666.666667, $line['DGia'] );
		$this->assertSame( 54000, $line['TgTien'] );
		$this->assertSame( 54000, $invoice['TgTTTBSo'] );
	}

	public function test_invoice_totals_only_add_the_lines(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order(
			array(
				array( $this->create_product( 'A', '1290000', self::CLASS_FIVE ), 1 ),
				array( $this->create_product( 'B', '318500', self::CLASS_FIVE ), 1 ),
				array( $this->create_product( 'C', '875000', self::CLASS_FIVE ), 1 ),
			)
		);

		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$this->assertSame( array( 61429, 15167, 41667 ), array_column( $invoice['DSHHDVu'], 'TThue' ) );
		$this->assertSame( array( 1290000, 318500, 875000 ), array_column( $invoice['DSHHDVu'], 'TgTien' ) );
		$this->assertSame( 118263, $invoice['TgTThue'] );
		$this->assertSame( 2365237, $invoice['TgThTien'] );
		$this->assertSame( 2483500, $invoice['TgTTTBSo'] );
	}

	public function test_tax_inclusive_line_with_fractional_price_rounds_to_whole_dong(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '1006', self::CLASS_EIGHT ), 7 ) ) );

		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$line    = $invoice['DSHHDVu'][0];
		$this->assertSame( 7042, $line['TgTien'] );
		// 7042 * 8 / 108 = 521.6 -> 522; 7042 - 522 = 6520.
		$this->assertSame( 522, $line['TThue'] );
		$this->assertSame( 6520, $line['ThTien'] );
		$this->assertSame( (float) $order->get_total(), (float) $invoice['TgTTTBSo'] );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_tax_inclusive_coupon_line(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$coupon = new WC_Coupon();
		$coupon->set_code( 'einv10inc' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		$order = $this->create_order( array( array( $this->create_product( 'A', '89900', self::CLASS_EIGHT ), 4 ) ) );
		$this->assertTrue( $order->get_prices_include_tax() );
		$order->apply_coupon( 'einv10inc' );
		$order->save();

		$this->complete_and_run( $order );

		$invoice = $this->sent_invoices()[0];
		$line    = $invoice['DSHHDVu'][0];
		$this->assertSame( 323640, $line['TgTien'] );
		$this->assertSame( 23973, $line['TThue'] );
		$this->assertSame( 299667, $line['ThTien'] );
		$this->assertSame( 0, $line['STCKhau'] );
		$this->assertSame( (float) $order->get_total(), (float) $invoice['TgTTTBSo'] );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_tax_inclusive_order_with_shipping_matches_total(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '60000', self::CLASS_EIGHT ), 1 ) ) );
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
		$lines   = $invoice['DSHHDVu'];
		$this->assertSame( array( 'A', 'Phí xử lý', 'Giao hàng' ), array_column( $lines, 'THHDVu' ) );
		// Fees and shipping are taxed on top of their stored amount.
		$this->assertSame( array( 20000, 30000 ), array( $lines[1]['ThTien'], $lines[2]['ThTien'] ) );
		// A: 60000 * 8 / 108 = 4444.4 -> 4444, ThTien 55556. Fee (standard 10% rate) 20000 + 10% = 22000 -> 2000. Shipping 30000 + 8% = 32400 -> 2400.
		$this->assertSame( array( 4444, 2000, 2400 ), array_column( $lines, 'TThue' ) );
		$this->assertSame( array( 55556, 20000, 30000 ), array_column( $lines, 'ThTien' ) );
		$this->assertSame( array( 60000, 22000, 32400 ), array_column( $lines, 'TgTien' ) );
		$this->assertSame( (float) $order->get_total(), (float) $invoice['TgTTTBSo'] );
		$this->assertSame( InvoiceStatus::DRAFT_CREATED, $this->invoice_of( $order )?->status );
	}

	public function test_tax_inclusive_zero_group_line(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'A', '60000', self::CLASS_ZERO ), 1 ) ) );

		$this->complete_and_run( $order );

		$line = $this->sent_invoices()[0]['DSHHDVu'][0];
		$this->assertSame( 0, $line['TSuat'] );
		$this->assertSame( 0, $line['TThue'] );
		$this->assertSame( 60000, $line['ThTien'] );
		$this->assertSame( 60000, $line['TgTien'] );
	}

	public function test_tsuat_amount_large_total(): void {
		$this->assertSame( 67632850, DraftPayloadBuilder::line_tax( 2000000000, 3.5 ) );
		$this->assertSame( 75, DraftPayloadBuilder::line_tax( 1006, 8 ) );
		$this->assertSame( 74, DraftPayloadBuilder::line_tax( 1005, 8 ) );
	}

	public function test_fractional_line_gross_blocks(): void {
		$this->configure_matbao();
		$this->fake_create_invoice_ok();
		$order = $this->create_order( array( array( $this->create_product( 'Lẻ', '33333' ), 1 ) ) );

		$this->complete_and_run( $order );

		$this->assertCount( 0, $this->http->requests_to( self::CREATE_ROUTE ) );
		$record = $this->invoice_of( $order );
		$this->assertSame( InvoiceStatus::FAILED, $record?->status );
		$this->assertSame( InvoiceErrorCode::AMOUNT_NOT_WHOLE_VND->value, $record?->error_code );
		$this->assertStringContainsString( 'số nguyên', (string) $record?->status_reason );
		$this->assertStringContainsString( wc_format_localized_decimal( '36666.3' ), (string) $record?->status_reason );
	}

	public function test_tax_total_mismatch_does_not_block_and_is_reported(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$order = $this->create_order( array( array( $this->create_product( 'A', '60000', self::CLASS_EIGHT ), 1 ) ) );
		$order->set_cart_tax( '4445' );
		$order->save();

		$payload = $this->build( $order );

		$this->assertNotNull( $payload->tax_mismatch );
		$this->assertSame( 4444, $payload->tax_mismatch->invoice_tax );
		$this->assertSame( 4445, $payload->tax_mismatch->order_tax );
		$this->assertSame( 4444, $payload->fields['TgTThue'] );
	}

	public function test_matching_tax_has_no_mismatch(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$order = $this->create_order( array( array( $this->create_product( 'A', '60000', self::CLASS_EIGHT ), 1 ) ) );

		$payload = $this->build( $order );

		$this->assertNull( $payload->tax_mismatch );
		$this->assertSame( 4444, $payload->fields['TgTThue'] );
	}

	/**
	 * A one-line 8% order whose line WooCommerce stored as checkout would for a tax-inclusive price.
	 *
	 * @param string $unit_price Unit price including tax.
	 * @param int    $quantity   Quantity.
	 * @param string $total      Stored `line_total` (net, 6 decimals).
	 * @param string $tax        Stored raw tax.
	 */
	private function stored_tax_inclusive_line( string $unit_price, int $quantity, string $total, string $tax ): WC_Order {
		$order = $this->create_order( array( array( $this->create_product( 'A', $unit_price, self::CLASS_EIGHT ), 1 ) ) );
		$this->assertTrue( $order->get_prices_include_tax() );
		$this->restate_line( $order, $quantity, $total, $tax );

		return $order;
	}

	/**
	 * Overwrites the only product line's stored quantity, amounts and 8% tax, then re-totals without
	 * recalculating taxes.
	 *
	 * @param WC_Order $order    Order.
	 * @param int      $quantity Quantity.
	 * @param string   $total    Stored `line_total`.
	 * @param string   $tax      Stored raw tax.
	 */
	private function restate_line( WC_Order $order, int $quantity, string $total, string $tax ): void {
		$rate_id = $this->rate_id_of( self::CLASS_EIGHT );
		foreach ( $order->get_items() as $item ) {
			$this->assertInstanceOf( WC_Order_Item_Product::class, $item );
			$item->set_quantity( $quantity );
			$item->set_subtotal( $total );
			$item->set_total( $total );
			$item->set_taxes(
				array(
					'total'    => array( $rate_id => $tax ),
					'subtotal' => array( $rate_id => $tax ),
				)
			);
			$item->save();
		}
		$order->update_taxes();
		$order->calculate_totals( false );
		$order->save();
	}

	/**
	 * Builds the payload directly.
	 *
	 * @param WC_Order $order Order.
	 */
	private function build( WC_Order $order ): DraftPayload {
		return ( new DraftPayloadBuilder() )->build(
			$order,
			'REF-1',
			array(),
			array(
				'form'   => self::TEMPLATE_FORM,
				'series' => self::TEMPLATE_SERIES,
			),
			new \DateTimeImmutable( '2026-10-14' )
		);
	}
}
