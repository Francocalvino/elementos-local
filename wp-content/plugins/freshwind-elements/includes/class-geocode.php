<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class FW_Elements_Geocode {

	// Open-Meteo Geocoding (forward)
	const SEARCH_BASE  = 'https://geocoding-api.open-meteo.com/v1/search';

	// Open-Meteo Forecast (para timezone=auto)
	const FORECAST_BASE = 'https://api.open-meteo.com/v1/forecast';

	// Nominatim Reverse (para country/region)
	const NOMINATIM_REVERSE = 'https://nominatim.openstreetmap.org/reverse';

	/**
	 * Forward geocode: name -> lat/lon/country/region/timezone
	 */
	public function geocode_name( $name ) {
		$name = is_string( $name ) ? trim( $name ) : '';
		if ( $name === '' ) {
			return new WP_Error( 'fwe_geocode_empty', 'Nombre vacío para geocoding.' );
		}

		$cache_key = 'fwe_geocode_name_' . md5( mb_strtolower( $name ) );
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) return $cached;

		$url = self::SEARCH_BASE . '?name=' . rawurlencode( $name ) . '&count=1&language=es&format=json';

		$response = wp_remote_get( $url, array(
			'timeout'     => 15,
			'redirection' => 3,
			'headers'     => array(
				'Accept'     => 'application/json',
				'User-Agent' => 'FreshWindElements/' . ( defined('FWE_VERSION') ? FWE_VERSION : 'dev' ),
			),
		) );

		if ( is_wp_error( $response ) ) return $response;

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'fwe_geocode_http', 'HTTP ' . $code . ' en geocoding. Body: ' . $body );
		}

		$data = json_decode( $body, true );
		if ( ! is_array( $data ) || empty( $data['results'] ) || ! is_array( $data['results'] ) ) {
			return new WP_Error( 'fwe_geocode_no_results', 'Sin resultados de geocoding.' );
		}

		$r = $data['results'][0];

		$result = array(
			'lat'      => isset( $r['latitude'] ) ? (float) $r['latitude'] : null,
			'lon'      => isset( $r['longitude'] ) ? (float) $r['longitude'] : null,
			'country'  => isset( $r['country'] ) ? sanitize_text_field( $r['country'] ) : null,
			'region'   => isset( $r['admin1'] ) ? sanitize_text_field( $r['admin1'] ) : null,
			'timezone' => isset( $r['timezone'] ) ? sanitize_text_field( $r['timezone'] ) : null,
		);

		set_transient( $cache_key, $result, 30 * DAY_IN_SECONDS );
		return $result;
	}

	/**
	 * Reverse geocode: lat/lon -> country/region/timezone
	 * - country/region: Nominatim (OSM)
	 * - timezone: Open-Meteo forecast (timezone=auto)
	 */
	public function geocode_latlon( $lat, $lon ) {
		// Normaliza
		$lat = is_string($lat) ? trim(str_replace(',', '.', $lat)) : $lat;
		$lon = is_string($lon) ? trim(str_replace(',', '.', $lon)) : $lon;

		if ( ! is_numeric( $lat ) || ! is_numeric( $lon ) ) {
			return new WP_Error( 'fwe_reverse_invalid', 'Lat/Lon inválidos para reverse geocoding.' );
		}

		$latf = (float) $lat;
		$lonf = (float) $lon;

		$cache_key = 'fwe_geocode_latlon_' . md5( $latf . ',' . $lonf );
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) return $cached;

		// 1) Nominatim reverse -> country / region
		$n_url = add_query_arg(
			array(
				'format'           => 'jsonv2',
				'lat'              => (string) $latf,
				'lon'              => (string) $lonf,
				'zoom'             => '10',
				'addressdetails'   => '1',
				'accept-language'  => 'es',
			),
			self::NOMINATIM_REVERSE
		);

		$n_resp = wp_remote_get( $n_url, array(
			'timeout'     => 20,
			'redirection' => 3,
			'headers'     => array(
				'Accept'     => 'application/json',
				'User-Agent' => 'FreshWindElements/' . ( defined('FWE_VERSION') ? FWE_VERSION : 'dev' ),
			),
		) );

		$country = null;
		$region  = null;

		if ( is_wp_error( $n_resp ) ) {
			// seguimos igual para sacar timezone al menos
			error_log('FWE NOMINATIM FAIL lat=' . $latf . ' lon=' . $lonf . ' err=' . $n_resp->get_error_message());
		} else {
			$n_code = wp_remote_retrieve_response_code( $n_resp );
			$n_body = wp_remote_retrieve_body( $n_resp );

			if ( $n_code >= 200 && $n_code < 300 ) {
				$n_data = json_decode( $n_body, true );
				if ( is_array($n_data) && ! empty($n_data['address']) && is_array($n_data['address']) ) {
					$addr = $n_data['address'];
					$country = isset($addr['country']) ? sanitize_text_field($addr['country']) : null;

					// región: priorizamos state, luego region, luego county
					if ( isset($addr['state']) ) {
						$region = sanitize_text_field($addr['state']);
					} elseif ( isset($addr['region']) ) {
						$region = sanitize_text_field($addr['region']);
					} elseif ( isset($addr['county']) ) {
						$region = sanitize_text_field($addr['county']);
					}
				}
			} else {
				error_log('FWE NOMINATIM HTTP ' . $n_code . ' body=' . $n_body);
			}
		}

		// 2) Open-Meteo forecast -> timezone (timezone=auto devuelve timezone en la respuesta)
		$t_url = add_query_arg(
			array(
				'latitude'  => (string) $latf,
				'longitude' => (string) $lonf,
				'timezone'  => 'auto',
				'current'   => 'temperature_2m',
			),
			self::FORECAST_BASE
		);

		$t_resp = wp_remote_get( $t_url, array(
			'timeout'     => 15,
			'redirection' => 3,
			'headers'     => array(
				'Accept'     => 'application/json',
				'User-Agent' => 'FreshWindElements/' . ( defined('FWE_VERSION') ? FWE_VERSION : 'dev' ),
			),
		) );

		if ( is_wp_error( $t_resp ) ) {
			return new WP_Error( 'fwe_tz_http', 'Error timezone (Open-Meteo): ' . $t_resp->get_error_message() );
		}

		$t_code = wp_remote_retrieve_response_code( $t_resp );
		$t_body = wp_remote_retrieve_body( $t_resp );

		if ( $t_code < 200 || $t_code >= 300 ) {
			return new WP_Error( 'fwe_tz_http', 'HTTP ' . $t_code . ' en timezone. Body: ' . $t_body );
		}

		$t_data = json_decode( $t_body, true );
		$timezone = ( is_array($t_data) && ! empty($t_data['timezone']) ) ? sanitize_text_field($t_data['timezone']) : null;

		$result = array(
			'lat'      => $latf,
			'lon'      => $lonf,
			'country'  => $country,
			'region'   => $region,
			'timezone' => $timezone,
		);

		set_transient( $cache_key, $result, 14 * DAY_IN_SECONDS );
		return $result;
	}
}
