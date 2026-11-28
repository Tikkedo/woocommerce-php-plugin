<?php

use PHPUnit\Framework\TestCase;

final class ValidationTest extends TestCase {

	public function test_ruc_check_digit(): void {
		$this->assertTrue( Tikkedo_Ruc::is_valid( '20131312955' ) ); // SUNAT.
		$this->assertTrue( Tikkedo_Ruc::is_valid( '20100047218' ) ); // Banco de Crédito del Perú.
		$this->assertFalse( Tikkedo_Ruc::is_valid( '20131312954' ) ); // Dígito verificador incorrecto.
		$this->assertFalse( Tikkedo_Ruc::is_valid( '30131312955' ) ); // Prefijo no admitido.
		$this->assertFalse( Tikkedo_Ruc::is_valid( '2013131295' ) );
		$this->assertFalse( Tikkedo_Ruc::is_valid( '2013131295a' ) );
	}

	public function test_checkout_factura_requires_valid_ruc_and_name(): void {
		$errors = Tikkedo_Checkout::errors( array( 'billing_tikkedo_doc_type' => '01', 'billing_tikkedo_ruc' => '20123456789' ) );
		$this->assertSame( array( 'tikkedo_ruc', 'tikkedo_razon_social' ), array_keys( $errors ) );

		$this->assertSame( array(), Tikkedo_Checkout::errors( array( 'billing_tikkedo_doc_type' => '01', 'billing_tikkedo_ruc' => '20131312955', 'billing_tikkedo_razon_social' => 'SUNAT' ) ) );
	}

	public function test_checkout_boleta_dni_is_optional(): void {
		$this->assertSame( array(), Tikkedo_Checkout::errors( array( 'billing_tikkedo_doc_type' => '03' ) ) );
		$this->assertSame( array(), Tikkedo_Checkout::errors( array( 'billing_tikkedo_doc_type' => '03', 'billing_tikkedo_dni' => '12345678' ) ) );
		$this->assertArrayHasKey( 'tikkedo_dni', Tikkedo_Checkout::errors( array( 'billing_tikkedo_doc_type' => '03', 'billing_tikkedo_dni' => '1234' ) ) );
	}

	public function test_mask_hides_secret(): void {
		$this->assertSame( 'tk_test_…wxyz', Tikkedo_Settings::mask( 'tk_test_abcdefghijklmnopqrstuvwxyz' ) );
		$this->assertSame( '', Tikkedo_Settings::mask( '' ) );
	}
}
