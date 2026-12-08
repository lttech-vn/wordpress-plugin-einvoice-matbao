<?php
/**
 * HTTP client for the Mat Bao e-invoice proxy API.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Matbao;

use LTTech\EinvoiceMatbao\Encryption;
use LTTech\EinvoiceMatbao\Monitoring\MetricAttributes;
use LTTech\EinvoiceMatbao\Monitoring\Monitor;
use LTTech\EinvoiceMatbao\Monitoring\TransportErrorData;

/**
 * Talks to Mat Bao through the WordPress HTTP API, which is the fake-able boundary in tests
 * (`pre_http_request`). The access token is cached in a transient, encrypted, and is never
 * logged or included in error messages.
 */
final class MatbaoClient {

	public const ENDPOINT_LOGIN          = '/api/auth/login';
	public const ENDPOINT_TEMPLATES      = '/api/invoice/templates';
	public const ENDPOINT_CREATE_INVOICE = '/api/invoice/create-invoice';
	public const ENDPOINT_DETAIL_BATCH   = '/api/invoice/invoice-detail-batch';
	public const ENDPOINT_DOWNLOAD       = '/api/invoice/download-invoice';

	/**
	 * Every Mat Bao path the client calls (without query); the closed endpoint set of the request metric.
	 */
	public const ENDPOINTS = array(
		self::ENDPOINT_LOGIN,
		self::ENDPOINT_TEMPLATES,
		self::ENDPOINT_CREATE_INVOICE,
		self::ENDPOINT_DETAIL_BATCH,
		self::ENDPOINT_DOWNLOAD,
	);

	private const TOKEN_TRANSIENT_PREFIX = 'einvoice_matbao_token_';

	/**
	 * Option listing the token transient names in use. The names hash the MST and username, which
	 * only live encrypted in the credentials, so uninstall cannot recompute them; with a
	 * persistent object cache the options table does not show them either.
	 */
	public const TOKEN_KEYS_OPTION = 'einvoice_matbao_token_keys';

	/** Most token names remembered; the oldest transient is deleted beyond this. */
	private const MAX_TOKEN_KEYS = 5;

	/** Upper bound for the cached token lifetime; the token expiry is also honoured when shorter. */
	private const MAX_TOKEN_TTL = HOUR_IN_SECONDS;

	/** Refresh the token this long before Mat Bao says it expires. */
	private const TOKEN_EXPIRY_MARGIN = 5 * MINUTE_IN_SECONDS;

	private const TIMEOUT_SECONDS = 30;

	/**
	 * Creates the client.
	 *
	 * @param MatbaoCredentials $credentials Login and environment.
	 * @param Encryption        $encryption  Encrypts the cached token.
	 */
	public function __construct(
		private readonly MatbaoCredentials $credentials,
		private readonly Encryption $encryption = new Encryption(),
	) {
	}

	/**
	 * Logs in with fresh credentials, ignoring any cached token, and caches the new token.
	 *
	 * @throws MatbaoError When login fails.
	 */
	public function test_connection(): void {
		$this->login();
	}

	/**
	 * Drops the cached token, e.g. before the credentials it was issued for are replaced.
	 */
	public function forget_token(): void {
		$name = $this->token_transient();
		delete_transient( $name );
		update_option( self::TOKEN_KEYS_OPTION, array_values( array_diff( self::token_keys(), array( $name ) ) ), false );
	}

