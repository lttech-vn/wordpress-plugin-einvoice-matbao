<?php
/**
 * Built create-invoice payload with what the order check found.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Invoice;

/**
 * The fields to send, and the tax total mismatch that does not block sending but must be reported.
 */
final class DraftPayload {

	/**
	 * Creates the value.
	 *
	 * @param array<string, mixed>  $fields       create-invoice fields of one invoice.
	 * @param TaxTotalMismatch|null $tax_mismatch Null when `TgTThue` equals the order tax total.
	 */
	public function __construct(
		public readonly array $fields,
		public readonly ?TaxTotalMismatch $tax_mismatch,
	) {}
}
