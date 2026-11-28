<?php
/**
 * Pestaña WooCommerce > Ajustes > Tikkedo.
 *
 * @package Tikkedo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ajustes del plugin. Cada campo se guarda como una opción de WordPress con su id.
 */
final class Tikkedo_Settings {

	private const TAB = 'tikkedo';

	/** Campos que nunca se vuelven a mostrar completos. */
	private const SECRETS = array( 'tikkedo_api_key', 'tikkedo_webhook_secret' );

	/** Serie => letra con la que debe empezar (facturas y sus notas: F; boletas y sus notas: B). */
	public const SERIES = array(
		'tikkedo_series_factura'    => 'F',
		'tikkedo_series_nc_factura' => 'F',
		'tikkedo_series_boleta'     => 'B',
		'tikkedo_series_nc_boleta'  => 'B',
	);

	/** Todas las opciones del plugin (uninstall.php las borra). */
	public const OPTIONS = array(
		'tikkedo_api_key',
		'tikkedo_webhook_secret',
		'tikkedo_issuer_ruc',
		'tikkedo_emit_on',
		'tikkedo_send_email',
		'tikkedo_series_boleta',
		'tikkedo_series_factura',
		'tikkedo_series_nc_boleta',
		'tikkedo_series_nc_factura',
		'tikkedo_default_tax_code',
	);

	/**
	 * Registra los hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_settings_tabs_array', array( __CLASS__, 'add_tab' ), 50 );
		add_action( 'woocommerce_settings_' . self::TAB, array( __CLASS__, 'output' ) );
		add_action( 'woocommerce_update_options_' . self::TAB, array( __CLASS__, 'save' ) );
		foreach ( self::SECRETS as $id ) {
			add_filter( 'woocommerce_admin_settings_sanitize_option_' . $id, array( __CLASS__, 'keep_secret' ), 10, 2 );
		}
		foreach ( array_keys( self::SERIES ) as $id ) {
			add_filter( 'woocommerce_admin_settings_sanitize_option_' . $id, array( __CLASS__, 'sanitize_series' ), 10, 2 );
		}
		add_filter( 'woocommerce_admin_settings_sanitize_option_tikkedo_issuer_ruc', array( __CLASS__, 'sanitize_issuer_ruc' ), 10, 2 );
	}

	/**
	 * Normaliza la serie (mayúsculas). Si no es válida, avisa y conserva la guardada.
	 *
	 * @param mixed $value  Valor sanitizado por WooCommerce.
	 * @param array $option Definición del campo.
	 */
	public static function sanitize_series( $value, $option ): string {
		$series = strtoupper( trim( (string) $value ) );
		if ( self::valid_series( $series, self::SERIES[ $option['id'] ] ) ) {
			return $series;
		}
		/* translators: 1: serie ingresada, 2: letra inicial. */
		WC_Admin_Settings::add_error( sprintf( __( 'La serie "%1$s" no es válida: deben ser 4 caracteres, empezando con %2$s y seguidos de 3 letras o dígitos. Se conservó la anterior.', 'tikkedo' ), $series, self::SERIES[ $option['id'] ] ) );
		return (string) get_option( $option['id'], $option['default'] ?? '' );
	}

	/**
	 * Valida el RUC emisor (opcional). Si no es válido, avisa y conserva el guardado.
	 *
	 * @param mixed $value  Valor sanitizado por WooCommerce.
	 * @param array $option Definición del campo.
	 */
	public static function sanitize_issuer_ruc( $value, $option ): string {
		$ruc = trim( (string) $value );
		if ( '' === $ruc || Tikkedo_Ruc::is_valid( $ruc ) ) {
			return $ruc;
		}
		/* translators: %s: RUC ingresado. */
		WC_Admin_Settings::add_error( sprintf( __( 'El RUC emisor "%s" no es válido. Se conservó el anterior.', 'tikkedo' ), $ruc ) );
		return (string) get_option( $option['id'], '' );
	}

