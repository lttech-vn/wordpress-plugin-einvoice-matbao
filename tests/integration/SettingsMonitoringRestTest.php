<?php
/**
 * Monitoring settings routes of the admin REST seam.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use LTTech\EinvoiceMatbao\CredentialStore;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\MonitoringConfig;
use LTTech\EinvoiceMatbao\Settings;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\MonitoringFixture;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SentrySink;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\SettingsRestTestCase;
use LTTech\EinvoiceMatbao\Uninstall\Uninstaller;

/**
 * Administrators configure error monitoring; the DSN is stored encrypted and never rendered back.
 */
final class SettingsMonitoringRestTest extends SettingsRestTestCase {

	use MonitoringFixture;

	private const DSN = 'https://secretpubkey@sentry.example.com/3';

	/**
	 * Sink of the DSN saved through the form.
	 *
	 * @var SentrySink
	 */
	private SentrySink $sink;

	public function set_up(): void {
		parent::set_up();
		$this->login_as( 'administrator' );
		$this->sink = SentrySink::install( $this->http, 'sentry.example.com', 3 );
	}

	public function tear_down(): void {
		$this->reset_monitoring();
		parent::tear_down();
	}

	/**
	 * Posts the monitoring form.
	 *
	 * @param array<string, string> $params Form fields.
	 */
	private function save( array $params ): string {
		return $this->html( $this->htmx( 'POST', '/settings/monitoring', $params ) );
	}

	private function tab_html(): string {
		return $this->html( $this->htmx( 'GET', '/tabs/monitoring' ) );
	}

	public function test_save_valid_settings(): void {
		$this->with_encryption_key();

		$html = $this->save(
			array(
				'enabled'            => '1',
				'dsn'                => self::DSN,
				'traces_sample_rate' => '0.5',
			)
		);

		$this->assertStringContainsString( 'data-einv-status="success"', $html );
		$config = MonitoringConfig::current();
		$this->assertTrue( $config->active() );
		$this->assertSame( 0.5, $config->traces_sample_rate );
		$this->assertStringNotContainsString( 'secretpubkey', $this->stored_plugin_options() );
	}

	public function test_form_never_renders_dsn(): void {
		$this->with_encryption_key();
		$html = $this->save(
			array(
				'enabled'            => '1',
				'dsn'                => self::DSN,
				'traces_sample_rate' => '1',
			)
		);

		$tab = $this->tab_html();

		$this->assertStringContainsString( 'sentry.example.com · project 3', $tab );
		$this->assertStringNotContainsString( 'secretpubkey', $tab . $html );
	}

	public function test_invalid_dsn_rejected(): void {
		$this->with_encryption_key();
		( new CredentialStore() )->save_sentry_dsn( self::DSN );

		$html = $this->save(
			array(
				'enabled'            => '1',
				'dsn'                => 'not-a-dsn',
				'traces_sample_rate' => '1',
			)
		);

		$this->assertStringContainsString( 'data-einv-status="error"', $html );
		$this->assertStringContainsString( 'DSN không hợp lệ', $html );
		$this->assertSame( self::DSN, ( new CredentialStore() )->sentry_dsn() );
		$this->assertFalse( ( new Settings() )->monitoring_enabled() );
	}

	/**
	 * Rates outside 0..1 or not numeric.
	 *
	 * @return array<string, array{string}>
	 */
	public static function bad_rates(): array {
		return array(
			'too high' => array( '1.5' ),
			'negative' => array( '-0.1' ),
			'text'     => array( 'abc' ),
			'blank'    => array( '' ),
		);
	}

	/**
	 * Keeps the previous configuration when the rate is invalid.
	 *
	 * @dataProvider bad_rates
	 *
	 * @param string $rate Posted rate.
	 */
	public function test_rate_out_of_range_rejected( string $rate ): void {
		$this->with_encryption_key();
		( new Settings() )->save_monitoring( false, 0.25 );

		$html = $this->save(
			array(
				'enabled'            => '1',
				'dsn'                => self::DSN,
				'traces_sample_rate' => $rate,
			)
		);

		$this->assertStringContainsString( 'data-einv-status="error"', $html );
		$this->assertStringContainsString( 'Tỉ lệ lấy mẫu phải là số từ 0 đến 1', $html );
		$this->assertFalse( ( new Settings() )->monitoring_enabled() );
		$this->assertSame( 0.25, ( new Settings() )->traces_sample_rate() );
		$this->assertFalse( ( new CredentialStore() )->has_sentry_dsn() );
	}

