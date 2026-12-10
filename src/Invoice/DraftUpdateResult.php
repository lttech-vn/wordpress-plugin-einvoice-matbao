<?php
/**
 * Outcome of one draft update.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Invoice;

/**
 * What DraftUpdater::update() did, so the caller (admin route, queued action) can answer.
 */
enum DraftUpdateResult: string {

	/** Mat Bao accepted the overwrite. */
	case UPDATED = 'updated';

	/** Mat Bao no longer holds a single draft under the reference; nothing was sent. */
	case ISSUED = 'issued';

	/** Not overwritten: Mat Bao rejected it, the call failed or the order cannot be sent. */
	case FAILED = 'failed';

	/** Another update of the same invoice is running. */
	case BUSY = 'busy';

	/** The invoice is not `draft_created`. */
	case WRONG_STATUS = 'wrong_status';

	/** The order is missing or (partly) refunded. */
	case REFUNDED = 'refunded';
}
