<?php
/**
 * Tracks which order the current breadcrumbs belong to.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

/**
 * Breadcrumbs are shared by the whole request, so entering the context of another order must
 * drop the previous order's trail. Breadcrumbs recorded before any order is known (owner null)
 * are adopted by the first order that is entered.
 */
final class BreadcrumbOwner {

	/**
	 * Order ID that owns the current breadcrumbs; null when none.
	 *
	 * @var int|null
	 */
	private ?int $owner = null;

	/**
	 * Records that $order_id is now the owner.
	 *
	 * @param int $order_id Order ID.
	 * @return bool True when the owner was a different order, so the caller must clear breadcrumbs.
	 */
	public function enter_order( int $order_id ): bool {
		$clear       = null !== $this->owner && $this->owner !== $order_id;
		$this->owner = $order_id;

		return $clear;
	}

	/**
	 * Forgets the owner.
	 */
	public function reset(): void {
		$this->owner = null;
	}
}
