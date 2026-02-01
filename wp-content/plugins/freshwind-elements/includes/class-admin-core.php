<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class FW_Elements_Admin_Core {

	/** @var FW_Elements_DB */
	private $db;

	const NOTICE_TRANSIENT_KEY = 'fwe_admin_notice_core';

	public function __construct( FW_Elements_DB $db ) {
		$this->db = $db;

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_post_fwe_create_tables', array( $this, 'handle_create_tables' ) );

		add_action( 'admin_post_fwe_sync_centers', array( $this, 'handle_sync_centers' ) );
		add_action( 'admin_post_fwe_geocode_all', array( $this, 'handle_geocode_all' ) );

		add_action( 'admin_notices', array( $this, 'render_notices' ) );
		
		add_action( 'admin_post_fwe_toggle_geo_lock', array( $this, 'handle_toggle_geo_lock' ) );
        add_action( 'admin_post_fwe_clear_geo', array( $this, 'handle_clear_geo' ) );
        add_action( 'admin_post_fwe_geocode_one', array( $this, 'handle_geocode_one' ) );

		
	}

	public function register_menu() {
		add_management_page(
			'FreshWind Core',
			'FreshWind Core',
			'manage_options',
			'freshwind-core',
			array( $this, 'render_page' )
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No tienes permisos para ver esta página.', 'freshwind-elements' ) );
		}

		$action_url = admin_url( 'admin-post.php' );
		?>
		<div class="wrap">
			<h1>FreshWind Core</h1>

			<p>Acciones CORE (DB). En este paso solo está activo el botón de tablas.</p>

			<hr />

			<h2>Base de datos</h2>

			<form method="post" action="<?php echo esc_url( $action_url ); ?>">
				<input type="hidden" name="action" value="fwe_create_tables" />
				<?php wp_nonce_field( 'fwe_create_tables_nonce', '_fwe_nonce' ); ?>
				<?php submit_button( 'Crear/Actualizar tablas', 'primary', 'submit', false ); ?>
			</form>

			<hr />

			<h2>Sync</h2>

			<form method="post" action="<?php echo esc_url( $action_url ); ?>">
				<input type="hidden" name="action" value="fwe_sync_centers" />
				<?php wp_nonce_field( 'fwe_sync_centers_nonce', '_fwe_nonce' ); ?>
				<?php submit_button( 'Sync CPT → CORE', 'secondary', 'submit', false ); ?>
				<p style="margin-top:8px; opacity:.8;">Crea/actualiza filas en <code><?php echo esc_html( $this->db->get_centers_table_name() ); ?></code> usando el meta <code>station_slug</code> (o genera desde título).</p>
			</form>

			<hr />

			<h2>Geocode</h2>

			<form method="post" action="<?php echo esc_url( $action_url ); ?>">
				<input type="hidden" name="action" value="fwe_geocode_all" />
				<?php wp_nonce_field( 'fwe_geocode_all_nonce', '_fwe_nonce' ); ?>
				<?php submit_button( 'Geocode TODOS', 'secondary', 'submit', false ); ?>
				<p style="margin-top:8px; opacity:.8;">Completa <code>lat/lon/country/region/timezone</code> en <code><?php echo esc_html( $this->db->get_centers_table_name() ); ?></code> usando Open-Meteo.</p>
			</form>
			
			<hr />

            <h3>Geocode (forzar)</h3>
            
            <form method="post" action="<?php echo esc_url( $action_url ); ?>">
            	<input type="hidden" name="action" value="fwe_geocode_all" />
            	<input type="hidden" name="force" value="1" />
            	<?php wp_nonce_field( 'fwe_geocode_all_nonce', '_fwe_nonce' ); ?>
            	<?php submit_button( 'Re-Geocode TODOS (forzar)', 'secondary', 'submit', false ); ?>
            	<p style="margin-top:8px; opacity:.8;">Recalcula <code>country/region/timezone</code> incluso si ya existen (útil si cambiaste lat/lon manual).</p>
            </form>

			
        <hr />
        <h2>Centros (gestión)</h2>
        
        <?php
        $q     = isset($_GET['q']) ? sanitize_text_field($_GET['q']) : '';
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        
        $per_page = 20;
        $offset   = ($paged - 1) * $per_page;
        
        $total = $this->db->count_centers( $q );
        $rows  = $this->db->get_centers_paginated( $per_page, $offset, $q );
        
        $total_pages = max(1, (int) ceil($total / $per_page));
        
        $base_url = admin_url('tools.php?page=freshwind-core');
        ?>
        
        <form method="get" action="<?php echo esc_url($base_url); ?>" style="margin: 12px 0;">
        	<input type="hidden" name="page" value="freshwind-core" />
        	<input type="text" name="q" value="<?php echo esc_attr($q); ?>" placeholder="Buscar por slug / país / región / timezone..." style="min-width: 320px;" />
        	<?php submit_button('Buscar', 'secondary', '', false); ?>
        </form>
        
        <p style="opacity:.8;">Total: <strong><?php echo (int)$total; ?></strong> — Página <?php echo (int)$paged; ?> de <?php echo (int)$total_pages; ?></p>
        
        <table class="widefat striped">
        	<thead>
        	<tr>
        		<th>ID</th>
        		<th>Slug</th>
        		<th>Post</th>
        		<th>Lat/Lon</th>
        		<th>Country</th>
        		<th>Region</th>
        		<th>Timezone</th>
        		<th>Lock</th>
        		<th>Acciones</th>
        	</tr>
        	</thead>
        	<tbody>
        	<?php if ( empty($rows) ) : ?>
        		<tr><td colspan="9">No hay centros.</td></tr>
        	<?php else : ?>
        		<?php foreach ( $rows as $r ) : ?>
        			<?php
        			$id      = (int) ($r['id'] ?? 0);
        			$post_id = (int) ($r['post_id'] ?? 0);
        			$locked  = ! empty($r['geo_locked']);
        
        			$post_link = $post_id ? get_edit_post_link($post_id, '') : '';
        			$post_title = $post_id ? get_the_title($post_id) : '(sin post)';
        			?>
        			<tr>
        				<td><?php echo $id; ?></td>
        				<td><code><?php echo esc_html($r['source_slug'] ?? ''); ?></code></td>
        				<td>
        					<?php if ( $post_link ) : ?>
        						<a href="<?php echo esc_url($post_link); ?>"><?php echo esc_html($post_title); ?></a>
        					<?php else : ?>
        						<?php echo esc_html($post_title); ?>
        					<?php endif; ?>
        				</td>
        				<td><?php echo esc_html(($r['lat'] ?? '') . ' / ' . ($r['lon'] ?? '')); ?></td>
        				<td><?php echo esc_html($r['country'] ?? ''); ?></td>
        				<td><?php echo esc_html($r['region'] ?? ''); ?></td>
        				<td><?php echo esc_html($r['timezone'] ?? ''); ?></td>
        				<td><?php echo $locked ? '🔒' : '—'; ?></td>
        				<td>
        					<?php
        					$lock_url = wp_nonce_url(
        						add_query_arg(
        							array(
        								'action' => 'fwe_toggle_geo_lock',
        								'id'     => $id,
        								'locked' => $locked ? 0 : 1,
        							),
        							admin_url('admin-post.php')
        						),
        						'fwe_toggle_geo_lock_nonce',
        						'_fwe_nonce'
        					);
        
        					$clear_url = wp_nonce_url(
        						add_query_arg(
        							array(
        								'action' => 'fwe_clear_geo',
        								'id'     => $id,
        							),
        							admin_url('admin-post.php')
        						),
        						'fwe_clear_geo_nonce',
        						'_fwe_nonce'
        					);
        
        					$geo_url = wp_nonce_url(
        						add_query_arg(
        							array(
        								'action' => 'fwe_geocode_one',
        								'id'     => $id,
        							),
        							admin_url('admin-post.php')
        						),
        						'fwe_geocode_one_nonce',
        						'_fwe_nonce'
        					);
        
        					$geo_force_url = wp_nonce_url(
        						add_query_arg(
        							array(
        								'action' => 'fwe_geocode_one',
        								'id'     => $id,
        								'force'  => 1,
        							),
        							admin_url('admin-post.php')
        						),
        						'fwe_geocode_one_nonce',
        						'_fwe_nonce'
        					);
        					?>
        
        					<a class="button button-small" href="<?php echo esc_url($lock_url); ?>">
        						<?php echo $locked ? 'Unlock' : 'Lock'; ?>
        					</a>
        
        					<a class="button button-small" href="<?php echo esc_url($geo_url); ?>">
        						Geocode
        					</a>
        
        					<a class="button button-small" href="<?php echo esc_url($geo_force_url); ?>">
        						Forzar
        					</a>
        
        					<a class="button button-small" href="<?php echo esc_url($clear_url); ?>"
        					   onclick="return confirm('¿Seguro? Esto borra country/region/timezone (solo si NO está locked).');">
        						Limpiar GEO
        					</a>
        				</td>
        			</tr>
        		<?php endforeach; ?>
        	<?php endif; ?>
        	</tbody>
        </table>
        
        <?php if ( $total_pages > 1 ) : ?>
        	<div style="margin-top:12px;">
        		<?php for ( $i=1; $i <= $total_pages; $i++ ) : ?>
        			<?php
        			$page_url = add_query_arg(
        				array(
        					'page'  => 'freshwind-core',
        					'paged' => $i,
        					'q'     => $q,
        				),
        				admin_url('tools.php')
        			);
        			?>
        			<a class="button button-small <?php echo $i === $paged ? 'button-primary' : ''; ?>"
        			   href="<?php echo esc_url($page_url); ?>">
        				<?php echo (int)$i; ?>
        			</a>
        		<?php endfor; ?>
        	</div>
        <?php endif; ?>

			
			

		</div>
		<?php
	}

	public function handle_create_tables() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No tienes permisos para ejecutar esta acción.', 'freshwind-elements' ) );
		}

		check_admin_referer( 'fwe_create_tables_nonce', '_fwe_nonce' );

		$result = $this->db->create_or_update_tables();

		set_transient(
			self::NOTICE_TRANSIENT_KEY,
			array(
				'type' => 'success',
				'text' => 'Tablas creadas/actualizadas: ' . esc_html( implode( ', ', array_values( $result ) ) ),
			),
			30
		);

		wp_safe_redirect( admin_url( 'tools.php?page=freshwind-core' ) );
		exit;
	}

	public function render_notices() {
		if ( ! is_admin() ) return;
		if ( empty( $_GET['page'] ) || 'freshwind-core' !== $_GET['page'] ) return;

		$notice = get_transient( self::NOTICE_TRANSIENT_KEY );
		if ( ! $notice ) return;

		delete_transient( self::NOTICE_TRANSIENT_KEY );

		$type = ! empty( $notice['type'] ) ? $notice['type'] : 'info';
		$text = ! empty( $notice['text'] ) ? $notice['text'] : '';

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $text )
		);
	}

	/**
	 * Sync CPT -> CORE (centers)
	 */
	public function handle_sync_centers() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'No tienes permisos para ejecutar esta acción.', 'freshwind-elements' ) );
		}

		check_admin_referer( 'fwe_sync_centers_nonce', '_fwe_nonce' );

		$posts = get_posts( array(
			'post_type'      => 'ski_center',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		) );

		$synced  = 0;
		$skipped = 0;

		foreach ( $posts as $post_id ) {
			$meta_slug = get_post_meta( $post_id, 'station_slug', true );
			$meta_slug = is_string( $meta_slug ) ? trim( $meta_slug ) : '';

			// Si no hay meta, usa título
			$final_slug = $meta_slug !== '' ? $meta_slug : get_the_title( $post_id );
			$final_slug = is_string( $final_slug ) ? trim( $final_slug ) : '';

			if ( $final_slug === '' ) {
				$skipped++;
				continue;
			}

			// 1) Upsert center
			$this->db->upsert_center( $post_id, $final_slug );

			// 2) Traer lat/lon del CPT (meta real)
			$lat = get_post_meta( $post_id, 'station_lat', true );
			$lon = get_post_meta( $post_id, 'station_lon', true );

			$lat = is_string( $lat ) ? trim( $lat ) : $lat;
			$lon = is_string( $lon ) ? trim( $lon ) : $lon;

			// Normaliza coma decimal por si acaso
			if ( is_string( $lat ) ) $lat = str_replace( ',', '.', $lat );
			if ( is_string( $lon ) ) $lon = str_replace( ',', '.', $lon );

			// 3) Si hay lat/lon válidos, forzar update en la tabla
			if ( $lat !== '' && $lon !== '' && is_numeric( $lat ) && is_numeric( $lon ) ) {
				$ok = $this->db->update_center_latlon_by_post_id( $post_id, (float) $lat, (float) $lon );
				error_log( 'FWE SYNC LATLON post_id=' . $post_id . ' lat=' . $lat . ' lon=' . $lon . ' ok=' . var_export( $ok, true ) );
			} else {
				error_log( 'FWE SYNC LATLON SKIP post_id=' . $post_id . ' lat=' . var_export( $lat, true ) . ' lon=' . var_export( $lon, true ) );
			}

			$synced++;
		}

		set_transient(
			self::NOTICE_TRANSIENT_KEY,
			array(
				'type' => 'success',
				'text' => "Sync terminado. Synced: {$synced} | Skipped: {$skipped}",
			),
			30
		);

		wp_safe_redirect( admin_url( 'tools.php?page=freshwind-core' ) );
		exit;
	}

	/**
	 * Geocode ALL:
	 * - Si tiene lat/lon -> reverse geocode (country/region/timezone)
	 * - Si NO tiene lat/lon -> forward por nombre (y guarda también lat/lon)
	 */
	public function handle_geocode_all() {
    	if ( ! current_user_can( 'manage_options' ) ) {
    		wp_die( esc_html__( 'No tienes permisos para ejecutar esta acción.', 'freshwind-elements' ) );
    	}
    
    	check_admin_referer( 'fwe_geocode_all_nonce', '_fwe_nonce' );
    
    	$force = ! empty( $_POST['force'] );
    
    	error_log('FWE GEOCODE START force=' . ($force ? '1' : '0'));
    
    	$geocoder = new FW_Elements_Geocode();
    	$rows = $this->db->get_all_centers_rows();
    
    	// Si hay error SQL o null, lo vemos ya
    	if ( ! is_array( $rows ) ) {
    		error_log('FWE GEOCODE rows NOT array. Type=' . gettype($rows));
    		$rows = array();
    	}
    
    	error_log('FWE GEOCODE rows_count=' . count($rows));
    
    	$updated = 0;
    	$skipped = 0;
    	$failed  = 0;
    
    	foreach ( $rows as $row ) {
    
    		$center_id = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
    		$post_id   = isset( $row['post_id'] ) ? absint( $row['post_id'] ) : 0;
    
    		if ( $center_id <= 0 || $post_id <= 0 ) {
    			$failed++;
    			error_log('FWE GEOCODE FAIL invalid ids center_id=' . $center_id . ' post_id=' . $post_id);
    			continue;
    		}
    
    		// Si está locked, siempre skip (aunque force)
    		$geo_locked = ! empty( $row['geo_locked'] );
    		if ( $geo_locked ) {
    			$skipped++;
    			error_log('FWE GEOCODE SKIP locked center_id=' . $center_id . ' post_id=' . $post_id);
    			continue;
    		}
    
    		$lat = isset( $row['lat'] ) ? $row['lat'] : '';
    		$lon = isset( $row['lon'] ) ? $row['lon'] : '';
    
    		$has_geo = ( ! empty( $row['country'] ) || ! empty( $row['region'] ) || ! empty( $row['timezone'] ) );
    
    		// Si ya tiene geo y NO es force => skip
    		if ( $has_geo && ! $force ) {
    			$skipped++;
    			error_log('FWE GEOCODE SKIP already_has_geo center_id=' . $center_id);
    			continue;
    		}
    
    		// Reverse si hay lat/lon, si no forward por nombre
    		if ( $lat !== '' && $lon !== '' ) {
    			$geo = $geocoder->geocode_latlon( $lat, $lon );
    		} else {
    			$name = get_the_title( $post_id );
    			$geo = $geocoder->geocode_name( $name );
    		}
    
    		if ( is_wp_error( $geo ) ) {
    			$failed++;
    			error_log( 'FWE GEOCODE FAIL center_id=' . $center_id . ' post_id=' . $post_id . ' err=' . $geo->get_error_message() );
    			continue;
    		}
    
    		$ok = $this->db->update_center_geodata( $center_id, $geo );
    
    		if ( $ok ) {
    			$updated++;
    			error_log('FWE GEOCODE OK center_id=' . $center_id . ' post_id=' . $post_id);
    		} else {
    			$failed++;
    			error_log('FWE GEOCODE FAIL db_update center_id=' . $center_id . ' post_id=' . $post_id);
    		}
    	}
    
    	set_transient(
    		self::NOTICE_TRANSIENT_KEY,
    		array(
    			'type' => 'success',
    			'text' => "Geocode terminado. Updated: {$updated} | Skipped: {$skipped} | Failed: {$failed} | Rows: " . count($rows) . " | Force: " . ($force ? '1' : '0'),
    		),
    		30
    	);
    
    	wp_safe_redirect( admin_url( 'tools.php?page=freshwind-core' ) );
    	exit;
    }

    public function handle_toggle_geo_lock() {
    	if ( ! current_user_can( 'manage_options' ) ) {
    		wp_die( 'No tienes permisos.' );
    	}
    	check_admin_referer( 'fwe_toggle_geo_lock_nonce', '_fwe_nonce' );
    
    	$id     = isset($_GET['id']) ? absint($_GET['id']) : 0;
    	$locked = isset($_GET['locked']) ? (int) $_GET['locked'] : 0;
    
    	if ( $id <= 0 ) {
    		set_transient(self::NOTICE_TRANSIENT_KEY, array('type'=>'error','text'=>'ID inválido.'), 30);
    		wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    		exit;
    	}
    
    	$ok = $this->db->set_geo_locked( $id, $locked );
    
    	set_transient(
    		self::NOTICE_TRANSIENT_KEY,
    		array(
    			'type' => $ok ? 'success' : 'error',
    			'text' => $ok ? 'Geo lock actualizado.' : 'No se pudo actualizar geo lock.',
    		),
    		30
    	);
    
    	wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    	exit;
    }
    
    public function handle_clear_geo() {
    	if ( ! current_user_can( 'manage_options' ) ) {
    		wp_die( 'No tienes permisos.' );
    	}
    	check_admin_referer( 'fwe_clear_geo_nonce', '_fwe_nonce' );
    
    	$id = isset($_GET['id']) ? absint($_GET['id']) : 0;
    	if ( $id <= 0 ) {
    		set_transient(self::NOTICE_TRANSIENT_KEY, array('type'=>'error','text'=>'ID inválido.'), 30);
    		wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    		exit;
    	}
    
    	$row = $this->db->get_center_row_by_id( $id );
    	if ( ! $row ) {
    		set_transient(self::NOTICE_TRANSIENT_KEY, array('type'=>'error','text'=>'Centro no encontrado.'), 30);
    		wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    		exit;
    	}
    
    	if ( ! empty($row['geo_locked']) ) {
    		set_transient(self::NOTICE_TRANSIENT_KEY, array('type'=>'warning','text'=>'Ese centro está LOCKED. Desbloquéalo para limpiar.'), 30);
    		wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    		exit;
    	}
    
    	$ok = $this->db->clear_center_geo( $id );
    
    	set_transient(
    		self::NOTICE_TRANSIENT_KEY,
    		array(
    			'type' => $ok ? 'success' : 'error',
    			'text' => $ok ? 'GEO limpiado (country/region/timezone).' : 'No se pudo limpiar.',
    		),
    		30
    	);
    
    	wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    	exit;
    }
    
    public function handle_geocode_one() {
    	if ( ! current_user_can( 'manage_options' ) ) {
    		wp_die( 'No tienes permisos.' );
    	}
    	check_admin_referer( 'fwe_geocode_one_nonce', '_fwe_nonce' );
    
    	$id    = isset($_GET['id']) ? absint($_GET['id']) : 0;
    	$force = ! empty($_GET['force']) ? 1 : 0;
    
    	if ( $id <= 0 ) {
    		set_transient(self::NOTICE_TRANSIENT_KEY, array('type'=>'error','text'=>'ID inválido.'), 30);
    		wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    		exit;
    	}
    
    	$row = $this->db->get_center_row_by_id( $id );
    	if ( ! $row ) {
    		set_transient(self::NOTICE_TRANSIENT_KEY, array('type'=>'error','text'=>'Centro no encontrado.'), 30);
    		wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    		exit;
    	}
    
    	if ( ! $force && ! empty($row['geo_locked']) ) {
    		set_transient(self::NOTICE_TRANSIENT_KEY, array('type'=>'warning','text'=>'Está LOCKED. Usa “Forzar” si quieres recalcular igual.'), 30);
    		wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    		exit;
    	}
    
    	$geocoder = new FW_Elements_Geocode();
    
    	$lat = isset($row['lat']) ? $row['lat'] : '';
    	$lon = isset($row['lon']) ? $row['lon'] : '';
    
    	if ( $lat !== '' && $lon !== '' ) {
    		$geo = $geocoder->geocode_latlon( $lat, $lon );
    	} else {
    		$post_id = isset($row['post_id']) ? absint($row['post_id']) : 0;
    		$name = $post_id ? get_the_title($post_id) : ( $row['source_slug'] ?? '' );
    		$geo = $geocoder->geocode_name( $name );
    	}
    
    	if ( is_wp_error($geo) ) {
    		set_transient(self::NOTICE_TRANSIENT_KEY, array('type'=>'error','text'=>'Geocode falló: '.$geo->get_error_message()), 30);
    		wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    		exit;
    	}
    
    	$ok = $this->db->update_center_geodata( $id, $geo );
    
    	set_transient(
    		self::NOTICE_TRANSIENT_KEY,
    		array(
    			'type' => $ok ? 'success' : 'error',
    			'text' => $ok ? 'Centro geocodificado.' : 'No se pudo guardar en DB.',
    		),
    		30
    	);
    
    	wp_safe_redirect( admin_url('tools.php?page=freshwind-core') );
    	exit;
    }


}
