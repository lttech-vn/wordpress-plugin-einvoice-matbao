<?php
/**
 * Invoice request block in the billing column of the order edit screen.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Admin;

use Automattic\WooCommerce\Utilities\OrderUtil;
use LTTech\EinvoiceMatbao\Buyer\BuyerEditInput;
use LTTech\EinvoiceMatbao\Buyer\BuyerEditResult;
use LTTech\EinvoiceMatbao\Buyer\BuyerRequestEdit;
use LTTech\EinvoiceMatbao\Buyer\BuyerRequestStore;
use LTTech\EinvoiceMatbao\Buyer\BuyerRules;
use LTTech\EinvoiceMatbao\Buyer\BuyerType;
use LTTech\EinvoiceMatbao\Encryption;
use LTTech\EinvoiceMatbao\Monitoring\HookGuard;
use LTTech\EinvoiceMatbao\Monitoring\OrderRedaction;
use WC_Order;

/**
 * Lets staff who may edit orders view and change the invoice request below the billing address
 * (HPOS and legacy screens). The summary sits in `div.address` and the form in `div.edit_address`,
 * so core's "Edit" toggle shows one or the other. The form is posted with every order save, hence
 * a marker and its own nonce: saves without them (bulk edit, REST, other code) never touch the
 * request. BuyerRequestEdit decides what a save does; errors survive core's redirect as message
 * keys in a short-lived transient. The full citizen ID is never printed, only its mask.
 *
 * @phpstan-import-type Request from BuyerRequestStore
 */
final class OrderBuyerRequestBox {

	public const MARKER = 'einv_admin_request_form';

	public const NONCE_FIELD = 'einv_admin_request_nonce';

	public const NONCE_ACTION = 'einv_admin_buyer_request';

	/** Error message keys per user and order: sprintf( ERRORS_TRANSIENT, $user_id, $order_id ). */
	public const ERRORS_TRANSIENT = 'einv_buyer_request_errors_%d_%d';

	private const ERRORS_TTL = 300;

	private const SCRIPT_HANDLE = 'einvoice-matbao-admin-order';

	private const CAPABILITY = 'edit_shop_orders';

	/** Posted block fields holding values a failure report must mask. */
	private const VALUE_FIELDS = array( 'einv_business_name', 'einv_tax_code', 'einv_id_number' );

