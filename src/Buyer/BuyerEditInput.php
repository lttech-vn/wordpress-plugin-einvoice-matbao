<?php
/**
 * The invoice request block as staff submitted it on the order screen.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Buyer;

/**
 * Raw, already sanitized form values; BuyerRequestEdit decides what they mean.
 */
final class BuyerEditInput {

	/**
	 * Creates the input.
	 *
	 * @param bool   $requested     Whether "request an invoice" is ticked.
	 * @param string $type          BuyerType::INDIVIDUAL, BuyerType::BUSINESS or anything else when none was chosen.
	 * @param string $business_name Business name (business).
	 * @param string $tax_code      Business tax code (business).
	 * @param string $new_id_number New citizen ID (individual); empty keeps the stored one.
	 */
	public function __construct(
		public readonly bool $requested,
		public readonly string $type = '',
		public readonly string $business_name = '',
		public readonly string $tax_code = '',
		public readonly string $new_id_number = '',
	) {
	}
}
