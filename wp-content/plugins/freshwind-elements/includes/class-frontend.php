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
	}

	public function register_assets() {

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
	 * Shortcode de comparación de centros
	 * Uso: [fwe_centers_compare]
	 */
	public function shortcode_centers_compare( $atts ) {
		$atts = shortcode_atts( array(
			'limit' => 20, // máximo de centros a mostrar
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

		// Renderizar tabla comparativa
		ob_start();
		?>
		<div style="overflow-x: auto; margin: 20px 0;">
			<table style="width: 100%; border-collapse: collapse; background: #fff; box-shadow: 0 2px 8px rgba(0,0,0,0.1);">
				<thead>
					<tr style="background: #333; color: #fff;">
						<th style="padding: 12px; text-align: left; border-bottom: 2px solid #ddd;">🏔️ Centro</th>
						<th style="padding: 12px; text-align: center; border-bottom: 2px solid #ddd;">Estado</th>
						<th style="padding: 12px; text-align: center; border-bottom: 2px solid #ddd;">Score</th>
						<th style="padding: 12px; text-align: center; border-bottom: 2px solid #ddd;">🌡️ Temp</th>
						<th style="padding: 12px; text-align: center; border-bottom: 2px solid #ddd;">💨 Viento</th>
						<th style="padding: 12px; text-align: center; border-bottom: 2px solid #ddd;">📍 Ubicación</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $results as $index => $item ) : ?>
						<?php
						$status_color = '#999';
						if ( $item['status'] === 'ideal' ) $status_color = '#28a745';
						elseif ( $item['status'] === 'good' ) $status_color = '#17a2b8';
						elseif ( $item['status'] === 'regular' ) $status_color = '#ffc107';
						else $status_color = '#dc3545';

						$row_bg = $index % 2 === 0 ? '#f9f9f9' : '#fff';
						?>
						<tr style="background: <?php echo $row_bg; ?>;">
							<td style="padding: 12px; border-bottom: 1px solid #ddd; font-weight: bold;">
								<?php echo esc_html( $item['center_name'] ); ?>
							</td>
							<td style="padding: 12px; border-bottom: 1px solid #ddd; text-align: center;">
								<span style="display: inline-block; padding: 4px 12px; border-radius: 12px; background: <?php echo $status_color; ?>; color: #fff; font-weight: bold; font-size: 12px; text-transform: uppercase;">
									<?php echo esc_html( $item['status'] ); ?>
								</span>
							</td>
							<td style="padding: 12px; border-bottom: 1px solid #ddd; text-align: center; font-weight: bold; font-size: 18px;">
								<?php echo (int) $item['score']; ?>
							</td>
							<td style="padding: 12px; border-bottom: 1px solid #ddd; text-align: center;">
								<?php echo isset( $item['data']['temp_current'] ) ? round( $item['data']['temp_current'], 1 ) . '°C' : 'N/A'; ?>
							</td>
							<td style="padding: 12px; border-bottom: 1px solid #ddd; text-align: center;">
								<?php echo isset( $item['data']['wind_current'] ) ? round( $item['data']['wind_current'], 1 ) . ' km/h' : 'N/A'; ?>
							</td>
							<td style="padding: 12px; border-bottom: 1px solid #ddd; text-align: center; font-size: 13px; color: #666;">
								<?php echo esc_html( $item['data']['region'] ?? '' ); ?>, <?php echo esc_html( $item['data']['country'] ?? '' ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		
		<p style="font-size: 12px; color: #666; text-align: right; margin-top: 10px;">
			Última actualización: <?php echo current_time( 'Y-m-d H:i:s' ); ?>
		</p>
		<?php
		return ob_get_clean();
	}


}
