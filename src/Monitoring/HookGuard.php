<?php
/**
 * Reports unexpected failures of the callbacks the plugin registers on WordPress hooks.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

/**
 * Wraps the body of a hook callback: when it throws, the exception is reported once and thrown
 * again unchanged, so WordPress and WooCommerce handle it exactly as without monitoring. The guard
 * lives inside the registered method, so the callback identity (`has_action`, `remove_action`) is
 * unchanged. Exceptions the callback means to raise for the user (checkout validation) must be
 * thrown outside the guarded closure.
 */
final class HookGuard {

	/**
	 * Runs $callback and reports any exception it throws.
	 *
	 * @template T
	 * @param string        $hook     Registered hook name, the `hook` tag of the event.
	 * @param callable(): T $callback Callback body.
	 * @param \Closure|null $known    Collects the personal values to mask (`Closure(): list<string>`); runs only on failure while monitoring is active.
	 * @return T Result of $callback.
	 * @throws \Throwable The exception of $callback, unchanged.
	 */
	public static function run( string $hook, callable $callback, ?\Closure $known = null ): mixed {
		try {
			return $callback();
		} catch ( \Throwable $e ) {
			self::report( $e, $hook, $known );

			throw $e;
		}
	}

	/**
	 * Reports the failure; never throws, so it can never replace the original exception.
	 *
	 * @param \Throwable    $e     Exception of the callback.
	 * @param string        $hook  Hook name.
	 * @param \Closure|null $known Collects the personal values to mask.
	 */
	private static function report( \Throwable $e, string $hook, ?\Closure $known ): void {
		try {
			Monitor::with_known_values(
				$known ?? static fn(): array => array(),
				static fn() => Monitor::capture_exception(
					$e,
					array(
						'component' => 'hook',
						'hook'      => $hook,
					)
				)
			);
		} catch ( \Throwable $failure ) {
			InternalFailure::report( $failure );
		}
	}
}
