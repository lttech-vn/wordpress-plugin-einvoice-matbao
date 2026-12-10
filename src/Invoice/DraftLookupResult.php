<?php
/**
 * What Mat Bao holds under the reference of a draft about to be overwritten.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Invoice;

/**
 * Answer of DraftUpdateLookup::find_single_draft().
 */
enum DraftLookupResult: string {

	/** Exactly one invoice, with the same `MTChieu`, still a draft: safe to overwrite. */
	case FOUND = 'found';

	/** One invoice with the same `MTChieu`, no longer a draft. */
	case NOT_DRAFT = 'not_draft';

	/** Several invoices, or one with another `MTChieu`. */
	case AMBIGUOUS = 'ambiguous';

	/** Mat Bao has no invoice under the reference. */
	case MISSING = 'missing';
}
