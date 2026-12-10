<?php
/**
 * REST routes behind the htmx settings page.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Admin;

use LTTech\EinvoiceMatbao\CredentialStore;
use LTTech\EinvoiceMatbao\Encryption;
use LTTech\EinvoiceMatbao\Invoice\TaxRateMap;
use LTTech\EinvoiceMatbao\Lark\LarkClient;
use LTTech\EinvoiceMatbao\Lark\LarkError;
use LTTech\EinvoiceMatbao\Lark\LarkWebhook;
use LTTech\EinvoiceMatbao\Matbao\MatbaoClient;
use LTTech\EinvoiceMatbao\Matbao\MatbaoCredentials;
use LTTech\EinvoiceMatbao\Matbao\MatbaoError;
use LTTech\EinvoiceMatbao\Matbao\MatbaoTemplate;
use LTTech\EinvoiceMatbao\Monitoring\AdminFailure;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\MonitoringConfig;
use LTTech\EinvoiceMatbao\Monitoring\SentryDsn;
use LTTech\EinvoiceMatbao\Settings;
use LTTech\EinvoiceMatbao\Uninstall\Uninstaller;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Settings routes under `einvoice-matbao/v1`. Every route returns an HTML fragment, is limited
 * to Administrators (`manage_options`) and requires a valid `wp_rest` nonce in `X-WP-Nonce`.
 */
final class SettingsController {

	public const NAMESPACE = 'einvoice-matbao/v1';

	/** Fired on the client (HX-Trigger) after Mat Bao credentials are saved, to reload templates. */
	public const EVENT_MATBAO_SAVED = 'einv-matbao-saved';

	/**
	 * Registers the routes. Hooked to `rest_api_init`.
	 */
	public static function register_routes(): void {
		$routes = array(
			'/settings/templates'           => array( WP_REST_Server::READABLE, 'list_templates' ),
			'/settings/matbao'              => array( WP_REST_Server::CREATABLE, 'save_matbao' ),
			'/settings/matbao/test'         => array( WP_REST_Server::CREATABLE, 'test_matbao' ),
			'/settings/lark'                => array( WP_REST_Server::CREATABLE, 'save_lark' ),
			'/settings/lark/test'           => array( WP_REST_Server::CREATABLE, 'test_lark' ),
			'/settings/monitoring'          => array( WP_REST_Server::CREATABLE, 'save_monitoring' ),
			'/settings/monitoring/test'     => array( WP_REST_Server::CREATABLE, 'test_monitoring' ),
			'/settings/template'            => array( WP_REST_Server::CREATABLE, 'save_template' ),
			'/settings/invoicing'           => array( WP_REST_Server::CREATABLE, 'save_invoicing' ),
			'/settings/unit'                => array( WP_REST_Server::CREATABLE, 'save_unit' ),
			'/settings/draft-update'        => array( WP_REST_Server::CREATABLE, 'save_draft_update' ),
			'/settings/tax-rate-map/add'    => array( WP_REST_Server::CREATABLE, 'add_tax_rate' ),
			'/settings/tax-rate-map/remove' => array( WP_REST_Server::CREATABLE, 'remove_tax_rate' ),
			'/tabs/(?P<tab>[^/]+)'          => array( WP_REST_Server::READABLE, 'show_tab' ),
		);

		foreach ( $routes as $route => list( $methods, $handler ) ) {
			register_rest_route(
				self::NAMESPACE,
				$route,
				array(
					'methods'             => $methods,
					'callback'            => array( new self(), $handler ),
					'permission_callback' => array( self::class, 'check_permission' ),
				)
			);
		}
	}

