<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class FW_Elements_UI_Centers {

	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_shortcode( 'freshwind_centers_ui', array( $this, 'shortcode' ) );
	}

	public function register_assets() {

		// Leaflet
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

		// UI assets
		wp_register_style(
			'fwe-centers-ui',
			plugins_url( 'assets/centers-ui.css', FWE_PLUGIN_FILE ),
			array( 'fwe-leaflet' ),
			defined('FWE_VERSION') ? FWE_VERSION : 'dev'
		);

		wp_register_script(
			'fwe-centers-ui',
			plugins_url( 'assets/centers-ui.js', FWE_PLUGIN_FILE ),
			array( 'fwe-leaflet' ),
			defined('FWE_VERSION') ? FWE_VERSION : 'dev',
			true
		);
	}

	/**
	 * Shortcode:
	 * [freshwind_centers_ui height="520" zoom="6" limit="200"]
	 */
	public function shortcode( $atts ) {

		$atts = shortcode_atts(
			array(
				'height' => '520',
				'zoom'   => '6',
				'limit'  => '200',
			),
			$atts,
			'freshwind_centers_ui'
		);

		$height = max( 260, (int) $atts['height'] );
		$zoom   = max( 2, min( 18, (int) $atts['zoom'] ) );
		$limit  = max( 1, min( 500, (int) $atts['limit'] ) );

		wp_enqueue_style( 'fwe-leaflet' );
		wp_enqueue_script( 'fwe-leaflet' );
		wp_enqueue_style( 'fwe-centers-ui' );
		wp_enqueue_script( 'fwe-centers-ui' );

		$ui_id = 'fwe-centers-ui-' . wp_generate_uuid4();

		// Config que pasamos al JS
		// restUrlAlt usa ?rest_route= como fallback si /wp-json/ está bloqueado
		$cfg = array(
			'uiId'        => $ui_id,
			'restUrl'     => rest_url( 'freshwind/v1/centers' ),
			'restUrlAlt'  => home_url( '?rest_route=/freshwind/v1/centers' ),
			'forecastUrl' => rest_url( 'freshwind/v1/forecast/{slug}' ),
			'forecastUrlAlt' => home_url( '?rest_route=/freshwind/v1/forecast/{slug}' ),
			'height'      => $height,
			'zoom'        => $zoom,
			'limit'       => $limit,
		);

		wp_add_inline_script(
			'fwe-centers-ui',
			'window.FWE_CENTERS_UI = window.FWE_CENTERS_UI || {}; window.FWE_CENTERS_UI[' . wp_json_encode($ui_id) . '] = ' . wp_json_encode($cfg) . ';',
			'before'
		);

		ob_start();
		?>
		<div id="<?php echo esc_attr($ui_id); ?>" class="fwe-centers-ui">

			<div class="fwe-ui-filters">
              <input type="text" class="fwe-ui-q" placeholder="Buscar centro..." />
              <select class="fwe-ui-country">
                <option value="">País (todos)</option>
              </select>
              <select class="fwe-ui-region" disabled>
                <option value="">Región (todas)</option>
              </select>
            
              <!-- NUEVO: orden -->
              <select class="fwe-ui-sort" aria-label="Ordenar centros">
                <option value="top" selected>Top hoy</option>
                <option value="wind">Menos viento</option>
                <option value="snow">Más nieve</option>
                <option value="temp">Mejor temperatura</option>
                <option value="az">A–Z</option>
              </select>
            
              <button type="button" class="fwe-ui-apply">Buscar</button>
              <button type="button" class="fwe-ui-reset">Reset</button>
            </div>


			<div class="fwe-ui-map" style="height: <?php echo esc_attr($height); ?>px;"></div>

			<div class="fwe-ui-meta">
				<span class="fwe-ui-count"></span>
				<span class="fwe-ui-status"></span>
			</div>

			<div class="fwe-ui-list"></div>
		</div>
		<?php
		return ob_get_clean();
	}
}