	/**
	 * Hooks the block, its save (after core saved billing and status at 40) and the notice.
	 */
	public static function register(): void {
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( self::class, 'render' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( self::class, 'save' ), 45 );
		add_action( 'admin_notices', array( self::class, 'print_notice' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_script' ) );
	}

	/**
	 * Loads the field toggle on the order edit screen only. Without it every field stays visible.
	 */
	public static function enqueue_script(): void {
		HookGuard::run(
			'admin_enqueue_scripts',
			static function (): void {
				$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
				if ( null === $screen || OrderUtil::get_order_admin_screen() !== $screen->id ) {
					return;
				}

				wp_enqueue_script( self::SCRIPT_HANDLE, plugins_url( 'assets/dist/admin-order.js', EINVOICE_MATBAO_FILE ), array(), EINVOICE_MATBAO_VERSION, true );
			}
		);
	}

	/**
	 * Prints the summary and the edit form for staff who may edit orders.
	 *
	 * @param WC_Order $order Order on screen.
	 */
	public static function render( WC_Order $order ): void {
		HookGuard::run(
			'woocommerce_admin_order_data_after_billing_address',
			static function () use ( $order ): void {
				if ( ! current_user_can( self::CAPABILITY ) ) {
					return;
				}

				$stored = ( new BuyerRequestStore() )->load( $order );
				self::print_summary( $stored );
				self::print_form( $stored, ( new Encryption() )->is_available() );
			},
			static fn(): array => OrderRedaction::values_for_order( $order )
		);
	}

	/**
	 * Applies the submitted block to the order saved by core.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function save( int $order_id ): void {
		HookGuard::run(
			'woocommerce_process_shop_order_meta',
			static fn() => self::save_from_post( $order_id ),
			static fn(): array => array_merge( self::posted_values(), OrderRedaction::values_for( $order_id ) )
		);
	}

	/**
	 * Shows, once, the errors of the last save of the order on screen.
	 */
	public static function print_notice(): void {
		HookGuard::run( 'admin_notices', self::print_errors( ... ) );
	}

	/**
	 * Read-only summary of the stored request.
	 *
	 * @param Request|null $stored Stored request.
	 */
	private static function print_summary( ?array $stored ): void {
		echo '<div class="address einv-buyer-request-summary"><p><strong>' . esc_html__( 'Yêu cầu xuất hóa đơn', 'einvoice-matbao' ) . ':</strong><br />';
		if ( null === $stored ) {
			echo esc_html__( 'Không yêu cầu xuất hóa đơn', 'einvoice-matbao' );
		} elseif ( BuyerType::INDIVIDUAL === $stored['type'] ) {
			echo esc_html__( 'Cá nhân', 'einvoice-matbao' ) . '<br />';
			/* translators: %s: masked citizen ID, e.g. ********1234 */
			echo esc_html( sprintf( __( 'CCCD: %s', 'einvoice-matbao' ), $stored['id_mask'] ) );
		} else {
			echo esc_html__( 'Doanh nghiệp', 'einvoice-matbao' ) . '<br />' . esc_html( $stored['business_name'] ) . '<br />';
			/* translators: %s: business tax code */
			echo esc_html( sprintf( __( 'MST: %s', 'einvoice-matbao' ), $stored['tax_code'] ) );
		}
		echo '</p></div>';
	}

	/**
	 * Edit form, filled from the stored request. Without the encryption key a new individual
	 * request is impossible, but a stored one keeps its choice so an untouched save posts it.
	 *
	 * @param Request|null $stored     Stored request.
	 * @param bool         $can_person Whether a citizen ID can be encrypted.
	 */
	private static function print_form( ?array $stored, bool $can_person ): void {
		$type              = $stored['type'] ?? '';
		$person_selectable = $can_person || BuyerType::INDIVIDUAL === $type;
		?>
		<div class="edit_address einv-buyer-request-form" role="group" aria-label="<?php echo esc_attr__( 'Thông tin xuất hóa đơn', 'einvoice-matbao' ); ?>">
			<input type="hidden" name="<?php echo esc_attr( self::MARKER ); ?>" value="1" />
			<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false ); ?>
			<p class="form-field form-field-wide">
				<label>
					<input type="checkbox" class="checkbox" name="einv_request_invoice" value="1"<?php checked( null !== $stored ); ?> />
					<?php esc_html_e( 'Yêu cầu xuất hóa đơn', 'einvoice-matbao' ); ?>
				</label>
			</p>
			<fieldset class="form-field form-field-wide" data-einv-fields>
				<legend><?php esc_html_e( 'Xuất hóa đơn cho', 'einvoice-matbao' ); ?></legend>
				<label>
					<input type="radio" class="checkbox" name="einv_buyer_type" value="<?php echo esc_attr( BuyerType::INDIVIDUAL ); ?>"<?php checked( BuyerType::INDIVIDUAL, $type ); ?><?php disabled( ! $person_selectable ); ?> />
					<?php esc_html_e( 'Cá nhân', 'einvoice-matbao' ); ?>
				</label>
				<label>
					<input type="radio" class="checkbox" name="einv_buyer_type" value="<?php echo esc_attr( BuyerType::BUSINESS ); ?>"<?php checked( BuyerType::BUSINESS, $type ); ?> />
					<?php esc_html_e( 'Doanh nghiệp', 'einvoice-matbao' ); ?>
				</label>
				<?php if ( ! $person_selectable ) : ?>
					<span class="description"><?php esc_html_e( 'Hiện cửa hàng chưa nhận được xuất hóa đơn cho cá nhân.', 'einvoice-matbao' ); ?></span>
				<?php endif; ?>
			</fieldset>
			<?php
			self::text_field( 'einv_business_name', __( 'Tên doanh nghiệp', 'einvoice-matbao' ), BuyerType::BUSINESS, $stored['business_name'] ?? '', BuyerRules::MAX_BUSINESS_NAME );
			self::text_field( 'einv_tax_code', __( 'Mã số thuế', 'einvoice-matbao' ), BuyerType::BUSINESS, $stored['tax_code'] ?? '', BuyerRules::MAX_TAX_CODE );
			self::print_id_field( $stored['id_mask'] ?? '', $can_person );
			?>
			<div class="clear"></div>
		</div>
		<?php
	}

	/**
	 * One prefilled text row.
	 *
	 * @param string $name       Input name and ID.
	 * @param string $label      Label.
	 * @param string $only_for   Buyer type the row belongs to.
	 * @param string $value      Prefilled value.
	 * @param int    $max_length Maximum length.
	 */
	private static function text_field( string $name, string $label, string $only_for, string $value, int $max_length ): void {
		printf(
			'<p class="form-field form-field-wide" data-einv-only="%1$s"><label for="%2$s">%3$s</label><input type="text" name="%2$s" id="%2$s" value="%4$s" maxlength="%5$d" autocomplete="off" /></p>',
			esc_attr( $only_for ),
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $value ),
			(int) $max_length
		);
	}

