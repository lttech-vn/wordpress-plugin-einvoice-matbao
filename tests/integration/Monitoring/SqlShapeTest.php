<?php
/**
 * Value-free shape of database span descriptions.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Monitoring;

use LTTech\EinvoiceMatbao\Monitoring\SqlShape;
use WP_UnitTestCase;

/**
 * SqlShape::of().
 */
final class SqlShapeTest extends WP_UnitTestCase {

	public function test_quoted_literal_filters_whole_description(): void {
		$this->assertSame( '[filtered]', SqlShape::of( "SELECT * FROM wp_x WHERE email = 'a@b.vn'" ) );
		$this->assertSame( '[filtered]', SqlShape::of( 'SELECT * FROM wp_x WHERE email = "a@b.vn"' ) );
	}

	public function test_standalone_numbers_become_placeholders(): void {
		$this->assertSame( 'SELECT * FROM wp2_x WHERE id = %d LIMIT %d', SqlShape::of( 'SELECT * FROM wp2_x WHERE id = 901399 LIMIT 100' ) );
	}

	public function test_template_unchanged(): void {
		$template = 'UPDATE wp_x SET status = %s, updated_at = %s WHERE id = %d AND status = %s';

		$this->assertSame( $template, SqlShape::of( $template ) );
	}

	public function test_identifiers_with_digits_kept(): void {
		$this->assertSame( 'SELECT utf8mb4 FROM wp2_x', SqlShape::of( 'SELECT utf8mb4 FROM wp2_x' ) );
	}

	public function test_coalesce_shape(): void {
		$this->assertSame( 'COALESCE(MAX(id), %d) + %d', SqlShape::of( 'COALESCE(MAX(id), 0) + 1' ) );
	}
}
