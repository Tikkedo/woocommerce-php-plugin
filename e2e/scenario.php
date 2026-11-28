<?php
/**
 * Escenario e2e, por fases: wp eval-file /scenario.php <setup|orders|refunds|retry|show>.
 * La llave de API y el secreto del webhook llegan por variables de entorno y nunca se imprimen.
 *
 * @package Tikkedo
 */

$phase = $args[0] ?? 'show';

/**
 * Crea un pedido con un polo, envío y, opcionalmente, un cupón.
 */
function tikkedo_e2e_order( int $qty, array $meta, bool $coupon ): WC_Order {
	$product = wc_get_product( wc_get_product_id_by_sku( 'POLO-1' ) );
	$order   = wc_create_order();
	$order->add_product( $product, $qty );
	$order->set_billing_first_name( 'Ana' );
	$order->set_billing_last_name( 'Quispe' );
	$order->set_billing_email( 'ana@example.com' );
	$order->set_billing_address_1( 'Av. Arequipa 123' );
	$order->set_billing_city( 'Lima' );
	$order->set_billing_country( 'PE' );
	$shipping = new WC_Order_Item_Shipping();
	$shipping->set_method_title( 'Envío a Lima' );
	$shipping->set_total( '8.47' );
	$order->add_item( $shipping );
	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
	$order->calculate_totals();
	if ( $coupon ) {
		$order->apply_coupon( 'desc10' );
	}
	$order->save();
	$order->update_status( 'completed' );
	return $order;
}

