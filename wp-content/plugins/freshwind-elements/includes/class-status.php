<?php
if (! defined('ABSPATH')) exit;

/**
 * FW_Elements_Status
 * 
 * Función CORE del MVP: combina datos de centro + forecast + snapshot
 * y devuelve un objeto normalizado con estado/score.
 */
class FW_Elements_Status
{

    /** @var FW_Elements_DB */
    private $db;

    /** @var FW_Elements_Forecast */
    private $forecast;

    public function __construct(FW_Elements_DB $db, FW_Elements_Forecast $forecast)
    {
        $this->db = $db;
        $this->forecast = $forecast;
    }

    /**
     * Cache TTL para status calculado (5 minutos).
     * El forecast subyacente tiene su propio cache de 10 min.
     */
    const STATUS_CACHE_TTL = 300;

    /**
     * Función CORE: devuelve el estado actual de un centro.
     *
     * @param int $center_id ID del centro en fw_centers
     * @return array|WP_Error
     */

    public function get_current_status($center_id)
    {
        $center_id = absint($center_id);
        if ($center_id <= 0) {
            return new WP_Error('invalid_center', 'ID de centro inválido.');
        }

        // Cache del status completo para evitar N+1 en [fwe_compare]
        $cache_key = 'fwe_status_' . $center_id;
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        // 1. Obtener datos del centro
        $center = $this->db->get_center_row_by_id($center_id);
        if (! $center) {
            return new WP_Error('center_not_found', 'Centro no encontrado.');
        }

        // 2. Obtener forecast completo (de Open-Meteo, cacheado 10 min)
        $forecast_data = $this->forecast->get_forecast_for_center($center);
        if (is_wp_error($forecast_data)) {
            $forecast_data = array();
        }

        // 3. Obtener snapshot si existe (de fw_center_snapshot)
        $snapshot = $this->get_snapshot_for_center($center_id);

        // 4. Combinar todo en un objeto normalizado
        $combined = $this->combine_data($center, $forecast_data, $snapshot);

        // 5. Calcular score y estado
        $score = $this->calculate_score($combined);
        $status_label = $this->get_status_label($score);

        // 6. Construir objeto final
        $result = array(
            'center_id'    => $center_id,
            'center_name'  => get_the_title($center['post_id'] ?? 0),
            'center_slug'  => $center['source_slug'] ?? '',
            'status'       => $status_label,
            'score'        => $score,
            'data'         => $combined,
            'last_updated' => current_time('mysql'),
        );

        // 7. Cachear resultado 5 min
        set_transient($cache_key, $result, self::STATUS_CACHE_TTL);

        return $result;
    }

    /**
     * Combina datos de diferentes fuentes en un objeto normalizado.
     */
    private function combine_data($center, $forecast_data, $snapshot)
    {
        $combined = array(
            // Datos del centro
            'lat'      => $center['lat'] ?? null,
            'lon'      => $center['lon'] ?? null,
            'country'  => $center['country'] ?? '',
            'region'   => $center['region'] ?? '',
            'timezone' => $center['timezone'] ?? 'Europe/Madrid',
        );

        // Extraer datos de forecast (current)
        if (! empty($forecast_data['current'])) {
            $current = $forecast_data['current'];

            $combined['temp_current']   = $current['temperature_2m'] ?? null;
            $combined['wind_current']   = $current['wind_speed_10m'] ?? null;
            $combined['wind_gusts']     = $current['wind_gusts_10m'] ?? null;
            $combined['precip_current'] = $current['precipitation'] ?? null;
            $combined['weather_code']   = $current['weather_code'] ?? null;
        }

        // TODO: Extraer datos de forecast (daily para HOY)
        // Extraer datos de snapshot (si existe)
        if ($snapshot !== null) {
            $combined['snapshot'] = array(
                'snow_min_cm'  => $snapshot['snow_min_cm'],
                'snow_max_cm'  => $snapshot['snow_max_cm'],
                'km_pistas'    => $snapshot['km_pistas'],
                'desnivel'     => $snapshot['desnivel'],
                'lifts_total'  => $snapshot['lifts_total'],
                'snowparks'    => $snapshot['snowparks'],
                'scraped_at'   => $snapshot['scraped_at'],
            );
        }

        return $combined;
    }

