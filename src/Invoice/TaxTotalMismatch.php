<?php
/**
 * Invoice tax total that differs from the order's while the totals match.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Invoice;

/**
 * Tax amounts compared when the payload matches the order total: the invoice's is computed per line
 * from the line gross, WooCommerce's is rounded its own way.
 */
final class TaxTotalMismatch {

	/**
	 * Creates the value.
	 *
	 * @param int $invoice_tax `TgTThue` of the payload, whole VND.
	 * @param int $order_tax   Order tax total, rounded to whole VND.
	 */
	public function __construct(
		public readonly int $invoice_tax,
		public readonly int $order_tax,
	) {}

	/**
	 * Admin-facing reason, without personal data.
	 */
	public function reason(): string {
		return sprintf(
			/* translators: 1: invoice tax total, 2: order tax total. */
			__( 'Tiền thuế trên hóa đơn (%1$s) khác tiền thuế WooCommerce ghi trên đơn (%2$s); tổng thanh toán đã khớp đơn.', 'einvoice-matbao' ),
			wc_format_localized_decimal( (string) $this->invoice_tax ),
			wc_format_localized_decimal( (string) $this->order_tax )
		);
	}
}
