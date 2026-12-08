<?php
/**
 * Samples and measures the plugin's hooks on the checkout and order save request path.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

/**
 * Decides per call, before the backend exists, whether a hook becomes a transaction: a site with
 * monitoring off or a request rate of 0 never loads the SDK. A sampled transaction is `deferred`,
 * so it is sent after the response was closed (see Monitor::flush_at_shutdown()). Inside an open
 * transaction (REST, Action Scheduler) the hook is only a child span.
 */
final class RequestTracing {

	private const OP = 'function.wp_hook';

	private const NONE        = 'none';
	private const SPAN        = 'span';
	private const TRANSACTION = 'transaction';

	/**
	 * Random source of the sampling decision; null = wp_rand().
	 *
	 * @var \Closure|null
	 */
	private static ?\Closure $random = null;

	/**
	 * Runs $callback exactly once, measured when monitoring decides so; returns its value and
	 * rethrows its exception unchanged.
	 *
	 * @param string   $hook     Hook name, the transaction or span name.
	 * @param callable $callback Hook body.
	 * @return mixed Result of $callback.
	 * @throws \Throwable The exception of $callback, unchanged.
	 */
	public static function measure( string $hook, callable $callback ): mixed {
		$mode = self::mode();
		if ( self::SPAN === $mode ) {
			return Monitor::span( 'function', $hook, $callback );
		}
		if ( self::TRANSACTION !== $mode ) {
			return $callback();
		}

		Monitor::start_transaction( $hook, self::OP, true );
		try {
			$result = $callback();
		} catch ( \Throwable $e ) {
			Monitor::finish_transaction( 'internal_error' );

			throw $e;
		}
		Monitor::finish_transaction();

		return $result;
	}

	/**
	 * Replaces the random source (tests).
	 *
	 * @internal Test seam.
	 *
	 * @param \Closure|null $random `Closure(): float` in [0, 1), or null for wp_rand().
	 */
	public static function set_random_for_tests( ?\Closure $random ): void {
		self::$random = $random;
	}

	/**
	 * How the hook is measured; any failure of the decision means not measured.
	 */
	private static function mode(): string {
		try {
			if ( ! Monitor::is_active() ) {
				return self::NONE;
			}
			if ( Monitor::has_open_transaction() ) {
				return self::SPAN;
			}

			return self::random() < MonitoringConfig::current()->request_sample_rate ? self::TRANSACTION : self::NONE;
		} catch ( \Throwable $failure ) {
			InternalFailure::report( $failure );

			return self::NONE;
		}
	}

	/**
	 * A number in [0, 1).
	 */
	private static function random(): float {
		if ( null !== self::$random ) {
			return ( self::$random )();
		}

		return wp_rand( 0, 999999 ) / 1000000;
	}
}
