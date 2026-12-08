<?php
/**
 * Closed allowlist for metric attributes.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

use LTTech\EinvoiceMatbao\Invoice\DraftInvoiceWorkflow;
use LTTech\EinvoiceMatbao\Invoice\InvoiceErrorCode;
use LTTech\EinvoiceMatbao\Invoice\MatbaoStatusSync;
use LTTech\EinvoiceMatbao\Invoice\StatusSyncBackoff;
use LTTech\EinvoiceMatbao\Matbao\MatbaoClient;

/**
 * Metric attributes become Rustrak/Sentry dimensions, so only low-cardinality values from closed
 * sets may pass: a key outside KEYS is dropped, a value outside its set becomes `other`. The
 * redactor still runs on the result so a regression cannot leak a personal value (fail closed).
 */
final class MetricAttributes {

	public const KEYS = array( 'error_code', 'endpoint', 'status_class', 'hook' );

	public const OTHER = 'other';

	public const STATUS_CLASSES = array( '2xx', '3xx', '4xx', '5xx', 'transport' );

	/**
	 * Allowlisted, redacted attributes.
	 *
	 * @param array<array-key, mixed> $attrs    Raw attributes.
	 * @param Redactor                $redactor Redactor holding the current known values.
	 * @return array<string, string>
	 */
	public static function normalize( array $attrs, Redactor $redactor ): array {
		$normalized = array();
		foreach ( self::KEYS as $key ) {
			if ( array_key_exists( $key, $attrs ) ) {
				$value              = is_scalar( $attrs[ $key ] ) ? (string) $attrs[ $key ] : '';
				$normalized[ $key ] = $redactor->text( in_array( $value, self::allowed( $key ), true ) ? $value : self::OTHER );
			}
		}

		return $normalized;
	}

	/**
	 * HTTP status class of a response; null (no response) is a transport failure.
	 *
	 * @param int|null $http_status HTTP status code.
	 */
	public static function status_class( ?int $http_status ): string {
		if ( null === $http_status || $http_status < 200 || $http_status > 599 ) {
			return 'transport';
		}

		return self::STATUS_CLASSES[ intdiv( $http_status, 100 ) - 2 ];
	}

	/**
	 * The closed value set of an attribute key.
	 *
	 * @param string $key Attribute key.
	 * @return list<string>
	 */
	private static function allowed( string $key ): array {
		return match ( $key ) {
			'error_code'   => array_column( InvoiceErrorCode::cases(), 'value' ),
			'endpoint'     => MatbaoClient::ENDPOINTS,
			'status_class' => self::STATUS_CLASSES,
			default        => array(
				DraftInvoiceWorkflow::ACTION,
				DraftInvoiceWorkflow::RECOVERY_ACTION,
				MatbaoStatusSync::ACTION,
				StatusSyncBackoff::RETRY_ACTION,
			),
		};
	}
}