	/**
	 * Invoice templates registered for a year.
	 *
	 * @param int $year Template year; Mat Bao series carry the year (e.g. C26...).
	 * @return list<MatbaoTemplate>
	 * @throws MatbaoError When the call fails.
	 */
	public function templates( int $year ): array {
		$data = $this->authorized( 'GET', self::ENDPOINT_TEMPLATES . '?year=' . $year );

		if ( ! is_array( $data ) ) {
			throw new MatbaoError( MatbaoError::KIND_API, 'Unexpected templates response.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where rendered (Admin\Fragment).
		}

		return array_values( array_map( array( MatbaoTemplate::class, 'from_api' ), array_filter( $data, 'is_array' ) ) );
	}

	/**
	 * Creates one invoice (`/api/invoice/create-invoice` takes a list; this sends a list of one).
	 *
	 * The envelope can succeed while the invoice itself is rejected (per-item `success` false), so
	 * the item result is checked too.
	 *
	 * @param array<string, mixed> $invoice Invoice payload, see Invoice\DraftPayloadBuilder.
	 * @return string `maSoHDon` (encrypted Mat Bao invoice ID) of the created invoice.
	 * @throws MatbaoError When the call fails or Mat Bao rejects the invoice.
	 */
	public function create_invoice( array $invoice ): string {
		// The demo answers an item rejection (e.g. 305) with envelope `success` false and `errorCode` 201;
		// the item carries the real code, so the item list is read whatever the envelope says.
		$data = $this->authorized( 'POST', self::ENDPOINT_CREATE_INVOICE, array( $invoice ), true );

		$item = is_array( $data ) && is_array( $data[0] ?? null ) ? array_change_key_case( $data[0], CASE_LOWER ) : null;
		if ( null === $item ) {
			throw new MatbaoError( MatbaoError::KIND_API, 'Unexpected create-invoice response.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where rendered.
		}

		$api_code = is_numeric( $item['errorcode'] ?? null ) ? (int) $item['errorcode'] : null;
		$message  = is_string( $item['message'] ?? null ) && '' !== $item['message'] ? $item['message'] : 'Invoice rejected.';
		if ( true !== ( $item['success'] ?? null ) ) {
			// An explicit `success` false is a rejection even without an errorCode; a missing flag is unreadable.
			throw new MatbaoError( MatbaoError::KIND_API, $message, $api_code, null, true, array_key_exists( 'success', $item ) && false === $item['success'] ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Mat Bao message, escaped where rendered.
		}

		$created    = is_array( $item['data'] ?? null ) ? $item['data'] : array();
		$invoice_id = is_string( $created['maSoHDon'] ?? null ) ? $created['maSoHDon'] : '';
		if ( '' === $invoice_id ) {
			throw new MatbaoError( MatbaoError::KIND_API, 'Create-invoice response has no invoice ID.', $api_code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where rendered.
		}

		return $invoice_id;
	}

	/**
	 * Looks up the invoices with a reference (`invoice-detail-batch`, `loai` 1 = by `MTChieu`).
	 * Every row Mat Bao returns is passed on; the caller decides whether one is its draft.
	 *
	 * @param string $reference `MTChieu`.
	 * @param string $form      `KHMSHDon` the invoice was sent with.
	 * @param string $series    `KHHDon` the invoice was sent with.
	 * @return list<MatbaoInvoice> Empty when Mat Bao has no such invoice.
	 * @throws MatbaoError When the call fails.
	 */
	public function find_invoices_by_reference( string $reference, string $form, string $series ): array {
		return array_values( $this->find_invoices_by_references( array( $reference ), $form, $series )->invoices );
	}

	/**
	 * Looks up several invoices of one template in one request (`invoice-detail-batch`, `loai` 1).
	 * `errorCode` 301 means none of them exists, so every reference is reported as not found.
	 *
	 * @param string[] $references `MTChieu` values.
	 * @param string   $form       `KHMSHDon` the invoices were sent with.
	 * @param string   $series     `KHHDon` the invoices were sent with.
	 * @throws MatbaoError When the call fails or the answer carries no invoice list.
	 */
	public function find_invoices_by_references( array $references, string $form, string $series ): MatbaoLookup {
		try {
			$data = $this->authorized(
				'POST',
				self::ENDPOINT_DETAIL_BATCH,
				array(
					'loai'     => 1,
					'mauSo'    => $form,
					'kiHieu'   => $series,
					'danhSach' => $references,
				)
			);
		} catch ( MatbaoError $error ) {
			if ( MatbaoError::API_NOT_FOUND === $error->api_code ) {
				return new MatbaoLookup( array(), $references );
			}
			throw $error;
		}

		// Only an explicit list proves anything; a 200 without one is an unreadable answer, not "not found".
		if ( ! is_array( $data ) || ! is_array( $data['invoices'] ?? null ) ) {
			throw new MatbaoError( MatbaoError::KIND_API, 'Unreadable invoice lookup response.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where rendered (Admin\Fragment).
		}

		$not_found = is_array( $data['notFound'] ?? null ) ? array_values( array_map( 'strval', array_filter( $data['notFound'], 'is_scalar' ) ) ) : array();

		return new MatbaoLookup(
			array_values( array_map( array( MatbaoInvoice::class, 'from_api' ), array_filter( $data['invoices'], 'is_array' ) ) ),
			$not_found
		);
	}

	/**
	 * Downloads the PDF of an issued invoice (`download-invoice`).
	 *
	 * @param string $invoice_id  `MaSoHDon` Mat Bao returned for the invoice.
	 * @param string $lookup_code `MaTraCuu` of the invoice.
	 * @return string Raw PDF bytes.
	 * @throws MatbaoError When the call fails or the answer carries no readable PDF.
	 */
	public function download_invoice_pdf( string $invoice_id, string $lookup_code ): string {
		$data = $this->authorized(
			'POST',
			self::ENDPOINT_DOWNLOAD,
			array(
				'MaTraCuu' => $lookup_code,
				'MaSoHDon' => $invoice_id,
			)
		);

		// Messages never carry the body: it is base64 of a customer document.
		if ( ! is_array( $data ) ) {
			throw new MatbaoError( MatbaoError::KIND_API, 'Unreadable invoice download response.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text.
		}
		$data  = array_change_key_case( $data, CASE_LOWER );
		$value = $data['data_pdf_base64'] ?? null;
		if ( ! is_string( $value ) ) {
			throw new MatbaoError( MatbaoError::KIND_API, 'Invoice download response has no PDF.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text.
		}
		$bytes = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the API carries the PDF as base64.
		if ( false === $bytes ) {
			throw new MatbaoError( MatbaoError::KIND_API, 'Invoice PDF is not valid base64.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text.
		}
		if ( ! str_starts_with( $bytes, '%PDF-' ) ) {
			throw new MatbaoError( MatbaoError::KIND_API, 'Invoice download is not a PDF.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text.
		}

		return $bytes;
	}

	/**
	 * Calls an endpoint with the cached token, logging in again once if Mat Bao rejects it.
	 *
	 * @param string            $method     HTTP method.
	 * @param string            $path       Path with query string.
	 * @param array<mixed>|null $body       JSON body.
	 * @param bool              $item_list  Whether a failed envelope with a list of item results still returns that list.
	 * @return mixed Decoded `data` of the response.
	 * @throws MatbaoError When the call fails; errors from logging in are marked as raised before the call was sent.
	 */
	private function authorized( string $method, string $path, ?array $body = null, bool $item_list = false ): mixed {
		$token = $this->cached_token() ?? $this->login_before_call();

		try {
			return $this->request( $method, $path, $body, $token, $item_list );
		} catch ( MatbaoError $error ) {
			if ( ! $error->is_unauthorized() ) {
				throw $error;
			}

			return $this->request( $method, $path, $body, $this->login_before_call(), $item_list );
		}
	}

	/**
	 * Logs in for another call, marking a failure as "that call was not sent".
	 *
	 * @throws MatbaoError When login fails.
	 */
	private function login_before_call(): string {
		try {
			return $this->login();
		} catch ( MatbaoError $error ) {
			throw $error->before_target_request();
		}
	}

	/**
	 * Logs in and caches the token.
	 *
	 * @return string Access token.
	 * @throws MatbaoError When login fails.
	 */
	private function login(): string {
		$this->forget_token();

		$data = $this->request(
			'POST',
			self::ENDPOINT_LOGIN,
			array(
				'MST'    => $this->credentials->mst,
				'TDNhap' => $this->credentials->username,
				'MKhau'  => $this->credentials->password,
			)
		);

		$token = is_array( $data ) && is_string( $data['accessToken'] ?? null ) ? $data['accessToken'] : '';
		if ( '' === $token ) {
			throw new MatbaoError( MatbaoError::KIND_API, 'Login response has no access token.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where rendered (Admin\Fragment).
		}

		$this->cache_token( $token, is_string( $data['expiredDate'] ?? null ) ? $data['expiredDate'] : '' );

		return $token;
	}

	/**
	 * Sends one request and unwraps the `{success, errorCode, message, data}` envelope.
	 *
	 * @param string            $method HTTP method.
	 * @param string            $path   Path with query string.
	 * @param array<mixed>|null $body   JSON body.
	 * @param string|null       $token  Bearer token.
	 * @param bool              $item_list Whether a failed 2xx envelope whose `data` is a non-empty list of item
	 *                                     results returns that list instead of throwing.
	 * @return mixed Decoded `data`.
	 * @throws MatbaoError When the call fails.
	 */
	private function request( string $method, string $path, ?array $body, ?string $token = null, bool $item_list = false ): mixed {
		$headers = array(
			'Accept'       => 'application/json',
			'Content-Type' => 'application/json',
		);
		if ( null !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$args = array(
			'method'      => $method,
			'headers'     => $headers,
			'timeout'     => self::TIMEOUT_SECONDS,
			'redirection' => 0,
		);
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}

		// The span and breadcrumb name the path only: no query string, body or headers.
		$crumb_name = $method . ' ' . explode( '?', $path, 2 )[0];
		$started    = hrtime( true );
		$response   = Monitor::span(
			'http.client',
			$crumb_name,
			fn() => wp_remote_request( $this->credentials->base_url() . $path, $args ),
			static fn( $result ): array => self::span_data( $result )
		);
		self::record_duration( explode( '?', $path, 2 )[0], $response, $started );

		if ( is_wp_error( $response ) ) {
			self::breadcrumb( $crumb_name, array(), MatbaoError::KIND_TRANSPORT );
			// The WP_Error message may echo request details; keep only its code.
			throw new MatbaoError( MatbaoError::KIND_TRANSPORT, 'Request did not complete (' . $response->get_error_code() . ').' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where rendered (Admin\Fragment).
		}

		$status   = (int) wp_remote_retrieve_response_code( $response );
		$envelope = json_decode( wp_remote_retrieve_body( $response ), true );
		$envelope = is_array( $envelope ) ? array_change_key_case( $envelope, CASE_LOWER ) : array();
		$api_code = is_numeric( $envelope['errorcode'] ?? null ) ? (int) $envelope['errorcode'] : null;
		$message  = is_string( $envelope['message'] ?? null ) ? $envelope['message'] : '';

		$crumb_data = array( 'status' => $status );
		if ( null !== $api_code ) {
			$crumb_data['api_code'] = $api_code;
		}

		if ( $status < 200 || $status >= 300 ) {
			self::breadcrumb( $crumb_name, $crumb_data, MatbaoError::KIND_HTTP );
			throw new MatbaoError( MatbaoError::KIND_HTTP, '' !== $message ? $message : 'HTTP ' . $status, $api_code, $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where rendered (Admin\Fragment).
		}

		if ( true !== ( $envelope['success'] ?? null ) ) {
			$data = $envelope['data'] ?? null;
			if ( $item_list && is_array( $data ) && array_is_list( $data ) && is_array( $data[0] ?? null ) ) {
				self::breadcrumb( $crumb_name, $crumb_data );
				return $data;
			}
			self::breadcrumb( $crumb_name, $crumb_data, MatbaoError::KIND_API );
			throw new MatbaoError( MatbaoError::KIND_API, '' !== $message ? $message : 'Unexpected response.', $api_code, $status ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text, escaped where rendered (Admin\Fragment).
		}

		self::breadcrumb( $crumb_name, $crumb_data );

		return $envelope['data'] ?? null;
	}

	/**
	 * Records one request on the breadcrumb trail: status and codes only, never body, headers or token.
	 *
	 * @param string               $name       `METHOD /path`, without query string.
	 * @param array<string, mixed> $data       `status` and `api_code` when known.
	 * @param string|null          $error_kind MatbaoError::KIND_* when the call failed.
	 */
	private static function breadcrumb( string $name, array $data, ?string $error_kind = null ): void {
		if ( null === $error_kind ) {
			Monitor::breadcrumb( 'matbao', $name, $data );
			return;
		}

		Monitor::breadcrumb( 'matbao', $name, $data + array( 'error_kind' => $error_kind ), 'warning' );
	}

	/**
	 * Records how long a Mat Bao request took, whether or not its span was sampled.
	 *
	 * @param string                         $endpoint Path without query.
	 * @param array<string, mixed>|\WP_Error $response Response of wp_remote_request().
	 * @param int                            $started  hrtime( true ) before the request.
	 */
	private static function record_duration( string $endpoint, $response, int $started ): void {
		Monitor::metric(
			'distribution',
			'einvoice.matbao.request.duration',
			( hrtime( true ) - $started ) / 1e6,
			'millisecond',
			array(
				'endpoint'     => $endpoint,
				'status_class' => MetricAttributes::status_class( is_wp_error( $response ) ? null : (int) wp_remote_retrieve_response_code( $response ) ),
			)
		);
	}

	/**
	 * Span data of a Mat Bao response: HTTP status and Mat Bao `errorCode`, never the body.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response of wp_remote_request().
	 * @return array<string, int|string>
	 */
	private static function span_data( $response ): array {
		if ( is_wp_error( $response ) ) {
			return TransportErrorData::of( $response );
		}

		$data     = array( 'http.response.status_code' => (int) wp_remote_retrieve_response_code( $response ) );
		$envelope = json_decode( wp_remote_retrieve_body( $response ), true );
		$envelope = is_array( $envelope ) ? array_change_key_case( $envelope, CASE_LOWER ) : array();
		if ( is_numeric( $envelope['errorcode'] ?? null ) ) {
			$data['matbao.error_code'] = (int) $envelope['errorcode'];
		}

		return $data;
	}

	/**
	 * Decrypted cached token, or null.
	 */
	private function cached_token(): ?string {
		$cached = get_transient( $this->token_transient() );

		return is_string( $cached ) ? $this->encryption->decrypt( $cached ) : null;
	}

	/**
	 * Caches the token encrypted. Without an encryption key the token is not cached.
	 *
	 * @param string $token        Access token.
	 * @param string $expired_date `expiredDate` from the login response, Vietnam local time.
	 */
	private function cache_token( string $token, string $expired_date ): void {
		if ( ! $this->encryption->is_available() ) {
			return;
		}

		$ttl = self::MAX_TOKEN_TTL;
		$exp = date_create_immutable( $expired_date, new \DateTimeZone( 'Asia/Ho_Chi_Minh' ) );
		if ( '' !== $expired_date && false !== $exp ) {
			$ttl = min( $ttl, $exp->getTimestamp() - time() - self::TOKEN_EXPIRY_MARGIN );
		}

		if ( $ttl > 0 ) {
			$name = $this->token_transient();
			set_transient( $name, $this->encryption->encrypt( $token ), $ttl );
			$keys   = array_values( array_diff( self::token_keys(), array( $name ) ) );
			$keys[] = $name;
			foreach ( array_splice( $keys, 0, max( 0, count( $keys ) - self::MAX_TOKEN_KEYS ) ) as $evicted ) {
				delete_transient( $evicted );
			}
			update_option( self::TOKEN_KEYS_OPTION, $keys, false );
		}
	}

	/**
	 * Token transient names remembered in the option.
	 *
	 * @return list<string>
	 */
	private static function token_keys(): array {
		$keys = get_option( self::TOKEN_KEYS_OPTION, array() );

		return is_array( $keys ) ? array_values( array_filter( $keys, 'is_string' ) ) : array();
	}

	/**
	 * Transient name bound to the environment and login, so changing credentials drops the token.
	 */
	private function token_transient(): string {
		return self::TOKEN_TRANSIENT_PREFIX . md5( $this->credentials->environment . '|' . $this->credentials->mst . '|' . $this->credentials->username );
	}
}