	public function test_blank_dsn_keeps_stored(): void {
		$this->with_encryption_key();
		( new CredentialStore() )->save_sentry_dsn( self::DSN );

		$html = $this->save(
			array(
				'enabled'            => '1',
				'dsn'                => '',
				'traces_sample_rate' => '0.1',
			)
		);

		$this->assertStringContainsString( 'data-einv-status="success"', $html );
		$this->assertSame( self::DSN, ( new CredentialStore() )->sentry_dsn() );
		$this->assertTrue( MonitoringConfig::current()->active() );
	}

	public function test_dsn_is_trimmed(): void {
		$this->with_encryption_key();

		$this->save(
			array(
				'enabled'            => '1',
				'dsn'                => '  ' . self::DSN . "\n",
				'traces_sample_rate' => '1',
			)
		);

		$this->assertSame( self::DSN, ( new CredentialStore() )->sentry_dsn() );
	}

	public function test_missing_key_rejects_save(): void {
		$html = $this->save(
			array(
				'enabled'            => '1',
				'dsn'                => self::DSN,
				'traces_sample_rate' => '1',
			)
		);

		$this->assertStringContainsString( 'data-einv-status="error"', $html );
		$this->assertStringContainsString( 'EINVOICE_MATBAO_ENCRYPTION_KEY', $html );
		$this->assertFalse( ( new CredentialStore() )->has_sentry_dsn() );
		$this->assertFalse( ( new Settings() )->monitoring_enabled() );
	}

	public function test_undecryptable_dsn_warns(): void {
		$this->with_encryption_key();
		( new CredentialStore() )->save_sentry_dsn( self::DSN );
		remove_all_filters( 'einvoice_matbao_encryption_key' );
		add_filter( 'einvoice_matbao_encryption_key', static fn(): string => 'another-key-material-0123456789abcdef' );

		$tab = $this->tab_html();

		$this->assertStringContainsString( 'DSN đã lưu không đọc được', $tab );
		$this->assertStringNotContainsString( 'secretpubkey', $tab );
	}

	public function test_constant_fields_readonly_and_ignored(): void {
		$this->with_encryption_key();
		( new CredentialStore() )->save_sentry_dsn( self::DSN );
		$this->monitoring_constants(
			array(
				'EINVOICE_MATBAO_SENTRY_DSN'     => 'https://constkey@const.test/9',
				'EINVOICE_MATBAO_SENTRY_ENABLED' => false,
			)
		);

		$tab = $this->tab_html();
		$this->assertStringContainsString( 'Đặt trong wp-config', $tab );
		$this->assertSame( 2, substr_count( $tab, 'Đặt trong wp-config' ) );
		$this->assertMatchesRegularExpression( '/<input[^>]*name="dsn"[^>]*readonly/', $tab );
		$this->assertMatchesRegularExpression( '/<input[^>]*name="enabled"[^>]*disabled/', $tab );
		$this->assertStringNotContainsString( 'constkey', $tab );

		$html = $this->save(
			array(
				'enabled'            => '1',
				'dsn'                => 'https://other@elsewhere.test/5',
				'traces_sample_rate' => '1',
			)
		);

		$this->assertStringContainsString( 'data-einv-status="success"', $html );
		$this->assertSame( self::DSN, ( new CredentialStore() )->sentry_dsn() );
		$this->assertFalse( ( new Settings() )->monitoring_enabled() );
		$this->assertSame( 'constant', MonitoringConfig::current()->dsn_source );
	}

	public function test_invalid_dsn_constant_warning(): void {
		$this->monitoring_constants( array( 'EINVOICE_MATBAO_SENTRY_DSN' => 'not-a-dsn' ) );

		$tab = $this->tab_html();

		$this->assertStringContainsString( 'Hằng EINVOICE_MATBAO_SENTRY_DSN không hợp lệ', $tab );
	}

	public function test_default_request_sample_rate_is_point_one(): void {
		$this->assertSame( 0.1, ( new Settings() )->request_sample_rate() );
		$this->assertSame( 0.1, MonitoringConfig::current()->request_sample_rate );
		$this->assertMatchesRegularExpression( '/<input[^>]*name="request_sample_rate"[^>]*min="0"[^>]*max="1"[^>]*step="any"/', $this->tab_html() );
	}

