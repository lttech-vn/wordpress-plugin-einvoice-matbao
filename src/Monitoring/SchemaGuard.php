<?php
/**
 * Reports plugin schema installation failures.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

use LTTech\EinvoiceMatbao\Invoice\Schema;

/**
 * Wraps `Schema::install()` so a failing or incomplete install reaches monitoring.
 */
final class SchemaGuard {

	/**
	 * Installs the schema on the stored-version mismatch (plugins_loaded upgrade path).
	 */
	public static function maybe_upgrade(): void {
		if ( Schema::VERSION !== get_option( Schema::VERSION_OPTION ) ) {
			self::install( 'upgrade' );
		}
	}

	/**
	 * Runs the schema install; reports an exception (rethrown) or tables still missing afterwards.
	 *
	 * @param string                        $hook   `activate` or `upgrade`.
	 * @param (callable(string): bool)|null $exists Table existence check (prefixed name); default `SHOW TABLES LIKE`.
	 * @throws \Throwable The install failure, after it was reported.
	 */
	public static function install( string $hook, ?callable $exists = null ): void {
		try {
			Schema::install();
		} catch ( \Throwable $failure ) {
			Monitor::capture_exception( $failure, self::tags( $hook ) );
			throw $failure;
		}

		if ( ! Monitor::is_active() ) {
			return;
		}

		$missing = Schema::missing_tables( $exists );
		if ( array() === $missing ) {
			return;
		}

		Monitor::capture_message(
			'Plugin schema tables missing after install',
			'error',
			self::tags( $hook ),
			array( 'lifecycle', 'schema_missing' ),
			static fn(): array => array( 'schema' => array( 'missing' => $missing ) )
		);
	}

	/**
	 * Event tags of a lifecycle hook.
	 *
	 * @param string $hook Hook name.
	 * @return array<string, string>
	 */
	private static function tags( string $hook ): array {
		return array(
			'component' => 'lifecycle',
			'hook'      => $hook,
		);
	}
}
