<?php
/**
 * Desinstalación: borra las opciones del plugin, incluidas la llave de API y el secreto del webhook.
 * Los comprobantes guardados en los pedidos se conservan: son registros tributarios de la tienda.
 *
 * @package Tikkedo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array(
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
) as $tikkedo_option ) {
	delete_option( $tikkedo_option );
}