    /**
     * Calcula el "score" (0-100) según condiciones actuales.
     * 
     * @param array $data Datos combinados (centro + forecast + snapshot)
     * @return int Score 0-100
     */
    private function calculate_score($data)
    {
        $score = 50; // Base: condiciones "normales"

        // 1. TEMPERATURA (-5 a 5°C es ideal para esquí)
        $temp = $data['temp_current'] ?? null;
        if ($temp !== null) {
            if ($temp >= -5 && $temp <= 5) {
                $score += 20; // Temperatura ideal
            } elseif ($temp >= -10 && $temp < -5) {
                $score += 10; // Fría pero aceptable
            } elseif ($temp > 5 && $temp <= 10) {
                $score += 5; // Un poco cálida
            } elseif ($temp < -15) {
                $score -= 15; // Demasiado fría
            } elseif ($temp > 10) {
                $score -= 20; // Demasiado cálida (nieve se derrite)
            }
        }

        // 2. VIENTO (<20 km/h es bueno, >40 km/h es malo)
        $wind = $data['wind_current'] ?? null;
        if ($wind !== null) {
            if ($wind < 10) {
                $score += 15; // Viento calmo, ideal
            } elseif ($wind >= 10 && $wind < 20) {
                $score += 10; // Viento leve
            } elseif ($wind >= 20 && $wind < 30) {
                $score += 0; // Viento moderado
            } elseif ($wind >= 30 && $wind < 40) {
                $score -= 10; // Viento fuerte
            } else {
                $score -= 25; // Viento muy fuerte (peligroso)
            }
        }

        // 3. RACHAS DE VIENTO (si hay rachas >50 km/h, penalizar más)
        $gusts = $data['wind_gusts'] ?? null;
        if ($gusts !== null && $gusts > 50) {
            $score -= 15; // Rachas peligrosas
        }

        // 4. PRECIPITACIÓN ACTUAL (lluvia penaliza, nieve bonifica)
        $precip = $data['precip_current'] ?? null;
        $weather_code = $data['weather_code'] ?? null;

        if ($precip !== null && $precip > 0) {
            // Si hay precipitación, depende del weather_code
            // Códigos Open-Meteo: 71-77 = nieve, 61-67 = lluvia
            if ($weather_code >= 71 && $weather_code <= 77) {
                $score += 10; // ¡Nevando! Bueno para esquí
            } elseif ($weather_code >= 61 && $weather_code <= 67) {
                $score -= 20; // Lloviendo, malo
            }
        }

        // 5. CONDICIONES GENERALES (weather_code)
        if ($weather_code !== null) {
            // 0-3: Despejado/parcialmente nublado → bueno
            if ($weather_code <= 3) {
                $score += 10;
            }
            // 45-48: Niebla → reduce visibilidad
            elseif ($weather_code >= 45 && $weather_code <= 48) {
                $score -= 10;
            }
            // 95-99: Tormenta
            elseif ($weather_code >= 95) {
                $score -= 30;
            }
        }

        // Limitar score entre 0 y 100
        $score = max(0, min(100, $score));

        return (int) $score;
    }

    /**
     * Determina el estado general: ideal / good / regular / bad
     * 
     * @param int $score Score calculado (0-100)
     * @return string
     */
    private function get_status_label($score)
    {
        if ($score >= 80) {
            return 'ideal';
        } elseif ($score >= 60) {
            return 'good';
        } elseif ($score >= 40) {
            return 'regular';
        } else {
            return 'bad';
        }
    }

    /**
 * Obtiene el snapshot (datos scrapeados) de un centro si existe.
 * 
 * @param int $center_id
 * @return array|null
 */
private function get_snapshot_for_center( $center_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'fw_center_snapshot';
        
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE center_id = %d LIMIT 1",
                $center_id
            ),
            ARRAY_A
        );
        
        if ( ! $row ) {
            return null;
        }
        
        // Parsear JSON si existe
        $data_json = ! empty( $row['data_json'] ) ? json_decode( $row['data_json'], true ) : array();
                
        // Extraer snow_min_cm y snow_max_cm
        $snow_min = null;
        $snow_max = null;
        
        // Prioridad 1: columnas directas de la tabla
        if ( isset( $row['snow_min_cm'] ) && $row['snow_min_cm'] !== null && $row['snow_min_cm'] !== '' ) {
            $snow_min = (int) $row['snow_min_cm'];
        }
        if ( isset( $row['snow_max_cm'] ) && $row['snow_max_cm'] !== null && $row['snow_max_cm'] !== '' ) {
            $snow_max = (int) $row['snow_max_cm'];
        }
        
        // Prioridad 2: JSON (si las columnas estaban vacías)
        if ( $snow_min === null && isset( $data_json['snow_min_cm'] ) ) {
            $snow_min = (int) $data_json['snow_min_cm'];
        }
        if ( $snow_max === null && isset( $data_json['snow_max_cm'] ) ) {
            $snow_max = (int) $data_json['snow_max_cm'];
        }
        
        // km_pistas
        $km_pistas = null;
        if ( isset( $row['km_pistas'] ) && $row['km_pistas'] !== null ) {
            $km_pistas = (float) $row['km_pistas'];
        } elseif ( isset( $data_json['km_pistas'] ) ) {
            $km_str = is_string( $data_json['km_pistas'] ) ? $data_json['km_pistas'] : '';
            $km_pistas = (float) preg_replace( '/[^0-9\.]/', '', $km_str );
        }
        
        // desnivel (limpiar "870 m" → 870)
        $desnivel = null;
        if ( isset( $row['desnivel'] ) && $row['desnivel'] !== null ) {
            $desnivel = (int) preg_replace( '/[^0-9]/', '', $row['desnivel'] );
        } elseif ( isset( $data_json['desnivel'] ) ) {
            $desnivel = (int) preg_replace( '/[^0-9]/', '', $data_json['desnivel'] );
        }
        
        return array(
            'scraped_at'  => $row['scraped_at'] ?? null,
            'km_pistas'   => $km_pistas,
            'desnivel'    => $desnivel,
            'lifts_total' => $row['lifts_total'] ?? null,
            'snowparks'   => $row['snowparks'] ?? ( $data_json['snowparks'] ?? null ),
            'snow_min_cm' => $snow_min,
            'snow_max_cm' => $snow_max,
            'phone'       => $row['phone'] ?? ( $data_json['telefono'] ?? null ),
            'raw_data'    => $data_json,
        );
    }
}
