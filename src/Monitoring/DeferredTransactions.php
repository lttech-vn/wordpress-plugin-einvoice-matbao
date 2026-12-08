<?php
/**
 * Transactions closed but not yet sent.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

use Sentry\Tracing\Transaction;

/**
 * Holds request-path transactions until the response is closed, so the visitor never waits for
 * them. Each entry keeps the close time (the transaction ends then, not when it is sent) and the
 * known personal values of its trace.
 */
final class DeferredTransactions {

	/**
	 * Transactions held per request; later ones are dropped.
	 */
	public const MAX = 10;

	/**
	 * Held entries, oldest first.
	 *
	 * @var list<array{tx: Transaction, end: float, known: array<int, string>}>
	 */
	private array $held = array();

	/**
	 * Holds a closed transaction.
	 *
	 * @param Transaction        $tx    Transaction.
	 * @param float              $end   Close time (microtime).
	 * @param array<int, string> $known Known personal values of its trace.
	 * @return bool False when MAX transactions are already held.
	 */
	public function hold( Transaction $tx, float $end, array $known ): bool {
		if ( count( $this->held ) >= self::MAX ) {
			return false;
		}

		$this->held[] = array(
			'tx'    => $tx,
			'end'   => $end,
			'known' => $known,
		);

		return true;
	}

	/**
	 * Removes and returns every held transaction.
	 *
	 * @return list<array{tx: Transaction, end: float, known: array<int, string>}>
	 */
	public function take(): array {
		$held       = $this->held;
		$this->held = array();

		return $held;
	}

	/**
	 * Drops every held transaction.
	 */
	public function clear(): void {
		$this->held = array();
	}

	/**
	 * Whether nothing is held.
	 */
	public function is_empty(): bool {
		return array() === $this->held;
	}
}
