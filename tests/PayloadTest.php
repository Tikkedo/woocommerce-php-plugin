<?php

use PHPUnit\Framework\TestCase;

final class PayloadTest extends TestCase {

	private const SETTINGS = array(
		'series_factura'    => 'F001',
		'series_boleta'     => 'B001',
		'series_nc_factura' => 'FC01',
		'series_nc_boleta'  => 'BC01',
		'default_tax_code'  => '10',
	);

	public function test_factura_with_shipping_and_coupon(): void {
		// 2 polos a S/ 50 con IGV y un cupón de S/ 10: WooCommerce deja la línea en 76.27 + 13.73 de IGV.
		$order = new FakeOrder(
			array(
				new FakeLine( 'Polo', 2, 76.27, 13.73 ),
				new FakeLine( 'Envío a Lima', 1, 8.47, 1.53 ),
				new FakeLine( 'Envío gratis', 1, 0, 0 ),
			),
			array(
				'_billing_tikkedo_doc_type'     => '01',
				'_billing_tikkedo_ruc'          => '20131312955',
				'_billing_tikkedo_razon_social' => 'Comercial Andina SAC',
			),
			'PEN',
			array( 'address_1' => 'Av. Arequipa 123', 'city' => 'Lima' )
		);

		$this->assertSame(
			array(
				'documentType' => '01',
				'series'       => 'F001',
				'currency'     => 'PEN',
				'customer'     => array(
					'documentType'   => '6',
					'documentNumber' => '20131312955',
					'name'           => 'Comercial Andina SAC',
					'address'        => 'Av. Arequipa 123, Lima',
				),
				'items'        => array(
					array( 'description' => 'Polo', 'quantity' => '2', 'unitPrice' => '45', 'taxCode' => '10' ),
					array( 'description' => 'Envío a Lima', 'quantity' => '1', 'unitPrice' => '10', 'taxCode' => '10' ),
				),
			),
			Tikkedo_Payload::document( $order, self::SETTINGS )
		);
	}

	public function test_boleta_without_dni_and_untaxed_lines_use_default_tax_code(): void {
		$order = new FakeOrder( array( new FakeLine( 'Libro', 3, 100, 0 ) ), array(), 'usd', array( 'first_name' => 'Ana', 'last_name' => 'Quispe' ) );

		$payload = Tikkedo_Payload::document( $order, array( 'default_tax_code' => '20', 'issuer_ruc' => '20000000001' ) + self::SETTINGS );

		$this->assertSame( 'issuerRuc', array_key_first( $payload ), 'issuerRuc va primero cuando la cuenta tiene varias empresas.' );
		$this->assertSame( '20000000001', $payload['issuerRuc'] );
		$this->assertSame( '03', $payload['documentType'] );
		$this->assertSame( 'B001', $payload['series'] );
		$this->assertSame( 'USD', $payload['currency'] );
		$this->assertSame( array( 'documentType' => '0', 'documentNumber' => '-', 'name' => 'Ana Quispe' ), $payload['customer'] );
		$this->assertSame( array( 'description' => 'Libro', 'quantity' => '3', 'unitPrice' => '33.3333333333', 'taxCode' => '20' ), $payload['items'][0] );
	}

	public function test_unit_price_uses_the_rounded_line_total(): void {
		// Precio con IGV de S/ 50: WooCommerce guarda 42.372881 sin IGV y 7.63 de IGV.
		$items = Tikkedo_Payload::items( array( new FakeLine( 'Polo', 1, 42.372881, 7.63 ) ), '10' );

		$this->assertSame( '50', $items[0]['unitPrice'] );
	}

	public function test_customer_email_follows_the_setting(): void {
		$order = new FakeOrder( array( new FakeLine( 'Café', 1, 10, 1.8 ) ), array(), 'PEN', array( 'email' => 'ana@example.com' ) );

		$this->assertSame( 'ana@example.com', Tikkedo_Payload::document( $order, array( 'send_email' => 'yes' ) + self::SETTINGS )['customer']['email'] );
		$this->assertArrayNotHasKey( 'email', Tikkedo_Payload::document( $order, array( 'send_email' => 'no' ) + self::SETTINGS )['customer'] );

		$invalid = new FakeOrder( array( new FakeLine( 'Café', 1, 10, 1.8 ) ), array(), 'PEN', array( 'email' => 'no-es-correo' ) );
		$this->assertArrayNotHasKey( 'email', Tikkedo_Payload::document( $invalid, array( 'send_email' => 'yes' ) + self::SETTINGS )['customer'] );
	}

	public function test_boleta_with_dni(): void {
		$order = new FakeOrder( array( new FakeLine( 'Café', 1, 10, 1.8 ) ), array( '_billing_tikkedo_dni' => '12345678' ) );

		$this->assertSame(
			array( 'documentType' => '1', 'documentNumber' => '12345678', 'name' => 'Cliente' ),
			Tikkedo_Payload::document( $order, self::SETTINGS )['customer']
		);
	}