	/**
	 * Allows logged-in Administrators presenting a valid `wp_rest` nonce.
	 *
	 * Core only verifies the nonce for cookie-authenticated requests inside serve_request(), so it
	 * is checked here too: every route requires it, regardless of how the user authenticated.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function check_permission( WP_REST_Request $request ): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', __( 'Bạn cần đăng nhập để thực hiện thao tác này.', 'einvoice-matbao' ), array( 'status' => 401 ) );
		}

		$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new WP_Error( 'rest_cookie_invalid_nonce', __( 'Phiên làm việc đã hết hạn. Hãy tải lại trang.', 'einvoice-matbao' ), array( 'status' => 403 ) );
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Chỉ Administrator được quản lý cấu hình hóa đơn.', 'einvoice-matbao' ), array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * Serves plugin route responses as HTML instead of JSON. Hooked to `rest_pre_serve_request`.
	 *
	 * Error responses produced by core (permission, routing, validation) carry
	 * `{code, message, data}`; they are rendered as an error notice so htmx can swap them in.
	 *
	 * @param bool             $served  Whether the request has already been served.
	 * @param WP_HTTP_Response $result  Response to send.
	 * @param WP_REST_Request  $request Request.
	 * @param WP_REST_Server   $server  Server instance.
	 */
	public static function serve_html( $served, $result, $request, $server ): bool {
		if ( $served || ! str_starts_with( $request->get_route(), '/' . self::NAMESPACE . '/' ) ) {
			return (bool) $served;
		}

		$data = $result->get_data();
		if ( is_string( $data ) ) {
			$html = $data;
		} else {
			$message = is_array( $data ) && is_string( $data['message'] ?? null ) ? $data['message'] : __( 'Yêu cầu không hợp lệ.', 'einvoice-matbao' );
			$html    = Fragment::notice( Fragment::STATUS_ERROR, $message );
		}

		if ( ! headers_sent() ) {
			$server->send_header( 'Content-Type', 'text/html; charset=' . get_option( 'blog_charset' ) );
		}

		if ( 'HEAD' !== $request->get_method() ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fragments are escaped when built (Fragment, SettingsPage).
		}

		return true;
	}

	/**
	 * Serves the tab bar plus one tab panel, for htmx swaps into `#einv-tabs`.
	 *
	 * The key check is exact and case-sensitive, matching `AdminTabs::canonical()`; legacy aliases open the notifications tab.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function show_tab( WP_REST_Request $request ): WP_REST_Response {
		$key = AdminTabs::canonical( $request['tab'] );

		if ( null === $key ) {
			return Fragment::error( __( 'Không tìm thấy tab này.', 'einvoice-matbao' ), 404 );
		}

		return Fragment::response( SettingsPage::render_tabs( $key ) );
	}

	/**
	 * Saves Mat Bao credentials, encrypted. A blank password keeps the stored one.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_matbao( WP_REST_Request $request ): WP_REST_Response {
		$store = new CredentialStore();
		if ( ! ( new Encryption() )->is_available() ) {
			return self::missing_key_error();
		}

		$environment = self::text_param( $request, 'environment' );
		$mst         = self::text_param( $request, 'mst' );
		$username    = self::text_param( $request, 'username' );
		$password    = self::raw_param( $request, 'password' );
		$previous    = $store->matbao();

		if ( '' === $password && null !== $previous ) {
			$password = $previous->password;
		}

		if ( ! isset( MatbaoCredentials::BASE_URLS[ $environment ] ) ) {
			return Fragment::error( __( 'Môi trường không hợp lệ.', 'einvoice-matbao' ) );
		}
		if ( '' === $mst || '' === $username || '' === $password ) {
			return Fragment::error( __( 'Cần nhập đủ mã số thuế, tên đăng nhập và mật khẩu.', 'einvoice-matbao' ) );
		}
		if ( mb_strlen( $mst ) > MatbaoCredentials::MAX_MST_LENGTH
			|| mb_strlen( $username ) > MatbaoCredentials::MAX_USERNAME_LENGTH
			|| mb_strlen( $password ) > MatbaoCredentials::MAX_PASSWORD_LENGTH ) {
			return Fragment::error( __( 'Mã số thuế tối đa 20 ký tự, tên đăng nhập và mật khẩu tối đa 50 ký tự.', 'einvoice-matbao' ) );
		}

		if ( null !== $previous ) {
			( new MatbaoClient( $previous ) )->forget_token();
		}
		$store->save_matbao( new MatbaoCredentials( $environment, $mst, $username, $password ) );

		$response = Fragment::success( __( 'Đã lưu thông tin kết nối Mắt Bão (mã hóa).', 'einvoice-matbao' ) );
		$response->header( 'HX-Trigger', self::EVENT_MATBAO_SAVED );

		return $response;
	}

	/**
	 * Logs in to Mat Bao with the stored credentials and reports the outcome.
	 */
	public function test_matbao(): WP_REST_Response {
		$credentials = $this->stored_matbao_credentials();
		if ( $credentials instanceof WP_REST_Response ) {
			return $credentials;
		}

		try {
			( new MatbaoClient( $credentials ) )->test_connection();
		} catch ( MatbaoError $error ) {
			AdminFailure::report( $error, 'settings.test_matbao' );
			return self::matbao_error( $error );
		}

		return Fragment::success( __( 'Kết nối Mắt Bão thành công.', 'einvoice-matbao' ) );
	}