	/**
	 * Serie válida para la API: 4 caracteres, la letra inicial indicada y 3 letras o dígitos.
	 *
	 * @param string $series Serie en mayúsculas.
	 * @param string $prefix F o B.
	 */
	public static function valid_series( string $series, string $prefix ): bool {
		return 1 === preg_match( '/^' . $prefix . '[A-Z0-9]{3}$/', $series );
	}

	/**
	 * Valores vigentes, con sus valores por defecto.
	 *
	 * @return array<string, string>
	 */
	public static function get(): array {
		return array(
			'api_key'           => (string) get_option( 'tikkedo_api_key', '' ),
			'issuer_ruc'        => (string) get_option( 'tikkedo_issuer_ruc', '' ),
			'series_factura'    => (string) get_option( 'tikkedo_series_factura', 'F001' ),
			'series_boleta'     => (string) get_option( 'tikkedo_series_boleta', 'B001' ),
			'series_nc_factura' => (string) get_option( 'tikkedo_series_nc_factura', 'FC01' ),
			'series_nc_boleta'  => (string) get_option( 'tikkedo_series_nc_boleta', 'BC01' ),
			'emit_on'           => (string) get_option( 'tikkedo_emit_on', 'completed' ),
			'default_tax_code'  => (string) get_option( 'tikkedo_default_tax_code', '10' ),
			'send_email'        => (string) get_option( 'tikkedo_send_email', 'yes' ),
			'webhook_secret'    => (string) get_option( 'tikkedo_webhook_secret', '' ),
		);
	}

	/**
	 * Agrega la pestaña.
	 *
	 * @param array $tabs Pestañas de WooCommerce.
	 * @return array
	 */
	public static function add_tab( array $tabs ): array {
		$tabs[ self::TAB ] = __( 'Tikkedo', 'tikkedo' );
		return $tabs;
	}

	/**
	 * Muestra los campos.
	 */
	public static function output(): void {
		woocommerce_admin_fields( self::fields() );
	}

	/**
	 * Guarda los campos (WooCommerce ya verificó el nonce y la capacidad manage_woocommerce).
	 */
	public static function save(): void {
		woocommerce_update_options( self::fields() );
	}

	/**
	 * Si el campo secreto llega vacío, conserva el valor guardado.
	 *
	 * @param mixed $value  Valor sanitizado.
	 * @param array $option Definición del campo.
	 * @return string
	 */
	public static function keep_secret( $value, $option ): string {
		$value = trim( (string) $value );
		return '' === $value ? (string) get_option( $option['id'], '' ) : $value;
	}

	/**
	 * Muestra solo el prefijo y los últimos 4 caracteres de un secreto.
	 *
	 * @param string $secret Secreto guardado.
	 */
	public static function mask( string $secret ): string {
		if ( '' === $secret ) {
			return '';
		}
		$prefix = preg_match( '/^(tk_(?:test|live)_|whsec_)/', $secret, $m ) ? $m[1] : '';
		return $prefix . '…' . substr( $secret, -4 );
	}