switch ( $phase ) {
	case 'setup':
		update_option( 'woocommerce_currency', 'PEN' );
		update_option( 'woocommerce_default_country', 'PE:LIM' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_based_on', 'base' );
		update_option( 'tikkedo_api_key', getenv( 'TIKKEDO_API_KEY' ) );
		update_option( 'tikkedo_webhook_secret', getenv( 'TIKKEDO_WEBHOOK_SECRET' ) );
		update_option( 'tikkedo_emit_on', 'completed' );
		update_option( 'tikkedo_issuer_ruc', getenv( 'TIKKEDO_ISSUER_RUC' ) ?: '' );
		if ( ! WC_Tax::get_rates_for_tax_class( '' ) ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'PE',
					'tax_rate'          => '18.0000',
					'tax_rate_name'     => 'IGV',
					'tax_rate_shipping' => 1,
					'tax_rate_order'    => 1,
				)
			);
		}
		if ( ! wc_get_product_id_by_sku( 'POLO-1' ) ) {
			$product = new WC_Product_Simple();
			$product->set_name( 'Polo de algodón' );
			$product->set_sku( 'POLO-1' );
			$product->set_regular_price( '50' );
			$product->save();
			$coupon = new WC_Coupon();
			$coupon->set_code( 'desc10' );
			$coupon->set_discount_type( 'fixed_cart' );
			$coupon->set_amount( 10 );
			$coupon->save();
		}
		if ( ! wc_get_product_id_by_sku( 'CURSO-1' ) ) {
			// Producto virtual para el checkout por bloques: no necesita envío.
			$course = new WC_Product_Simple();
			$course->set_name( 'Curso en línea' );
			$course->set_sku( 'CURSO-1' );
			$course->set_regular_price( '118' );
			$course->set_virtual( true );
			$course->save();
		}
		update_option(
			'woocommerce_cod_settings',
			array(
				'enabled'            => 'yes',
				'title'              => 'Pago contra entrega',
				'enable_for_virtual' => 'yes',
			)
		);
		$fields = array_keys( WC()->checkout()->get_checkout_fields( 'billing' ) );
		echo wp_json_encode(
			array(
				'checkout_fields' => array_values( preg_grep( '/tikkedo/', $fields ) ),
				'block_fields'    => array_keys( Automattic\WooCommerce\Blocks\Package::container()->get( Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class )->get_fields_for_location( 'order' ) ),
				'course_id'       => wc_get_product_id_by_sku( 'CURSO-1' ),
			)
		), "\n";
		break;

	case 'orders':
		// Ids de pedido nuevos en cada corrida: con los mismos ids, la API devolvería los comprobantes de la corrida
		// anterior por la idempotencia.
		global $wpdb;
		$wpdb->query( "ALTER TABLE {$wpdb->posts} AUTO_INCREMENT = " . random_int( 1000, 9999999 ) ); // phpcs:ignore WordPress.DB
		$factura = tikkedo_e2e_order(
			2,
			array(
				'_billing_tikkedo_doc_type'     => '01',
				'_billing_tikkedo_ruc'          => '20131312955',
				'_billing_tikkedo_razon_social' => 'Comercial Andina SAC',
			),
			true
		);
		$boleta  = tikkedo_e2e_order( 1, array( '_billing_tikkedo_doc_type' => '03' ), false );
		// RUC con formato inválido para la API (el checkout lo habría rechazado): prueba el error y el reintento.
		$fallido = tikkedo_e2e_order(
			1,
			array(
				'_billing_tikkedo_doc_type'     => '01',
				'_billing_tikkedo_ruc'          => '123',
				'_billing_tikkedo_razon_social' => 'Comercial Andina SAC',
			),
			false
		);
		update_option( 'tikkedo_e2e_orders', array( $factura->get_id(), $boleta->get_id(), $fallido->get_id() ) );
		break;

	case 'retry':
		$order = wc_get_order( get_option( 'tikkedo_e2e_orders' )[2] );
		$order->update_meta_data( '_billing_tikkedo_ruc', '20131312955' );
		$order->save();
		Tikkedo_Emitter::retry( $order->get_id() );
		break;

	case 'refunds':
		list( $factura_id, $boleta_id ) = get_option( 'tikkedo_e2e_orders' );
		$factura                        = wc_get_order( $factura_id );
		wc_create_refund(
			array(
				'order_id' => $factura_id,
				'amount'   => $factura->get_total(),
				'reason'   => 'Anulación total',
			)
		);
		// Devolución parcial: solo el envío de la boleta.
		$boleta   = wc_get_order( $boleta_id );
		$shipping = current( $boleta->get_items( 'shipping' ) );
		wc_create_refund(
			array(
				'order_id'   => $boleta_id,
				'amount'     => (float) $shipping->get_total() + (float) $shipping->get_total_tax(),
				'reason'     => 'Devolución del envío',
				'line_items' => array(
					$shipping->get_id() => array(
						'qty'          => 0,
						'refund_total' => $shipping->get_total(),
						'refund_tax'   => $shipping->get_taxes()['total'],
					),
				),
			)
		);
		break;

	case 'blocks_order':
		// Pedido creado por la Store API (checkout por bloques): se marca como completado para emitir.
		$order = wc_get_order( (int) $args[1] );
		$order->update_status( 'completed' );
		update_option( 'tikkedo_e2e_orders', array_merge( get_option( 'tikkedo_e2e_orders', array() ), array( $order->get_id() ) ) );
		break;

	case 'audit_setup':
		// Pedido pendiente (sin comprobante) con un reembolso parcial del envío: el reembolso llega antes que la boleta.
		$product = wc_get_product( wc_get_product_id_by_sku( 'POLO-1' ) );
		$order   = wc_create_order();
		$order->add_product( $product, 1 );
		$order->set_billing_first_name( 'Rosa' );
		$order->set_billing_last_name( 'Huamán' );
		$order->set_billing_email( 'rosa@example.com' );
		$order->set_billing_country( 'PE' );
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Envío a Lima' );
		$shipping->set_total( '8.47' );
		$order->add_item( $shipping );
		$order->update_meta_data( '_billing_tikkedo_doc_type', '03' );
		$order->calculate_totals();
		$order->save();
		$shipping = current( $order->get_items( 'shipping' ) );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => (float) $shipping->get_total() + (float) $shipping->get_total_tax(),
				'reason'     => 'Devolución del envío',
				'line_items' => array(
					$shipping->get_id() => array(
						'qty'          => 0,
						'refund_total' => $shipping->get_total(),
						'refund_tax'   => $shipping->get_taxes()['total'],
					),
				),
			)
		);
		update_option( 'tikkedo_e2e_audit', $order->get_id() );
		break;

	case 'audit_complete':
		wc_get_order( get_option( 'tikkedo_e2e_audit' ) )->update_status( 'completed' );
		break;

	case 'audit_retry':
		Tikkedo_Emitter::retry( (int) get_option( 'tikkedo_e2e_audit' ) );
		break;

	case 'audit_show':
		$order = wc_get_order( get_option( 'tikkedo_e2e_audit' ) );
		$docs  = array_map(
			static fn( $d ) => array_intersect_key( $d, array_flip( array( 'id', 'type', 'number', 'status', 'key', 'refund_id' ) ) ),
			array_values( Tikkedo_Emitter::docs( $order ) )
		);
		// La llave sin el hash del sitio, para leerla mejor.
		foreach ( $docs as &$doc ) {
			$doc['key'] = preg_replace( '/^wc-[0-9a-f]{8}-/', 'wc-…-', $doc['key'] );
		}
		echo wp_json_encode(
			array(
				'order' => $order->get_id(),
				'error' => $order->get_meta( Tikkedo_Emitter::ERROR ),
				'docs'  => $docs,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		), "\n";
		break;

	case 'show':
		$out = array();
		foreach ( get_option( 'tikkedo_e2e_orders', array() ) as $id ) {
			$order = wc_get_order( $id );
			$docs  = array_map(
				static fn( $d ) => array_intersect_key( $d, array_flip( array( 'id', 'type', 'number', 'status', 'links', 'refund_id' ) ) ) + array( 'items' => count( $d['items'] ) ),
				array_values( Tikkedo_Emitter::docs( $order ) )
			);
			$api   = $docs ? Tikkedo_Emitter::client()->documents->retrieve( $docs[0]['id'] ) : null;
			$out[] = array(
				'order'  => $id,
				'total'  => $order->get_total(),
				// Total que calculó Tikkedo para el comprobante; debe coincidir con el del pedido.
				'api'    => $api ? $api['totals']['total'] : null,
				'key'    => $order->get_order_key(),
				'error'  => $order->get_meta( Tikkedo_Emitter::ERROR ),
				'meta'   => array_filter( array_map( static fn( $k ) => $order->get_meta( $k ), Tikkedo_Checkout_Blocks::FIELDS ) ),
				'docs'   => $docs,
				'notes'  => array_map( static fn( $n ) => $n->content, wc_get_order_notes( array( 'order_id' => $id ) ) ),
			);
		}
		echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), "\n";
		break;
}