	/**
	 * Lists the VAT templates of the current year from Mat Bao as a selection form.
	 */
	public function list_templates(): WP_REST_Response {
		$credentials = $this->stored_matbao_credentials();
		if ( $credentials instanceof WP_REST_Response ) {
			return $credentials;
		}

		try {
			$templates = $this->vat_templates( $credentials );
		} catch ( MatbaoError $error ) {
			AdminFailure::report( $error, 'settings.list_templates' );
			return self::matbao_error( $error );
		}

		return Fragment::response( SettingsPage::render_template_form( $templates, ( new Settings() )->default_template() ) );
	}

	/**
	 * Saves the default template after confirming Mat Bao still offers it with numbers left.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_template( WP_REST_Request $request ): WP_REST_Response {
		$credentials = $this->stored_matbao_credentials();
		if ( $credentials instanceof WP_REST_Response ) {
			return $credentials;
		}

		$choice = explode( '|', self::text_param( $request, 'template' ), 2 );
		if ( 2 !== count( $choice ) ) {
			return Fragment::error( __( 'Hãy chọn một mẫu hóa đơn.', 'einvoice-matbao' ) );
		}

		try {
			$templates = $this->vat_templates( $credentials );
		} catch ( MatbaoError $error ) {
			AdminFailure::report( $error, 'settings.save_template' );
			return self::matbao_error( $error );
		}

		foreach ( $templates as $template ) {
			if ( $template->form === $choice[0] && $template->series === $choice[1] && $template->has_remaining_numbers() ) {
				( new Settings() )->save_default_template( $template->form, $template->series );

				/* translators: 1: template form number (KHMSHDon), 2: template series (KHHDon). */
				return Fragment::success( sprintf( __( 'Đã chọn mẫu mặc định %1$s / %2$s.', 'einvoice-matbao' ), $template->form, $template->series ) );
			}
		}

		return Fragment::error( __( 'Mẫu này không còn hiệu lực hoặc đã hết số trên Mắt Bão. Hãy chọn mẫu khác.', 'einvoice-matbao' ) );
	}

	/**
	 * Saves the `MTChieu` prefix and the walk-in buyer name.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_invoicing( WP_REST_Request $request ): WP_REST_Response {
		$prefix = trim( self::raw_param( $request, 'reference_prefix' ) );
		$name   = self::text_param( $request, 'walk_in_buyer_name' );

		if ( ! Settings::is_valid_reference_prefix( $prefix ) ) {
			return Fragment::error(
				sprintf(
					/* translators: %d: maximum prefix length. */
					__( 'Prefix chỉ gồm chữ cái không dấu và chữ số, tối đa %d ký tự, để mã tham chiếu (MTChieu) không vượt 20 ký tự.', 'einvoice-matbao' ),
					Settings::MAX_REFERENCE_PREFIX_LENGTH
				)
			);
		}
		if ( mb_strlen( $name ) > Settings::MAX_BUYER_NAME_LENGTH ) {
			return Fragment::error( __( 'Tên người mua vãng lai tối đa 400 ký tự.', 'einvoice-matbao' ) );
		}

		$settings = new Settings();
		$settings->save_invoicing( $prefix, $name );

		return Fragment::success(
			sprintf(
				/* translators: 1: example reference code, 2: walk-in buyer name. */
				__( 'Đã lưu. Ví dụ MTChieu: %1$s. Tên người mua vãng lai: %2$s.', 'einvoice-matbao' ),
				$prefix . Settings::REFERENCE_MARKER . '1234',
				$settings->walk_in_buyer_name()
			)
		);
	}

	/**
	 * Saves the store-wide default unit of measure (`DVTinh`).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_unit( WP_REST_Request $request ): WP_REST_Response {
		$unit = self::text_param( $request, 'default_unit' );

		if ( mb_strlen( $unit ) > Settings::MAX_UNIT_LENGTH ) {
			return Fragment::error(
				sprintf(
					/* translators: %d: maximum unit length in characters. */
					__( 'Đơn vị tính tối đa %d ký tự.', 'einvoice-matbao' ),
					Settings::MAX_UNIT_LENGTH
				)
			);
		}

		$settings = new Settings();
		$settings->save_default_unit( $unit );

		return Fragment::success(
			sprintf(
				/* translators: %s: default unit of measure. */
				__( 'Đã lưu. Đơn vị tính mặc định: %s.', 'einvoice-matbao' ),
				$settings->default_unit()
			)
		);
	}

	/**
	 * Saves the switch that overwrites a draft automatically when its order changes.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_draft_update( WP_REST_Request $request ): WP_REST_Response {
		$enable = '1' === $request->get_param( 'auto_update_draft' );

		( new Settings() )->save_auto_update_draft( $enable );

		return Fragment::success(
			$enable
				? __( 'Đã bật: khi đơn đổi sau khi có nháp, nháp được ghi đè bằng dữ liệu mới của đơn.', 'einvoice-matbao' )
				: __( 'Đã tắt: khi đơn đổi sau khi có nháp, hệ thống chỉ cảnh báo và không sửa nháp.', 'einvoice-matbao' )
		);
	}

	/**
	 * Adds one WooCommerce tax rate to a Mat Bao group. The rate must exist and not be in the table yet.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function add_tax_rate( WP_REST_Request $request ): WP_REST_Response {
		$group   = $this->tax_group( $request );
		$rate_id = Settings::parse_rate_id( $request->get_param( 'rate_id' ) );
		$rate    = null === $rate_id ? null : TaxRateCatalog::find( $rate_id );
		$map     = ( new Settings() )->tax_rate_map();

		if ( null === $group || null === $rate_id || null === $rate || null !== ( new TaxRateMap( $map ) )->group_of( $rate_id ) ) {
			return $this->tax_map_error( __( 'Không thêm được thuế suất. Tải lại trang rồi thử lại.', 'einvoice-matbao' ) );
		}

		$map[ $group ][] = $rate_id;
		( new Settings() )->save_tax_rate_map( $map );

		return $this->tax_map_saved(
			/* translators: 1: tax rate name, 2: group label. */
			sprintf( __( 'Đã thêm "%1$s" vào %2$s.', 'einvoice-matbao' ), $rate['name'], TaxRateMap::label( $group ) )
		);
	}

	/**
	 * Removes one tax rate from the group it belongs to, also when WooCommerce no longer has the rate.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function remove_tax_rate( WP_REST_Request $request ): WP_REST_Response {
		$group   = $this->tax_group( $request );
		$rate_id = Settings::parse_rate_id( $request->get_param( 'rate_id' ) );
		$map     = ( new Settings() )->tax_rate_map();

		if ( null === $group || null === $rate_id || ! in_array( $rate_id, $map[ $group ] ?? array(), true ) ) {
			return $this->tax_map_error( __( 'Không bỏ được thuế suất. Tải lại trang rồi thử lại.', 'einvoice-matbao' ) );
		}

		$map[ $group ] = array_values( array_diff( $map[ $group ], array( $rate_id ) ) );
		( new Settings() )->save_tax_rate_map( array_filter( $map ) );

		$rate = TaxRateCatalog::find( $rate_id );

		return $this->tax_map_saved(
			/* translators: 1: tax rate name, 2: group label. */
			sprintf( __( 'Đã bỏ "%1$s" khỏi %2$s.', 'einvoice-matbao' ), $rate['name'] ?? '#' . $rate_id, TaxRateMap::label( $group ) )
		);
	}

	/**
	 * The `group` parameter when it is one of the Mat Bao groups.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function tax_group( WP_REST_Request $request ): ?string {
		$group = $request->get_param( 'group' );

		return is_string( $group ) && in_array( $group, TaxRateMap::groups(), true ) ? $group : null;
	}

	/**
	 * 422 response carrying the unchanged card and an error notice.
	 *
	 * @param string $message Plain-text message.
	 */
	private function tax_map_error( string $message ): WP_REST_Response {
		return Fragment::response( TaxRateMapCard::render( Fragment::notice( Fragment::STATUS_ERROR, $message ) ) . TaxRateMapCard::oob_notice( '' ), 422 );
	}

	/**
	 * 200 response: the fresh card plus the success notice swapped out-of-band into the persistent live region.
	 *
	 * @param string $message Plain-text message.
	 */
	private function tax_map_saved( string $message ): WP_REST_Response {
		return Fragment::response( TaxRateMapCard::render() . TaxRateMapCard::oob_notice( Fragment::notice( Fragment::STATUS_SUCCESS, $message ) ) );
	}

	/**
	 * Saves the Lark switch and webhook, encrypted. Blank fields keep the stored values.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_lark( WP_REST_Request $request ): WP_REST_Response {
		$store = new CredentialStore();
		if ( ! ( new Encryption() )->is_available() ) {
			return self::missing_key_error();
		}

		$previous = $store->lark();
		$url      = trim( self::raw_param( $request, 'webhook_url' ) );
		$secret   = trim( self::raw_param( $request, 'secret' ) );

		$clear_secret  = '' !== self::raw_param( $request, 'clear_secret' );
		$enabled       = '1' === self::raw_param( $request, 'enabled' );
		$notify_draft  = '1' === self::raw_param( $request, 'notify_draft' );
		$notify_issued = '1' === self::raw_param( $request, 'notify_issued' );

		// Turning alerts off needs no webhook, so it also works when the stored one cannot be decrypted.
		if ( ! $enabled && ! $notify_draft && ! $notify_issued && '' === $url && '' === $secret && ! $clear_secret ) {
			$settings = new Settings();
			$settings->save_lark_enabled( false );
			$settings->save_lark_notify( false, false );

			return Fragment::success( __( 'Đã tắt cảnh báo Lark. Webhook đã lưu được giữ nguyên.', 'einvoice-matbao' ) );
		}

		if ( '' === $url && null !== $previous ) {
			$url = $previous->webhook_url;
		}
		// The stored secret belongs to the stored bot: keep it only for the same webhook, never send it to another one.
		if ( '' === $secret && ! $clear_secret && null !== $previous && $previous->webhook_url === $url ) {
			$secret = $previous->secret;
		}

		if ( ! LarkWebhook::is_valid_url( $url ) ) {
			return Fragment::error( __( 'Webhook phải là URL HTTPS của custom bot Lark (open.larksuite.com/open-apis/bot/v2/hook/...).', 'einvoice-matbao' ) );
		}

		// A blank URL with no stored webhook failed validation above, so enabling always has a webhook to send to.
		$store->save_lark( new LarkWebhook( $url, $secret ) );
		$settings = new Settings();
		$settings->save_lark_enabled( $enabled );
		$settings->save_lark_notify( $notify_draft, $notify_issued );

		return Fragment::success( __( 'Đã lưu webhook Lark (mã hóa).', 'einvoice-matbao' ) );
	}

	/**
	 * Sends a test message to the stored Lark webhook and reports the outcome.
	 */
	public function test_lark(): WP_REST_Response {
		$store   = new CredentialStore();
		$webhook = $store->lark();
		if ( null === $webhook ) {
			return $store->has_lark() ? self::undecryptable_error() : Fragment::error( __( 'Chưa có webhook Lark. Hãy lưu webhook trước.', 'einvoice-matbao' ) );
		}

		try {
			( new LarkClient( $webhook ) )->send_text(
				sprintf(
					/* translators: %s: site address. */
					__( '[Hóa đơn Mắt Bão] Tin nhắn kiểm tra kết nối từ %s.', 'einvoice-matbao' ),
					(string) wp_parse_url( home_url(), PHP_URL_HOST )
				)
			);
		} catch ( LarkError $error ) {
			AdminFailure::report( $error, 'settings.test_lark' );
			return Fragment::response(
				Fragment::notice(
					Fragment::STATUS_ERROR,
					__( 'Lark không nhận tin nhắn kiểm tra.', 'einvoice-matbao' ),
					null === $error->lark_code ? $error->getMessage() : $error->lark_code . ': ' . $error->getMessage()
				)
			);
		}

		return Fragment::success( __( 'Đã gửi tin nhắn kiểm tra tới Lark.', 'einvoice-matbao' ) );
	}

	/**
	 * Saves the error monitoring switch, DSN (encrypted) and trace sample rate.
	 *
	 * A blank DSN keeps the stored one. A field overridden by a wp-config constant is ignored.
	 * Everything is validated before anything is written.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function save_monitoring( WP_REST_Request $request ): WP_REST_Response {
		$config = MonitoringConfig::current();

		$rate = trim( self::raw_param( $request, 'traces_sample_rate' ) );
		if ( ! is_numeric( $rate ) || (float) $rate < 0.0 || (float) $rate > 1.0 ) {
			return Fragment::error( __( 'Tỉ lệ lấy mẫu phải là số từ 0 đến 1.', 'einvoice-matbao' ) );
		}

		$request_rate = $config->request_rate_from_constant ? null : self::request_rate_param( $request );
		if ( false === $request_rate ) {
			return Fragment::error( __( 'Tỉ lệ lấy mẫu checkout/lưu đơn phải là số từ 0 đến 1.', 'einvoice-matbao' ) );
		}

		$dsn = 'constant' === $config->dsn_source ? '' : trim( self::raw_param( $request, 'dsn' ) );
		if ( '' !== $dsn ) {
			if ( null === SentryDsn::parse( $dsn ) ) {
				return Fragment::error( __( 'DSN không hợp lệ.', 'einvoice-matbao' ) );
			}
			if ( ! ( new Encryption() )->is_available() ) {
				return self::missing_key_error();
			}
		}

		$settings = new Settings();
		$enabled  = $config->enabled_from_constant ? $settings->monitoring_enabled() : '1' === self::raw_param( $request, 'enabled' );
		$settings->save_monitoring( $enabled, (float) $rate, $request_rate );
		if ( '' !== $dsn ) {
			( new CredentialStore() )->save_sentry_dsn( $dsn );
		}
		// This request is traced on a backend built from the old configuration: drop it unsent,
		// then clear the pause it earned, so the new configuration gets a fresh attempt.
		Monitor::reconfigure();
		delete_option( Uninstaller::SENTRY_BACKOFF_OPTION );

		return Fragment::success( __( 'Đã lưu cấu hình giám sát lỗi.', 'einvoice-matbao' ) );
	}

	/**
	 * Sends a test event to the monitoring server and reports the event ID.
	 */
	public function test_monitoring(): WP_REST_Response {
		if ( ! MonitoringConfig::current()->active() ) {
			return Fragment::error( __( 'Cần bật giám sát và nhập DSN hợp lệ trước khi gửi thử.', 'einvoice-matbao' ) );
		}

		$paused_until = (int) get_option( Uninstaller::SENTRY_BACKOFF_OPTION, 0 );
		if ( $paused_until > time() ) {
			/* translators: %s: local time, for example 19:02. */
			return Fragment::error( sprintf( __( 'Đang tạm ngừng gửi tới máy chủ Sentry đến %s (sau một lần gửi lỗi). Hãy thử lại sau.', 'einvoice-matbao' ), wp_date( 'H:i', $paused_until ) ) );
		}

		$event_id = Monitor::send_test_event();
		if ( null === $event_id ) {
			return Fragment::error( __( 'Máy chủ Sentry không nhận event thử. Kiểm tra DSN và kết nối mạng.', 'einvoice-matbao' ) );
		}

		/* translators: %s: Sentry event ID. */
		return Fragment::success( sprintf( __( 'Đã gửi event thử (ID: %s).', 'einvoice-matbao' ), $event_id ) );
	}

	/**
	 * Year of the invoice templates to offer. Mat Bao series carry the Vietnam-time year (e.g. C26...),
	 * so it does not follow the site timezone.
	 *
	 * @param \DateTimeImmutable|null $now Instant to evaluate; defaults to the current time.
	 */
	public static function template_year( ?\DateTimeImmutable $now = null ): int {
		return (int) ( $now ?? new \DateTimeImmutable( 'now' ) )->setTimezone( new \DateTimeZone( 'Asia/Ho_Chi_Minh' ) )->format( 'Y' );
	}

	/**
	 * VAT templates of the current year, in Mat Bao order.
	 *
	 * @param MatbaoCredentials $credentials Stored credentials.
	 * @return list<MatbaoTemplate>
	 * @throws MatbaoError When Mat Bao cannot be reached or rejects the call.
	 */
	private function vat_templates( MatbaoCredentials $credentials ): array {
		$templates = ( new MatbaoClient( $credentials ) )->templates( self::template_year() );

		return array_values( array_filter( $templates, static fn( MatbaoTemplate $template ): bool => $template->is_vat() ) );
	}

	/**
	 * Stored Mat Bao credentials, or an error fragment explaining why they are unavailable.
	 */
	private function stored_matbao_credentials(): MatbaoCredentials|WP_REST_Response {
		$store       = new CredentialStore();
		$credentials = $store->matbao();
		if ( null !== $credentials ) {
			return $credentials;
		}

		return $store->has_matbao()
			? self::undecryptable_error()
			: Fragment::error( __( 'Chưa có thông tin kết nối Mắt Bão. Hãy lưu thông tin kết nối trước.', 'einvoice-matbao' ) );
	}

	/**
	 * Error fragment for a failed Mat Bao call, with the Mat Bao code but no secrets.
	 *
	 * @param MatbaoError $error Failure.
	 */
	private static function matbao_error( MatbaoError $error ): WP_REST_Response {
		if ( MatbaoError::KIND_TRANSPORT === $error->kind ) {
			return Fragment::response( Fragment::notice( Fragment::STATUS_ERROR, __( 'Không kết nối được tới Mắt Bão.', 'einvoice-matbao' ), $error->getMessage() ) );
		}

		$code = $error->api_code ?? $error->http_status;

		return Fragment::response(
			Fragment::notice(
				Fragment::STATUS_ERROR,
				$error->is_unauthorized() ? __( 'Mắt Bão từ chối thông tin đăng nhập.', 'einvoice-matbao' ) : __( 'Mắt Bão trả về lỗi.', 'einvoice-matbao' ),
				null === $code ? $error->getMessage() : $code . ': ' . $error->getMessage()
			)
		);
	}

	/**
	 * Refusal when the encryption key constant is missing.
	 */
	private static function missing_key_error(): WP_REST_Response {
		return Fragment::error(
			sprintf(
				/* translators: 1: constant name, 2: wp-config.php. */
				__( 'Không lưu được: chưa cấu hình khóa mã hóa. Thêm hằng %1$s (chuỗi ngẫu nhiên tối thiểu 32 ký tự) vào %2$s rồi thử lại.', 'einvoice-matbao' ),
				Encryption::KEY_CONSTANT,
				'wp-config.php'
			)
		);
	}

	/**
	 * Error when stored credentials exist but cannot be decrypted with the current key.
	 */
	private static function undecryptable_error(): WP_REST_Response {
		return Fragment::error(
			sprintf(
				/* translators: %s: constant name. */
				__( 'Không giải mã được thông tin đã lưu (thiếu hoặc đã đổi %s). Hãy nhập lại.', 'einvoice-matbao' ),
				Encryption::KEY_CONSTANT
			)
		);
	}

	/**
	 * A sanitized single-line text parameter.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Parameter name.
	 */
	private static function text_param( WP_REST_Request $request, string $name ): string {
		return trim( sanitize_text_field( self::raw_param( $request, $name ) ) );
	}

	/**
	 * The posted request path sample rate: null when the field is absent (keep the stored value),
	 * false when present but not a number in [0, 1].
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function request_rate_param( WP_REST_Request $request ): float|false|null {
		if ( null === $request->get_param( 'request_sample_rate' ) ) {
			return null;
		}

		$raw = trim( self::raw_param( $request, 'request_sample_rate' ) );
		if ( ! is_numeric( $raw ) || (float) $raw < 0.0 || (float) $raw > 1.0 ) {
			return false;
		}

		return (float) $raw;
	}

	/**
	 * A raw string parameter, for secrets whose characters must be kept as typed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Parameter name.
	 */
	private static function raw_param( WP_REST_Request $request, string $name ): string {
		$value = $request->get_param( $name );

		return is_string( $value ) ? $value : '';
	}
}
