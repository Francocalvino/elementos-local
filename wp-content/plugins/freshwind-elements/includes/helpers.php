<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Fuerza IPv4 en requests salientes (útil en algunos hostings con IPv6 problemático).
 */
add_filter( 'http_api_curl', function( $handle ) {
	if ( is_resource( $handle ) ) {
		// CURLOPT_IPRESOLVE = 113; CURL_IPRESOLVE_V4 = 1
		curl_setopt( $handle, 113, 1 );
	}
	return $handle;
}, 10, 1 );


/**
 * Logger simple para FreshWind Elements
 * 
 * @param string $message Mensaje a loggear
 * @param string $level Nivel: 'info', 'error', 'debug'
 * @param array $context Contexto adicional
 */
function fwe_log( $message, $level = 'info', $context = array() ) {
	// Solo loggear si WP_DEBUG está activo
	if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
		return;
	}
	
	$prefix = '[FWE ' . strtoupper( $level ) . ']';
	
	// Si hay contexto, añadirlo
	if ( ! empty( $context ) ) {
		$message .= ' | Context: ' . print_r( $context, true );
	}
	
	error_log( $prefix . ' ' . $message );
}

/**
 * Helper para logging de errores
 */
function fwe_log_error( $message, $context = array() ) {
	fwe_log( $message, 'error', $context );
}

/**
 * Helper para logging de debug
 */
function fwe_log_debug( $message, $context = array() ) {
	fwe_log( $message, 'debug', $context );
}