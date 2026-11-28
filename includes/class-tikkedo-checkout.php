<?php
/**
 * Campos de boleta o factura en el checkout clásico.
 *
 * @package Tikkedo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Los campos van en el grupo de facturación: WooCommerce los muestra, los sanitiza y los guarda en el pedido como
 * _billing_tikkedo_doc_type, _billing_tikkedo_ruc, _billing_tikkedo_razon_social y _billing_tikkedo_dni.
 */
final class Tikkedo_Checkout {

	/**
	 * Registra los hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'fields' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate' ), 10, 2 );
	}

	/**
	 * Agrega los campos.
	 *
	 * @param array $fields Campos del checkout.
	 * @return array
	 */
	public static function fields( array $fields ): array {
		$fields['billing']['billing_tikkedo_doc_type']     = array(
			'type'     => 'select',
			'label'    => __( 'Comprobante', 'tikkedo' ),
			'required' => true,
			'options'  => array(
				Tikkedo_Payload::BOLETA  => __( 'Boleta', 'tikkedo' ),
				Tikkedo_Payload::FACTURA => __( 'Factura', 'tikkedo' ),
			),
			'default'  => Tikkedo_Payload::BOLETA,
			'priority' => 200,
		);
		$fields['billing']['billing_tikkedo_dni']          = array(
			'label'             => __( 'DNI (opcional, solo boleta)', 'tikkedo' ),
			'required'          => false,
			'priority'          => 210,
			'custom_attributes' => array(
				'inputmode' => 'numeric',
				'maxlength' => '8',
			),
		);
		$fields['billing']['billing_tikkedo_ruc']          = array(
			'label'             => __( 'RUC (solo factura)', 'tikkedo' ),
			'required'          => false,
			'priority'          => 220,
			'custom_attributes' => array(
				'inputmode' => 'numeric',
				'maxlength' => '11',
			),
		);
		$fields['billing']['billing_tikkedo_razon_social'] = array(
			'label'    => __( 'Razón social (solo factura)', 'tikkedo' ),
			'required' => false,
			'priority' => 230,
		);
		return $fields;
	}

	/**
	 * Valida los datos según el comprobante elegido.
	 *
	 * @param array    $data   Datos ya sanitizados por WooCommerce.
	 * @param WP_Error $errors Errores del checkout.
	 */
	public static function validate( array $data, $errors ): void {
		foreach ( self::errors( $data ) as $code => $message ) {
			$errors->add( $code, $message );
		}
	}

	/**
	 * Errores de validación (lógica pura). Los campos del otro tipo de comprobante se ignoran al emitir.
	 *
	 * @param array $data Datos del checkout.
	 * @return array<string, string>
	 */
	public static function errors( array $data ): array {
		$errors = array();
		if ( Tikkedo_Payload::FACTURA === ( $data['billing_tikkedo_doc_type'] ?? '' ) ) {
			if ( ! Tikkedo_Ruc::is_valid( (string) ( $data['billing_tikkedo_ruc'] ?? '' ) ) ) {
				$errors['tikkedo_ruc'] = __( 'El RUC no es válido: debe tener 11 dígitos y un dígito verificador correcto.', 'tikkedo' );
			}
			if ( '' === trim( (string) ( $data['billing_tikkedo_razon_social'] ?? '' ) ) ) {
				$errors['tikkedo_razon_social'] = __( 'Ingrese la razón social para emitir la factura.', 'tikkedo' );
			}
			return $errors;
		}

		// Boleta: la documentación de la API no fija un monto a partir del cual el DNI sea obligatorio.
		$dni = (string) ( $data['billing_tikkedo_dni'] ?? '' );
		if ( '' !== $dni && ! preg_match( '/^\d{8}$/', $dni ) ) {
			$errors['tikkedo_dni'] = __( 'El DNI debe tener 8 dígitos.', 'tikkedo' );
		}
		return $errors;
	}
}
