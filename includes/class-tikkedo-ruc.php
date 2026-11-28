<?php
/**
 * Validación del RUC.
 *
 * @package Tikkedo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Valida un RUC peruano: 11 dígitos, prefijo admitido por la API y dígito verificador (módulo 11).
 */
final class Tikkedo_Ruc {

	private const WEIGHTS  = array( 5, 4, 3, 2, 7, 6, 5, 4, 3, 2 );
	private const PREFIXES = array( '10', '15', '16', '17', '20' );

	/**
	 * Indica si el RUC es válido.
	 *
	 * @param string $ruc RUC sin espacios.
	 */
	public static function is_valid( string $ruc ): bool {
		if ( ! preg_match( '/^\d{11}$/', $ruc ) || ! in_array( substr( $ruc, 0, 2 ), self::PREFIXES, true ) ) {
			return false;
		}

		$sum = 0;
		foreach ( self::WEIGHTS as $i => $weight ) {
			$sum += (int) $ruc[ $i ] * $weight;
		}
		// 11 - (suma mod 11); los resultados 10 y 11 se reducen a 0 y 1.
		$check = ( 11 - $sum % 11 ) % 10;

		return (int) $ruc[10] === $check;
	}
}
