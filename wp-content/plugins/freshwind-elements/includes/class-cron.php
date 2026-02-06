<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class FW_Elements_Cron {

	const HOOK_FORECAST = 'fwe_cron_refresh_forecasts';
	const INTERVAL_NAME = 'fwe_thirty_minutes';
	const INTERVAL_SECS = 1800; // 30 minutos

	/** @var FW_Elements_DB */
	private $db;

	/** @var FW_Elements_Forecast */
	private $forecast;

	public function __construct( FW_Elements_DB $db, FW_Elements_Forecast $forecast ) {
		$this->db       = $db;
		$this->forecast = $forecast;

		add_filter( 'cron_schedules', array( $this, 'add_intervals' ) );
		add_action( self::HOOK_FORECAST, array( $this, 'run_forecast_refresh' ) );
	}

	/**
	 * Registra intervalo personalizado de 30 min.
	 */
	public function add_intervals( $schedules ) {
		if ( ! isset( $schedules[ self::INTERVAL_NAME ] ) ) {
			$schedules[ self::INTERVAL_NAME ] = array(
				'interval' => self::INTERVAL_SECS,
				'display'  => 'Cada 30 minutos (FreshWind)',
			);
		}
		return $schedules;
	}

	/**
	 * Programa el cron si no existe ya.
	 * Llamar en activation hook.
	 */
	public function schedule() {
		if ( ! wp_next_scheduled( self::HOOK_FORECAST ) ) {
			wp_schedule_event( time(), self::INTERVAL_NAME, self::HOOK_FORECAST );
		}
	}

	/**
	 * Desprograma el cron.
	 * Llamar en deactivation hook.
	 */
	public function unschedule() {
		$ts = wp_next_scheduled( self::HOOK_FORECAST );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::HOOK_FORECAST );
		}
	}

	/**
	 * Callback del cron: refresca forecasts de todos los centros.
	 * Procesa en batches con pausa entre llamadas para no saturar Open-Meteo.
	 */
	public function run_forecast_refresh() {
		$centers = $this->db->get_all_centers_rows();

		if ( empty( $centers ) ) {
			fwe_log( 'Cron forecast: sin centros para procesar.' );
			return;
		}

		$refreshed = 0;
		$errors    = 0;

		foreach ( $centers as $center ) {
			$lat = $center['lat'] ?? null;
			$lon = $center['lon'] ?? null;

			// Saltar centros sin coordenadas
			if ( ! is_numeric( $lat ) || ! is_numeric( $lon ) ) {
				continue;
			}

			$result = $this->forecast->get_forecast_for_center( $center, true ); // force=true

			if ( is_wp_error( $result ) ) {
				$errors++;
				fwe_log( sprintf(
					'Cron forecast ERROR [%s]: %s',
					$center['source_slug'] ?? $center['id'],
					$result->get_error_message()
				) );
			} else {
				$refreshed++;
			}

			// Pausa 1.5s entre llamadas para respetar rate limits de Open-Meteo
			usleep( 1500000 );
		}

		fwe_log( sprintf(
			'Cron forecast completado: %d refrescados, %d errores, %d total.',
			$refreshed,
			$errors,
			count( $centers )
		) );
	}
}
