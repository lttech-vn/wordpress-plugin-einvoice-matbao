<?php
/**
 * Send budget deadline arithmetic.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use LTTech\EinvoiceMatbao\Monitoring\SendBudget;
use WP_UnitTestCase;

/**
 * SendBudget with a fake clock.
 */
final class SendBudgetTest extends WP_UnitTestCase {

	public function test_no_budget_means_null_remaining(): void {
		$budget = new SendBudget( static fn(): float => 100.0 );

		$this->assertNull( $budget->remaining() );
		$this->assertFalse( $budget->exhausted() );
	}

	public function test_remaining_counts_down(): void {
		$clock  = 100.0;
		$budget = new SendBudget(
			static function () use ( &$clock ): float {
				return $clock;
			}
		);
		$budget->begin( 3.0 );
		$clock = 101.5;

		$this->assertEqualsWithDelta( 1.5, (float) $budget->remaining(), 0.0001 );
	}

	public function test_exhausted_below_fifty_ms(): void {
		$clock  = 0.0;
		$budget = new SendBudget(
			static function () use ( &$clock ): float {
				return $clock;
			}
		);
		$budget->begin( 3.0 );

		$clock = 2.9;
		$this->assertFalse( $budget->exhausted() );
		$clock = 2.96;
		$this->assertTrue( $budget->exhausted() );
		$clock = 5.0;
		$this->assertTrue( $budget->exhausted() );
	}
}
