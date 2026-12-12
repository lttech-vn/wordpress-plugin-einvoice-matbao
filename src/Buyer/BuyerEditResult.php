<?php
/**
 * What saving the invoice request block does to an order.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Buyer;

/**
 * Outcome of BuyerRequestEdit::apply().
 *
 * @phpstan-import-type Request from BuyerRequestStore
 */
final class BuyerEditResult {

	public const UNCHANGED = 'unchanged';
	public const SAVED     = 'saved';
	public const CLEARED   = 'cleared';
	public const INVALID   = 'invalid';

	/**
	 * Creates the result.
	 *
	 * @param string             $outcome    One of the outcome constants.
	 * @param Request|null       $request    Request to store; only when saved.
	 * @param array<int, string> $error_keys Keys of BuyerRules::messages(); only when invalid.
	 * @param string             $note       Order note text; empty when unchanged or invalid. Never holds a full citizen ID.
	 */
	public function __construct(
		public readonly string $outcome,
		public readonly ?array $request = null,
		public readonly array $error_keys = array(),
		public readonly string $note = '',
	) {
	}
}
