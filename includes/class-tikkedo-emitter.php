<?php
/**
 * Emisión de comprobantes y notas de crédito, y su registro en el pedido.
 *
 * @package Tikkedo
 */

defined( 'ABSPATH' ) || exit;

use Tikkedo\Exception\TikkedoException;
use Tikkedo\TikkedoClient;

/**
 * Cada comprobante emitido se guarda en la meta _tikkedo_docs del pedido (arreglo indexado por el id del
 * comprobante) y su id, además, en _tikkedo_doc_id, para encontrar el pedido cuando llega un webhook.
 */
final class Tikkedo_Emitter {

	public const DOCS    = '_tikkedo_docs';
	public const DOC_ID  = '_tikkedo_doc_id';
	public const ERROR   = '_tikkedo_error';
	public const ATTEMPT = '_tikkedo_attempt';

	/** Estados finales en los que el comprobante no vale y se puede emitir otro. */
	public const FAILED = array( 'rejected', 'invalid' );

	private const GROUP = 'tikkedo';

	/**
	 * Registra los hooks.
	 */
	public static function init(): void {
		$status = 'processing' === Tikkedo_Settings::get()['emit_on'] ? 'processing' : 'completed';
		add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'enqueue' ) );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'enqueue_credit_note' ), 10, 2 );
		add_action( 'tikkedo_emit_order', array( __CLASS__, 'emit' ) );
		add_action( 'tikkedo_emit_credit_note', array( __CLASS__, 'emit_credit_note' ), 10, 2 );
	}

	/**
	 * Encola la emisión con Action Scheduler (incluido en WooCommerce), para no demorar el cambio de estado
	 * mientras se espera la respuesta de SUNAT.
	 *
	 * @param int $order_id Pedido.
	 */
	public static function enqueue( $order_id ): void {
		as_enqueue_async_action( 'tikkedo_emit_order', array( (int) $order_id ), self::GROUP );
	}

	/**
	 * Encola la nota de crédito de un reembolso.
	 *
	 * @param int $order_id  Pedido.
	 * @param int $refund_id Reembolso.
	 */
	public static function enqueue_credit_note( $order_id, $refund_id ): void {
		as_enqueue_async_action( 'tikkedo_emit_credit_note', array( (int) $order_id, (int) $refund_id ), self::GROUP );
	}

	/**
	 * Cliente de la API. La URL base se puede cambiar con la constante TIKKEDO_BASE_URL (por ejemplo, en pruebas).
	 */
	public static function client(): TikkedoClient {
		return new TikkedoClient(
			array(
				'api_key'  => Tikkedo_Settings::get()['api_key'],
				'base_url' => defined( 'TIKKEDO_BASE_URL' ) ? TIKKEDO_BASE_URL : TikkedoClient::DEFAULT_BASE_URL,
			)
		);
	}

	/**
	 * Comprobantes emitidos para el pedido.
	 *
	 * @param WC_Order $order Pedido.
	 * @return array<string, array<string, mixed>>
	 */
	public static function docs( $order ): array {
		$docs = $order->get_meta( self::DOCS );
		return is_array( $docs ) ? $docs : array();
	}

	/**
	 * La factura o boleta vigente del pedido (la última emitida), o null.
	 *
	 * @param WC_Order $order Pedido.
	 */
	public static function invoice( $order ): ?array {
		$invoice = null;
		foreach ( self::docs( $order ) as $doc ) {
			if ( Tikkedo_Payload::CREDIT_NOTE !== $doc['type'] ) {
				$invoice = $doc;
			}
		}
		return $invoice;
	}

	/**
	 * Emite la factura o boleta del pedido, si aún no la tiene.
	 *
	 * @param int  $order_id Pedido.
	 * @param bool $reissue  Si el comprobante anterior fue rechazado o inválido, emite uno nuevo (con otra llave).
	 */
	public static function emit( $order_id, bool $reissue = false ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return;
		}

		$attempt = (int) $order->get_meta( self::ATTEMPT );
		$invoice = self::invoice( $order );
		if ( null !== $invoice ) {
			if ( ! $reissue || ! in_array( $invoice['status'], self::FAILED, true ) ) {
				return;
			}
			++$attempt;
			$order->update_meta_data( self::ATTEMPT, $attempt );
		}

		$settings = Tikkedo_Settings::get();
		try {
			$payload = Tikkedo_Payload::document( $order, $settings );
		} catch ( InvalidArgumentException $e ) {
			self::fail( $order, $e->getMessage() );
			return;
		}

		$key = self::key( $order, $payload['documentType'] ) . ( $attempt > 0 ? '-r' . $attempt : '' );
		self::issue( $order, $payload, $key, null );
	}

	/**
	 * Emite la nota de crédito de un reembolso: motivo 01 si devuelve el pedido completo, 07 si es parcial.
	 *
	 * @param int $order_id  Pedido.
	 * @param int $refund_id Reembolso.
	 */
	public static function emit_credit_note( $order_id, $refund_id ): void {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof WC_Order || ! $refund instanceof WC_Order_Refund ) {
			return;
		}

		$invoice = self::invoice( $order );
		$notes   = array_filter( self::docs( $order ), static fn( $doc ) => Tikkedo_Payload::CREDIT_NOTE === $doc['type'] );
		if ( in_array( (int) $refund_id, array_column( $notes, 'refund_id' ), true ) ) {
			return;
		}
		if ( null === $invoice || in_array( $invoice['status'], self::FAILED, true ) ) {
			/* translators: %d: id del reembolso. */
			$order->add_order_note( sprintf( __( 'Tikkedo: no se emitió la nota de crédito del reembolso %d porque el pedido no tiene un comprobante vigente.', 'tikkedo' ), $refund_id ) );
			return;
		}

		$full = array() === $notes && abs( (float) $refund->get_amount() ) >= (float) $order->get_total() - 0.005;
		try {
			$payload = Tikkedo_Payload::credit_note( $invoice, $refund, $full, Tikkedo_Settings::get() );
		} catch ( InvalidArgumentException $e ) {
			/* translators: %s: motivo. */
			self::fail( $order, sprintf( __( 'Nota de crédito: %s Indique los ítems reembolsados o emítala desde el panel de Tikkedo.', 'tikkedo' ), $e->getMessage() ) );
			return;
		}

		self::issue( $order, $payload, self::key( $order, Tikkedo_Payload::CREDIT_NOTE ) . '-' . (int) $refund_id, (int) $refund_id );
	}

	/**
	 * Reintento desde la página del pedido: el comprobante y las notas de crédito que falten.
	 *
	 * @param int $order_id Pedido.
	 */
	public static function retry( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		// Si algo vuelve a fallar, fail() registra el error de nuevo.
		$order->delete_meta_data( self::ERROR );
		$order->save();
		self::emit( $order_id, true );
		foreach ( $order->get_refunds() as $refund ) {
			self::emit_credit_note( $order_id, $refund->get_id() );
		}
	}

	/**
	 * Aplica un evento de webhook al pedido del comprobante. Devuelve si cambió algo.
	 *
	 * @param array $event Evento verificado.
	 */
	public static function handle_event( array $event ): bool {
		$document_id = (string) ( $event['data']['documentId'] ?? '' );
		if ( '' === $document_id ) {
			return false;
		}
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'type'       => 'shop_order',
				// meta_key/meta_value funcionan con HPOS y con el almacenamiento en posts; meta_query no en este último.
				'meta_key'   => self::DOC_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $document_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		if ( array() === $orders ) {
			return false;
		}

		$order = $orders[0];
		$docs  = Tikkedo_Webhook::apply( self::docs( $order ), $event );
		if ( null === $docs ) {
			return false;
		}
		$doc = $docs[ $document_id ];
		/* translators: 1: número del comprobante, 2: estado, 3: mensaje de SUNAT. */
		$note = sprintf( __( 'Tikkedo: el comprobante %1$s pasó a %2$s. %3$s', 'tikkedo' ), $doc['number'], Tikkedo_Order_View::status_label( $doc['status'] ), (string) ( $event['data']['sunat']['message'] ?? '' ) );
		if ( in_array( $doc['status'], self::FAILED, true ) ) {
			$order->update_meta_data( self::ERROR, $note ); // Muestra "Reintentar" en el pedido.
		}
		$order->update_meta_data( self::DOCS, $docs );
		$order->add_order_note( $note );
		$order->save();
		return true;
	}

	/**
	 * Llave de idempotencia: identifica la venta. Incluye un hash del sitio para que dos tiendas con la misma cuenta
	 * de Tikkedo no compartan llaves.
	 *
	 * @param WC_Order $order Pedido.
	 * @param string   $type  Tipo de comprobante.
	 */
	private static function key( $order, string $type ): string {
		return 'wc-' . substr( md5( home_url() ), 0, 8 ) . '-' . $order->get_id() . '-' . $type;
	}

	/**
	 * Envía el comprobante y guarda el resultado en el pedido.
	 *
	 * @param WC_Order $order     Pedido.
	 * @param array    $payload   Cuerpo de POST /v1/documents.
	 * @param string   $key       Llave de idempotencia.
	 * @param int|null $refund_id Reembolso, si es una nota de crédito.
	 */
	private static function issue( $order, array $payload, string $key, ?int $refund_id ): void {
		try {
			$doc = self::client()->documents->create( $payload, array( 'idempotency_key' => $key ) );
		} catch ( TikkedoException $e ) {
			$details = array_map(
				static fn( $d ) => ( $d['field'] ?? '' ) . ': ' . ( $d['message'] ?? '' ),
				$e->getDetails()
			);
			self::fail( $order, trim( $e->getMessage() . ' ' . implode( '; ', $details ) ) . ' [' . $e->getErrorCode() . ']' );
			return;
		}

		$docs               = self::docs( $order );
		$docs[ $doc['id'] ] = array(
			'id'        => $doc['id'],
			'type'      => $payload['documentType'],
			'number'    => $doc['number'],
			'status'    => $doc['status'],
			'links'     => $doc['links'] ?? array(),
			'issuerRuc' => $payload['issuerRuc'] ?? '',
			'currency'  => $payload['currency'],
			'customer'  => $payload['customer'],
			'items'     => $payload['items'],
			'refund_id' => $refund_id,
		);
		$order->update_meta_data( self::DOCS, $docs );
		$order->add_meta_data( self::DOC_ID, $doc['id'] );

		/* translators: 1: número del comprobante, 2: estado. */
		$note = sprintf( __( 'Tikkedo: comprobante %1$s emitido. Estado: %2$s.', 'tikkedo' ), $doc['number'], Tikkedo_Order_View::status_label( $doc['status'] ) );
		if ( in_array( $doc['status'], self::FAILED, true ) ) {
			$sunat = trim( ( $doc['sunat']['code'] ?? '' ) . ' ' . ( $doc['sunat']['message'] ?? '' ) );
			$order->update_meta_data( self::ERROR, $note . ' ' . $sunat );
			$note .= ' ' . $sunat . ' ' . __( 'Corrija los datos y use "Reintentar" para emitir un comprobante nuevo.', 'tikkedo' );
		} else {
			$order->delete_meta_data( self::ERROR );
		}
		$order->add_order_note( $note );
		$order->save();
	}

	/**
	 * Registra un error en el pedido.
	 *
	 * @param WC_Order $order   Pedido.
	 * @param string   $message Motivo.
	 */
	private static function fail( $order, string $message ): void {
		$order->update_meta_data( self::ERROR, $message );
		/* translators: %s: motivo del error. */
		$order->add_order_note( sprintf( __( 'Tikkedo: no se pudo emitir el comprobante. %s', 'tikkedo' ), $message ) );
		$order->save();
	}
}
