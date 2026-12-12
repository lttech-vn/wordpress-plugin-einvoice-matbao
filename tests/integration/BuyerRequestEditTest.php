<?php
/**
 * Staff edits of the invoice request of an order.
 *
 * @package EinvoiceMatbao
 */

namespace LTTech\EinvoiceMatbao\Tests\Integration;

use LTTech\EinvoiceMatbao\Buyer\BuyerEditInput;
use LTTech\EinvoiceMatbao\Buyer\BuyerEditResult;
use LTTech\EinvoiceMatbao\Buyer\BuyerRequestEdit;
use LTTech\EinvoiceMatbao\Encryption;
use LTTech\EinvoiceMatbao\Tests\Integration\Support\InvoiceWorkflowTestCase;
use WC_Order;

/**
 * BuyerRequestEdit::apply decides saved / cleared / unchanged / invalid. All identity numbers are fake.
 */
final class BuyerRequestEditTest extends InvoiceWorkflowTestCase {

	private const ID_OLD = '001234561234';
	private const ID_NEW = '009999995678';

	/**
	 * A pending order with a valid billing address and phone.
	 */
	private function order(): WC_Order {
		$order = $this->create_order( array() );
		$order->set_billing_address_1( 'Số 1 Đường Thử' );
		$order->set_billing_phone( '0901234567' );
		$order->save();

		return $order;
	}

	/**
	 * A stored business request.
	 *
	 * @return array{type: string, business_name: string, tax_code: string, address: string, id_encrypted: string, id_mask: string}
	 */
	private function business(): array {
		return array(
			'type'          => 'business',
			'business_name' => 'Công ty ABC',
			'tax_code'      => '0312345678',
			'address'       => '',
			'id_encrypted'  => '',
			'id_mask'       => '',
		);
	}

	/**
	 * A stored individual request.
	 *
	 * @param string $encrypted Stored ciphertext.
	 * @return array{type: string, business_name: string, tax_code: string, address: string, id_encrypted: string, id_mask: string}
	 */
	private function individual( string $encrypted = 'garbage' ): array {
		return array(
			'type'          => 'individual',
			'business_name' => '',
			'tax_code'      => '',
			'address'       => '',
			'id_encrypted'  => $encrypted,
			'id_mask'       => '********1234',
		);
	}

	private function business_form( string $name = 'Công ty ABC', string $tax = '0312345678', string $id = '' ): BuyerEditInput {
		return new BuyerEditInput( true, 'business', $name, $tax, $id );
	}

	private function individual_form( string $id = '' ): BuyerEditInput {
		return new BuyerEditInput( true, 'individual', '', '', $id );
	}

	private function apply( ?array $stored, BuyerEditInput $form, ?WC_Order $order = null ): BuyerEditResult {
		return BuyerRequestEdit::apply( $stored, $form, $order ?? $this->order(), new Encryption() );
	}

	public function test_creates_business_request(): void {
		$this->with_encryption_key();

		$result = $this->apply( null, $this->business_form() );

		$this->assertSame( 'saved', $result->outcome );
		$this->assertSame( '0312345678', $result->request['tax_code'] ?? null );
		$this->assertSame( '', $result->request['address'] ?? null );
	}

	public function test_switches_business_to_individual(): void {
		$this->with_encryption_key();

		$result = $this->apply( $this->business(), $this->individual_form( self::ID_OLD ) );

		$this->assertSame( 'saved', $result->outcome );
		$this->assertSame( '********1234', $result->request['id_mask'] ?? null );
		$this->assertSame( self::ID_OLD, ( new Encryption() )->decrypt( $result->request['id_encrypted'] ?? '' ) );
		$this->assertSame( '', $result->request['business_name'] ?? null );
		$this->assertSame( '', $result->request['tax_code'] ?? null );
	}

	public function test_blank_id_keeps_stored_ciphertext(): void {
		$this->with_encryption_key();

		$this->assertSame( 'unchanged', $this->apply( $this->individual(), $this->individual_form() )->outcome );

		$result = $this->apply( $this->individual(), $this->individual_form( self::ID_NEW ) );
		$this->assertSame( 'saved', $result->outcome );
		$this->assertSame( '********5678', $result->request['id_mask'] ?? null );
	}

