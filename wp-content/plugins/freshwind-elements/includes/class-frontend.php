<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class FW_Elements_Frontend {

	/** @var FW_Elements_DB */
	private $db;

	public function __construct( FW_Elements_DB $db ) {
		$this->db = $db;

		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_shortcode( 'fwe_centers_map', array( $this, 'shortcode_centers_map' ) );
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
}
