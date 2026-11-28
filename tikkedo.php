<?php
/**
 * Plugin Name:          Tikkedo para WooCommerce
 * Plugin URI:           https://docs.tikkedo.com
 * Description:          Emite la boleta o la factura electrónica de cada pedido ante SUNAT con la API de Tikkedo.
 * Version:              0.1.0
 * Requires at least:    6.4
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.2
 * Author:               Tikkedo
 * Author URI:           https://tikkedo.com
 * License:              MIT
 * License URI:          https://opensource.org/licenses/MIT
 * Text Domain:          tikkedo
 * Domain Path:          /languages
 *
 * @package Tikkedo
 */

defined( 'ABSPATH' ) || exit;

// El zip de distribución trae vendor/ con el SDK; en una instalación con Composer, el autoload ya está cargado.
if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}

if ( ! class_exists( \Tikkedo\TikkedoClient::class ) || ! class_exists( 'Tikkedo_Emitter' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Tikkedo para WooCommerce: falta el SDK de PHP de Tikkedo. Instale el plugin desde su zip de distribución o ejecute composer install.', 'tikkedo' ) . '</p></div>';
		}
	);
	return;
}

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			// Los campos de boleta o factura solo existen en el checkout clásico.
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, false );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		load_plugin_textdomain( 'tikkedo', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
		Tikkedo_Settings::init();
		Tikkedo_Checkout::init();
		Tikkedo_Emitter::init();
		Tikkedo_Webhook::init();
		Tikkedo_Order_View::init();
	}
);
