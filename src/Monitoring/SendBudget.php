<?php
/**
 * Total time allowed for sending monitoring data at shutdown.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

/**
 * Holds one deadline; WpHttpClient caps every request by what is left of it.
 */
final class SendBudget {

	private const EXHAUSTED_BELOW = 0.05;

	/**
	 * Clock returning seconds as a float.
	 *
	 * @var callable(): float
	 */
	private $now;

	/**
	 * Deadline, or null while no budget is running.
	 *
	 * @var float|null
	 */
	private ?float $deadline = null;

	/**
	 * Creates the budget.
	 *
	 * @param (callable(): float)|null $now Clock seam for tests; defaults to microtime( true ).
	 */
	public function __construct( ?callable $now = null ) {
		$this->now = $now ?? static fn(): float => microtime( true );
	}

	/**
	 * Starts the budget.
	 *
	 * @param float $seconds Total time from now.
	 */
	public function begin( float $seconds ): void {
		$this->deadline = ( $this->now )() + $seconds;
	}

	/**
	 * Seconds left, or null when no budget is running.
	 */
	public function remaining(): ?float {
		return null === $this->deadline ? null : $this->deadline - ( $this->now )();
	}

	/**
	 * Whether too little time is left to send anything.
	 */
	public function exhausted(): bool {
		$remaining = $this->remaining();

		return null !== $remaining && $remaining <= self::EXHAUSTED_BELOW;
	}
}
