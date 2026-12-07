<?php
/**
 * Saves a fake Lark webhook and runs the Lark actions queued in Action Scheduler.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration\Support;

use ActionScheduler;
use LTTech\EinvoiceMatbao\CredentialStore;
use LTTech\EinvoiceMatbao\Lark\LarkWebhook;

/**
 * For InvoiceWorkflowTestCase subclasses (uses its LARK_WEBHOOK, LARK_SECRET and `$http`).
 */
trait LarkFixture {

	/**
	 * Route key of the fake Lark webhook.
	 */
	protected function lark_route(): string {
		return 'POST ' . (string) wp_parse_url( self::LARK_WEBHOOK, PHP_URL_PATH );
	}

	/**
	 * Saves Lark and fakes its webhook with a success reply.
	 */
	protected function configure_lark(): void {
		$this->with_encryption_key();
		( new CredentialStore() )->save_lark( new LarkWebhook( self::LARK_WEBHOOK, self::LARK_SECRET ) );
		$this->http->respond_json(
			$this->lark_route(),
			200,
			array(
				'code' => 0,
				'msg'  => 'success',
			)
		);
	}

	/**
	 * Runs every pending action of a hook.
	 *
	 * @param string $hook Action Scheduler hook.
	 * @return int Number of actions run.
	 */
	protected function run_actions( string $hook ): int {
		$ids = as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		);
		foreach ( $ids as $id ) {
			ActionScheduler::runner()->process_action( (int) $id, 'einv-test' );
		}

		return count( $ids );
	}
}