	public function test_rejects_unsupported_currency(): void {
		$this->expectException( InvalidArgumentException::class );
		Tikkedo_Payload::document( new FakeOrder( array( new FakeLine( 'X', 1, 10, 0 ) ), array(), 'CLP' ), self::SETTINGS );
	}

	public function test_rejects_negative_fee(): void {
		$this->expectException( InvalidArgumentException::class );
		Tikkedo_Payload::items( array( new FakeLine( 'Polo', 1, 10, 1.8 ), new FakeLine( 'Descuento', 1, -5, 0 ) ), '10' );
	}

	/** Impuestos redondeados en el subtotal: 1.004 + 1.004 + 10.034 son 12.04 en el pedido y 12.03 sumando líneas redondeadas. */
	public function test_rounding_cents_go_to_the_largest_line(): void {
		$lines = static fn( int $sign ) => array( new FakeLine( 'A', $sign, $sign * 0.85, $sign * 0.154 ), new FakeLine( 'B', $sign, $sign * 0.85, $sign * 0.154 ), new FakeLine( 'C', $sign * 2, $sign * 8.5, $sign * 1.534 ) );
		$price = static fn( array $payload ) => array_column( $payload['items'], 'unitPrice' );
		$order = new FakeOrder( $lines( 1 ) );
		self::assertSame( array( '1', '1', '5.02' ), $price( Tikkedo_Payload::document( $order, self::SETTINGS ) ) );
		$refund = new FakeOrder( $lines( -1 ) );
		$note   = Tikkedo_Payload::credit_note( array( 'type' => '03', 'number' => 'B001-7', 'currency' => 'PEN', 'customer' => array() ), $refund, false, self::SETTINGS );
		self::assertSame( array( '1', '1', '5.02' ), $price( $note ) );
		// Los demás casos: cuadra, o la diferencia no es de redondeo.
		foreach ( array( 12.03, 12.06, 11.0 ) as $total ) {
			$order->total = $total;
			self::assertSame( array( '1', '1', '5.015' ), $price( Tikkedo_Payload::document( $order, self::SETTINGS ) ), (string) $total );
		}
	}

	public function test_full_credit_note_reuses_invoice_items(): void {
		$invoice = array(
			'type'      => '01',
			'number'    => 'F001-12',
			'issuerRuc' => '20000000001',
			'currency' => 'PEN',
			'customer' => array( 'documentType' => '6', 'documentNumber' => '20131312955', 'name' => 'Comercial Andina SAC' ),
			'items'    => array( array( 'description' => 'Polo', 'quantity' => '2', 'unitPrice' => '45', 'taxCode' => '10' ) ),
		);

		$note = Tikkedo_Payload::credit_note( $invoice, new FakeOrder( array() ), true, self::SETTINGS );

		$this->assertSame( '20000000001', $note['issuerRuc'] );
		$this->assertSame( '07', $note['documentType'] );
		$this->assertSame( 'FC01', $note['series'] );
		$this->assertSame( array( 'documentType' => '01', 'number' => 'F001-12' ), $note['reference'] );
		$this->assertSame( '01', $note['reasonCode'] );
		$this->assertSame( $invoice['customer'], $note['customer'] );
		$this->assertSame( $invoice['items'], $note['items'] );
	}

	public function test_partial_credit_note_uses_refunded_lines(): void {
		$invoice = array(
			'type'     => '03',
			'number'   => 'B001-7',
			'currency' => 'PEN',
			'customer' => array( 'documentType' => '0', 'documentNumber' => '-', 'name' => 'Cliente' ),
			'items'    => array(),
		);
		// Los reembolsos de WooCommerce traen cantidades y montos negativos; una línea sin cantidad vale como 1.
		$refund = new FakeOrder( array( new FakeLine( 'Polo', -1, -38.14, -6.86 ), new FakeLine( 'Envío a Lima', 0, -8.47, -1.53 ) ) );

		$note = Tikkedo_Payload::credit_note( $invoice, $refund, false, self::SETTINGS );

		$this->assertSame( 'BC01', $note['series'] );
		$this->assertSame( '07', $note['reasonCode'] );
		$this->assertSame(
			array(
				array( 'description' => 'Polo', 'quantity' => '1', 'unitPrice' => '45', 'taxCode' => '10' ),
				array( 'description' => 'Envío a Lima', 'quantity' => '1', 'unitPrice' => '10', 'taxCode' => '10' ),
			),
			$note['items']
		);
	}

	public function test_partial_credit_note_without_lines_fails(): void {
		$this->expectException( InvalidArgumentException::class );
		Tikkedo_Payload::credit_note( array( 'type' => '03', 'number' => 'B001-7', 'currency' => 'PEN', 'customer' => array() ), new FakeOrder( array() ), false, self::SETTINGS );
	}
}
