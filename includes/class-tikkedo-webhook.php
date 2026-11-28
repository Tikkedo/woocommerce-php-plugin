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

		$result = Tikkedo_Emitter::handle_event( $event );
		$status = 200;
		if ( 'unknown' === $result ) {
			$status = self::unknown_status( $event, time() );
			$result = 409 === $status ? 'unknown' : 'ignored';
		}
		return new WP_REST_Response( array( 'result' => $result ), $status );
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

	/** Segundos durante los que un comprobante desconocido puede ser de esta tienda y aún no estar guardado. */
	public const RECENT_WINDOW = 600;

	/**
	 * Respuesta para un evento cuyo comprobante no está en ningún pedido. Si el comprobante es reciente, puede ser
	 * de esta tienda y su webhook haber llegado antes de que se guardara la respuesta de la emisión: 409, para que
	 * Tikkedo reintente. Si no, es de otro sistema de la misma cuenta (por ejemplo, el panel): 200, para no dejarlo
	 * como entrega fallida.
	 *
	 * @param array $event Evento verificado.
	 * @param int   $now   Hora actual (Unix).
	 */
	public static function unknown_status( array $event, int $now ): int {
		// Fecha de creación del comprobante si el evento la trae; si no, la del evento.
		$created = strtotime( (string) ( $event['data']['createdAt'] ?? $event['created'] ?? '' ) );
		return false !== $created && $now - $created < self::RECENT_WINDOW ? 409 : 200;
	}

	/** Estados definitivos: un evento posterior no los devuelve a un estado intermedio. */
	public const FINAL_STATUSES = array( 'accepted', 'accepted_with_observations', 'rejected', 'invalid', 'voided' );

	/**
	 * Aplica un evento document.* a los comprobantes del pedido. Devuelve null si no hay nada que cambiar.
	 * Los eventos pueden llegar repetidos o desordenados: aplicar el mismo estado dos veces no cambia nada, un estado
	 * definitivo no retrocede a uno intermedio y un comprobante anulado (voided) no cambia más.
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
		$current = $docs[ $id ]['status'];
		if ( 'voided' === $current || ( in_array( $current, self::FINAL_STATUSES, true ) && ! in_array( $status, self::FINAL_STATUSES, true ) ) ) {
			return null;
		}
		$docs[ $id ]['status'] = $status;
		return $docs;
	}
}
