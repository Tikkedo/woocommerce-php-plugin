<?php
/**
 * Comprobantes en la página del pedido (admin y "Mi cuenta"), descarga de archivos y reintento.
 *
 * @package Tikkedo
 */

defined( 'ABSPATH' ) || exit;

use Tikkedo\Exception\TikkedoException;

/**
 * Los PDF y XML se sirven a través de WordPress porque la API los entrega solo con la llave.
 */
final class Tikkedo_Order_View {

	/**
	 * Registra los hooks.
	 */
	public static function init(): void {
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( __CLASS__, 'admin' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'customer' ) );
		add_action( 'admin_post_tikkedo_file', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_nopriv_tikkedo_file', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_tikkedo_retry', array( __CLASS__, 'retry' ) );
	}

	/**
	 * Nombre del estado del comprobante.
	 *
	 * @param string $status Estado de la API.
	 */
	public static function status_label( string $status ): string {
		$labels = array(
			'pending'                    => __( 'pendiente', 'tikkedo' ),
			'awaiting_summary'           => __( 'en espera del resumen diario', 'tikkedo' ),
			'accepted'                   => __( 'aceptado', 'tikkedo' ),
			'accepted_with_observations' => __( 'aceptado con observaciones', 'tikkedo' ),
			'rejected'                   => __( 'rechazado', 'tikkedo' ),
			'invalid'                    => __( 'inválido', 'tikkedo' ),
			'voided'                     => __( 'anulado', 'tikkedo' ),
			'needs_review'               => __( 'en revisión', 'tikkedo' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Bloque en la página del pedido del admin.
	 *
	 * @param WC_Order $order Pedido.
	 */
	public static function admin( $order ): void {
		$is_factura = Tikkedo_Payload::FACTURA === Tikkedo_Payload::document_type( $order );
		echo '<div class="tikkedo-order"><h3>' . esc_html__( 'Comprobante electrónico', 'tikkedo' ) . '</h3><p>';
		if ( $is_factura ) {
			/* translators: 1: RUC, 2: razón social. */
			echo esc_html( sprintf( __( 'Factura a RUC %1$s, %2$s', 'tikkedo' ), $order->get_meta( '_billing_tikkedo_ruc' ), $order->get_meta( '_billing_tikkedo_razon_social' ) ) );
		} else {
			$dni = (string) $order->get_meta( '_billing_tikkedo_dni' );
			/* translators: %s: DNI. */
			echo esc_html( '' === $dni ? __( 'Boleta sin documento', 'tikkedo' ) : sprintf( __( 'Boleta a DNI %s', 'tikkedo' ), $dni ) );
		}
		echo '</p>';

		self::list_docs( $order, true );

		$error   = (string) $order->get_meta( Tikkedo_Emitter::ERROR );
		$pending = null === Tikkedo_Emitter::invoice( $order );
		if ( '' !== $error ) {
			echo '<p style="color:#b32d2e">' . esc_html( $error ) . '</p>';
		}
		if ( '' !== $error || $pending ) {
			$args = array(
				'action' => 'tikkedo_retry',
				'order'  => $order->get_id(),
			);
			$url  = wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'tikkedo_retry_' . $order->get_id() );
			echo '<p><a class="button" href="' . esc_url( $url ) . '">' . esc_html( $pending ? __( 'Emitir comprobante', 'tikkedo' ) : __( 'Reintentar', 'tikkedo' ) ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * Bloque en "Mi cuenta" y en la página de pedido recibido.
	 *
	 * @param WC_Order $order Pedido.
	 */
	public static function customer( $order ): void {
		$valid = array_filter( Tikkedo_Emitter::docs( $order ), static fn( $doc ) => ! in_array( $doc['status'], Tikkedo_Emitter::FAILED, true ) );
		if ( array() === $valid ) {
			return;
		}
		echo '<section class="tikkedo-order"><h2>' . esc_html__( 'Comprobante electrónico', 'tikkedo' ) . '</h2>';
		self::list_docs( $order, false );
		echo '</section>';
	}

	/**
	 * Descarga el PDF o el XML. Acceso: quien gestiona pedidos, o quien tiene la clave del pedido (la misma que usa
	 * WooCommerce en la página de pedido recibido, también para invitados).
	 */
	public static function download(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Descarga de solo lectura; la autorización es la clave del pedido o la capacidad.
		$order  = wc_get_order( absint( $_GET['order'] ?? 0 ) );
		$doc_id = sanitize_text_field( wp_unslash( $_GET['doc'] ?? '' ) );
		$file   = 'xml' === sanitize_key( wp_unslash( $_GET['file'] ?? '' ) ) ? 'xml' : 'pdf';
		$key    = sanitize_text_field( wp_unslash( $_GET['key'] ?? '' ) );
		// phpcs:enable

		$docs    = $order instanceof WC_Order ? Tikkedo_Emitter::docs( $order ) : array();
		$allowed = $order instanceof WC_Order && ( current_user_can( 'edit_shop_orders' ) || hash_equals( $order->get_order_key(), $key ) );
		if ( ! $allowed || ! isset( $docs[ $doc_id ] ) ) {
			wp_die( esc_html__( 'No tiene acceso a este comprobante.', 'tikkedo' ), '', array( 'response' => 403 ) );
		}

		try {
			$bytes = Tikkedo_Emitter::client()->documents->{$file}( $doc_id );
		} catch ( TikkedoException $e ) {
			wp_die( esc_html( $e->getMessage() ), '', array( 'response' => 502 ) );
		}

		nocache_headers();
		header( 'Content-Type: ' . ( 'pdf' === $file ? 'application/pdf' : 'application/xml' ) );
		header( 'Content-Disposition: ' . ( 'pdf' === $file ? 'inline' : 'attachment' ) . '; filename="' . sanitize_file_name( $docs[ $doc_id ]['number'] . '.' . $file ) . '"' );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Archivo binario.
		exit;
	}

	/**
	 * Reintenta la emisión desde el admin.
	 */
	public static function retry(): void {
		$order_id = absint( $_GET['order'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Se verifica en la línea siguiente.
		check_admin_referer( 'tikkedo_retry_' . $order_id );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'No tiene permiso para gestionar pedidos.', 'tikkedo' ), '', array( 'response' => 403 ) );
		}
		Tikkedo_Emitter::retry( $order_id );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Lista de comprobantes con sus enlaces.
	 *
	 * @param WC_Order $order Pedido.
	 * @param bool     $admin Si se muestra en el admin (agrega el XML y los inválidos).
	 */
	private static function list_docs( $order, bool $admin ): void {
		$names = array(
			Tikkedo_Payload::FACTURA     => __( 'Factura', 'tikkedo' ),
			Tikkedo_Payload::BOLETA      => __( 'Boleta', 'tikkedo' ),
			Tikkedo_Payload::CREDIT_NOTE => __( 'Nota de crédito', 'tikkedo' ),
		);
		$docs  = Tikkedo_Emitter::docs( $order );
		if ( ! $admin ) {
			// El cliente solo ve los comprobantes vigentes.
			$docs = array_filter( $docs, static fn( $doc ) => ! in_array( $doc['status'], Tikkedo_Emitter::FAILED, true ) );
		}
		if ( array() === $docs ) {
			return;
		}
		echo '<ul>';
		foreach ( $docs as $doc ) {
			// Un comprobante inválido no tiene PDF ni XML.
			$has_files = 'invalid' !== $doc['status'];
			echo '<li>' . esc_html( $names[ $doc['type'] ] . ' ' . $doc['number'] . ' (' . self::status_label( $doc['status'] ) . ')' );
			if ( $has_files ) {
				echo ' <a href="' . esc_url( self::file_url( $order, $doc['id'], 'pdf' ) ) . '" target="_blank" rel="noopener">PDF</a>';
				if ( $admin ) {
					echo ' · <a href="' . esc_url( self::file_url( $order, $doc['id'], 'xml' ) ) . '">XML</a>';
				}
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * URL de descarga de un archivo.
	 *
	 * @param WC_Order $order  Pedido.
	 * @param string   $doc_id Comprobante.
	 * @param string   $file   pdf o xml.
	 */
	private static function file_url( $order, string $doc_id, string $file ): string {
		return add_query_arg(
			array(
				'action' => 'tikkedo_file',
				'order'  => $order->get_id(),
				'doc'    => $doc_id,
				'file'   => $file,
				'key'    => $order->get_order_key(),
			),
			admin_url( 'admin-post.php' )
		);
	}
}
