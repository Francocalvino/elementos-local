<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class FW_Elements_REST {

	/** @var FW_Elements_DB */
	private $db;

	public function __construct( FW_Elements_DB $db ) {
		$this->db = $db;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	public function register_routes() {

		// GET /wp-json/freshwind/v1/centers
		register_rest_route( 'freshwind/v1', '/centers', array(
			'methods'  => WP_REST_Server::READABLE,
			'callback' => array( $this, 'get_centers' ),
			'permission_callback' => '__return_true',
			'args' => array(
				'slug'    => array( 'type' => 'string',  'required' => false ), // NEW
				'country' => array( 'type' => 'string',  'required' => false ),
				'region'  => array( 'type' => 'string',  'required' => false ),
				'q'       => array( 'type' => 'string',  'required' => false ),
				'limit'   => array( 'type' => 'integer', 'required' => false, 'default' => 200 ),
				'offset'  => array( 'type' => 'integer', 'required' => false, 'default' => 0 ),
			),
		) );

		// GET /wp-json/freshwind/v1/centers/{slug}
		register_rest_route( 'freshwind/v1', '/centers/(?P<slug>[a-z0-9\-_]+)', array(
			'methods'  => WP_REST_Server::READABLE,
			'callback' => array( $this, 'get_center_by_slug' ),
			'permission_callback' => '__return_true',
			'args' => array(
				'slug' => array( 'type' => 'string', 'required' => true ),
			),
		) );
		
				// GET /wp-json/freshwind/v1/forecast/{slug}
		register_rest_route( 'freshwind/v1', '/forecast/(?P<slug>[a-z0-9\-_]+)', array(
			'methods'  => WP_REST_Server::READABLE,
			'callback' => array( $this, 'get_forecast_by_slug' ),
			'permission_callback' => '__return_true',
			'args' => array(
				'slug'  => array( 'type' => 'string', 'required' => true ),
				'force' => array( 'type' => 'integer', 'required' => false, 'default' => 0 ),
			),
		) );

	}

	public function get_centers( WP_REST_Request $request ) {
		global $wpdb;

		$table   = $this->db->get_centers_table_name();
		$slug    = trim( (string) $request->get_param('slug') ); // NEW
		$country = trim( (string) $request->get_param('country') );
		$region  = trim( (string) $request->get_param('region') );
		$q       = trim( (string) $request->get_param('q') );
		$limit   = max( 1, min( 500, (int) $request->get_param('limit') ) );
		$offset  = max( 0, (int) $request->get_param('offset') );

		$where = array();
		$args  = array();

		// NEW: filtro exacto por slug
		if ( $slug !== '' ) {
			$where[] = "source_slug = %s";
			$args[]  = $slug;
		}

		if ( $country !== '' ) {
			$where[] = "country = %s";
			$args[]  = $country;
		}
		if ( $region !== '' ) {
			$where[] = "region = %s";
			$args[]  = $region;
		}
		if ( $q !== '' ) {
			// Busca por source_slug o por título del post
			$where[] = "(source_slug LIKE %s OR post_id IN (SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s))";
			$args[]  = '%' . $wpdb->esc_like( $q ) . '%';
			$args[]  = '%' . $wpdb->esc_like( $q ) . '%';
		}

		$sql = "SELECT
					id, post_id, source_slug,
					country, region, timezone,
					lat, lon,
					elevation_min, elevation_max,
					updated_at
				FROM {$table}";

		if ( ! empty( $where ) ) {
			$sql .= " WHERE " . implode( " AND ", $where );
		}

		$sql .= " ORDER BY source_slug ASC LIMIT %d OFFSET %d";
		$args[] = $limit;
		$args[] = $offset;

		$query = $wpdb->prepare( $sql, $args );
		$rows  = $wpdb->get_results( $query, ARRAY_A );

		// Enriquecemos con title + permalink sin romper si falta el post
		foreach ( $rows as &$r ) {
			$post_id = isset( $r['post_id'] ) ? (int) $r['post_id'] : 0;
			$r['title']     = $post_id ? get_the_title( $post_id ) : null;
			$r['permalink'] = $post_id ? get_permalink( $post_id ) : null;
		}
		unset( $r );

		return rest_ensure_response( array(
			'ok'    => true,
			'count' => is_array( $rows ) ? count( $rows ) : 0,
			'data'  => $rows,
		) );
	}

	public function get_center_by_slug( WP_REST_Request $request ) {
		global $wpdb;

		$table = $this->db->get_centers_table_name();
		$slug  = trim( (string) $request->get_param('slug') );

		if ( $slug === '' ) {
			return new WP_Error( 'bad_request', 'Slug vacío', array( 'status' => 400 ) );
		}

		$sql = $wpdb->prepare(
			"SELECT
				id, post_id, source_slug,
				country, region, timezone,
				lat, lon,
				elevation_min, elevation_max,
				updated_at
			FROM {$table}
			WHERE source_slug = %s
			LIMIT 1",
			$slug
		);

		$row = $wpdb->get_row( $sql, ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'not_found', 'Center no encontrado', array( 'status' => 404 ) );
		}

		$post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
		$row['title']     = $post_id ? get_the_title( $post_id ) : null;
		$row['permalink'] = $post_id ? get_permalink( $post_id ) : null;

		return rest_ensure_response( array(
			'ok'   => true,
			'data' => $row,
		) );
	}
	
		public function get_forecast_by_slug( WP_REST_Request $request ) {
		$slug  = trim( (string) $request->get_param('slug') );
		$force = (int) $request->get_param('force') === 1;

		if ( $slug === '' ) {
			return new WP_Error( 'bad_request', 'Slug vacío', array( 'status' => 400 ) );
		}

		$center = $this->db->get_center_row_by_slug( $slug );
		
		if ( ! $center ) {
			return new WP_Error( 'not_found', 'Center no encontrado', array( 'status' => 404 ) );
		}

		$forecast_service = new FW_Elements_Forecast( $this->db );
		$data = $forecast_service->get_forecast_for_center( $center, $force );

		if ( is_wp_error($data) ) {
			return new WP_Error( 'forecast_error', $data->get_error_message(), array( 'status' => 500 ) );
		}

		// Respuesta “amigable” (devuelve raw también por si quieres)
		$post_id = isset($center['post_id']) ? (int) $center['post_id'] : 0;

		return rest_ensure_response( array(
			'ok'      => true,
			'center'  => array(
        	'id'        => isset( $center['id'] ) ? (string) $center['id'] : null,
        	'slug'      => isset( $center['source_slug'] ) ? (string) $center['source_slug'] : (string) $slug,
        	'title'     => $post_id ? get_the_title( $post_id ) : null,
        	'permalink' => $post_id ? get_permalink( $post_id ) : null,
        
        	'country'   => ( isset( $center['country'] ) && $center['country'] !== '' ) ? $center['country'] : null,
        	'region'    => ( isset( $center['region'] )  && $center['region']  !== '' ) ? $center['region']  : null,
        	'timezone'  => ( isset( $center['timezone'] )&& $center['timezone']!== '' ) ? $center['timezone']: null,
        
        	'lat'       => isset( $center['lat'] ) ? (float) $center['lat'] : null,
        	'lon'       => isset( $center['lon'] ) ? (float) $center['lon'] : null,
        ),

			'data'    => $data,
			'cached'  => $force ? false : true,
		) );
	}

}
