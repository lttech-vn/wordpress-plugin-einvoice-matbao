<?php
/**
 * Rules for staff editing the invoice request of an order.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Buyer;

use LTTech\EinvoiceMatbao\Encryption;
use WC_Order;

/**
 * Turns the submitted block into the request to store. It never decrypts the stored citizen ID:
 * an individual request is validated only when a new ID is typed, and an untouched block is
 * reported as unchanged so a save writes nothing (the ciphertext differs on every encryption).
 *
 * @phpstan-import-type Request from BuyerRequestStore
 */
final class BuyerRequestEdit {

	/**
	 * Decides what saving the block does.
	 *
	 * @param Request|null   $stored     BuyerRequestStore::load() of the order.
	 * @param BuyerEditInput $form       Submitted block.
	 * @param WC_Order       $order      Order (name, address, phone, email come from billing).
	 * @param Encryption     $encryption Encryption service.
	 */
	public static function apply( ?array $stored, BuyerEditInput $form, WC_Order $order, Encryption $encryption ): BuyerEditResult {
		if ( ! $form->requested ) {
			return null === $stored
				? new BuyerEditResult( BuyerEditResult::UNCHANGED )
				: new BuyerEditResult( BuyerEditResult::CLEARED, null, array(), __( 'Đã bỏ yêu cầu xuất hóa đơn.', 'einvoice-matbao' ) );
		}

		$form = self::normalize( $form );
		if ( self::is_unchanged( $stored, $form ) ) {
			return new BuyerEditResult( BuyerEditResult::UNCHANGED );
		}
		if ( BuyerType::INDIVIDUAL === $form->type && '' === $form->new_id_number ) {
			return self::invalid( array( 'id_number' ) );
		}

		$input  = self::build_input( $stored, $form, $order );
		$errors = BuyerRules::validate( $input, $encryption->is_available() );
		if ( array() !== $errors ) {
			return self::invalid( self::error_keys( $errors ) );
		}

		$request = BuyerRequestStore::from_input( $input, $encryption );
		if ( '' === BillingAddress::from_order( $order ) ) {
			$request['address'] = $stored['address'] ?? '';
		}

		return new BuyerEditResult( BuyerEditResult::SAVED, $request, array(), self::note( $stored, $request ) );
	}

	/**
	 * Drops the fields of the other type: the browser still posts hidden inputs.
	 *
	 * @param BuyerEditInput $form Submitted block.
	 */
	private static function normalize( BuyerEditInput $form ): BuyerEditInput {
		return match ( $form->type ) {
			BuyerType::BUSINESS   => new BuyerEditInput( true, $form->type, trim( $form->business_name ), trim( $form->tax_code ) ),
			BuyerType::INDIVIDUAL => new BuyerEditInput( true, $form->type, '', '', trim( $form->new_id_number ) ),
			default               => new BuyerEditInput( true, $form->type ),
		};
	}

	/**
	 * Whether the normalized block equals the stored request.
	 *
	 * @param Request|null   $stored Stored request.
	 * @param BuyerEditInput $form   Normalized block.
	 */
	private static function is_unchanged( ?array $stored, BuyerEditInput $form ): bool {
		if ( null === $stored || $stored['type'] !== $form->type ) {
			return false;
		}

		return match ( $form->type ) {
			BuyerType::BUSINESS   => trim( $stored['business_name'] ) === $form->business_name && trim( $stored['tax_code'] ) === $form->tax_code,
			BuyerType::INDIVIDUAL => '' === $form->new_id_number,
			default               => false,
		};
	}

	/**
	 * The buyer input as BuyerSnapshotter::validate() builds it, with the new citizen ID.
	 *
	 * @param Request|null   $stored Stored request, for the legacy address.
	 * @param BuyerEditInput $form   Normalized block.
	 * @param WC_Order       $order  Order.
	 */
	private static function build_input( ?array $stored, BuyerEditInput $form, WC_Order $order ): BuyerInput {
		$billing = BillingAddress::from_order( $order );

		return new BuyerInput(
			$form->type,
			trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			$form->business_name,
			$form->tax_code,
			'' !== $billing ? $billing : ( $stored['address'] ?? '' ),
			$form->new_id_number,
			$order->get_billing_phone(),
			$order->get_billing_email(),
		);
	}

	/**
	 * Maps each message back to its key in BuyerRules::messages().
	 *
	 * @param array<string, string> $errors Message by field key.
	 * @return list<string>
	 */
	private static function error_keys( array $errors ): array {
		$messages = BuyerRules::messages();
		$keys     = array();
		foreach ( $errors as $field => $message ) {
			$key    = array_search( $message, $messages, true );
			$keys[] = false === $key ? $field : (string) $key;
		}

		return $keys;
	}

	/**
	 * Invalid result.
	 *
	 * @param array<int, string> $keys Message keys.
	 */
	private static function invalid( array $keys ): BuyerEditResult {
		return new BuyerEditResult( BuyerEditResult::INVALID, null, $keys );
	}

	/**
	 * Order note: the type change and the names of the changed fields, never their values
	 * (the citizen ID only as its mask).
	 *
	 * @param Request|null          $stored  Stored request.
	 * @param array<string, string> $request New request.
	 */
	private static function note( ?array $stored, array $request ): string {
		$changed = array();
		if ( BuyerType::BUSINESS === $request['type'] ) {
			if ( ( $stored['business_name'] ?? '' ) !== $request['business_name'] ) {
				$changed[] = __( 'Tên doanh nghiệp', 'einvoice-matbao' );
			}
			if ( ( $stored['tax_code'] ?? '' ) !== $request['tax_code'] ) {
				$changed[] = __( 'Mã số thuế', 'einvoice-matbao' );
			}
		} else {
			/* translators: %s: masked citizen ID, e.g. ********1234 */
			$changed[] = sprintf( __( 'CCCD (%s)', 'einvoice-matbao' ), $request['id_mask'] );
		}

		$note = sprintf(
			/* translators: 1: old buyer type, 2: new buyer type */
			__( 'Đã cập nhật thông tin xuất hóa đơn (%1$s → %2$s)', 'einvoice-matbao' ),
			self::type_label( $stored['type'] ?? '' ),
			self::type_label( $request['type'] )
		);

		return $note . ( array() === $changed ? '' : ': ' . sprintf(
			/* translators: %s: comma-separated field names */
			__( 'đổi %s', 'einvoice-matbao' ),
			implode( ', ', $changed )
		) ) . '.';
	}

	/**
	 * Label of a stored buyer type.
	 *
	 * @param string $type Stored type.
	 */
	private static function type_label( string $type ): string {
		return match ( $type ) {
			BuyerType::INDIVIDUAL => __( 'Cá nhân', 'einvoice-matbao' ),
			BuyerType::BUSINESS   => __( 'Doanh nghiệp', 'einvoice-matbao' ),
			default               => __( 'Không yêu cầu', 'einvoice-matbao' ),
		};
	}
}
