<?php
/**
 * Campos de boleta o factura en el checkout por bloques (Additional Checkout Fields API).
 *
 * @package Tikkedo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registra los campos en la ubicación "order" del checkout por bloques, los valida en el servidor con las mismas
 * reglas del checkout clásico y copia sus valores a las metas que usa la emisión (_billing_tikkedo_*).
 */
final class Tikkedo_Checkout_Blocks {

	/** Campo del checkout por bloques => meta del pedido que lee Tikkedo_Payload. */
	public const FIELDS = array(
		'tikkedo/doc_type'     => '_billing_tikkedo_doc_type',
		'tikkedo/dni'          => '_billing_tikkedo_dni',
		'tikkedo/ruc'          => '_billing_tikkedo_ruc',
		'tikkedo/razon_social' => '_billing_tikkedo_razon_social',
	);

	/**
	 * Registra los hooks.
	 */
	public static function init(): void {
		add_action( 'woocommerce_init', array( __CLASS__, 'register' ) );
		add_action( 'woocommerce_blocks_validate_location_order_fields', array( __CLASS__, 'validate' ), 10, 2 );
		add_action( 'woocommerce_set_additional_field_value', array( __CLASS__, 'copy_to_order' ), 10, 4 );
	}

	/**
	 * Registra los campos. Las reglas condicionales (required y hidden) existen desde WooCommerce 9.8.
	 */
	public static function register(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		foreach ( self::definitions() as $field ) {
			woocommerce_register_additional_checkout_field( $field );
		}
	}

	/**
	 * Definición de los campos. El RUC y la razón social solo se muestran (y se exigen) para factura; el DNI, solo
	 * para boleta.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function definitions(): array {
		$is_factura = self::doc_type_rule( array( 'const' => Tikkedo_Payload::FACTURA ) );
		$is_boleta  = self::doc_type_rule( array( 'not' => array( 'const' => Tikkedo_Payload::FACTURA ) ) );

		return array(
			array(
				'id'       => 'tikkedo/doc_type',
				'label'    => __( 'Comprobante', 'tikkedo' ),
				'location' => 'order',
				'type'     => 'select',
				'required' => true,
				'options'  => array(
					array(
						'value' => Tikkedo_Payload::BOLETA,
						'label' => __( 'Boleta', 'tikkedo' ),
					),
					array(
						'value' => Tikkedo_Payload::FACTURA,
						'label' => __( 'Factura', 'tikkedo' ),
					),
				),
			),
			array(
				'id'         => 'tikkedo/dni',
				'label'      => __( 'DNI', 'tikkedo' ),
				'location'   => 'order',
				'hidden'     => $is_factura,
				'attributes' => array(
					'inputmode' => 'numeric',
					'maxLength' => 8,
				),
			),
			array(
				'id'         => 'tikkedo/ruc',
				'label'      => __( 'RUC', 'tikkedo' ),
				'location'   => 'order',
				'required'   => $is_factura,
				'hidden'     => $is_boleta,
				'attributes' => array(
					'inputmode' => 'numeric',
					'maxLength' => 11,
				),
			),
			array(
				'id'       => 'tikkedo/razon_social',
				'label'    => __( 'Razón social', 'tikkedo' ),
				'location' => 'order',
				'required' => $is_factura,
				'hidden'   => $is_boleta,
			),
		);
	}

	/**
	 * Valida en el servidor con las reglas del checkout clásico (RUC con dígito verificador, DNI de 8 dígitos).
	 *
	 * @param WP_Error $errors Errores del checkout.
	 * @param array    $fields Valores de los campos de la ubicación "order", sin sanitizar.
	 */
	public static function validate( $errors, $fields ): void {
		$data = self::to_classic( (array) $fields );
		foreach ( Tikkedo_Checkout::errors( $data ) as $code => $message ) {
			// Un campo vacío lo rechaza WooCommerce por la regla "required". Aquí solo se valida el formato, porque esta
			// acción también corre en las actualizaciones parciales (PUT) mientras el cliente llena el formulario.
			if ( '' !== $data[ 'billing_' . $code ] ) {
				$errors->add( $code, $message );
			}
		}
	}

	/**
	 * Copia el valor de un campo al pedido, en la misma meta que guarda el checkout clásico.
	 *
	 * @param string $key       Campo.
	 * @param mixed  $value     Valor sanitizado.
	 * @param string $group     Grupo (other).
	 * @param object $wc_object Pedido o cliente.
	 */
	public static function copy_to_order( $key, $value, $group, $wc_object ): void {
		if ( $wc_object instanceof WC_Order && isset( self::FIELDS[ $key ] ) ) {
			$wc_object->update_meta_data( self::FIELDS[ $key ], trim( (string) $value ) );
		}
	}

	/**
	 * Convierte los campos del checkout por bloques a las claves del checkout clásico.
	 *
	 * @param array $fields Valores por id de campo.
	 * @return array<string, string>
	 */
	public static function to_classic( array $fields ): array {
		$data = array();
		foreach ( self::FIELDS as $id => $meta ) {
			$data[ ltrim( $meta, '_' ) ] = trim( (string) ( $fields[ $id ] ?? '' ) );
		}
		return $data;
	}

	/**
	 * Regla condicional (JSON Schema) sobre el tipo de comprobante elegido.
	 *
	 * @param array $condition Condición sobre el valor de tikkedo/doc_type.
	 * @return array<string, mixed>
	 */
	private static function doc_type_rule( array $condition ): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'checkout' => array(
					'properties' => array(
						'additional_fields' => array(
							'properties' => array(
								'tikkedo/doc_type' => $condition,
							),
						),
					),
				),
			),
		);
	}
}
