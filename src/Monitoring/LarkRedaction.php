<?php
/**
 * Values of the Lark webhook that must never reach monitoring.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

use LTTech\EinvoiceMatbao\CredentialStore;

/**
 * Lark may echo the webhook in an error message, so every report of a Lark failure masks the
 * full URL, its path, the hook id (last path segment) and the signing secret.
 */
final class LarkRedaction {

	/**
	 * Webhook URL, its path and the secret; empty when no webhook is configured.
	 *
	 * @return list<string>
	 */
	public static function values(): array {
		$webhook = ( new CredentialStore() )->lark();
		if ( null === $webhook ) {
			return array();
		}

		$path = (string) wp_parse_url( $webhook->webhook_url, PHP_URL_PATH );

		return array_values( array_filter( array( $webhook->webhook_url, $path, basename( $path ), $webhook->secret ), static fn( string $value ): bool => '' !== $value ) );
	}
}
