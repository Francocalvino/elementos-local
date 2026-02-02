<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class FW_Elements_DB {

	/** @var wpdb */
	private $wpdb;

	public function __construct() {
		global $wpdb;
		$this->wpdb = $wpdb;
	}

	public function table_centers() {
		return $this->wpdb->prefix . 'fw_centers';
	}

	public function table_snapshot() {
		return $this->wpdb->prefix . 'fw_center_snapshot';
	}

	public function table_forecast_daily() {
		return $this->wpdb->prefix . 'fw_forecast_daily';
	}

	/**
	 * Getter oficial para la tabla centers (para UI/otros)
	 */
	public function get_centers_table_name() {
		return $this->table_centers();
	}

	public function create_or_update_tables() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $this->wpdb->get_charset_collate();

		$centers  = $this->table_centers();
		$snapshot = $this->table_snapshot();
		$forecast = $this->table_forecast_daily();

		/**
		 * Nota: dbDelta es sensible a formatos. Mantén EXACTO el SQL.
		 * - BIGINT(20) unsigned para IDs
		 * - DECIMAL para lat/lon
		 * - created_at/updated_at con defaults razonables
		 */

		$sql_centers = "CREATE TABLE {$centers} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			post_id BIGINT(20) UNSIGNED NOT NULL,
			source_slug VARCHAR(190) NOT NULL,
			country VARCHAR(100) NULL,
			region VARCHAR(150) NULL,
			timezone VARCHAR(80) NULL,
			lat DECIMAL(10,7) NULL,
			lon DECIMAL(10,7) NULL,
			geo_locked TINYINT(1) NOT NULL DEFAULT 0,
			elevation_min SMALLINT NULL,
			elevation_max SMALLINT NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY post_id (post_id),
			KEY source_slug (source_slug)
		) {$charset_collate};";

		$sql_snapshot = "CREATE TABLE {$snapshot} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			center_id BIGINT(20) UNSIGNED NOT NULL,
			scraped_at DATETIME NULL,
			data_json LONGTEXT NULL,
			km_pistas SMALLINT NULL,
			desnivel SMALLINT NULL,
			lifts_total SMALLINT NULL,
			snowparks TINYINT(1) NULL,
			snow_min_cm SMALLINT NULL,
			snow_max_cm SMALLINT NULL,
			phone VARCHAR(50) NULL,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY center_id (center_id)
		) {$charset_collate};";

		$sql_forecast = "CREATE TABLE {$forecast} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			center_id BIGINT(20) UNSIGNED NOT NULL,
			forecast_date DATE NOT NULL,
			snow_cm DECIMAL(6,2) NULL,
			temp_min DECIMAL(5,2) NULL,
			temp_max DECIMAL(5,2) NULL,
			wind_max DECIMAL(6,2) NULL,
			precip_mm DECIMAL(7,2) NULL,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY center_day (center_id, forecast_date),
			KEY forecast_date (forecast_date)
		) {$charset_collate};";

		dbDelta( $sql_centers );
		dbDelta( $sql_snapshot );
		dbDelta( $sql_forecast );

		// Devuelve info útil para notices
		return array(
			'centers'  => $centers,
			'snapshot' => $snapshot,
			'forecast' => $forecast,
		);
	}

	public function slug_from_title_underscored( $title ) {
		$slug = sanitize_title( (string) $title );
		$slug = str_replace( '-', '_', $slug );
		return $slug;
	}

	/**
	 * Upsert center by post_id: crea si no existe, si existe actualiza source_slug.
	 * Devuelve array: ['synced' => int, 'skipped' => int]
	 */
	public function sync_centers_from_cpt() {
		$t_centers = $this->table_centers();

		$posts = get_posts( array(
			'post_type'      => FW_Elements_CPT::POST_TYPE,
			'posts_per_page' => -1,
			'post_status'    => array( 'publish','draft','pending','private' ),
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
		) );

		if ( ! $posts ) {
			return array( 'synced' => 0, 'skipped' => 0 );
		}

		$synced  = 0;
		$skipped = 0;

		foreach ( $posts as $post_id ) {
			$post_id = (int) $post_id;

			$source_slug = get_post_meta( $post_id, FW_Elements_CPT::META_KEY, true );
			$source_slug = is_string( $source_slug ) ? trim( $source_slug ) : '';

			if ( $source_slug === '' ) {
				$title = get_the_title( $post_id );
				$source_slug = $this->slug_from_title_underscored( $title );
			}

			$source_slug = str_replace( '-', '_', $source_slug );
			$source_slug = trim( (string) $source_slug );
			$source_slug = $source_slug !== '' ? sanitize_text_field( $source_slug ) : null;

			$exists = $this->wpdb->get_var( $this->wpdb->prepare(
				"SELECT id FROM {$t_centers} WHERE post_id = %d LIMIT 1",
				$post_id
			) );

			if ( $exists ) {
				$updated = $this->wpdb->update(
					$t_centers,
					array( 'source_slug' => $source_slug ),
					array( 'post_id' => $post_id ),
					array( '%s' ),
					array( '%d' )
				);
				if ( $updated !== false ) $synced++;
				else $skipped++;
			} else {
				$inserted = $this->wpdb->insert(
					$t_centers,
					array(
						'post_id'     => $post_id,
						'source_slug' => $source_slug,
					),
					array( '%d', '%s' )
				);
				if ( $inserted ) $synced++;
				else $skipped++;
			}
		}

		return array( 'synced' => $synced, 'skipped' => $skipped );
	}

	public function upsert_center( $post_id, $source_slug ) {
		$table = $this->table_centers();

		$post_id     = absint( $post_id );
		$source_slug = sanitize_title( $source_slug );

		// Upsert por UNIQUE post_id
		$sql = $this->wpdb->prepare(
			"INSERT INTO {$table} (post_id, source_slug, created_at, updated_at)
			 VALUES (%d, %s, NOW(), NOW())
			 ON DUPLICATE KEY UPDATE
			   source_slug = VALUES(source_slug),
			   updated_at = NOW()",
			$post_id,
			$source_slug
		);

		return $this->wpdb->query( $sql );
	}

	public function get_all_centers_rows() {
		$table = $this->get_centers_table_name();

		$sql = "SELECT
			id,
			post_id,
			source_slug,
			geo_locked,
			lat,
			lon,
			country,
			region,
			timezone
		FROM {$table}";

		$rows = $this->wpdb->get_results( $sql, ARRAY_A );

		if ( ! is_array( $rows ) ) {
			error_log( 'FWE DB get_all_centers_rows ERROR: ' . $this->wpdb->last_error );
			return array();
		}

		return $rows;
	}

	public function update_center_geodata( $center_id, $geo ) {
		$table = $this->get_centers_table_name();

		$center_id = absint( $center_id );
		if ( $center_id <= 0 ) return false;

		if ( ! is_array( $geo ) ) return false;

		$data   = array();
		$format = array();

		// Solo actualizamos estos campos si vienen en $geo
		if ( array_key_exists( 'lat', $geo ) && $geo['lat'] !== null && $geo['lat'] !== '' ) {
			$data['lat'] = (float) $geo['lat'];
			$format[] = '%f';
		}
		if ( array_key_exists( 'lon', $geo ) && $geo['lon'] !== null && $geo['lon'] !== '' ) {
			$data['lon'] = (float) $geo['lon'];
			$format[] = '%f';
		}
		if ( array_key_exists( 'country', $geo ) ) {
			$data['country'] = $geo['country'] !== null ? sanitize_text_field( $geo['country'] ) : null;
			$format[] = '%s';
		}
		if ( array_key_exists( 'region', $geo ) ) {
			$data['region'] = $geo['region'] !== null ? sanitize_text_field( $geo['region'] ) : null;
			$format[] = '%s';
		}
		if ( array_key_exists( 'timezone', $geo ) ) {
			$data['timezone'] = $geo['timezone'] !== null ? sanitize_text_field( $geo['timezone'] ) : null;
			$format[] = '%s';
		}

		if ( empty( $data ) ) return false;

		// updated_at si existe en tu tabla (tu tabla lo tiene)
		$data['updated_at'] = current_time( 'mysql' );
		$format[] = '%s';

		$where        = array( 'id' => $center_id );
		$where_format = array( '%d' );

		$ok = $this->wpdb->update( $table, $data, $where, $format, $where_format );

		if ( $ok === false ) {
			error_log( 'FWE DB update_center_geodata ERROR: ' . $this->wpdb->last_error );
			return false;
		}

		return ( $ok >= 0 );
	}

	public function update_center_latlon_by_post_id( $post_id, $lat, $lon ) {
		$table   = $this->table_centers();
		$post_id = absint( $post_id );
		if ( $post_id <= 0 ) return false;

		// Normaliza: acepta coma o punto
		$lat = is_string( $lat ) ? trim( $lat ) : $lat;
		$lon = is_string( $lon ) ? trim( $lon ) : $lon;

		if ( is_string( $lat ) ) $lat = str_replace( ',', '.', $lat );
		if ( is_string( $lon ) ) $lon = str_replace( ',', '.', $lon );

		if ( ! is_numeric( $lat ) || ! is_numeric( $lon ) ) {
			return false; // no pisa con NULL si está mal
		}

		$lat = (float) $lat;
		$lon = (float) $lon;

		// IMPORTANTE: como esto viene manual, limpiamos el geo viejo para no dejar "Perú" etc.
		return $this->wpdb->update(
			$table,
			array(
				'lat'        => $lat,
				'lon'        => $lon,
				'country'    => null,
				'region'     => null,
				'timezone'   => null,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'post_id' => $post_id ),
			array( '%f', '%f', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/* -------------------------------------------------------------------------
	 * UI helpers (listado / paginado / acciones)
	 * ---------------------------------------------------------------------- */

	/**
	 * Listado paginado + búsqueda simple.
	 */
	public function get_centers_paginated( $limit = 20, $offset = 0, $q = '' ) {
		global $wpdb;
		$table = $this->get_centers_table_name();

		$limit  = max( 1, min( 200, (int) $limit ) );
		$offset = max( 0, (int) $offset );
		$q      = is_string( $q ) ? trim( $q ) : '';

		$where = '1=1';
		$args  = array();

		if ( $q !== '' ) {
			$like = '%' . $wpdb->esc_like( $q ) . '%';
			$where .= " AND (source_slug LIKE %s OR country LIKE %s OR region LIKE %s OR timezone LIKE %s)";
			$args[] = $like;
			$args[] = $like;
			$args[] = $like;
			$args[] = $like;
		}

		$sql = "
			SELECT
				id, post_id, source_slug, geo_locked,
				lat, lon,
				country, region, timezone,
				updated_at
			FROM {$table}
			WHERE {$where}
			ORDER BY source_slug ASC
			LIMIT %d OFFSET %d
		";

		$args[] = $limit;
		$args[] = $offset;

		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	}

	public function count_centers( $q = '' ) {
		global $wpdb;
		$table = $this->get_centers_table_name();

		$q = is_string( $q ) ? trim( $q ) : '';

		$where = '1=1';
		$args  = array();

		if ( $q !== '' ) {
			$like = '%' . $wpdb->esc_like( $q ) . '%';
			$where .= " AND (source_slug LIKE %s OR country LIKE %s OR region LIKE %s OR timezone LIKE %s)";
			$args[] = $like;
			$args[] = $like;
			$args[] = $like;
			$args[] = $like;
		}

		$sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		if ( ! empty( $args ) ) {
			return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
		}

		return (int) $wpdb->get_var( $sql );
	}

	public function get_center_row_by_id( $id ) {
		global $wpdb;
		$table = $this->get_centers_table_name();
		$id    = absint( $id );
		if ( $id <= 0 ) return null;

		$sql = $wpdb->prepare(
			"SELECT * FROM {$table} WHERE id = %d LIMIT 1",
			$id
		);

		$row = $wpdb->get_row( $sql, ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	public function set_geo_locked( $id, $locked ) {
		global $wpdb;
		$table  = $this->get_centers_table_name();
		$id     = absint( $id );
		$locked = $locked ? 1 : 0;

		if ( $id <= 0 ) return false;

		$ok = $wpdb->update(
			$table,
			array(
				'geo_locked' => $locked,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		return $ok !== false;
	}

	public function clear_center_geo( $id ) {
		global $wpdb;
		$table = $this->get_centers_table_name();
		$id    = absint( $id );
		if ( $id <= 0 ) return false;

		$ok = $wpdb->update(
			$table,
			array(
				'country'    => null,
				'region'     => null,
				'timezone'   => null,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);

		// Nota: wpdb no maneja null con %s perfecto siempre.
		// Si te falla, lo reemplazo por query directa. Primero probemos así.
		return $ok !== false;
	}
	
	
		public function get_center_row_by_slug( $slug ) {
    	$table = $this->get_centers_table_name();
    	$slug  = is_string( $slug ) ? trim( $slug ) : '';
    	if ( $slug === '' ) return null;
    
    	return $this->wpdb->get_row(
    		$this->wpdb->prepare(
    			"SELECT
    				id,
    				post_id,
    				source_slug,
    				country,
    				region,
    				timezone,
    				lat,
    				lon
    			FROM {$table}
    			WHERE source_slug = %s
    			LIMIT 1",
    			$slug
    		),
    		ARRAY_A
    	);
    }


	/**
	 * Upsert en fw_forecast_daily por (center_id, forecast_date)
	 * Espera: center_id, forecast_date (Y-m-d), snow_cm, temp_min, temp_max, wind_max, precip_mm
	 */
	public function upsert_forecast_daily( array $row ) {
		$table = $this->table_forecast_daily();

		$center_id = isset($row['center_id']) ? absint($row['center_id']) : 0;
		$date      = isset($row['forecast_date']) ? (string) $row['forecast_date'] : '';

		if ( $center_id <= 0 || $date === '' ) return false;

		$sql = $this->wpdb->prepare(
			"INSERT INTO {$table}
				(center_id, forecast_date, snow_cm, temp_min, temp_max, wind_max, precip_mm, updated_at)
			 VALUES
				(%d, %s, %f, %f, %f, %f, %f, NOW())
			 ON DUPLICATE KEY UPDATE
				snow_cm   = VALUES(snow_cm),
				temp_min  = VALUES(temp_min),
				temp_max  = VALUES(temp_max),
				wind_max  = VALUES(wind_max),
				precip_mm = VALUES(precip_mm),
				updated_at = NOW()",
			$center_id,
			$date,
			isset($row['snow_cm'])   ? (float) $row['snow_cm']   : 0.0,
			isset($row['temp_min'])  ? (float) $row['temp_min']  : 0.0,
			isset($row['temp_max'])  ? (float) $row['temp_max']  : 0.0,
			isset($row['wind_max'])  ? (float) $row['wind_max']  : 0.0,
			isset($row['precip_mm']) ? (float) $row['precip_mm'] : 0.0
		);

		return $this->wpdb->query( $sql ); }
		/**
		 * Obtiene el forecast diario de un centro (desde fw_forecast_daily)
		 * 
		 * @param int $center_id
		 * @param int $days Número de días (default 7)
		 * @return array
		 */
		public function get_forecast_daily_for_center( $center_id, $days = 7 ) {
			$table = $this->table_forecast_daily();
			$center_id = absint( $center_id );
			$days = absint( $days );
			
			if ( $center_id <= 0 || $days <= 0 ) {
				return array();
			}
			
			$sql = $this->wpdb->prepare(
				"SELECT 
					forecast_date,
					snow_cm,
					temp_min,
					temp_max,
					wind_max,
					precip_mm,
					updated_at
				FROM {$table}
				WHERE center_id = %d
				ORDER BY forecast_date ASC
				LIMIT %d",
				$center_id,
				$days
			);
			
			$rows = $this->wpdb->get_results( $sql, ARRAY_A );
			
			return is_array( $rows ) ? $rows : array();
		}

}