	public function test_request_rate_out_of_range_rejected(): void {
		$this->with_encryption_key();
		( new Settings() )->save_monitoring( false, 0.25, 0.3 );

		$html = $this->save(
			array(
				'enabled'             => '1',
				'dsn'                 => self::DSN,
				'traces_sample_rate'  => '1',
				'request_sample_rate' => '-0.1',
			)
		);

		$this->assertStringContainsString( 'data-einv-status="error"', $html );
		$this->assertStringContainsString( 'Tỉ lệ lấy mẫu checkout/lưu đơn phải là số từ 0 đến 1', $html );
		$this->assertSame( 0.3, ( new Settings() )->request_sample_rate() );
		$this->assertSame( 0.25, ( new Settings() )->traces_sample_rate() );
		$this->assertFalse( ( new CredentialStore() )->has_sentry_dsn() );
	}

	public function test_request_rate_saved(): void {
		$html = $this->save(
			array(
				'traces_sample_rate'  => '1',
				'request_sample_rate' => '0.25',
			)
		);

		$this->assertStringContainsString( 'data-einv-status="success"', $html );
		$this->assertSame( 0.25, MonitoringConfig::current()->request_sample_rate );
		$this->assertStringContainsString( 'value="0.25"', $this->tab_html() );
	}

	public function test_request_rate_constant_wins(): void {
		( new Settings() )->save_monitoring( false, 1.0, 1.0 );
		$this->monitoring_constants( array( 'EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE' => 0 ) );

		$config = MonitoringConfig::current();
		$this->assertSame( 0.0, $config->request_sample_rate );
		$this->assertTrue( $config->request_rate_from_constant );
		$tab = $this->tab_html();
		$this->assertStringContainsString( 'Đặt trong wp-config', $tab );
		$this->assertMatchesRegularExpression( '/<input[^>]*name="request_sample_rate"[^>]*readonly/', $tab );

		$html = $this->save(
			array(
				'traces_sample_rate'  => '1',
				'request_sample_rate' => '0.7',
			)
		);

		$this->assertStringContainsString( 'data-einv-status="success"', $html );
		$this->assertSame( 1.0, ( new Settings() )->request_sample_rate() );
	}

	public function test_invalid_request_rate_constant_ignored(): void {
		( new Settings() )->save_monitoring( false, 1.0, 0.2 );
		$this->monitoring_constants( array( 'EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE' => 'cao' ) );

		$config = MonitoringConfig::current();
		$tab    = $this->tab_html();

		$this->assertSame( 0.2, $config->request_sample_rate );
		$this->assertTrue( $config->request_rate_constant_invalid );
		$this->assertFalse( $config->request_rate_from_constant );
		$this->assertStringContainsString( 'Hằng EINVOICE_MATBAO_SENTRY_REQUEST_SAMPLE_RATE không hợp lệ', $tab );
		$this->assertDoesNotMatchRegularExpression( '/<input[^>]*name="request_sample_rate"[^>]*readonly/', $tab );
	}

	public function test_existing_save_without_request_rate_keeps_it(): void {
		( new Settings() )->save_monitoring( false, 1.0, 0.4 );

		$html = $this->save( array( 'traces_sample_rate' => '0.5' ) );

		$this->assertStringContainsString( 'data-einv-status="success"', $html );
		$this->assertSame( 0.4, ( new Settings() )->request_sample_rate() );
		$this->assertSame( 0.5, ( new Settings() )->traces_sample_rate() );
	}

	public function test_test_event_success(): void {
		$this->enable_monitoring();
		$sink = SentrySink::install( $this->http, 'sentry.test', 3 );

		$html = $this->html( $this->htmx( 'POST', '/settings/monitoring/test' ) );

		$this->assertStringContainsString( 'data-einv-status="success"', $html );
		$this->assertMatchesRegularExpression( '/ID: [0-9a-f]{32}/', $html );
		$this->assertStringNotContainsString( 'sentry.test/3', $html );
		$this->assertCount( 1, $sink->events() );
	}

	public function test_test_event_failure_reports_error(): void {
		$this->enable_monitoring();
		$sink = SentrySink::install( $this->http, 'sentry.test', 3 );
		$sink->respond_with( 401 );

		$response = $this->htmx( 'POST', '/settings/monitoring/test' );
		$html     = $this->html( $response );

		$this->assertStringContainsString( 'data-einv-status="error"', $html );
		$this->assertStringNotContainsString( 'k@sentry.test', $html );
	}