	/**
	 * Definición de los campos.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function fields(): array {
		$series_help = __( 'Cuatro caracteres. Facturas y sus notas empiezan con F; boletas y sus notas, con B.', 'tikkedo' );
		$secret_help = __( 'Por seguridad no se muestra el valor guardado. Déjelo vacío para conservarlo.', 'tikkedo' );
		$saved       = self::get();

		return array(
			array(
				'type'  => 'title',
				'id'    => 'tikkedo_section',
				'title' => __( 'Facturación electrónica con Tikkedo', 'tikkedo' ),
				'desc'  => __( 'Emite la boleta o la factura de cada pedido ante SUNAT.', 'tikkedo' ),
			),
			array(
				'type'        => 'password',
				'id'          => 'tikkedo_api_key',
				'title'       => __( 'Llave de API', 'tikkedo' ),
				'desc'        => __( 'tk_test_… (sandbox) o tk_live_… (producción).', 'tikkedo' ) . ' ' . $secret_help,
				'value'       => '',
				'placeholder' => self::mask( $saved['api_key'] ),
				'autoload'    => false,
			),
			array(
				'type'  => 'text',
				'id'    => 'tikkedo_issuer_ruc',
				'title' => __( 'RUC emisor', 'tikkedo' ),
				'desc'  => __( 'Solo si su cuenta de Tikkedo tiene varias empresas: el RUC con el que se emiten los comprobantes de esta tienda.', 'tikkedo' ),
			),
			array(
				'type'    => 'select',
				'id'      => 'tikkedo_emit_on',
				'title'   => __( 'Emitir el comprobante', 'tikkedo' ),
				'default' => 'completed',
				'options' => array(
					'completed'  => __( 'Cuando el pedido pasa a "Completado"', 'tikkedo' ),
					'processing' => __( 'Cuando el pedido pasa a "Procesando"', 'tikkedo' ),
				),
			),
			array(
				'type'     => 'checkbox',
				'id'       => 'tikkedo_send_email',
				'title'    => __( 'Correo al cliente', 'tikkedo' ),
				'desc'     => __( 'Enviar el comprobante al correo del cliente', 'tikkedo' ),
				'desc_tip' => __( 'Tikkedo envía el PDF y el XML al correo de facturación del pedido cuando SUNAT acepta el comprobante.', 'tikkedo' ),
				'default'  => 'yes',
			),
			array(
				'type'    => 'text',
				'id'      => 'tikkedo_series_boleta',
				'title'   => __( 'Serie de boletas', 'tikkedo' ),
				'default' => 'B001',
				'desc'    => $series_help,
			),
			array(
				'type'    => 'text',
				'id'      => 'tikkedo_series_factura',
				'title'   => __( 'Serie de facturas', 'tikkedo' ),
				'default' => 'F001',
			),
			array(
				'type'    => 'text',
				'id'      => 'tikkedo_series_nc_boleta',
				'title'   => __( 'Serie de notas de crédito de boletas', 'tikkedo' ),
				'default' => 'BC01',
				'desc'    => __( 'Use una serie distinta de la del comprobante para no dejar huecos en su numeración.', 'tikkedo' ),
			),
			array(
				'type'    => 'text',
				'id'      => 'tikkedo_series_nc_factura',
				'title'   => __( 'Serie de notas de crédito de facturas', 'tikkedo' ),
				'default' => 'FC01',
			),
			array(
				'type'    => 'select',
				'id'      => 'tikkedo_default_tax_code',
				'title'   => __( 'Afectación de las líneas sin impuesto', 'tikkedo' ),
				'desc'    => __( 'Para las líneas en las que WooCommerce no calculó impuesto. "Gravado" trata el precio como precio con IGV.', 'tikkedo' ),
				'default' => '10',
				'options' => array(
					'10' => __( 'Gravado (el precio incluye IGV)', 'tikkedo' ),
					'20' => __( 'Exonerado', 'tikkedo' ),
					'30' => __( 'Inafecto', 'tikkedo' ),
				),
			),
			array(
				'type'        => 'password',
				'id'          => 'tikkedo_webhook_secret',
				'title'       => __( 'Secreto del webhook', 'tikkedo' ),
				/* translators: %s: URL del endpoint del webhook. */
				'desc'        => sprintf( __( 'whsec_… Registre esta URL como endpoint en Tikkedo: %s', 'tikkedo' ), '<code>' . esc_html( rest_url( 'tikkedo/v1/webhook' ) ) . '</code>' ) . ' ' . $secret_help,
				'value'       => '',
				'placeholder' => self::mask( $saved['webhook_secret'] ),
				'autoload'    => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'tikkedo_section',
			),
		);
	}
}