	public function test_individual_without_any_id_is_invalid(): void {
		$this->with_encryption_key();

		$result = $this->apply( $this->business(), $this->individual_form() );

		$this->assertSame( 'invalid', $result->outcome );
		$this->assertSame( array( 'id_number' ), $result->error_keys );
		$this->assertNull( $result->request );
		$this->assertSame( '', $result->note );
	}

	public function test_individual_without_key_is_refused(): void {
		$result = $this->apply( null, $this->individual_form( self::ID_OLD ) );

		$this->assertSame( 'invalid', $result->outcome );
		$this->assertSame( array( 'id_encryption' ), $result->error_keys );
	}

	public function test_business_without_key_is_saved(): void {
		$this->assertSame( 'saved', $this->apply( null, $this->business_form() )->outcome );
	}

	public function test_malformed_tax_code_is_invalid(): void {
		$result = $this->apply( null, $this->business_form( 'Công ty ABC', '12' ) );

		$this->assertSame( 'invalid', $result->outcome );
		$this->assertSame( array( 'tax_code' ), $result->error_keys );
	}

	public function test_business_without_billing_email_is_invalid(): void {
		$order = $this->order();
		$order->set_billing_email( '' );
		$order->save();

		$result = $this->apply( null, $this->business_form(), $order );

		$this->assertSame( 'invalid', $result->outcome );
		$this->assertContains( 'email', $result->error_keys );
	}

	public function test_unticking_clears(): void {
		$result = $this->apply( $this->business(), new BuyerEditInput( false ) );

		$this->assertSame( 'cleared', $result->outcome );
		$this->assertStringContainsString( 'bỏ yêu cầu', $result->note );
	}

	public function test_unticking_without_request_is_unchanged(): void {
		$this->assertSame( 'unchanged', $this->apply( null, new BuyerEditInput( false ) )->outcome );
	}

	public function test_unchanged_save_writes_nothing(): void {
		$this->with_encryption_key();

		$result = $this->apply( $this->business(), $this->business_form() );

		$this->assertSame( 'unchanged', $result->outcome );
		$this->assertSame( '', $result->note );
	}

	public function test_unchanged_individual_without_key_is_unchanged(): void {
		$this->assertSame( 'unchanged', $this->apply( $this->individual(), $this->individual_form() )->outcome );
	}

	public function test_unchanged_request_with_broken_billing_is_unchanged(): void {
		$order = $this->order();
		$order->set_billing_email( '' );
		$order->save();

		$this->assertSame( 'unchanged', $this->apply( $this->business(), $this->business_form(), $order )->outcome );
	}

	public function test_ticked_without_type_is_invalid(): void {
		$result = $this->apply( null, new BuyerEditInput( true ) );

		$this->assertSame( 'invalid', $result->outcome );
		$this->assertSame( array( 'type' ), $result->error_keys );
	}

	public function test_hidden_fields_of_other_type_are_ignored(): void {
		$this->with_encryption_key();

		$this->assertSame( 'unchanged', $this->apply( $this->business(), $this->business_form( 'Công ty ABC', '0312345678', '12' ) )->outcome );
	}

	public function test_note_names_fields_without_values(): void {
		$this->with_encryption_key();

		$tax = $this->apply( $this->business(), $this->business_form( 'Công ty ABC', '0398765432' ) );
		$this->assertSame( 'saved', $tax->outcome );
		$this->assertStringContainsString( 'Mã số thuế', $tax->note );
		$this->assertStringContainsString( 'Doanh nghiệp → Doanh nghiệp', $tax->note );
		$this->assertStringNotContainsString( '0312345678', $tax->note );
		$this->assertStringNotContainsString( '0398765432', $tax->note );

		$id = $this->apply( $this->individual(), $this->individual_form( self::ID_NEW ) );
		$this->assertStringContainsString( '********5678', $id->note );
		$this->assertStringNotContainsString( self::ID_NEW, $id->note );
	}
}