	/**
	 * Real flow, one fresh Monitor per HTTP request (a PHP process boots its own backend, with its
	 * own circuit breaker): bad DSN fails the test event, then the admin saves the right DSN. The
	 * save request is traced on a backend built from the OLD DSN, which keeps answering 401.
	 */
	public function test_test_event_works_right_after_saving_a_fixed_dsn(): void {
		$this->enable_monitoring(); // Old DSN: project 3, rejected throughout.
		$old = SentrySink::install( $this->http, 'sentry.test', 3 );
		$old->respond_with( 401 );
		$new = SentrySink::install( $this->http, 'sentry.test', 4 );

		Monitor::reset_for_tests();
		$failed = $this->html( $this->htmx( 'POST', '/settings/monitoring/test' ) );
		Monitor::flush();
		$this->assertStringContainsString( 'Máy chủ Sentry không nhận event thử', $failed );
		$this->assertGreaterThan( time(), (int) get_option( Uninstaller::SENTRY_BACKOFF_OPTION, 0 ) );

		Monitor::reset_for_tests();
		$paused = $this->html( $this->htmx( 'POST', '/settings/monitoring/test' ) );
		$this->assertStringContainsString( 'Đang tạm ngừng gửi', $paused );

		Monitor::reset_for_tests(); // The save request starts on a backend built from the old DSN.
		$old_before = $old->request_count();
		$saved      = $this->save(
			array(
				'enabled'            => '1',
				'dsn'                => 'https://fixedkey@sentry.test/4',
				'traces_sample_rate' => '1',
			)
		);
		Monitor::flush(); // The shutdown flush of the save request.
		$this->assertStringContainsString( 'data-einv-status="success"', $saved );
		$this->assertSame( $old_before, $old->request_count(), 'The save request sends nothing to the old project.' );
		$this->assertSame( 0, (int) get_option( Uninstaller::SENTRY_BACKOFF_OPTION, 0 ) );

		Monitor::reset_for_tests();
		$retry = $this->html( $this->htmx( 'POST', '/settings/monitoring/test' ) );
		Monitor::flush();

		$this->assertStringContainsString( 'data-einv-status="success"', $retry );
		$this->assertCount( 1, $new->events(), 'The test event reached the new project.' );
		$this->assertSame( $old_before, $old->request_count(), 'The old project received nothing after the save.' );
	}

	public function test_test_event_during_backoff_explains_the_pause_without_sending(): void {
		$this->enable_monitoring();
		$sink  = SentrySink::install( $this->http, 'sentry.test', 3 );
		$until = time() + 300;
		update_option( Uninstaller::SENTRY_BACKOFF_OPTION, $until, false );

		$html = $this->html( $this->htmx( 'POST', '/settings/monitoring/test' ) );

		$this->assertStringContainsString( 'data-einv-status="error"', $html );
		$this->assertStringContainsString( 'Đang tạm ngừng gửi tới máy chủ Sentry đến ' . wp_date( 'H:i', $until ), $html );
		$this->assertSame( 0, $sink->request_count() );
	}

	public function test_test_event_when_disabled(): void {
		$html = $this->html( $this->htmx( 'POST', '/settings/monitoring/test' ) );

		$this->assertStringContainsString( 'data-einv-status="error"', $html );
		$this->assertStringContainsString( 'Cần bật giám sát và nhập DSN hợp lệ', $html );
		$this->assertSame( 0, $this->sink->request_count() );
		$this->assertCount( 0, $this->http->raw_requests() );
	}

	/**
	 * Both routes.
	 *
	 * @return array<string, array{string}>
	 */
	public static function routes(): array {
		return array(
			'save' => array( '/settings/monitoring' ),
			'test' => array( '/settings/monitoring/test' ),
		);
	}

	/**
	 * Anonymous users are rejected and nothing is written.
	 *
	 * @dataProvider routes
	 *
	 * @param string $route Route.
	 */
	public function test_anonymous_rejected( string $route ): void {
		$this->with_encryption_key();
		wp_set_current_user( 0 );

		$response = $this->htmx(
			'POST',
			$route,
			array(
				'enabled'            => '1',
				'dsn'                => self::DSN,
				'traces_sample_rate' => '1',
			)
		);

		$this->assertSame( 401, $response->get_status() );
		$this->assertFalse( ( new CredentialStore() )->has_sentry_dsn() );
	}

