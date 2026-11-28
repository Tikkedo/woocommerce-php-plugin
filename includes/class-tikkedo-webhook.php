<?php
/**
 * Endpoint de webhooks: POST /wp-json/tikkedo/v1/webhook.
 *
 * @package Tikkedo
 */

defined( 'ABSPATH' ) || exit;

use Tikkedo\Exception\SignatureVerificationException;
use Tikkedo\Webhook;

/**
 * Verifica la firma con el SDK y actualiza el estado del comprobante en el pedido.
 */
final class Tikkedo_Webhook {

	/**
	 * Registra los hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * Registra la ruta. Es pública: la autenticación es la firma HMAC del cuerpo.
	 */
	public static function register_route(): void {
		register_rest_route(
			'tikkedo/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Atiende una entrega.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response
	 */
	public static function handle( $request ) {
		try {
			$event = self::parse( $request->get_body(), $request->get_header( 'x_tikkedo_signature' ), Tikkedo_Settings::get()['webhook_secret'] );
		} catch ( SignatureVerificationException $e ) {
			return new WP_REST_Response( array( 'error' => $e->getMessage() ), 400 );
		}

		// 200 también si el comprobante no es de esta tienda: así Tikkedo no reintenta.
		return new WP_REST_Response(
			array(
				'received' => true,
				'updated'  => Tikkedo_Emitter::handle_event( $event ),
			),
			200
		);
	}

	/**
	 * Verifica la firma y devuelve el evento.
	 *
	 * @param string      $body      Cuerpo crudo.
	 * @param string|null $signature Cabecera X-Tikkedo-Signature.
	 * @param string      $secret    Secreto del endpoint (whsec_…).
	 * @return array<string, mixed>
	 * @throws SignatureVerificationException Si la firma no es válida o falta el secreto.
	 */
	public static function parse( string $body, ?string $signature, string $secret ): array {
		if ( '' === $secret ) {
			throw new SignatureVerificationException( 'El secreto del webhook no está configurado en WooCommerce > Ajustes > Tikkedo.' );
		}
		return Webhook::constructEvent( $body, $signature, $secret );
	}

	/**
	 * Aplica un evento document.* a los comprobantes del pedido. Devuelve null si no hay nada que cambiar.
	 * Los eventos pueden llegar repetidos o desordenados: aplicar el mismo estado dos veces no cambia nada.
	 *
	 * @param array $docs  Comprobantes del pedido (meta _tikkedo_docs).
	 * @param array $event Evento verificado.
	 * @return array|null
	 */
	public static function apply( array $docs, array $event ): ?array {
		$id     = (string) ( $event['data']['documentId'] ?? '' );
		$status = (string) ( $event['data']['status'] ?? '' );
		if ( 0 !== strpos( (string) ( $event['type'] ?? '' ), 'document.' ) || ! isset( $docs[ $id ] ) || '' === $status || $docs[ $id ]['status'] === $status ) {
			return null;
		}
		$docs[ $id ]['status'] = $status;
		return $docs;
	}
}
