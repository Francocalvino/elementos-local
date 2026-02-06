<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class FW_Elements_Forecast {

	// Open-Meteo Forecast API
	const API_BASE = 'https://api.open-meteo.com/v1/forecast';

	/** @var FW_Elements_DB */
	private $db;

	public function __construct( FW_Elements_DB $db ) {
		$this->db = $db;
	}

	/**
	 * Devuelve forecast (array) para un center row (fw_centers).
	 * Cachea en transient 10 min.
	 * También guarda DAILY en fw_forecast_daily (upsert).
	 */
	public function get_forecast_for_center( array $center_row, $force = false ) {

		$center_id = isset($center_row['id']) ? absint($center_row['id']) : 0;
		$lat       = isset($center_row['lat']) ? $center_row['lat'] : null;
		$lon       = isset($center_row['lon']) ? $center_row['lon'] : null;
		$tz        = isset($center_row['timezone']) ? (string) $center_row['timezone'] : 'Europe/Madrid';

		$lat = is_string($lat) ? trim(str_replace(',', '.', $lat)) : $lat;
		$lon = is_string($lon) ? trim(str_replace(',', '.', $lon)) : $lon;

		if ( $center_id <= 0 || ! is_numeric($lat) || ! is_numeric($lon) ) {
			return new WP_Error('fwe_forecast_invalid', 'Centro sin lat/lon válidos.');
		}

		$cache_key = 'fwe_forecast_' . $center_id;
		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_array($cached) ) return $cached;
		}

		$params = array(
			'latitude'  => (float) $lat,
			'longitude' => (float) $lon,

			// Current + hourly + daily
			'current' => 'temperature_2m,wind_speed_10m,wind_gusts_10m,precipitation,weather_code',

			'hourly' => implode(',', array(
				'temperature_2m',
				'precipitation',
				'snowfall',
				'wind_speed_10m',
				'wind_gusts_10m',
				'weather_code',
			)),

			'daily' => implode(',', array(
				'temperature_2m_min',
				'temperature_2m_max',
				'precipitation_sum',
				'snowfall_sum',
				'wind_speed_10m_max',
				'weather_code',
			)),

			// Ajusta a timezone del centro si existe
			'timezone' => $tz,

			// limitamos un poco para MVP (7 días, 48h)
			'forecast_days'  => 7,
			'forecast_hours' => 48,
		);

		$url = add_query_arg( $params, self::API_BASE );

		$response = wp_remote_get( $url, array(
			'timeout' => 20,
			'headers' => array(
				'Accept'     => 'application/json',
				'User-Agent' => 'FreshWindElements/' . ( defined('FWE_VERSION') ? FWE_VERSION : 'dev' ),
			),
		) );

		if ( is_wp_error($response) ) return $response;

		$code = wp_remote_retrieve_response_code($response);
		$body = wp_remote_retrieve_body($response);

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error('fwe_forecast_http', 'HTTP '.$code.' en forecast.');
		}

		$data = json_decode($body, true);
		if ( ! is_array($data) ) {
			return new WP_Error('fwe_forecast_bad_json', 'Respuesta JSON inválida.');
		}

		// Guardar DAILY en DB (si viene bien formado)
		if ( ! empty($data['daily']['time']) && is_array($data['daily']['time']) ) {
			$this->persist_daily( $center_id, $data );
		}

		// Cache 10 min
		set_transient( $cache_key, $data, 10 * MINUTE_IN_SECONDS );

		return $data;
	}

	/**
	 * Comprueba si un centro tiene forecast en cache (transient vigente).
	 */
	public function has_cached_forecast( $center_id ) {
		$cache_key = 'fwe_forecast_' . absint( $center_id );
		$cached = get_transient( $cache_key );
		return is_array( $cached );
	}

	private function persist_daily( $center_id, array $api_data ) {
		if ( empty($api_data['daily']) || ! is_array($api_data['daily']) ) return;

		$daily = $api_data['daily'];

		$times = $daily['time'] ?? array();
		if ( ! is_array($times) ) return;

		foreach ( $times as $i => $date ) {
			$row = array(
				'center_id'      => (int) $center_id,
				'forecast_date'  => (string) $date,
				'snow_cm'        => isset($daily['snowfall_sum'][$i]) ? (float) $daily['snowfall_sum'][$i] : null,
				'temp_min'       => isset($daily['temperature_2m_min'][$i]) ? (float) $daily['temperature_2m_min'][$i] : null,
				'temp_max'       => isset($daily['temperature_2m_max'][$i]) ? (float) $daily['temperature_2m_max'][$i] : null,
				'wind_max'       => isset($daily['wind_speed_10m_max'][$i]) ? (float) $daily['wind_speed_10m_max'][$i] : null,
				'precip_mm'      => isset($daily['precipitation_sum'][$i]) ? (float) $daily['precipitation_sum'][$i] : null,
			);

			$this->db->upsert_forecast_daily( $row );
		}
	}
}
