<?php
/**
 * Reports a Mat Bao or Lark failure of an admin route.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Monitoring;

use LTTech\EinvoiceMatbao\CredentialStore;
use LTTech\EinvoiceMatbao\Matbao\MatbaoError;

/**
 * The admin routes show the failure to the admin; this also sends it as a warning so a broken
 * connection is noticed without anyone looking at the screen. Failures group by route and kind.
 */
final class AdminFailure {

	public const ROUTES = array(
		'invoices.check_status',
		'invoices.resend_lost_draft',
		'invoices.resend_template_change',
		'settings.test_matbao',
		'settings.list_templates',
		'settings.save_template',
		'settings.test_lark',
	);

	/**
	 * Reports the failure; never throws.
	 *
	 * @param \Throwable $e        MatbaoError or LarkError the route caught.
	 * @param string     $route    One of self::ROUTES.
	 * @param int|null   $order_id Order of the invoice, for `invoices.*` routes.
	 */
	public static function report( \Throwable $e, string $route, ?int $order_id = null ): void {
		$is_matbao = $e instanceof MatbaoError;
		$kind      = $is_matbao ? $e->kind : 'lark';
		$tags      = array(
			'component'  => 'admin',
			'route'      => $route,
			'error_kind' => $kind,
		);
		if ( $is_matbao && null !== $e->api_code ) {
			$tags['matbao.api_code'] = (string) $e->api_code;
		}
		$fingerprint = array( $is_matbao ? 'admin-matbao' : 'admin-lark', $route, $kind );

		$send = static function () use ( $e, $tags, $fingerprint ): void {
			Monitor::capture_exception( $e, $tags, null, 'warning', $fingerprint );
		};

		if ( null !== $order_id ) {
			Monitor::with_order_context( $order_id, $send );
			return;
		}
		if ( ! $is_matbao ) {
			Monitor::with_known_values( self::webhook_values( ... ), $send );
			return;
		}
		$send();
	}

	/**
	 * Webhook URL, its path and the secret, masked in case Lark echoes them in an error message.
	 *
	 * @return list<string>
	 */
	private static function webhook_values(): array {
		$webhook = ( new CredentialStore() )->lark();
		if ( null === $webhook ) {
			return array();
		}

		return array( $webhook->webhook_url, (string) wp_parse_url( $webhook->webhook_url, PHP_URL_PATH ), $webhook->secret );
	}
}
