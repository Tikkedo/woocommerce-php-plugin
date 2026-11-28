<?php
// Pruebas de la lógica pura, sin WordPress: solo se simulan ABSPATH y __().

define( 'ABSPATH', __DIR__ );

function __( string $text, string $domain = 'default' ): string {
	return $text;
}

require dirname( __DIR__ ) . '/vendor/autoload.php';
require __DIR__ . '/Fakes.php';
