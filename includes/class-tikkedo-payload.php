<?php
/**
 * Armado del cuerpo de POST /v1/documents a partir de un pedido de WooCommerce.
 *
 * Lógica pura: recibe el pedido (WC_Order o cualquier objeto con los mismos métodos) y no llama a WordPress,
 * salvo a __() para los mensajes.
 *
 * @package Tikkedo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Construye facturas, boletas y notas de crédito.
 */
final class Tikkedo_Payload {

	public const FACTURA     = '01';
	public const BOLETA      = '03';
	public const CREDIT_NOTE = '07';

	/** Monedas que acepta la API (catálogo 02). */
	public const CURRENCIES = array( 'PEN', 'USD', 'EUR' );

	/** Tipos de línea del pedido que van como ítems: productos, envío y cargos. */
	private const LINE_TYPES = array( 'line_item', 'shipping', 'fee' );

	/**
	 * Factura o boleta del pedido.
	 *
	 * @param object $order           Pedido (WC_Order).
	 * @param array  $settings        Ajustes: issuer_ruc, series_factura, series_boleta, default_tax_code, send_email.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException Si el pedido no se puede facturar.
	 */
	public static function document( $order, array $settings ): array {
		$type     = self::document_type( $order );
		$currency = strtoupper( (string) $order->get_currency() );
		if ( ! in_array( $currency, self::CURRENCIES, true ) ) {
			/* translators: %s: código de moneda del pedido. */
			throw new InvalidArgumentException( sprintf( __( 'La moneda %s no se puede facturar: use PEN, USD o EUR.', 'tikkedo' ), $currency ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Se escapa al mostrarse.
		}

		return self::issuer(
			$settings['issuer_ruc'] ?? '',
			array(
				'documentType' => $type,
				'series'       => self::FACTURA === $type ? $settings['series_factura'] : $settings['series_boleta'],
				'currency'     => $currency,
				'customer'     => self::customer( $order, ( $settings['send_email'] ?? 'yes' ) === 'yes' ),
				'items'        => self::items( $order->get_items( self::LINE_TYPES ), $settings['default_tax_code'], false, (float) $order->get_total() ),
			)
		);
	}

	/**
	 * Nota de crédito de un comprobante.
	 *
	 * Anulación total (motivo 01): los mismos ítems del comprobante. Devolución parcial (motivo 07): solo los ítems
	 * del reembolso.
	 *
	 * @param array  $invoice  Registro del comprobante guardado en el pedido (type, number, issuerRuc, currency, customer, items).
	 * @param object $refund   Reembolso (WC_Order_Refund).
	 * @param bool   $full     Si el reembolso cubre el pedido completo.
	 * @param array  $settings Ajustes: series_nc_factura, series_nc_boleta, default_tax_code.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException Si el reembolso parcial no tiene ítems.
	 */
	public static function credit_note( array $invoice, $refund, bool $full, array $settings ): array {
		$items = $full ? $invoice['items'] : self::items( $refund->get_items( self::LINE_TYPES ), $settings['default_tax_code'], true, (float) $refund->get_total() );

		return self::issuer(
			$invoice['issuerRuc'] ?? '',
			array(
				'documentType' => self::CREDIT_NOTE,
				'series'       => self::FACTURA === $invoice['type'] ? $settings['series_nc_factura'] : $settings['series_nc_boleta'],
				'currency'     => $invoice['currency'],
				'reference'    => array(
					'documentType' => $invoice['type'],
					'number'       => $invoice['number'],
				),
				'reasonCode'   => $full ? '01' : '07',
				'customer'     => $invoice['customer'],
				'items'        => $items,
			)
		);
	}

	/**
	 * Tipo de comprobante elegido en el checkout; boleta si no se eligió (por ejemplo, un pedido creado en el admin).
	 *
	 * @param object $order Pedido.
	 */
	public static function document_type( $order ): string {
		return self::FACTURA === $order->get_meta( '_billing_tikkedo_doc_type' ) ? self::FACTURA : self::BOLETA;
	}

	/**
	 * Cliente del comprobante. Con $send_email, lleva el correo de facturación: Tikkedo le envía el PDF y el XML cuando
	 * SUNAT acepta el comprobante (las boletas, cuando acepta su resumen diario).
	 *
	 * @param object $order      Pedido.
	 * @param bool   $send_email Si se incluye customer.email.
	 * @return array<string, string>
	 */
	public static function customer( $order, bool $send_email = false ): array {
		$customer = self::identity( $order );
		$email    = trim( (string) $order->get_billing_email() );
		// Un correo inválido haría fallar la emisión (422): se omite y el comprobante se emite sin envío por correo.
		if ( $send_email && strlen( $email ) <= 254 && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			$customer['email'] = $email;
		}
		return $customer;
	}

	/**
	 * Documento, nombre y dirección del cliente.
	 *
	 * @param object $order Pedido.
	 * @return array<string, string>
	 */
	private static function identity( $order ): array {
		if ( self::FACTURA === self::document_type( $order ) ) {
			$customer = array(
				'documentType'   => '6',
				'documentNumber' => (string) $order->get_meta( '_billing_tikkedo_ruc' ),
				'name'           => self::cut( (string) $order->get_meta( '_billing_tikkedo_razon_social' ) ),
			);
			$address  = implode( ', ', array_filter( array( $order->get_billing_address_1(), $order->get_billing_city() ) ) );
			if ( '' !== $address ) {
				$customer['address'] = self::cut( $address );
			}
			return $customer;
		}

		$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$name = '' === $name ? 'Cliente' : self::cut( $name );
		$dni  = (string) $order->get_meta( '_billing_tikkedo_dni' );

		// Boleta sin DNI: catálogo 06, código "0" (sin documento); la API pide un número de 1 a 15 caracteres.
		return '' === $dni
			? array(
				'documentType'   => '0',
				'documentNumber' => '-',
				'name'           => $name,
			)
			: array(
				'documentType'   => '1',
				'documentNumber' => $dni,
				'name'           => $name,
			);
	}

	/**
	 * Ítems con su precio unitario con IGV.
	 *
	 * El precio sale del total de la línea después de cupones (get_total), así que el descuento ya va restado: no
	 * se envía además en el campo discount de la API, que lo restaría dos veces.
	 *
	 * @param iterable $lines            Líneas del pedido o del reembolso (productos, envío, cargos).
	 * @param string   $default_tax_code Afectación de las líneas sin impuesto en WooCommerce: 10, 20 o 30.
	 * @param bool     $is_refund        Si las líneas son de un reembolso.
	 * @param float|null $total           Total del pedido o del reembolso (negativo); null no ajusta los céntimos.
	 * @return array<int, array<string, mixed>>
	 * @throws InvalidArgumentException Si no hay ítems con monto o hay un cargo negativo.
	 */
	public static function items( iterable $lines, string $default_tax_code, bool $is_refund = false, ?float $total = null ): array {
		$items = array();
		$lines_total = array();
		// Los reembolsos traen cantidades y montos negativos.
		$sign = $is_refund ? -1 : 1;
		foreach ( $lines as $line ) {
			$tax      = $sign * (float) $line->get_total_tax();
			// WooCommerce guarda el total sin IGV con más decimales (42.372881 + 7.63): se redondea a lo que paga el cliente.
			$gross    = round( $sign * (float) $line->get_total() + $tax, 2 );
			$quantity = $sign * (float) $line->get_quantity();
			if ( $gross <= -0.005 ) {
				throw new InvalidArgumentException( __( 'El pedido tiene un cargo negativo: la API no admite montos negativos. Use un cupón en su lugar.', 'tikkedo' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Se escapa al mostrarse.
			}
			if ( abs( $gross ) < 0.005 ) {
				// shortcut: las líneas gratis (envío gratis, producto al 100 %) se omiten; SUNAT las trata como transferencia gratuita, que la API aún no admite.
				continue;
			}
			if ( $quantity <= 0 ) {
				$quantity = 1.0; // Reembolso de un monto sin cantidad.
			}

			$lines_total[] = $gross;
			$items[]       = array(
				'description' => self::cut( (string) $line->get_name() ),
				'quantity'    => self::amount( $quantity ),
				'unitPrice'   => self::amount( $gross / $quantity ),
				'taxCode'     => abs( $tax ) >= 0.005 ? '10' : $default_tax_code,
			);
		}

		if ( array() === $items ) {
			throw new InvalidArgumentException( __( 'No hay ítems con monto para emitir el comprobante.', 'tikkedo' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Se escapa al mostrarse.
		}

		if ( null !== $total ) {
			// Con los impuestos redondeados en el subtotal, las líneas redondeadas no suman el pedido: los céntimos van a la
			// línea mayor. Una diferencia más grande que el redondeo no es nuestra (por ejemplo, otro plugin) y no se toca.
			$diff = round( $sign * $total - array_sum( $lines_total ), 2 );
			if ( 0.0 !== $diff && abs( $diff ) <= 0.005 * count( $items ) + 0.005 ) {
				$i     = array_search( max( $lines_total ), $lines_total, true );
				$gross = round( $lines_total[ $i ] + $diff, 2 );
				if ( $gross > 0 ) {
					$items[ $i ]['unitPrice'] = self::amount( $gross / (float) $items[ $i ]['quantity'] );
				}
			}
		}

		return $items;
	}

	/**
	 * Monto como texto con hasta 10 decimales, sin ceros a la derecha (formato que acepta la API).
	 *
	 * @param float $value Monto positivo.
	 */
	public static function amount( float $value ): string {
		return rtrim( rtrim( number_format( $value, 10, '.', '' ), '0' ), '.' );
	}

	/**
	 * Agrega issuerRuc al inicio del cuerpo cuando la cuenta tiene varias empresas.
	 *
	 * @param string $ruc     RUC emisor, o vacío.
	 * @param array  $payload Cuerpo.
	 * @return array<string, mixed>
	 */
	private static function issuer( string $ruc, array $payload ): array {
		return '' === $ruc ? $payload : array( 'issuerRuc' => $ruc ) + $payload;
	}

	/**
	 * Corta un texto al máximo de 500 caracteres de la API.
	 *
	 * @param string $text Texto.
	 */
	private static function cut( string $text ): string {
		return mb_substr( trim( $text ), 0, 500 );
	}
}
