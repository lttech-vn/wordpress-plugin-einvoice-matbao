<?php
/**
 * Plugin Name: E-Invoice Mat Bao E2E HTTP guard
 * Description: E2E only (copied into mu-plugins by tests/e2e/setup-site.sh). Never ship.
 *
 * Every mode: a Mat Bao request to any host other than the local fake or the demo API is refused before it
 * leaves. Mode `fake` (option `einv_e2e_mode`, the CI default): EINVOICE_MATBAO_BASE_URL points at the fake
 * server in tests/e2e/fake-matbao, so no request reaches Mat Bao. Mode `demo`: requests go to the demo API.
 *
 * Also registers the `einv-e2e/v1` REST seams the browser suite uses to arrange and inspect state the UI
 * cannot reach quickly (create/complete/refund orders, make retries due, read rows). They answer only on a
 * site that ran configure.php (option `einv_e2e_mode`) and defines EINV_E2E in wp-config.php, which exist on
 * throwaway E2E containers only. The file is copied into mu-plugins by setup-site.sh and never packaged.
 *
 * @package EinvoiceMatbao
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- E2E fixture, functions are prefixed einv_e2e_.

const EINV_E2E_DEMO_HOST = 'demo-api-hddt.matbao.in';
const EINV_E2E_FAKE_HOST = '127.0.0.1';

/*
 * Every mode: a Mat Bao request goes either to the local fake server (mode `fake`, base URL set by
 * EINVOICE_MATBAO_BASE_URL in wp-config.php) or to the demo API (mode `demo`). Anything else that looks
 * like Mat Bao is refused before it leaves, so the production host can never be reached from a test.
 */
add_filter(
	'pre_http_request',
	static function ( $preempt, array $args, string $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$mode = (string) get_option( 'einv_e2e_mode', 'fake' );
		if ( EINV_E2E_FAKE_HOST === $host && 'fake' === $mode ) {
			return $preempt;
		}
		if ( ! str_contains( $host, 'matbao' ) ) {
			return $preempt;
		}
		if ( 'demo' === $mode && EINV_E2E_DEMO_HOST === $host && 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			return $preempt;
		}

		return new WP_Error( 'einv_e2e_blocked', 'E2E: only the local fake or the Mat Bao demo API is allowed.' );
	},
	1,
	3
);

/*
 * Story 29: a test can take the encryption key away (option `einv_e2e_no_key`) through the plugin's own
 * `einvoice_matbao_encryption_key` filter, which core only honours in local/development environments (the
 * E2E site is `local`, see setup-site.sh).
 */
add_filter(
	'einvoice_matbao_encryption_key',
	static fn( $material ) => get_option( 'einv_e2e_no_key' ) ? '' : $material
);

/*
 * Monitoring constants a test can "define" without touching wp-config.php: the option `einv_e2e_monitoring_constants`
 * feeds the plugin's own `einvoice_matbao_monitoring_constants` filter (honoured only in local/development).
 */
add_filter(
	'einvoice_matbao_monitoring_constants',
	static fn( $constants ) => array_merge( (array) $constants, (array) get_option( 'einv_e2e_monitoring_constants', array() ) )
);

/**
 * Runs the due Action Scheduler actions of the plugin (and the rest of the queue).
 */
function einv_e2e_run_queue(): int {
	if ( ! class_exists( 'ActionScheduler_QueueRunner' ) ) {
		return 0;
	}
	return (int) ActionScheduler_QueueRunner::instance()->run( 'E2E' );
}

/**
 * Makes every pending plugin action due now (stands in for waiting out the 1 min ... 6 h backoff).
 */
function einv_e2e_make_due(): int {
	global $wpdb;
	$now = gmdate( 'Y-m-d H:i:s' );

	return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->prepare(
			"UPDATE {$wpdb->prefix}actionscheduler_actions a JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id
			SET a.scheduled_date_gmt = %s, a.scheduled_date_local = %s WHERE a.status = 'pending' AND g.slug = 'einvoice-matbao'",
			$now,
			$now
		)
	);
}

