<?php
/**
 * Value-free templates of InvoiceRepository queries.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use LTTech\EinvoiceMatbao\Invoice\InvoiceRepository;
use LTTech\EinvoiceMatbao\Monitoring\SqlShape;
use ReflectionMethod;
use WP_UnitTestCase;

/**
 * InvoiceRepository::describe() through reflection.
 */
final class InvoiceRepositoryDescribeTest extends WP_UnitTestCase {

	public function test_status_sync_template_has_no_quotes(): void {
		$sql = self::call( 'status_sync_sql', 3 );

		$described = self::call( 'describe', $sql, 'wp_einvoice_matbao_invoice' );

		$this->assertStringContainsString( 'matbao_invoice_id <> %s', $described );
		$this->assertStringContainsString( 'NOT IN (%d)', $described );
		$this->assertStringNotContainsString( "'", $described );
	}

	public function test_record_status_case_literals_become_placeholders(): void {
		$sql = "UPDATE %i SET matbao_status = NULL, error_code = CASE WHEN error_code IN ('a','b') THEN '' ELSE error_code END WHERE id = %d";

		$described = self::call( 'describe', $sql, 'wp_einvoice_matbao_invoice' );

		$this->assertStringContainsString( 'IN (%s)', $described );
		$this->assertStringContainsString( 'THEN %s', $described );
		$this->assertStringContainsString( 'matbao_status = %s', $described );
		$this->assertStringNotContainsString( "'", $described );
	}

	public function test_touch_checked_in_list_collapses(): void {
		$five = self::call( 'describe', 'UPDATE %i SET x = %s WHERE id IN (%d,%d,%d,%d,%d)', 't' );
		$one  = self::call( 'describe', 'UPDATE %i SET x = %s WHERE id IN (%d)', 't' );

		$this->assertSame( $one, $five );
		$this->assertStringContainsString( 'IN (%d)', $five );
	}

	public function test_described_templates_survive_sql_shape(): void {
		$templates = array(
			self::call( 'describe', self::call( 'status_sync_sql', 2 ), 't' ),
			self::call( 'describe', 'UPDATE %i SET a = %s, b = NULL WHERE id = %d AND status IN (%s,%s)', 't' ),
			self::call( 'describe', 'UPDATE %i SET status = %s, retry_cycle_start = (SELECT COALESCE(MAX(id), 0) + 1 FROM %i WHERE invoice_id = %d) WHERE id = %d', 't', 'u' ),
			self::call( 'describe', "UPDATE %i SET e = CASE WHEN e IN ('x','y') THEN '' ELSE e END WHERE id = %d", 't' ),
		);

		foreach ( $templates as $template ) {
			$this->assertNotSame( SqlShape::FILTERED, SqlShape::of( $template ), $template );
		}
	}

	/**
	 * Calls a private static method of the repository.
	 *
	 * @param string $method Method name.
	 * @param mixed  ...$args Arguments.
	 */
	private static function call( string $method, mixed ...$args ): mixed {
		return ( new ReflectionMethod( InvoiceRepository::class, $method ) )->invoke( null, ...$args );
	}
}