	/**
	 * The new citizen ID row: always empty, with the stored mask as a hint.
	 *
	 * @param string $mask       Stored mask, empty when none.
	 * @param bool   $can_person Whether a citizen ID can be encrypted.
	 */
	private static function print_id_field( string $mask, bool $can_person ): void {
		?>
		<p class="form-field form-field-wide" data-einv-only="<?php echo esc_attr( BuyerType::INDIVIDUAL ); ?>">
			<label for="einv_id_number"><?php esc_html_e( 'Số CCCD', 'einvoice-matbao' ); ?></label>
			<input type="text" name="einv_id_number" id="einv_id_number" value="" maxlength="12" inputmode="numeric" autocomplete="off"<?php disabled( ! $can_person ); ?> />
			<?php if ( '' !== $mask ) : ?>
				<?php /* translators: %s: masked citizen ID, e.g. ********1234 */ ?>
				<span class="description"><?php echo esc_html( sprintf( __( 'CCCD đã lưu: %s. Để trống để giữ nguyên.', 'einvoice-matbao' ), $mask ) ); ?></span>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Body of save(): checks the marker, nonce and capability, then stores, clears or reports.
	 *
	 * @param int $order_id Order ID.
	 */
	private static function save_from_post( int $order_id ): void {
		if ( '1' !== self::posted( self::MARKER )
			|| false === wp_verify_nonce( self::posted( self::NONCE_FIELD ), self::NONCE_ACTION )
			|| ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$store  = new BuyerRequestStore();
		$result = BuyerRequestEdit::apply( $store->load( $order ), self::posted_form(), $order, new Encryption() );
		switch ( $result->outcome ) {
			case BuyerEditResult::SAVED:
				$request = $result->request;
				if ( null !== $request ) {
					self::store( $order, $result, static fn() => $store->save( $order, $request ) );
				}
				break;
			case BuyerEditResult::CLEARED:
				self::store( $order, $result, static fn() => $store->clear( $order ) );
				break;
			case BuyerEditResult::INVALID:
				set_transient( self::errors_key( $order_id ), $result->error_keys, self::ERRORS_TTL );
				break;
		}
	}

	/**
	 * Writes the change, saves the order and adds the internal note naming the editor.
	 *
	 * @param WC_Order        $order  Order.
	 * @param BuyerEditResult $result Saved or cleared result.
	 * @param callable        $write  Writes the meta change.
	 */
	private static function store( WC_Order $order, BuyerEditResult $result, callable $write ): void {
		$write();
		$order->save();
		$order->add_order_note( $result->note, 0, true );
	}

	/**
	 * Body of print_notice().
	 */
	private static function print_errors(): void {
		$order_id = self::screen_order_id();
		if ( 0 === $order_id ) {
			return;
		}

		$key  = self::errors_key( $order_id );
		$keys = get_transient( $key );
		if ( ! is_array( $keys ) ) {
			return;
		}
		delete_transient( $key );

		$messages = array_values( array_intersect_key( BuyerRules::messages(), array_flip( array_filter( $keys, 'is_string' ) ) ) );
		if ( array() === $messages ) {
			return;
		}

		echo '<div class="notice notice-error"><p>' . esc_html__( 'Chưa lưu thông tin xuất hóa đơn:', 'einvoice-matbao' ) . '</p><ul>';
		foreach ( $messages as $message ) {
			echo '<li>' . esc_html( $message ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * ID of the order open on the order edit screen (HPOS `id`, legacy `post`), 0 elsewhere.
	 */
	private static function screen_order_id(): int {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || OrderUtil::get_order_admin_screen() !== $screen->id ) {
			return 0;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only: selects which notice to show.
		$raw = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;

		return 0 !== $raw ? $raw : ( isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0 );
		// phpcs:enable
	}

	/**
	 * Transient key of the current user's errors for an order.
	 *
	 * @param int $order_id Order ID.
	 */
	private static function errors_key( int $order_id ): string {
		return sprintf( self::ERRORS_TRANSIENT, get_current_user_id(), $order_id );
	}

	/**
	 * The submitted block.
	 */
	private static function posted_form(): BuyerEditInput {
		return new BuyerEditInput(
			'1' === self::posted( 'einv_request_invoice' ),
			self::posted( 'einv_buyer_type' ),
			self::posted( 'einv_business_name' ),
			self::posted( 'einv_tax_code' ),
			self::posted( 'einv_id_number' ),
		);
	}

	/**
	 * Non-empty posted values to mask in a failure report.
	 *
	 * @return list<string>
	 */
	private static function posted_values(): array {
		return array_values( array_filter( array_map( self::posted( ... ), self::VALUE_FIELDS ), static fn( string $value ): bool => '' !== $value ) );
	}

	/**
	 * A posted field as trimmed plain text.
	 *
	 * @param string $key Field name.
	 */
	private static function posted( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- save_from_post() verifies the nonce before using any value.
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : '';
	}
}
