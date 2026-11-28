<?php

use PHPUnit\Framework\TestCase;

final class CheckoutBlocksTest extends TestCase {

	public function test_maps_block_fields_to_classic_keys(): void {
		$this->assertSame(
			array(
				'billing_tikkedo_doc_type'     => '01',
				'billing_tikkedo_dni'          => '',
				'billing_tikkedo_ruc'          => '20131312955',
				'billing_tikkedo_razon_social' => 'SUNAT',
			),
			Tikkedo_Checkout_Blocks::to_classic( array( 'tikkedo/doc_type' => '01', 'tikkedo/ruc' => ' 20131312955 ', 'tikkedo/razon_social' => 'SUNAT' ) )
		);
	}

	public function test_server_validation_checks_ruc_check_digit(): void {
		$errors = new FakeErrors();
		Tikkedo_Checkout_Blocks::validate( $errors, array( 'tikkedo/doc_type' => '01', 'tikkedo/ruc' => '20131312954', 'tikkedo/razon_social' => 'SUNAT' ) );
		$this->assertSame( array( 'tikkedo_ruc' ), array_keys( $errors->errors ) );

		$errors = new FakeErrors();
		Tikkedo_Checkout_Blocks::validate( $errors, array( 'tikkedo/doc_type' => '01', 'tikkedo/ruc' => '20131312955', 'tikkedo/razon_social' => 'SUNAT' ) );
		$this->assertSame( array(), $errors->errors );
	}

	public function test_empty_fields_are_left_to_the_required_rule(): void {
		$errors = new FakeErrors();
		Tikkedo_Checkout_Blocks::validate( $errors, array( 'tikkedo/doc_type' => '01' ) );
		$this->assertSame( array(), $errors->errors );
	}

	public function test_boleta_without_dni_is_valid_and_bad_dni_is_not(): void {
		$errors = new FakeErrors();
		Tikkedo_Checkout_Blocks::validate( $errors, array( 'tikkedo/doc_type' => '03' ) );
		$this->assertSame( array(), $errors->errors );

		Tikkedo_Checkout_Blocks::validate( $errors, array( 'tikkedo/doc_type' => '03', 'tikkedo/dni' => '123' ) );
		$this->assertSame( array( 'tikkedo_dni' ), array_keys( $errors->errors ) );
	}

	public function test_fields_ids_match_the_meta_map_and_rules_depend_on_doc_type(): void {
		$fields = array_column( Tikkedo_Checkout_Blocks::definitions(), null, 'id' );

		$this->assertSame( array_keys( Tikkedo_Checkout_Blocks::FIELDS ), array_keys( $fields ) );
		$this->assertTrue( $fields['tikkedo/doc_type']['required'] );
		$rule = $fields['tikkedo/ruc']['required']['properties']['checkout']['properties']['additional_fields']['properties']['tikkedo/doc_type'];
		$this->assertSame( array( 'const' => '01' ), $rule );
	}
}