	/**
	 * Shop managers are rejected and nothing is written.
	 *
	 * @dataProvider routes
	 *
	 * @param string $route Route.
	 */
	public function test_shop_manager_rejected( string $route ): void {
		$this->with_encryption_key();
		$this->login_as( 'shop_manager' );

		$response = $this->htmx(
			'POST',
			$route,
			array(
				'enabled'            => '1',
				'dsn'                => self::DSN,
				'traces_sample_rate' => '1',
			)
		);

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( ( new CredentialStore() )->has_sentry_dsn() );
		$this->assertFalse( ( new Settings() )->monitoring_enabled() );
	}

	/**
	 * A wrong nonce is rejected and nothing is written.
	 *
	 * @dataProvider routes
	 *
	 * @param string $route Route.
	 */
	public function test_invalid_nonce_rejected( string $route ): void {
		$this->with_encryption_key();

		$response = $this->htmx(
			'POST',
			$route,
			array(
				'enabled'            => '1',
				'dsn'                => self::DSN,
				'traces_sample_rate' => '1',
			),
			'bad'
		);

		$this->assertSame( 403, $response->get_status() );
		$this->assertFalse( ( new CredentialStore() )->has_sentry_dsn() );
	}

	public function test_constant_dsn_without_key_saves_flag_and_rate(): void {
		$this->monitoring_constants( array( 'EINVOICE_MATBAO_SENTRY_DSN' => 'https://constkey@const.test/9' ) );

		$html = $this->save(
			array(
				'enabled'            => '1',
				'dsn'                => '',
				'traces_sample_rate' => '0.5',
			)
		);

		$this->assertStringContainsString( 'data-einv-status="success"', $html );
		$config = MonitoringConfig::current();
		$this->assertTrue( $config->active() );
		$this->assertSame( 'constant', $config->dsn_source );
		$this->assertSame( 0.5, $config->traces_sample_rate );
		$this->assertFalse( ( new CredentialStore() )->has_sentry_dsn() );
	}

	public function test_blank_dsn_without_key_saves_flag_but_stays_inactive(): void {
		$html = $this->save(
			array(
				'enabled'            => '1',
				'dsn'                => '',
				'traces_sample_rate' => '1',
			)
		);

		$this->assertStringContainsString( 'data-einv-status="success"', $html );
		$this->assertTrue( ( new Settings() )->monitoring_enabled() );
		$this->assertFalse( MonitoringConfig::current()->active() );
		$this->assertFalse( ( new CredentialStore() )->has_sentry_dsn() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$page = get_echo( array( \LTTech\EinvoiceMatbao\Admin\SettingsPage::class, 'render' ) );
		$this->assertStringContainsString( 'EINVOICE_MATBAO_ENCRYPTION_KEY', $page );
	}

	/**
	 * Access checks with monitoring active: no event is sent and nothing changes.
	 *
	 * @dataProvider denied_callers
	 *
	 * @param string $caller Caller kind.
	 */
	public function test_denied_test_event_with_active_monitoring( string $caller ): void {
		$this->enable_monitoring();
		$sink   = SentrySink::install( $this->http, 'sentry.test', 3 );
		$before = array( $this->stored_plugin_options(), MonitoringConfig::current()->traces_sample_rate );
		$nonce  = null;
		if ( 'anonymous' === $caller ) {
			wp_set_current_user( 0 );
		} elseif ( 'shop_manager' === $caller ) {
			$this->login_as( 'shop_manager' );
		} else {
			$nonce = 'bad';
		}

		$response = $this->htmx( 'POST', '/settings/monitoring/test', array(), $nonce );

		$this->assertContains( $response->get_status(), array( 401, 403 ) );
		// Denied calls stay traced: the only item is the route transaction, never a test event.
		$items = $sink->items();
		$this->assertCount( 1, $items );
		$this->assertSame( 'transaction', $items[0]['type'] );
		$this->assertSame( '/einvoice-matbao/v1/settings/monitoring/test', $items[0]['payload']['transaction'] );
		$this->assertSame( 'http.server', $items[0]['payload']['contexts']['trace']['op'] );
		$this->assertCount( 0, $sink->events() );
		$this->assertCount( 0, $sink->logs() );
		$this->assertCount( 0, $sink->check_ins() );
		$this->assertSame( $before, array( $this->stored_plugin_options(), MonitoringConfig::current()->traces_sample_rate ) );
	}

	/**
	 * Callers that must be refused.
	 *
	 * @return array<string, array{string}>
	 */
	public static function denied_callers(): array {
		return array(
			'anonymous'    => array( 'anonymous' ),
			'shop manager' => array( 'shop_manager' ),
			'bad nonce'    => array( 'bad_nonce' ),
		);
	}
}
