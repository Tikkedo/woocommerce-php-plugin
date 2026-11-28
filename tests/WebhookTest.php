<?php

use PHPUnit\Framework\TestCase;
use Tikkedo\Exception\SignatureVerificationException;

final class WebhookTest extends TestCase {

	private const SECRET = 'whsec_test_secret';

	private function event( string $type = 'document.accepted', string $status = 'accepted' ): string {
		return json_encode(
			array(
				'id'   => 'evt_1',
				'type' => $type,
				'data' => array( 'documentId' => 'doc-1', 'number' => 'B001-7', 'status' => $status ),
			)
		);
	}

	private function sign( string $body, string $secret = self::SECRET ): string {
		$t = time();
		return 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $body, $secret );
	}

	public function test_valid_signature_returns_event(): void {
		$body = $this->event();
		$this->assertSame( 'document.accepted', Tikkedo_Webhook::parse( $body, $this->sign( $body ), self::SECRET )['type'] );
	}

	public function test_invalid_signature_is_rejected(): void {
		$body = $this->event();
		$this->expectException( SignatureVerificationException::class );
		Tikkedo_Webhook::parse( $body, $this->sign( $body, 'whsec_other' ), self::SECRET );
	}

	public function test_missing_secret_is_rejected(): void {
		$body = $this->event();
		$this->expectException( SignatureVerificationException::class );
		Tikkedo_Webhook::parse( $body, $this->sign( $body ), '' );
	}

	public function test_apply_updates_status_once(): void {
		$docs  = array( 'doc-1' => array( 'id' => 'doc-1', 'status' => 'awaiting_summary' ) );
		$event = json_decode( $this->event(), true );

		$updated = Tikkedo_Webhook::apply( $docs, $event );
		$this->assertSame( 'accepted', $updated['doc-1']['status'] );
		$this->assertNull( Tikkedo_Webhook::apply( $updated, $event ), 'Un evento repetido no cambia nada.' );
		$this->assertNull( Tikkedo_Webhook::apply( array(), $event ), 'Comprobante de otra tienda.' );
		$this->assertNull( Tikkedo_Webhook::apply( $docs, json_decode( $this->event( 'sunat.degraded' ), true ) ) );
	}
}
