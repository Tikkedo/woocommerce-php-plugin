<?php

use PHPUnit\Framework\TestCase;

final class AuditTest extends TestCase {

	public function test_key_changes_only_after_a_stored_rejection(): void {
		// Sin comprobante guardado (primer intento, timeout o error de red): misma llave.
		$this->assertSame( 'wc-abc-10-01', Tikkedo_Emitter::key( 'wc-abc-10-01', 0 ) );
		// Con uno o dos comprobantes guardados y rechazados: -r1, -r2.
		$this->assertSame( 'wc-abc-10-01-r1', Tikkedo_Emitter::key( 'wc-abc-10-01', 1 ) );
		$this->assertSame( 'wc-abc-10-07-55-r2', Tikkedo_Emitter::key( 'wc-abc-10-07-55', 2 ) );
	}

	private function event( string $status ): array {
		return array(
			'type' => 'document.' . $status,
			'data' => array( 'documentId' => 'doc-1', 'status' => $status ),
		);
	}

	public function test_final_status_does_not_go_back_to_an_intermediate_one(): void {
		$accepted = array( 'doc-1' => array( 'status' => 'accepted' ) );
		$this->assertNull( Tikkedo_Webhook::apply( $accepted, $this->event( 'needs_review' ) ) );
		$this->assertNull( Tikkedo_Webhook::apply( $accepted, $this->event( 'pending' ) ) );
		$this->assertSame( 'voided', Tikkedo_Webhook::apply( $accepted, $this->event( 'voided' ) )['doc-1']['status'] );

		$pending = array( 'doc-1' => array( 'status' => 'pending' ) );
		$this->assertSame( 'needs_review', Tikkedo_Webhook::apply( $pending, $this->event( 'needs_review' ) )['doc-1']['status'] );
		$this->assertSame( 'rejected', Tikkedo_Webhook::apply( $pending, $this->event( 'rejected' ) )['doc-1']['status'] );
	}

	public function test_voided_is_terminal(): void {
		$voided = array( 'doc-1' => array( 'status' => 'voided' ) );
		$this->assertNull( Tikkedo_Webhook::apply( $voided, $this->event( 'accepted' ) ), 'Un accepted atrasado no deshace la baja.' );
	}

	public function test_unknown_document_is_retried_only_while_recent(): void {
		$now = strtotime( '2026-11-28T15:00:00Z' );

		// Comprobante creado hace 2 minutos: puede ser de esta tienda y aún no estar guardado.
		$this->assertSame( 409, Tikkedo_Webhook::unknown_status( array( 'created' => '2026-11-28T14:58:00Z', 'data' => array( 'createdAt' => '2026-11-28T14:58:00.000Z' ) ), $now ) );
		// Creado hace 15 minutos (por ejemplo, desde el panel): se ignora con 200.
		$this->assertSame( 200, Tikkedo_Webhook::unknown_status( array( 'created' => '2026-11-28T14:59:00Z', 'data' => array( 'createdAt' => '2026-11-28T14:45:00.000Z' ) ), $now ) );
		// Sin fecha del comprobante: se usa la del evento.
		$this->assertSame( 409, Tikkedo_Webhook::unknown_status( array( 'created' => '2026-11-28T14:55:01Z' ), $now ) );
		$this->assertSame( 200, Tikkedo_Webhook::unknown_status( array( 'created' => '2026-11-28T14:40:00Z' ), $now ) );
		// Sin ninguna fecha: no se puede saber si es reciente, se ignora.
		$this->assertSame( 200, Tikkedo_Webhook::unknown_status( array(), $now ) );
	}

	public function test_series_validation(): void {
		$this->assertTrue( Tikkedo_Settings::valid_series( 'F001', 'F' ) );
		$this->assertTrue( Tikkedo_Settings::valid_series( 'BC01', 'B' ) );
		$this->assertFalse( Tikkedo_Settings::valid_series( 'B001', 'F' ), 'Una factura no usa serie B.' );
		$this->assertFalse( Tikkedo_Settings::valid_series( 'F01', 'F' ) );
		$this->assertFalse( Tikkedo_Settings::valid_series( 'F0011', 'F' ) );
		$this->assertFalse( Tikkedo_Settings::valid_series( 'F-01', 'F' ) );
	}

	public function test_uninstall_deletes_every_option(): void {
		$source = file_get_contents( dirname( __DIR__ ) . '/uninstall.php' );
		preg_match_all( "/'(tikkedo_[a-z_]+)'/", $source, $m );
		$this->assertEqualsCanonicalizing( Tikkedo_Settings::OPTIONS, $m[1] );

		$settings = file_get_contents( dirname( __DIR__ ) . '/includes/class-tikkedo-settings.php' );
		preg_match_all( "/get_option\( '(tikkedo_[a-z_]+)'/", $settings, $read );
		$this->assertEqualsCanonicalizing( Tikkedo_Settings::OPTIONS, array_unique( $read[1] ), 'Cada opción que se lee está en OPTIONS.' );
	}
}
