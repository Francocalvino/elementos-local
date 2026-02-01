<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class FW_Elements_CPT {

	const CPT       = 'ski_center';
	const META_SLUG = 'station_slug';
	const META_LAT  = 'station_lat';
	const META_LON  = 'station_lon';

	const NONCE_ACTION = 'fwe_station_meta_nonce_action';
	const NONCE_FIELD  = '_fwe_station_nonce';

	public function __construct() {
		add_action( 'init', array( $this, 'register_cpt' ) );
		add_action( 'add_meta_boxes_' . self::CPT, array( $this, 'add_metabox' ) );
		add_action( 'save_post_' . self::CPT, array( $this, 'save_metabox' ) );
	}

	public function register_cpt() {
		$labels = array(
			'name'          => 'Centros de Ski',
			'singular_name' => 'Centro de Ski',
			'add_new_item'  => 'Añadir nuevo centro',
			'edit_item'     => 'Editar centro',
			'menu_name'     => 'Centros de Ski',
		);

		register_post_type( self::CPT, array(
			'labels'        => $labels,
			'public'        => false,
			'show_ui'       => true,
			'show_in_menu'  => true,
			'menu_position' => 25,
			'supports'      => array( 'title' ),
			'has_archive'   => false,
			'rewrite'       => false,
		) );
	}

	public function add_metabox() {
		add_meta_box(
			'fwe_station_meta',
			'Station Slug',
			array( $this, 'render_metabox' ),
			self::CPT,
			'side',
			'default'
		);
	}

	public function render_metabox( $post ) {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		$slug = get_post_meta( $post->ID, self::META_SLUG, true );
		$lat  = get_post_meta( $post->ID, self::META_LAT, true );
		$lon  = get_post_meta( $post->ID, self::META_LON, true );

		echo '<p><label for="fwe_station_slug">Slug (LugaresDeNieve / fuente)</label></p>';
		echo '<input type="text" id="fwe_station_slug" name="fwe_station_slug" value="' . esc_attr( $slug ) . '" style="width:100%;" placeholder="baqueira_beret" />';

		echo '<hr style="margin:12px 0;" />';

		echo '<p><label for="fwe_station_lat">Lat</label></p>';
		echo '<input type="text" id="fwe_station_lat" name="fwe_station_lat" value="' . esc_attr( $lat ) . '" style="width:100%;" placeholder="42.7017" />';

		echo '<p style="margin-top:10px;"><label for="fwe_station_lon">Lon</label></p>';
		echo '<input type="text" id="fwe_station_lon" name="fwe_station_lon" value="' . esc_attr( $lon ) . '" style="width:100%;" placeholder="0.7956" />';

		echo '<p style="opacity:.8; font-size:12px; margin-top:6px;">Formato decimal con punto (o coma; se convierte). Ej: <code>42.7017</code>, <code>0.7956</code></p>';
	}

	private function normalize_decimal( $v ) {
		$v = is_string( $v ) ? trim( $v ) : '';
		if ( $v === '' ) return '';

		// Permite que el usuario meta coma: 0,7956 -> 0.7956
		$v = str_replace( ' ', '', $v );
		$v = str_replace( ',', '.', $v );

		// Dejá solo números, punto, y signo menos
		$v = preg_replace( '/[^0-9\.\-]/', '', $v );

		// Si no es numérico, lo descartamos
		if ( $v === '' || ! is_numeric( $v ) ) return '';

		return (string) $v;
	}

	public function save_metabox( $post_id ) {
		// Autosave / revisions
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) return;
		if ( wp_is_post_revision( $post_id ) ) return;

		// Caps
		if ( ! current_user_can( 'edit_post', $post_id ) ) return;

		// Nonce
		if ( empty( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( $_POST[ self::NONCE_FIELD ], self::NONCE_ACTION ) ) return;

		// Save slug
		$slug = isset( $_POST['fwe_station_slug'] )
			? sanitize_text_field( wp_unslash( $_POST['fwe_station_slug'] ) )
			: '';

		if ( $slug === '' ) {
			delete_post_meta( $post_id, self::META_SLUG );
		} else {
			update_post_meta( $post_id, self::META_SLUG, $slug );
		}

		// Save lat/lon
		$lat_raw = isset( $_POST['fwe_station_lat'] ) ? wp_unslash( $_POST['fwe_station_lat'] ) : '';
		$lon_raw = isset( $_POST['fwe_station_lon'] ) ? wp_unslash( $_POST['fwe_station_lon'] ) : '';

		$lat = $this->normalize_decimal( $lat_raw );
		$lon = $this->normalize_decimal( $lon_raw );

		if ( $lat === '' ) delete_post_meta( $post_id, self::META_LAT );
		else update_post_meta( $post_id, self::META_LAT, $lat );

		if ( $lon === '' ) delete_post_meta( $post_id, self::META_LON );
		else update_post_meta( $post_id, self::META_LON, $lon );
	}
}