/**
 * Deletes plugin data and queued actions, so every test starts from an empty ledger.
 */
function einv_e2e_reset_data(): void {
	global $wpdb;
	$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}einvoice_matbao_attempt" ); // phpcs:ignore WordPress.DB
	$wpdb->query( "TRUNCATE TABLE {$wpdb->prefix}einvoice_matbao_invoice" ); // phpcs:ignore WordPress.DB
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'einvoice\\_matbao\\_alert\\_%' OR option_name LIKE '\\_transient\\_einvoice\\_matbao%' OR option_name LIKE '\\_transient\\_timeout\\_einvoice\\_matbao%'" ); // phpcs:ignore WordPress.DB
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( array( 'einvoice_matbao_create_draft', 'einvoice_matbao_send_alert' ) as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}
	delete_option( 'einvoice_matbao_token_keys' );
	// Every plugin transient (token, templates cache) goes by name, also under a persistent object cache.
	delete_transient( 'einvoice_matbao_templates' );
}

add_action(
	'rest_api_init',
	static function (): void {
		$permission = static fn(): bool => defined( 'EINV_E2E' ) && false !== get_option( 'einv_e2e_mode', false );
		$route      = static function ( string $path, callable $callback, string $methods = 'POST' ) use ( $permission ): void {
			register_rest_route(
				'einv-e2e/v1',
				$path,
				array(
					'methods'             => $methods,
					'permission_callback' => $permission,
					'callback'            => $callback,
				)
			);
		};

		// Sets any order status and runs the queue: {status}.
		$route(
			'/status/(?P<id>\d+)',
			static function ( WP_REST_Request $request ): array {
				$order = wc_get_order( (int) $request['id'] );
				if ( ! $order ) {
					return array( 'ok' => false );
				}
				$order->update_status( (string) $request->get_param( 'status' ) );
				if ( false !== $request->get_param( 'run_queue' ) ) {
					einv_e2e_run_queue();
				}
				return array( 'ok' => true );
			}
		);

		// Creates a VND order from product SKUs. Body: lines (sku and qty), optional customer_id, billing, request (buyer type fields), total, status.
		$route(
			'/order',
			static function ( WP_REST_Request $request ): array {
				$order = wc_create_order();
				$order->set_currency( 'VND' );
				$order->set_customer_id( (int) $request->get_param( 'customer_id' ) );
				$billing = array_merge(
					array(
						'first_name' => 'Nguyễn',
						'last_name'  => 'Văn Thử',
						'email'      => 'e2e-buyer@example.invalid',
						'phone'      => '0912345678',
						'address_1'  => '3 Đường Thử Nghiệm',
						'city'       => 'Hồ Chí Minh',
						'country'    => 'VN',
					),
					(array) $request->get_param( 'billing' )
				);
				$order->set_address( $billing, 'billing' );
				foreach ( (array) $request->get_param( 'lines' ) as $line ) {
					$id      = wc_get_product_id_by_sku( (string) ( $line['sku'] ?? '' ) );
					$product = $id ? wc_get_product( $id ) : null;
					if ( $product ) {
						$order->add_product( $product, (int) ( $line['qty'] ?? 1 ) );
					}
				}
				foreach ( (array) $request->get_param( 'fees' ) as $def ) {
					$fee = new WC_Order_Item_Fee();
					$fee->set_name( (string) ( $def['name'] ?? 'Phí' ) );
					$fee->set_amount( (string) ( $def['amount'] ?? '0' ) );
					$fee->set_total( (string) ( $def['amount'] ?? '0' ) );
					$fee->set_tax_status( ( $def['taxable'] ?? true ) ? 'taxable' : 'none' );
					$order->add_item( $fee );
				}
				$order->calculate_totals();
				if ( null !== $request->get_param( 'total' ) ) {
					$order->set_total( (string) $request->get_param( 'total' ) ); // Tamper: lines no longer add up to the total.
				}
				$buyer = (array) $request->get_param( 'request' );
				if ( array() !== $buyer && class_exists( \LTTech\EinvoiceMatbao\Buyer\BuyerRequestStore::class ) ) {
					$input = new \LTTech\EinvoiceMatbao\Buyer\BuyerInput(
						(string) ( $buyer['type'] ?? '' ),
						(string) ( $buyer['full_name'] ?? '' ),
						(string) ( $buyer['business_name'] ?? '' ),
						(string) ( $buyer['tax_code'] ?? '' ),
						(string) ( $buyer['address'] ?? '' ),
						(string) ( $buyer['id_number'] ?? '' ),
						(string) ( $buyer['phone'] ?? '' ),
						(string) ( $buyer['email'] ?? '' )
					);
					( new \LTTech\EinvoiceMatbao\Buyer\BuyerRequestStore() )->save(
						$order,
						\LTTech\EinvoiceMatbao\Buyer\BuyerRequestStore::from_input( $input, new \LTTech\EinvoiceMatbao\Encryption() )
					);
				}
				$order->save();
				$status = (string) $request->get_param( 'status' );
				if ( '' !== $status ) {
					$order->update_status( $status );
					einv_e2e_run_queue();
				}
				return array(
					'id'    => $order->get_id(),
					'total' => (string) $order->get_total(),
				);
			}
		);

		// Edits an order. Body: billing (fields to overwrite) and/or total. OrderChangeWatcher compares at shutdown, as the user in the request.
		$route(
			'/edit/(?P<id>\d+)',
			static function ( WP_REST_Request $request ): array {
				$order = wc_get_order( (int) $request['id'] );
				if ( ! $order ) {
					return array( 'ok' => false );
				}
				if ( is_array( $request->get_param( 'billing' ) ) ) {
					$order->set_address( array_merge( $order->get_address( 'billing' ), $request->get_param( 'billing' ) ), 'billing' );
				}
				if ( null !== $request->get_param( 'total' ) ) {
					$order->set_total( (string) $request->get_param( 'total' ) );
				}
				$order->save();
				return array( 'ok' => true );
			}
		);

		// Refunds an order: {amount}.
		$route(
			'/refund/(?P<id>\d+)',
			static function ( WP_REST_Request $request ): array {
				$refund = wc_create_refund(
					array(
						'order_id' => (int) $request['id'],
						'amount'   => (string) $request->get_param( 'amount' ),
						'reason'   => 'E2E',
					)
				);
				return array( 'ok' => ! is_wp_error( $refund ) );
			}
		);

		$route(
			'/run-queue',
			static fn(): array => array( 'ran' => einv_e2e_run_queue() )
		);

		// Makes retries due now and runs them: {rounds?}.
		$route(
			'/tick',
			static function ( WP_REST_Request $request ): array {
				$ran = 0;
				for ( $i = 0, $n = max( 1, (int) $request->get_param( 'rounds' ) ); $i < $n; ++$i ) {
					einv_e2e_make_due();
					$ran += einv_e2e_run_queue();
				}
				return array( 'ran' => $ran );
			}
		);

		// Empties invoices, attempts, alerts and plugin transients; leaves orders, products and settings.
		$route(
			'/reset',
			static function (): array {
				einv_e2e_reset_data();
				return array( 'ok' => true );
			}
		);

		// Plugin rows of an order, for assertions the UI does not show: no CCCD ciphertext is returned.
		$route(
			'/invoice/(?P<id>\d+)',
			static function ( WP_REST_Request $request ): array {
				global $wpdb;
				$row      = $wpdb->get_row( $wpdb->prepare( "SELECT id, order_id, reference, status, matbao_status, error_code, error_kind, alert_cycle FROM {$wpdb->prefix}einvoice_matbao_invoice WHERE order_id = %d", (int) $request['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB
				$attempts = $row ? $wpdb->get_results( $wpdb->prepare( "SELECT outcome, http_status, api_code FROM {$wpdb->prefix}einvoice_matbao_attempt WHERE invoice_id = %d ORDER BY id", (int) $row['id'] ), ARRAY_A ) : array(); // phpcs:ignore WordPress.DB
				if ( $row && null !== $row['matbao_status'] ) {
					$row['matbao_status'] = (int) $row['matbao_status'];
				}
				return array(
					'invoice'  => $row,
					'attempts' => $attempts,
				);
			},
			'GET'
		);

		// Order meta the plugin keeps about the buyer, to prove the citizen ID is never stored in the clear.
		$route(
			'/order-meta/(?P<id>\\d+)',
			static function ( WP_REST_Request $request ): array {
				$order = wc_get_order( (int) $request['id'] );
				return array(
					'request'  => $order ? $order->get_meta( '_einvoice_buyer_request' ) : null,
					'snapshot' => $order ? $order->get_meta( '_einvoice_buyer_snapshot' ) : null,
				);
			},
			'GET'
		);

		// Takes the encryption key away or gives it back: {off: bool}.
		$route(
			'/encryption-key',
			static function ( WP_REST_Request $request ): array {
				update_option( 'einv_e2e_no_key', $request->get_param( 'off' ) ? '1' : '', false );
				return array( 'ok' => true );
			}
		);

		// Clears every per-product unit override and the users the permission tests created.
		$route(
			'/product-units/clear',
			static function (): array {
				global $wpdb;
				require_once ABSPATH . 'wp-admin/includes/user.php';
				$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_einvoice_matbao_unit'" ); // phpcs:ignore WordPress.DB
				foreach ( get_users(
					array(
						'search'         => 'e2e-*',
						'search_columns' => array( 'user_login' ),
					)
				) as $user ) {
					wp_delete_user( $user->ID );
				}
				wp_cache_flush();
				return array( 'ok' => true );
			}
		);

		// Product ID of a seeded SKU.
		$route(
			'/product-id/(?P<sku>[A-Za-z0-9-]+)',
			static fn( WP_REST_Request $request ): array => array( 'id' => (int) wc_get_product_id_by_sku( (string) $request['sku'] ) ),
			'GET'
		);

		// Removes the stored Mat Bao credentials (settings tests that start unconfigured).
		$route(
			'/credentials/clear',
			static function (): array {
				delete_option( \LTTech\EinvoiceMatbao\CredentialStore::OPTION );
				return array( 'ok' => true );
			}
		);

		// Puts the fake-mode Mat Bao credentials (the ones configure.php stores) back.
		$route(
			'/credentials/restore',
			static function (): array {
				( new \LTTech\EinvoiceMatbao\CredentialStore() )->save_matbao( new \LTTech\EinvoiceMatbao\Matbao\MatbaoCredentials( 'demo', '0000000000', 'e2e', 'e2e-fake' ) );
				delete_transient( 'einvoice_matbao_templates' );
				return array( 'ok' => true );
			}
		);

		// Raw value of one plugin option, for "the secret is not stored in the clear" assertions.
		$route(
			'/option/(?P<name>einvoice_matbao_[a-z_]+)',
			static fn( WP_REST_Request $request ): array => array( 'value' => get_option( (string) $request['name'], null ) ),
			'GET'
		);

		// When the next queued draft retry is due, and the server clock, both Unix seconds (null when none is queued).
		$route(
			'/next-retry',
			static function (): array {
				$actions = as_get_scheduled_actions(
					array(
						'hook'     => 'einvoice_matbao_create_draft',
						'status'   => 'pending',
						'per_page' => 1,
						'orderby'  => 'date',
						'order'    => 'ASC',
					)
				);
				$action  = reset( $actions );
				$date    = $action ? $action->get_schedule()->get_date() : null;
				return array(
					'at'  => $date ? $date->getTimestamp() : null,
					'now' => time(),
				);
			},
			'GET'
		);

		// Number of queued draft actions (for "nothing is queued any more" assertions).
		$route(
			'/queued',
			static function (): array {
				return array(
					'drafts' => count(
						as_get_scheduled_actions(
							array(
								'hook'     => 'einvoice_matbao_create_draft',
								'status'   => 'pending',
								'per_page' => 100,
							),
							'ids'
						)
					),
				);
			},
			'GET'
		);

		// Creates a WordPress user for permission tests: {role}. Returns the login and a one-time password.
		$route(
			'/user',
			static function ( WP_REST_Request $request ): array {
				$login    = 'e2e-' . wp_generate_password( 6, false );
				$password = wp_generate_password( 20, false );
				$id       = wp_insert_user(
					array(
						'user_login' => $login,
						'user_pass'  => $password,
						'user_email' => $login . '@example.invalid',
						'role'       => (string) $request->get_param( 'role' ),
					)
				);
				return is_wp_error( $id ) ? array( 'ok' => false ) : array(
					'ok'       => true,
					'id'       => (int) $id,
					'login'    => $login,
					'password' => $password,
				);
			}
		);

		// Runs the Mat Bao status sync once, as its recurring action would.
		$route(
			'/status-sync',
			static function (): array {
				\LTTech\EinvoiceMatbao\Invoice\MatbaoStatusSync::run();
				return array( 'ok' => true );
			}
		);

		// Turns error monitoring off so a test starts from the default state.
		$route(
			'/monitoring/reset',
			static function (): array {
				( new \LTTech\EinvoiceMatbao\Settings() )->save_monitoring( false, 1.0 );
				delete_option( 'einv_e2e_monitoring_constants' );
				return array( 'ok' => true );
			}
		);

		// Overrides monitoring constants as if wp-config.php defined them. Body: constants ({ NAME: value }); an empty object clears them.
		$route(
			'/monitoring/constants',
			static function ( WP_REST_Request $request ): array {
				update_option( 'einv_e2e_monitoring_constants', (array) $request->get_param( 'constants' ), false );
				return array( 'ok' => true );
			}
		);

		// Sets plugin settings. Body: any of prefix (with walk_in), template (form and series), unit, tax_map ({ group: rate names }, replaces the table), auto_update_draft (bool, the draft-update switch; resetWorld leaves it off).
		$route(
			'/settings',
			static function ( WP_REST_Request $request ): array {
				$settings = new \LTTech\EinvoiceMatbao\Settings();
				if ( null !== $request->get_param( 'prefix' ) ) {
					$settings->save_invoicing( (string) $request->get_param( 'prefix' ), (string) $request->get_param( 'walk_in' ) );
				}
				$template = $request->get_param( 'template' );
				if ( is_array( $template ) ) {
					$settings->save_default_template( (string) $template['form'], (string) $template['series'] );
				}
				if ( null !== $request->get_param( 'unit' ) ) {
					$settings->save_default_unit( (string) $request->get_param( 'unit' ) );
				}
				if ( null !== $request->get_param( 'auto_update_draft' ) ) {
					$settings->save_auto_update_draft( (bool) $request->get_param( 'auto_update_draft' ) );
				}
				$tax_map = $request->get_param( 'tax_map' );
				if ( is_array( $tax_map ) ) {
					// Rate names per group become the IDs of the matching WooCommerce tax rates; replaces the whole table.
					global $wpdb;
					$map = array();
					foreach ( $tax_map as $group => $names ) {
						foreach ( (array) $names as $name ) {
							$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT tax_rate_id FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_name = %s", (string) $name ) ); // phpcs:ignore WordPress.DB
							if ( $id > 0 ) {
								$map[ (string) $group ][] = $id;
							}
						}
					}
					$settings->save_tax_rate_map( $map );
				}
				delete_transient( 'einvoice_matbao_templates' );
				return array( 'ok' => true );
			}
		);
	}
);
