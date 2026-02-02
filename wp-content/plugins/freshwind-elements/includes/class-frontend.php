<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class FW_Elements_Frontend {

		/** @var FW_Elements_DB */
		private $db;

		public function __construct( FW_Elements_DB $db ) {
		$this->db = $db;

		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_shortcode( 'fwe_centers_map', array( $this, 'shortcode_centers_map' ) );
		add_shortcode( 'fwe_compare', array( $this, 'shortcode_centers_compare' ) );
		add_shortcode( 'fwe_test_status', array( $this, 'shortcode_test_status' ) );
		add_shortcode( 'fwe_forecast_week', array( $this, 'shortcode_forecast_week' ) );
	}

	public function register_assets() {

		wp_enqueue_style(
			'leaflet-css',
			'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css',
			array(),
			'1.9.4'
		);

		wp_enqueue_script(
			'leaflet-js',
			'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js',
			array(),
			'1.9.4',
			true
		);

		// CSS del comparador
		wp_enqueue_style(
			'fwe-compare-ui',
			FWE_PLUGIN_URL . 'assets/css/compare-ui.css',
			array(),
			FWE_VERSION
		);

		// Leaflet (CDN)
		wp_register_style(
			'fwe-leaflet',
			'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css',
			array(),
			'1.9.4'
		);

		wp_register_script(
			'fwe-leaflet',
			'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js',
			array(),
			'1.9.4',
			true
		);

		// MarkerCluster (CDN) — depende de Leaflet
		wp_register_style(
			'leaflet-markercluster',
			'https://unpkg.com/leaflet.markercluster@1.5.3/dist/MarkerCluster.css',
			array( 'fwe-leaflet' ),
			'1.5.3'
		);

		wp_register_style(
			'leaflet-markercluster-default',
			'https://unpkg.com/leaflet.markercluster@1.5.3/dist/MarkerCluster.Default.css',
			array( 'leaflet-markercluster' ),
			'1.5.3'
		);

		wp_register_script(
			'leaflet-markercluster',
			'https://unpkg.com/leaflet.markercluster@1.5.3/dist/leaflet.markercluster.js',
			array( 'fwe-leaflet' ),
			'1.5.3',
			true
		);

		// Nuestros assets
		wp_register_style(
			'fwe-map',
			plugins_url( 'assets/fwe-map.css', FWE_PLUGIN_FILE ),
			array( 'fwe-leaflet' ),
			defined('FWE_VERSION') ? FWE_VERSION : 'dev'
		);

		wp_register_script(
			'fwe-map',
			plugins_url( 'assets/fwe-map.js', FWE_PLUGIN_FILE ),
			array( 'fwe-leaflet', 'leaflet-markercluster' ), // ✅ importante
			defined('FWE_VERSION') ? FWE_VERSION : 'dev',
			true
		);

	
	}

	/**
	 * Shortcode: [fwe_centers_map]
	 * Atributos:
	 *  - height="520"
	 *  - zoom="6"
	 *  - country="España"
	 *  - region="Cataluña"
	 *  - q="moli"
	 */
	public function shortcode_centers_map( $atts ) {

		$atts = shortcode_atts(
			array(
				'height'  => '520',
				'zoom'    => '6',
				'country' => '',
				'region'  => '',
				'q'       => '',
				'limit'   => '200',
			),
			$atts,
			'fwe_centers_map'
		);

		$height = max( 240, (int) $atts['height'] );
		$zoom   = max( 2, min( 18, (int) $atts['zoom'] ) );
		$limit  = max( 1, min( 500, (int) $atts['limit'] ) );

		$filters = array(
			'country' => sanitize_text_field( (string) $atts['country'] ),
			'region'  => sanitize_text_field( (string) $atts['region'] ),
			'q'       => sanitize_text_field( (string) $atts['q'] ),
			'limit'   => $limit,
			'offset'  => 0,
		);

		// Enqueue solo cuando se usa el shortcode
		wp_enqueue_style( 'fwe-leaflet' );
		wp_enqueue_script( 'fwe-leaflet' );

		// MarkerCluster (antes que tus scripts que lo usan)
		wp_enqueue_style( 'leaflet-markercluster' );
		wp_enqueue_style( 'leaflet-markercluster-default' );
		wp_enqueue_script( 'leaflet-markercluster' );

		wp_enqueue_style( 'fwe-map' );
		wp_enqueue_script( 'fwe-map' );

		$rest_url = rest_url( 'freshwind/v1/centers' );

		// Data para JS (por instancia)
		$map_id = 'fwe-map-' . wp_generate_uuid4();

		wp_add_inline_script(
          'fwe-map',
          'window.FWE_MAPS = window.FWE_MAPS || {}; window.FWE_MAPS[' . wp_json_encode( $map_id ) . '] = ' . wp_json_encode( array(
            'mapId'       => $map_id,
            'restUrl'     => $rest_url,
            'forecastUrl' => rest_url( 'freshwind/v1/forecast/{slug}' ),
            'filters'     => $filters,
            'zoom'        => $zoom,
          ) ) . ';',
          'before'
        );


		ob_start();
		?>
		<div class="fwe-centers-map-wrap">
			<div id="<?php echo esc_attr( $map_id ); ?>"
			     class="fwe-centers-map"
			     style="height: <?php echo esc_attr( $height ); ?>px;"></div>

			<div class="fwe-centers-map-status" data-for="<?php echo esc_attr( $map_id ); ?>"></div>
		</div>
		<?php
		return ob_get_clean();
	}


		/**
	 * Shortcode temporal de testing
	 * Uso: [fwe_test_status id="2"]
	 */
	public function shortcode_test_status( $atts ) {
		$atts = shortcode_atts( array(
			'id' => 0,
		), $atts );

		$center_id = absint( $atts['id'] );
		if ( $center_id <= 0 ) {
			return '<p style="color:red;">ERROR: Falta ID del centro. Uso: [fwe_test_status id="2"]</p>';
		}

		// Obtener instancia del plugin
		$plugin = freshwind_elements();
		
		// Llamar a get_current_status
		$status = $plugin->status->get_current_status( $center_id );

		if ( is_wp_error( $status ) ) {
			return '<p style="color:red;">ERROR: ' . esc_html( $status->get_error_message() ) . '</p>';
		}

		// Renderizar resultado en HTML para debug
		ob_start();
		?>
		<div style="border: 2px solid #333; padding: 20px; margin: 20px 0; background: #f9f9f9; font-family: monospace;">
			<h3 style="margin-top:0;">🎿 <?php echo esc_html( $status['center_name'] ); ?></h3>
			
			<p><strong>Estado:</strong> 
				<span style="font-size: 20px; font-weight: bold; color: 
					<?php 
					if ( $status['status'] === 'ideal' ) echo '#28a745';
					elseif ( $status['status'] === 'good' ) echo '#17a2b8';
					elseif ( $status['status'] === 'regular' ) echo '#ffc107';
					else echo '#dc3545';
					?>
				">
					<?php echo strtoupper( esc_html( $status['status'] ) ); ?>
				</span>
			</p>
			
			<p><strong>Score:</strong> <?php echo (int) $status['score']; ?> / 100</p>
			
			<hr />
			
			<h4>📊 Datos actuales:</h4>
			<ul>
				<li><strong>Temperatura:</strong> <?php echo isset( $status['data']['temp_current'] ) ? round( $status['data']['temp_current'], 1 ) . '°C' : 'N/A'; ?></li>
				<li><strong>Viento:</strong> <?php echo isset( $status['data']['wind_current'] ) ? round( $status['data']['wind_current'], 1 ) . ' km/h' : 'N/A'; ?></li>
				<li><strong>Rachas:</strong> <?php echo isset( $status['data']['wind_gusts'] ) ? round( $status['data']['wind_gusts'], 1 ) . ' km/h' : 'N/A'; ?></li>
				<li><strong>Precipitación:</strong> <?php echo isset( $status['data']['precip_current'] ) ? round( $status['data']['precip_current'], 1 ) . ' mm' : 'N/A'; ?></li>
			</ul>
			
			<hr />
			
			<p style="font-size: 12px; color: #666;">
				<strong>Última actualización:</strong> <?php echo esc_html( $status['last_updated'] ); ?><br>
				<strong>Ubicación:</strong> <?php echo esc_html( $status['data']['region'] ?? '' ); ?>, <?php echo esc_html( $status['data']['country'] ?? '' ); ?>
			</p>
			
			<details style="margin-top: 15px;">
				<summary style="cursor: pointer; font-weight: bold;">🔍 Ver datos RAW (debug)</summary>
				<pre style="background: #222; color: #0f0; padding: 10px; overflow-x: auto; font-size: 11px; margin-top: 10px;"><?php echo esc_html( print_r( $status, true ) ); ?></pre>
			</details>
		</div>
		<?php
		return ob_get_clean();
	}

		/**
	 * Shortcode de comparación de centros (versión mejorada con cards)
	 * Uso: [fwe_compare]
	 */
	public function shortcode_centers_compare( $atts ) {
		$atts = shortcode_atts( array(
			'limit' => 20,
		), $atts );

		// Obtener todos los centros
		global $wpdb;
		$table = $this->db->get_centers_table_name();
		$centers = $wpdb->get_results( "SELECT id, post_id FROM {$table} ORDER BY id ASC LIMIT " . absint( $atts['limit'] ), ARRAY_A );

		if ( empty( $centers ) ) {
			return '<p>No hay centros disponibles.</p>';
		}

		// Obtener instancia del plugin
		$plugin = freshwind_elements();

		// Recopilar status de todos los centros
		$results = array();
		foreach ( $centers as $center ) {
			$status = $plugin->status->get_current_status( $center['id'] );
			if ( ! is_wp_error( $status ) ) {
				$results[] = $status;
			}
		}

		if ( empty( $results ) ) {
			return '<p>No se pudieron obtener datos de los centros.</p>';
		}

		// Ordenar por score (de mayor a menor)
		usort( $results, function( $a, $b ) {
			return $b['score'] - $a['score'];
		});

		// Renderizar grid de cards
		ob_start(); 
		?>
		<div class="fwe-compare-wrapper">
			
			<div class="fwe-compare-header">
				<h2>🎿 Comparador de Centros de Ski</h2>
				<p>Condiciones en tiempo real - Ordenados por mejores condiciones</p>
			</div>

			<div class="fwe-compare-grid">
				<?php foreach ( $results as $item ) : ?>
					<?php
					$status_class = 'status-' . esc_attr( $item['status'] );
					$temp = $item['data']['temp_current'] ?? null;
					$wind = $item['data']['wind_current'] ?? null;
					$region = $item['data']['region'] ?? '';
					$country = $item['data']['country'] ?? '';
					?>
					
					<div class="fwe-center-card <?php echo $status_class; ?>">
						
						<!-- Header -->
						<div class="fwe-card-header">
							<h3 class="fwe-card-title"><?php echo esc_html( $item['center_name'] ); ?></h3>
							<span class="fwe-card-badge <?php echo $status_class; ?>">
								<?php echo esc_html( $item['status'] ); ?>
							</span>
						</div>

						<!-- Score -->
						<div class="fwe-card-score">
							<div class="fwe-score-number"><?php echo (int) $item['score']; ?></div>
							<div class="fwe-score-label">Score General</div>
						</div>

						<!-- Datos meteorológicos -->
						<?php
							$data_count = 2; // temp + viento siempre
							if ( $snow_min !== null || $snow_max !== null ) $data_count++;
							if ( $km_pistas !== null ) $data_count++;
							if ( $desnivel !== null && $desnivel > 0 ) $data_count++;
							if ( $lifts !== null && $lifts > 0 ) $data_count++;
							$has_many = $data_count > 4;
							?>
							<div class="fwe-card-data <?php echo $has_many ? 'has-many-items' : ''; ?>">
							
							<div class="fwe-data-item">
								<div class="fwe-data-icon">🌡️</div>
								<div class="fwe-data-value">
									<?php echo $temp !== null ? round( $temp, 1 ) . '°C' : 'N/A'; ?>
								</div>
								<div class="fwe-data-label">Temperatura</div>
							</div>

							<div class="fwe-data-item">
								<div class="fwe-data-icon">💨</div>
								<div class="fwe-data-value">
									<?php echo $wind !== null ? round( $wind, 1 ) . ' km/h' : 'N/A'; ?>
								</div>
								<div class="fwe-data-label">Viento</div>
							</div>
							
						<?php
						// Datos de snapshot (si existen)
						$has_snapshot = ! empty( $item['data']['snapshot'] );
						$snow_min = $has_snapshot ? $item['data']['snapshot']['snow_min_cm'] : null;
						$snow_max = $has_snapshot ? $item['data']['snapshot']['snow_max_cm'] : null;
						$km_pistas = $has_snapshot ? $item['data']['snapshot']['km_pistas'] : null;

						?>

						<?php if ( $snow_min !== null || $snow_max !== null ) : ?>
							<div class="fwe-data-item">
								<div class="fwe-data-icon">❄️</div>
								<div class="fwe-data-value">
									<?php 
									if ( $snow_min == $snow_max ) {
										echo (int) $snow_min . ' cm';
									} else {
										echo (int) $snow_min . '-' . (int) $snow_max . ' cm';
									}
									?>
								</div>
								<div class="fwe-data-label">Nieve</div>
							</div>
						<?php endif; ?>

						<?php if ( $km_pistas !== null ) : ?>
							<div class="fwe-data-item">
								<div class="fwe-data-icon">⛷️</div>
								<div class="fwe-data-value">
									<?php echo round( $km_pistas, 1 ) . ' km'; ?>
								</div>
								<div class="fwe-data-label">Pistas</div>
							</div>
						<?php endif; ?>


						<?php
							$desnivel = $has_snapshot ? $item['data']['snapshot']['desnivel'] : null;
							$lifts = $has_snapshot ? $item['data']['snapshot']['lifts_total'] : null;
							?>

							<?php if ( $desnivel !== null && $desnivel > 0 ) : ?>
								<div class="fwe-data-item">
									<div class="fwe-data-icon">⛰️</div>
									<div class="fwe-data-value">
										<?php echo (int) $desnivel . ' m'; ?>
									</div>
									<div class="fwe-data-label">Desnivel</div>
								</div>
							<?php endif; ?>

							<?php if ( $lifts !== null && $lifts > 0 ) : ?>
								<div class="fwe-data-item">
									<div class="fwe-data-icon">🚡</div>
									<div class="fwe-data-value">
										<?php echo (int) $lifts; ?>
									</div>
									<div class="fwe-data-label">Remontes</div>
								</div>
							<?php endif; ?>


						</div>

						<!-- Footer -->
						<div class="fwe-card-footer">
							<div class="fwe-location">
								<span>📍</span>
								<span><?php echo esc_html( $region ); ?>, <?php echo esc_html( $country ); ?></span>
							</div>
						</div>

					</div>

				<?php endforeach; ?>
			</div>

			<div class="fwe-compare-timestamp">
				⏱️ Última actualización: <?php echo current_time( 'Y-m-d H:i:s' ); ?>
			</div>

		</div>
		<?php
		return ob_get_clean();
	}
	/**
	 * Shortcode de forecast semanal para un centro
	 * Uso: [fwe_forecast_week id="2"]
	 */
	public function shortcode_forecast_week( $atts ) {
		$atts = shortcode_atts( array(
			'id' => 0,
			'days' => 7,
		), $atts );

		$center_id = absint( $atts['id'] );
		$days = absint( $atts['days'] );

		if ( $center_id <= 0 ) {
			return '<p style="color:red;">ERROR: Falta ID del centro. Uso: [fwe_forecast_week id="2"]</p>';
		}

		// Obtener datos del centro
		$center = $this->db->get_center_row_by_id( $center_id );
		if ( ! $center ) {
			return '<p style="color:red;">Centro no encontrado.</p>';
		}

		$center_name = get_the_title( $center['post_id'] ?? 0 );

		// Obtener forecast diario
		$forecast_rows = $this->db->get_forecast_daily_for_center( $center_id, $days );

		if ( empty( $forecast_rows ) ) {
			return '<p>No hay datos de forecast disponibles para este centro.</p>';
		}

		// Renderizar tabla de forecast
		ob_start();
		?>
		<div class="fwe-forecast-wrapper">
			<div class="fwe-forecast-header">
				<h3>📅 Forecast <?php echo (int) $days; ?> días - <?php echo esc_html( $center_name ); ?></h3>
			</div>

			<div class="fwe-forecast-table-wrapper">
				<table class="fwe-forecast-table">
					<thead>
						<tr>
							<th>Fecha</th>
							<th>🌡️ Temp</th>
							<th>💨 Viento</th>
							<th>❄️ Nieve</th>
							<th>💧 Lluvia</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $forecast_rows as $row ) : ?>
							<?php
							$date = $row['forecast_date'] ?? '';
							$temp_min = $row['temp_min'] ?? null;
							$temp_max = $row['temp_max'] ?? null;
							$wind = $row['wind_max'] ?? null;
							$snow = $row['snow_cm'] ?? null;
							$precip = $row['precip_mm'] ?? null;

							// Formatear fecha
							$date_obj = date_create( $date );
							$day_name = $date_obj ? date_i18n( 'D', $date_obj->getTimestamp() ) : '';
							$day_num = $date_obj ? date_i18n( 'd/m', $date_obj->getTimestamp() ) : $date;
							?>
							<tr>
								<td class="fwe-forecast-date">
									<div class="fwe-date-day"><?php echo esc_html( $day_name ); ?></div>
									<div class="fwe-date-num"><?php echo esc_html( $day_num ); ?></div>
								</td>
								<td class="fwe-forecast-temp">
									<?php if ( $temp_min !== null && $temp_max !== null ) : ?>
										<span class="temp-min"><?php echo round( $temp_min, 0 ); ?>°</span>
										<span class="temp-separator">/</span>
										<span class="temp-max"><?php echo round( $temp_max, 0 ); ?>°</span>
									<?php else : ?>
										<span class="no-data">—</span>
									<?php endif; ?>
								</td>
								<td class="fwe-forecast-wind">
									<?php if ( $wind !== null ) : ?>
										<?php echo round( $wind, 0 ); ?> km/h
									<?php else : ?>
										<span class="no-data">—</span>
									<?php endif; ?>
								</td>
								<td class="fwe-forecast-snow">
									<?php if ( $snow !== null && $snow > 0 ) : ?>
										<strong style="color: #17a2b8;"><?php echo round( $snow, 1 ); ?> cm</strong>
									<?php else : ?>
										<span class="no-data">—</span>
									<?php endif; ?>
								</td>
								<td class="fwe-forecast-precip">
									<?php if ( $precip !== null && $precip > 0 ) : ?>
										<?php echo round( $precip, 1 ); ?> mm
									<?php else : ?>
										<span class="no-data">—</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<div class="fwe-forecast-footer">
				<p style="font-size: 12px; color: #999; text-align: center; margin-top: 15px;">
					Última actualización: <?php echo isset( $forecast_rows[0]['updated_at'] ) ? esc_html( $forecast_rows[0]['updated_at'] ) : 'N/A'; ?>
				</p>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}


}
