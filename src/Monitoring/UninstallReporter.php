<?php
/**
 * Reports uninstall failures.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

use LTTech\EinvoiceMatbao\Uninstall\Uninstaller;

/**
 * Runs the uninstall and reports its failure after the stored DSN was already deleted.
 */
final class UninstallReporter {

	/**
	 * Runs the uninstall callback.
	 *
	 * @param callable $uninstall Uninstall step.
	 * @throws \Throwable The uninstall failure, after it was reported.
	 */
	public static function run( callable $uninstall ): void {
		// The backend must hold the DSN in memory before the uninstall deletes the stored one.
		Monitor::warm_up();

		try {
			$uninstall();
		} catch ( \Throwable $failure ) {
			Monitor::capture_exception(
				$failure,
				array(
					'component' => 'lifecycle',
					'hook'      => 'uninstall',
				)
			);
			Monitor::flush();
			// A failed send may have written the back-off option again after the uninstall removed it.
			delete_option( Uninstaller::SENTRY_BACKOFF_OPTION );
			throw $failure;
		}
	}
}
