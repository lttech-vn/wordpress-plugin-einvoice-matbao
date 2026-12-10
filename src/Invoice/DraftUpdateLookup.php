<?php
/**
 * Checks that Mat Bao still holds the draft before it is overwritten.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Invoice;

use LTTech\EinvoiceMatbao\Matbao\MatbaoClient;
use LTTech\EinvoiceMatbao\Matbao\MatbaoError;

/**
 * Looks the invoice up by its `MTChieu` under the template stored on the row (never the
 * current default) and tells whether exactly one draft of that reference exists.
 */
final class DraftUpdateLookup {

	/**
	 * What Mat Bao holds under the invoice's reference.
	 *
	 * @param MatbaoClient  $client  Client.
	 * @param InvoiceRecord $invoice Invoice with its stored template.
	 * @throws MatbaoError When the lookup fails or its answer is unreadable.
	 */
	public function find_single_draft( MatbaoClient $client, InvoiceRecord $invoice ): DraftLookupResult {
		$found = $client->find_invoices_by_reference( $invoice->reference, $invoice->template_form, $invoice->template_series );
		if ( array() === $found ) {
			return DraftLookupResult::MISSING;
		}
		if ( count( $found ) > 1 || $found[0]->reference !== $invoice->reference ) {
			return DraftLookupResult::AMBIGUOUS;
		}

		return $found[0]->is_draft() ? DraftLookupResult::FOUND : DraftLookupResult::NOT_DRAFT;
	}
}
