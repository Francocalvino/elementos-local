<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * FW_Elements_Status
 * 
 * Función CORE del MVP: combina datos de centro + forecast + snapshot
 * y devuelve un objeto normalizado con estado/score.
 */
class FW_Elements_Status {

	/** @var FW_Elements_DB */
	private $db;

	/** @var FW_Elements_Forecast */
	private $forecast;

	public function __construct( FW_Elements_DB $db, FW_Elements_Forecast $forecast ) {
		$this->db = $db;
		$this->forecast = $forecast;
	}

	/**
	 * Función CORE: devuelve el estado actual de un centro.
	 * 
	 * @param int $center_id ID del centro en fw_centers
	 * @return array|WP_Error
	 */
	public function get_current_status( $center_id ) {
		$center_id = absint( $center_id );
		if ( $center_id <= 0 ) {
			return new WP_Error( 'invalid_center', 'ID de centro inválido.' );
		}

		// 1. Obtener datos del centro
		$center = $this->db->get_center_row_by_id( $center_id );
		if ( ! $center ) {
			return new WP_Error( 'center_not_found', 'Centro no encontrado.' );
		}

		// 2. Obtener forecast completo (de Open-Meteo, cacheado 10 min)
		$forecast_data = $this->forecast->get_forecast_for_center( $center );
		if ( is_wp_error( $forecast_data ) ) {
			// Si falla forecast, degradar con elegancia
			$forecast_data = array();
		}

		// 3. TODO: Obtener snapshot si existe (de fw_center_snapshot)
		// Por ahora lo dejamos vacío, lo implementamos después
		$snapshot = null;

		// 4. Combinar todo en un objeto normalizado
		$combined = $this->combine_data( $center, $forecast_data, $snapshot );

		// 5. Calcular score y estado
		$score = $this->calculate_score( $combined );
		$status_label = $this->get_status_label( $score );

		// 6. Devolver objeto final
		return array(
			'center_id'    => $center_id,
			'center_name'  => get_the_title( $center['post_id'] ?? 0 ),
			'center_slug'  => $center['source_slug'] ?? '',
			'status'       => $status_label,
			'score'        => $score,
			'data'         => $combined,
			'last_updated' => current_time( 'mysql' ),
		);
	}

	/**
	 * Combina datos de diferentes fuentes en un objeto normalizado.
	 */
	private function combine_data( $center, $forecast_data, $snapshot ) {
		$combined = array(
			// Datos del centro
			'lat'      => $center['lat'] ?? null,
			'lon'      => $center['lon'] ?? null,
			'country'  => $center['country'] ?? '',
			'region'   => $center['region'] ?? '',
			'timezone' => $center['timezone'] ?? 'Europe/Madrid',
		);

		// Extraer datos de forecast (current)
		if ( ! empty( $forecast_data['current'] ) ) {
			$current = $forecast_data['current'];
			
			$combined['temp_current']   = $current['temperature_2m'] ?? null;
			$combined['wind_current']   = $current['wind_speed_10m'] ?? null;
			$combined['wind_gusts']     = $current['wind_gusts_10m'] ?? null;
			$combined['precip_current'] = $current['precipitation'] ?? null;
			$combined['weather_code']   = $current['weather_code'] ?? null;
		}

		// TODO: Extraer datos de forecast (daily para HOY)
		// TODO: Extraer datos de snapshot (si existe)

		return $combined;
	}

	/**
	 * Calcula el "score" (0-100) según condiciones actuales.
	 * 
	 * @param array $data Datos combinados (centro + forecast + snapshot)
	 * @return int Score 0-100
	 */
	private function calculate_score( $data ) {
		// TODO: Implementar lógica de scoring
		return 0;
	}

	/**
	 * Determina el estado general: ideal / good / regular / bad
	 * 
	 * @param int $score Score calculado (0-100)
	 * @return string
	 */
	private function get_status_label( $score ) {
		// TODO: Implementar umbrales
		return 'unknown';
	}
}