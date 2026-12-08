<?php
/**
 * Slugs of the cron monitors.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

/**
 * Builds a per-site monitor slug of at most 50 characters.
 */
final class MonitorSlug {

	public const RECOVERY    = 'recovery';
	public const STATUS_SYNC = 'status-sync';

	/**
	 * Host characters kept per job, so every slug stays within 50 characters.
	 */
	private const HOST_LENGTHS = array(
		self::RECOVERY    => 16,
		self::STATUS_SYNC => 12,
	);

	private const HASH_LENGTH    = 8;
	private const EMPTY_FALLBACK = 'site';

	/**
	 * `einvoice-matbao-<job>-<host>-<sha1(host)[0:8]>`; the hash keeps hosts that normalise alike apart.
	 *
	 * @param string $host Site host; may carry a port or non-ASCII characters.
	 * @param string $job  `self::RECOVERY` or `self::STATUS_SYNC`.
	 */
	public static function for_host( string $host, string $job = self::RECOVERY ): string {
		$host = strtolower( $host );
		$name = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $host ), '-' );
		$name = trim( substr( $name, 0, self::HOST_LENGTHS[ $job ] ), '-' );
		if ( '' === $name ) {
			$name = self::EMPTY_FALLBACK;
		}

		return 'einvoice-matbao-' . $job . '-' . $name . '-' . substr( sha1( $host ), 0, self::HASH_LENGTH );
	}
}
