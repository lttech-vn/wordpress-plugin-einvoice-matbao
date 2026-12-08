<?php
/**
 * Value-free shape of an SQL description.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

/**
 * Keeps database span descriptions groupable and free of values.
 */
final class SqlShape {

	/** Description of a statement that still carries a quoted literal. */
	public const FILTERED = '[filtered]';

	/**
	 * A statement with a quoted literal is dropped entirely (it cannot be told apart from
	 * personal data); standalone numbers become `%d`, so a template stays as it is.
	 *
	 * @param string $sql Statement or template.
	 */
	public static function of( string $sql ): string {
		if ( 1 === preg_match( '/[\'"]/', $sql ) ) {
			return self::FILTERED;
		}

		return (string) preg_replace( '/(?<![\w%])\d+(?:\.\d+)?(?!\w)/', '%d', $sql );
	}
}
