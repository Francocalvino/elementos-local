<?php
/*
Plugin Name: FreshWind Ski Data
Description: Obtiene datos de estaciones de esquí desde LugaresDeNieve con shortcodes individuales + CORE (tablas, sync, snapshots, geocode).
Version: 1.6.5
Author: FreshWind
*/

if (!defined('ABSPATH')) exit;

/* ============================================================
   CORE: Tablas propias + Sync desde CPT + Snapshots + Geocode
   - Tablas: {prefix}fw_centers, {prefix}fw_center_snapshot, {prefix}fw_forecast_daily
============================================================ */

define('FRESHWIND_DB_VERSION', '1.0.0');

function freshwind_table($suffix) {
    global $wpdb;
    return $wpdb->prefix . 'fw_' . $suffix;
}

/**
 * Activación: crear/actualizar tablas CORE + programar cron
 */
function freshwind_install_core_tables() {
    global $wpdb;

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $charset_collate = $wpdb->get_charset_collate();

    $t_centers   = freshwind_table('centers');
    $t_snapshot  = freshwind_table('center_snapshot');
    $t_forecast  = freshwind_table('forecast_daily');

    $sql_centers = "CREATE TABLE $t_centers (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        post_id BIGINT UNSIGNED NOT NULL,
        source_slug VARCHAR(190) DEFAULT NULL,
        country VARCHAR(80) DEFAULT NULL,
        region VARCHAR(120) DEFAULT NULL,
        timezone VARCHAR(60) DEFAULT NULL,
        lat DECIMAL(10,7) DEFAULT NULL,
        lon DECIMAL(10,7) DEFAULT NULL,
        elevation_min INT DEFAULT NULL,
        elevation_max INT DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY  (id),
        UNIQUE KEY post_id_unique (post_id),
        KEY source_slug_key (source_slug)
    ) $charset_collate;";

    $sql_snapshot = "CREATE TABLE $t_snapshot (
        center_id BIGINT UNSIGNED NOT NULL,
        scraped_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        data_json LONGTEXT NULL,
        km_pistas DECIMAL(10,2) DEFAULT NULL,
        desnivel INT DEFAULT NULL,
        lifts_total INT DEFAULT NULL,
        snowparks INT DEFAULT NULL,
        snow_min_cm DECIMAL(5,1) DEFAULT NULL,
        snow_max_cm DECIMAL(5,1) DEFAULT NULL,
        phone VARCHAR(60) DEFAULT NULL,
        PRIMARY KEY (center_id),
        KEY scraped_at_key (scraped_at)
    ) $charset_collate;";

    $sql_forecast = "CREATE TABLE $t_forecast (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        center_id BIGINT UNSIGNED NOT NULL,
        date DATE NOT NULL,
        snow_cm DECIMAL(10,2) DEFAULT NULL,
        temp_min DECIMAL(10,2) DEFAULT NULL,
        temp_max DECIMAL(10,2) DEFAULT NULL,
        wind_max DECIMAL(10,2) DEFAULT NULL,
        precip_mm DECIMAL(10,2) DEFAULT NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY center_date_unique (center_id, date),
        KEY date_key (date)
    ) $charset_collate;";

    dbDelta($sql_centers);
    dbDelta($sql_snapshot);
    dbDelta($sql_forecast);

    update_option('freshwind_db_version', FRESHWIND_DB_VERSION);

    // Programar cron al activar
    fw_schedule_daily_updates();
}
register_activation_hook(__FILE__, 'freshwind_install_core_tables');


/**
 * Slug fallback desde título (con "_" en vez de "-")
 */
function freshwind_slug_from_title_underscored($title) {
    $slug = sanitize_title($title);
    $slug = str_replace('-', '_', $slug);
    return $slug;
}

/**
 * Sync CPT ski_center -> tabla fw_centers
 * - Si NO hay station_slug en meta, genera uno desde el título (con "_")
 * - Guarda SIEMPRE en fw_centers.source_slug
 */
function freshwind_sync_centers_from_cpt() {
    global $wpdb;

    $t_centers = freshwind_table('centers');

    $posts = get_posts(array(
        'post_type'      => 'ski_center',
        'posts_per_page' => -1,
        'post_status'    => array('publish', 'draft', 'pending', 'private'),
        'orderby'        => 'ID',
        'order'          => 'ASC',
    ));

    if (!$posts) return array('synced' => 0, 'skipped' => 0);

    $synced = 0;
    $skipped = 0;

    foreach ($posts as $p) {
        $post_id = (int) $p->ID;

        $source_slug = get_post_meta($post_id, 'station_slug', true);
        $source_slug = is_string($source_slug) ? trim($source_slug) : '';

        if ($source_slug === '') {
            $source_slug = freshwind_slug_from_title_underscored($p->post_title);
        }

        $source_slug = str_replace('-', '_', $source_slug);
        $source_slug = $source_slug !== '' ? sanitize_text_field($source_slug) : null;

        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $t_centers WHERE post_id = %d LIMIT 1",
            $post_id
        ));

        if ($exists) {
            $wpdb->update(
                $t_centers,
                array('source_slug' => $source_slug),
                array('post_id' => $post_id),
                array('%s'),
                array('%d')
            );
            $synced++;
        } else {
            $ok = $wpdb->insert(
                $t_centers,
                array(
                    'post_id'     => $post_id,
                    'source_slug' => $source_slug,
                ),
                array('%d', '%s')
            );
            if ($ok) $synced++;
            else $skipped++;
        }
    }

    return array('synced' => $synced, 'skipped' => $skipped);
}

/* =========================
   ADMIN: Herramientas → FreshWind Core
========================= */
add_action('admin_menu', function () {
    add_submenu_page(
        'tools.php',
        'FreshWind Core',
        'FreshWind Core',
        'manage_options',
        'freshwind-core',
        'freshwind_core_admin_page'
    );
});

function freshwind_core_admin_page() {
    if (!current_user_can('manage_options')) return;

    $msg = '';

    if (isset($_POST['fw_install_tables']) && check_admin_referer('fw_core_actions')) {
        freshwind_install_core_tables();
        $msg = '✅ Tablas CORE creadas/actualizadas.';
    }

    if (isset($_POST['fw_sync_centers']) && check_admin_referer('fw_core_actions')) {
        $res = freshwind_sync_centers_from_cpt();
        $msg = '✅ Sync terminado. Synced: ' . intval($res['synced']) . ' | Skipped: ' . intval($res['skipped']);
    }

    echo '<div class="wrap">';
    echo '<h1>FreshWind – Core</h1>';

    if ($msg) {
        echo '<div class="updated notice"><p><strong>' . esc_html($msg) . '</strong></p></div>';
    }

    echo '<form method="post">';
    wp_nonce_field('fw_core_actions');

    echo '<p><button class="button button-primary" type="submit" name="fw_install_tables" value="1">Crear/Actualizar tablas (CORE)</button></p>';
    echo '<p><button class="button" type="submit" name="fw_sync_centers" value="1">Sincronizar centros (CPT → CORE)</button></p>';

    echo '</form>';

    echo '<hr>';

    // Botón geocode (admin-post.php)
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:10px;">';
    echo '<input type="hidden" name="action" value="fw_geocode_all_centers">';
    wp_nonce_field('fw_geocode_all_centers_action');
    echo '<p><button class="button button-primary" type="submit">Auto-geocodificar centros (lat/lon)</button></p>';
    echo '</form>';

    echo '<hr>';

    // Botón forecast (admin-post.php)
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin-top:10px;">';
    echo '<input type="hidden" name="action" value="fw_update_forecast_all">';
    wp_nonce_field('fw_update_forecast_all_action');
    echo '<p><button class="button button-primary" type="submit">Actualizar forecast (TODOS)</button></p>';
    echo '</form>';

    global $wpdb;
    echo '<hr>';
    echo '<p><strong>Prefijo detectado:</strong> ' . esc_html($wpdb->prefix) . '</p>';
    echo '<p><strong>Tablas esperadas:</strong><br>';
    echo esc_html(freshwind_table('centers')) . '<br>';
    echo esc_html(freshwind_table('center_snapshot')) . '<br>';
    echo esc_html(freshwind_table('forecast_daily')) . '</p>';

    echo '</div>';
}

/* =========================
   ADMIN NOTICES (transients)
========================= */

add_action('admin_notices', function () {
    // Geocode result
    $res = get_transient('fw_geocode_result');
    if ($res) {
        delete_transient('fw_geocode_result');

        echo '<div class="notice notice-success"><p><strong>Geocoding finalizado.</strong> OK: '
            . intval($res['ok']) . ' — Ya tenían coords: ' . intval($res['already'])
            . ' — Fallos: ' . intval($res['fail']) . '</p></div>';

        if (!empty($res['errors'])) {
            echo '<div class="notice notice-warning"><p><strong>Errores (primeros 10):</strong></p><ul style="margin-left:18px;">';
            foreach (array_slice($res['errors'], 0, 10) as $e) {
                echo '<li>' . esc_html($e) . '</li>';
            }
            echo '</ul></div>';
        }
    }

    // Forecast result
    $res2 = get_transient('fw_forecast_result');
    if ($res2) {
        delete_transient('fw_forecast_result');

        echo '<div class="notice notice-success"><p><strong>Forecast actualizado.</strong> OK: '
            . intval($res2['ok']) . ' — Fallos: ' . intval($res2['fail']) . '</p></div>';

        if (!empty($res2['errors'])) {
            echo '<div class="notice notice-warning"><p><strong>Errores (primeros 10):</strong></p><ul style="margin-left:18px;">';
            foreach (array_slice($res2['errors'], 0, 10) as $e) {
                echo '<li>' . esc_html($e) . '</li>';
            }
            echo '</ul></div>';
        }
    }
});

/* =========================
   GEO: helpers + geocoding (AUTO, robusto)
========================= */

function fw_geo_normalize_query($s) {
    $s = trim((string)$s);
    if ($s === '') return '';

    $s = preg_replace('/\([^)]*\)/', ' ', $s);
    $s = str_replace(array('_', '-', '–', '—'), ' ', $s);
    $s = preg_replace('/\b\d{2,5}\b/', ' ', $s);

    $stop = array(
        'estacion', 'estación', 'ski', 'esqui', 'esquí', 'resort',
        'centro', 'de', 'del', 'la', 'el', 'los', 'las'
    );
    $parts = preg_split('/\s+/', mb_strtolower($s));
    $parts = array_values(array_filter($parts, function($p) use ($stop){
        return $p !== '' && !in_array($p, $stop, true);
    }));

    $s = implode(' ', $parts);
    $s = trim($s);

    if ($s === '') $s = trim((string)$s);
    return $s;
}

function fw_geo_queries_for_center($title, $slug = '') {
    $out = array();

    $title = trim((string)$title);
    $slug  = trim((string)$slug);

    if ($title !== '') {
        $out[] = $title;
        $out[] = fw_geo_normalize_query($title);
    }

    if ($slug !== '') {
        $slug_words = str_replace(array('_','-'), ' ', $slug);
        $out[] = $slug_words;
        $out[] = fw_geo_normalize_query($slug_words);
    }

    $uniq = array();
    foreach ($out as $q) {
        $q = trim((string)$q);
        if ($q === '') continue;
        $k = mb_strtolower($q);
        $uniq[$k] = $q;
    }

    return array_values($uniq);
}

function fw_geo_extra_queries($title, $slug = '') {
    $title = trim((string)$title);
    $slug  = trim((string)$slug);

    $norm = function($s) {
        $s = (string)$s;
        $s = str_replace("\xC2\xA0", ' ', $s);
        $s = remove_accents($s);
        $s = mb_strtolower($s);
        $s = preg_replace('/\s+/', ' ', trim($s));
        return $s;
    };

    $norm_key = $norm($title);

    $overrides = array(
        'grandvalira'        => array('Grandvalira Andorra ski resort', 'Pas de la Casa Andorra ski resort'),
        'baqueira beret'     => array('Baqueira-Beret ski resort Spain', 'Baqueira Beret Vielha Spain'),
        'boi taull'          => array('Boí Taüll Vall de Boí Spain', 'Boi Taull ski resort Spain'),
        'boi taull resort'   => array('Boí Taüll Vall de Boí Spain'),
        'valdesqui'          => array('Valdesqui ski resort Madrid Spain'),
        'vallter 2000'       => array('Vallter 2000 ski resort Spain'),
        'espot esqui'        => array('Espot Esquí ski resort Spain'),
        'formigal panticosa' => array('Formigal ski resort Spain', 'Panticosa ski resort Spain'),
    );

    $out = array();

    if (isset($overrides[$norm_key])) {
        $out = array_merge($out, $overrides[$norm_key]);
    }

    if (empty($out)) {
        foreach ($overrides as $k => $arr) {
            if ($k !== '' && strpos($norm_key, $k) !== false) {
                $out = array_merge($out, $arr);
                break;
            }
        }
    }

    if ($title !== '') {
        $out[] = $title . ' ski resort';
        $out[] = $title . ' station de ski';
        $out[] = $title . ' ski area';
    }

    if ($slug !== '') {
        $slug_words = str_replace(array('_','-'), ' ', $slug);
        $slug_words = trim(preg_replace('/\s+/', ' ', $slug_words));
        if ($slug_words !== '') {
            $out[] = $slug_words . ' ski resort';
            $out[] = $slug_words . ' station de ski';
        }
    }

    $uniq = array();
    $clean = array();
    foreach ($out as $q) {
        $q = trim((string)$q);
        if ($q === '') continue;
        $k = $norm($q);
        if (isset($uniq[$k])) continue;
        $uniq[$k] = true;
        $clean[] = $q;
    }

    return $clean;
}

function fw_openmeteo_geocode($name, $countryCode = null) {
    $name = trim((string)$name);
    if ($name === '') return false;

    $cache_key = 'fw_geo_' . md5(mb_strtolower($name) . '|' . (string)$countryCode);
    $cached = get_transient($cache_key);
    if ($cached !== false) return $cached;

    $params = array(
        'name'     => $name,
        'count'    => 10,
        'language' => 'es',
        'format'   => 'json',
    );
    if ($countryCode) $params['countryCode'] = strtoupper($countryCode);

    $url = add_query_arg($params, 'https://geocoding-api.open-meteo.com/v1/search');

    $res = wp_remote_get($url, array(
        'timeout'    => 12,
        'user-agent' => 'Mozilla/5.0 (FreshWind Geocoder)'
    ));

    if (is_wp_error($res)) return false;
    if ((int)wp_remote_retrieve_response_code($res) !== 200) return false;

    $body = wp_remote_retrieve_body($res);
    if (!$body) return false;

    $json = json_decode($body, true);
    if (!is_array($json) || empty($json['results'])) {
        set_transient($cache_key, false, 6 * HOUR_IN_SECONDS);
        return false;
    }

    $norm = function($s) {
        $s = (string)$s;
        $s = remove_accents($s);
        $s = mb_strtolower($s);
        $s = preg_replace('/\s+/', ' ', trim($s));
        return $s;
    };

    $target = $norm($name);

    $best = null;
    foreach ($json['results'] as $r) {
        if (!empty($r['name']) && $norm($r['name']) === $target) {
            $best = $r;
            break;
        }
    }

    if (!$best) {
        $best_score = -999;
        foreach ($json['results'] as $r) {
            $score = 0;
            if (!empty($r['feature_code'])) $score += 1;
            if (!empty($r['name'])) $score += 2;
            if (empty($r['latitude']) || empty($r['longitude'])) $score -= 5;

            if ($score > $best_score) {
                $best_score = $score;
                $best = $r;
            }
        }
    }

    set_transient($cache_key, $best, 6 * HOUR_IN_SECONDS);
    return $best;
}

function fw_openmeteo_geocode_smart($title, $slug = '', $preferredCountryCodes = array()) {
    $queries = fw_geo_queries_for_center($title, $slug);

    $ccodes = $preferredCountryCodes;
    if (empty($ccodes)) $ccodes = array('ES','FR','AD','IT','CH','AT','DE');

    foreach ($queries as $q) {
        foreach ($ccodes as $cc) {
            $r = fw_openmeteo_geocode($q, $cc);
            if ($r && !empty($r['latitude']) && !empty($r['longitude'])) return $r;
        }
    }

    foreach ($queries as $q) {
        $r = fw_openmeteo_geocode($q, null);
        if ($r && !empty($r['latitude']) && !empty($r['longitude'])) return $r;
    }

    return false;
}

function fw_handle_geocode_all_centers() {
    if (!current_user_can('manage_options')) wp_die('No autorizado');
    check_admin_referer('fw_geocode_all_centers_action');

    global $wpdb;
    $t_centers = freshwind_table('centers');

    $rows = $wpdb->get_results("SELECT id, post_id, source_slug, lat, lon, country FROM $t_centers ORDER BY id ASC");
    if (!$rows) {
        set_transient('fw_geocode_result', array(
            'ok' => 0, 'already' => 0, 'fail' => 1, 'errors' => array('No hay centros en fw_centers. Primero sincroniza CPT → CORE.')
        ), 60);
        wp_redirect(wp_get_referer());
        exit;
    }

    $ok = 0; $already = 0; $fail = 0; $errors = array();

    $known_hints = array(
        'grandvalira'         => array('suffix' => 'Andorra', 'countryCode' => 'AD'),
        'baqueira beret'      => array('suffix' => 'Spain',   'countryCode' => 'ES'),
        'boi taull'           => array('suffix' => 'Spain',   'countryCode' => 'ES'),
        'boi tauell'          => array('suffix' => 'Spain',   'countryCode' => 'ES'),
        'boi taull resort'    => array('suffix' => 'Spain',   'countryCode' => 'ES'),
        'valdesqui'           => array('suffix' => 'Spain',   'countryCode' => 'ES'),
        'vallter 2000'        => array('suffix' => 'Spain',   'countryCode' => 'ES'),
        'espot esqui'         => array('suffix' => 'Spain',   'countryCode' => 'ES'),
        'formigal panticosa'  => array('suffix' => 'Spain',   'countryCode' => 'ES'),
    );

    $norm = function($s) {
        $s = remove_accents((string)$s);
        $s = mb_strtolower($s);
        $s = preg_replace('/\s+/', ' ', trim($s));
        return $s;
    };

    foreach ($rows as $r) {
        if (!empty($r->lat) && !empty($r->lon)) {
            $already++;
            continue;
        }

        $post_id = (int)$r->post_id;
        $title = $post_id ? get_the_title($post_id) : '';
        if (!$title) {
            $fail++;
            $errors[] = "Center ID {$r->id}: sin título";
            continue;
        }

        $title_n = $norm($title);

        $hint_countryCode = null;
        $hint_suffix = null;

        if (isset($known_hints[$title_n])) {
            $hint_suffix = $known_hints[$title_n]['suffix'];
            $hint_countryCode = $known_hints[$title_n]['countryCode'];
        } else {
            foreach ($known_hints as $k => $h) {
                if ($k !== '' && strpos($title_n, $k) !== false) {
                    $hint_suffix = $h['suffix'];
                    $hint_countryCode = $h['countryCode'];
                    break;
                }
            }
        }

        $queries = array();
        $queries[] = $title;

        if ($hint_suffix) {
            $queries[] = $title . ', ' . $hint_suffix;
            $queries[] = $title . ' ski resort ' . $hint_suffix;
        }

        $queries[] = $title . ' ski resort Spain';
        $queries[] = $title . ' ski resort Andorra';
        $queries[] = $title . ' ski area';
        $queries[] = $title . ' mountain';
        $queries[] = remove_accents($title);

        $queries = array_merge($queries, fw_geo_extra_queries($title, (string)$r->source_slug));
        $queries = array_values(array_unique(array_filter(array_map('trim', $queries))));

        $geo = false;
        foreach ($queries as $q) {
            $geo = fw_openmeteo_geocode($q, $hint_countryCode);
            if ($geo && !empty($geo['latitude']) && !empty($geo['longitude'])) {
                break;
            }
            usleep(120000);
        }

        if (!$geo || empty($geo['latitude']) || empty($geo['longitude'])) {
            $fail++;
            $errors[] = "{$title}: sin resultados geocoding";
            continue;
        }

        $wpdb->update(
            $t_centers,
            array(
                'lat'      => (float)$geo['latitude'],
                'lon'      => (float)$geo['longitude'],
                'country'  => isset($geo['country']) ? sanitize_text_field($geo['country']) : null,
                'region'   => isset($geo['admin1']) ? sanitize_text_field($geo['admin1']) : null,
                'timezone' => isset($geo['timezone']) ? sanitize_text_field($geo['timezone']) : null,
            ),
            array('id' => (int)$r->id),
            array('%f','%f','%s','%s','%s'),
            array('%d')
        );

        $ok++;
        usleep(180000);
    }

    set_transient('fw_geocode_result', array(
        'ok' => $ok,
        'already' => $already,
        'fail' => $fail,
        'errors' => $errors
    ), 60);

    wp_redirect(wp_get_referer());
    exit;
}
add_action('admin_post_fw_geocode_all_centers', 'fw_handle_geocode_all_centers');


/* ============================================================
   FORECAST (Open-Meteo) -> fw_forecast_daily
============================================================ */

function fw_openmeteo_fetch_daily_forecast($lat, $lon, $timezone = 'auto') {
    $lat = (float)$lat;
    $lon = (float)$lon;
    if (!$lat || !$lon) return false;

    $params = array(
        'latitude'  => $lat,
        'longitude' => $lon,
        'daily'     => 'temperature_2m_min,temperature_2m_max,precipitation_sum,windspeed_10m_max,snowfall_sum',
        'timezone'  => $timezone ? $timezone : 'auto',
    );

    $url = add_query_arg($params, 'https://api.open-meteo.com/v1/forecast');

    $res = wp_remote_get($url, array(
        'timeout'    => 12,
        'user-agent' => 'Mozilla/5.0'
    ));

    if (is_wp_error($res)) return false;
    if ((int)wp_remote_retrieve_response_code($res) !== 200) return false;

    $body = wp_remote_retrieve_body($res);
    if (!$body) return false;

    $json = json_decode($body, true);
    if (!is_array($json) || empty($json['daily']['time'])) return false;

    return $json['daily'];
}

function fw_save_daily_forecast_rows($center_id, $daily) {
    global $wpdb;
    $t_forecast = freshwind_table('forecast_daily');

    if (empty($daily['time']) || !is_array($daily['time'])) return false;

    $times = $daily['time'];
    $tmin  = $daily['temperature_2m_min'] ?? array();
    $tmax  = $daily['temperature_2m_max'] ?? array();
    $prec  = $daily['precipitation_sum'] ?? array();
    $wind  = $daily['windspeed_10m_max'] ?? array();
    $snow  = $daily['snowfall_sum'] ?? array();

    $count = count($times);
    $saved = 0;

    for ($i=0; $i<$count; $i++) {
        $date = $times[$i] ?? null;
        if (!$date) continue;

        $row = array(
            'center_id'  => (int)$center_id,
            'date'       => $date,
            'snow_cm'    => isset($snow[$i]) ? (float)$snow[$i] : null,
            'temp_min'   => isset($tmin[$i]) ? (float)$tmin[$i] : null,
            'temp_max'   => isset($tmax[$i]) ? (float)$tmax[$i] : null,
            'wind_max'   => isset($wind[$i]) ? (float)$wind[$i] : null,
            'precip_mm'  => isset($prec[$i]) ? (float)$prec[$i] : null,
        );

        $ok = $wpdb->replace($t_forecast, $row, array('%d','%s','%f','%f','%f','%f','%f'));
        if ($ok !== false) $saved++;
    }

    return $saved;
}

function fw_update_forecast_for_center($center_id) {
    global $wpdb;
    $t_centers = freshwind_table('centers');

    $c = $wpdb->get_row($wpdb->prepare("SELECT id, lat, lon, timezone FROM $t_centers WHERE id=%d LIMIT 1", (int)$center_id));
    if (!$c || empty($c->lat) || empty($c->lon)) return new WP_Error('no_coords', 'Sin lat/lon');

    $daily = fw_openmeteo_fetch_daily_forecast($c->lat, $c->lon, $c->timezone ? $c->timezone : 'auto');
    if (!$daily) return new WP_Error('no_forecast', 'No se pudo obtener forecast');

    $saved = fw_save_daily_forecast_rows((int)$c->id, $daily);
    if ($saved === false) return new WP_Error('save_failed', 'No se pudo guardar forecast');

    return $saved;
}

function fw_handle_update_forecast_all() {
    if (!current_user_can('manage_options')) wp_die('No autorizado');
    check_admin_referer('fw_update_forecast_all_action');

    global $wpdb;
    $t_centers = freshwind_table('centers');

    $rows = $wpdb->get_results("SELECT id, lat, lon FROM $t_centers ORDER BY id ASC");
    if (!$rows) {
        set_transient('fw_forecast_result', array('ok' => 0, 'fail' => 1, 'errors' => array('No hay centros en fw_centers.')), 60);
        wp_redirect(wp_get_referer());
        exit;
    }

    $ok = 0; $fail = 0; $errors = array();

    foreach ($rows as $r) {
        if (empty($r->lat) || empty($r->lon)) {
            $fail++;
            $errors[] = "Center {$r->id}: sin lat/lon";
            continue;
        }

        $res = fw_update_forecast_for_center((int)$r->id);
        if (is_wp_error($res)) {
            $fail++;
            $errors[] = "Center {$r->id}: " . $res->get_error_message();
            continue;
        }

        $ok++;
        usleep(150000);
    }

    set_transient('fw_forecast_result', array(
        'ok' => $ok,
        'fail' => $fail,
        'errors' => $errors
    ), 60);

    wp_redirect(wp_get_referer());
    exit;
}
add_action('admin_post_fw_update_forecast_all', 'fw_handle_update_forecast_all');


/* ============================================================
   SCRAPER + PARSER
============================================================ */

function freshwind_field_map() {
    return array(
        'cota maxima'           => 'cota_maxima',
        'cota minima'           => 'cota_minima',
        'desnivel'              => 'desnivel',
        'km de pistas'          => 'km_pistas',
        'km esquiables'         => 'km_pistas',
        'kilometros esquiables' => 'km_pistas',
        'terreno esquiable'     => 'terreno_esquiable',

        'numero de pistas'         => 'numero_pistas',
        'numero de pistas faciles' => 'numero_pistas',
        'pistas'                   => 'numero_pistas',

        'telefericos'         => 'telefericos',
        'telecabinas'         => 'telecabinas',
        'telesillas'          => 'telesillas',
        'telesquis'           => 'telesquis',
        'telesquís'           => 'telesquis',
        'telecuerdas'         => 'telecuerdas',
        'alfombras mecanicas' => 'alfombras_mecanicas',

        'snowparks'        => 'snowparks',
        'canones de nieve' => 'canones_nieve',
        'parte de nieve'   => 'parte_nieve',
        'telefono'         => 'telefono',
    );
}

function freshwind_allowed_ski_fields() {
    return array(
        'nombre_centro'       => 'Centro de esquí',
        'cota_maxima'         => 'Cota máxima',
        'cota_minima'         => 'Cota mínima',
        'desnivel'            => 'Desnivel',
        'km_pistas'           => 'Km de pistas',
        'numero_pistas'       => 'Número de pistas',
        'terreno_esquiable'   => 'Terreno esquiable',
        'parte_nieve'         => 'Parte de nieve',
        'telefericos'         => 'Teleféricos',
        'telecabinas'         => 'Telecabinas',
        'telesillas'          => 'Telesillas',
        'telesquis'           => 'Telesquís',
        'telecuerdas'         => 'Telecuerdas',
        'alfombras_mecanicas' => 'Alfombras mecánicas',
        'snowparks'           => 'Snowparks',
        'canones_nieve'       => 'Cañones de nieve',
        'telefono'            => 'Teléfono',
    );
}

function freshwind_normalize_label($label) {
    $label = trim(str_replace(':', '', $label));
    $label = strtolower($label);

    $label = preg_replace('/\([^)]*\)/', ' ', $label);
    $label = str_replace(array('nº', 'n°', 'nª'), 'numero', $label);
    $label = remove_accents($label);
    $label = preg_replace('/[^a-z0-9\s]/', ' ', $label);
    $label = preg_replace('/\b(m|km|kms|mts)\b/', ' ', $label);
    $label = preg_replace('/\s+/', ' ', trim($label));

    return $label;
}

function freshwind_get_station_html($station) {
    $station = sanitize_text_field($station);
    $station_for_url = str_replace('_', '-', $station);

    $cache_key = 'fw_ski_html_' . $station;
    $cached = get_transient($cache_key);
    if ($cached !== false) return $cached;

    $url = 'https://www.lugaresdenieve.com/?q=es/estacion/' . $station_for_url;

    $response = wp_remote_get($url, array(
        'timeout'    => 8,
        'user-agent' => 'Mozilla/5.0'
    ));

    if (is_wp_error($response)) return false;
    if (wp_remote_retrieve_response_code($response) !== 200) return false;

    $html = wp_remote_retrieve_body($response);
    if (!$html) return false;

    set_transient($cache_key, $html, 6 * HOUR_IN_SECONDS);
    return $html;
}

function freshwind_get_station_data($station) {
    $station = sanitize_text_field($station);
    $cache_key = 'fw_ski_data_' . $station;

    $cached = get_transient($cache_key);
    if ($cached !== false) return $cached;

    $html = freshwind_get_station_html($station);
    if (!$html) return false;

    $data = freshwind_parse_station_data($html);

    set_transient($cache_key, $data, 30 * MINUTE_IN_SECONDS);
    return $data;
}

function freshwind_clear_cache() {
    global $wpdb;
    $wpdb->query(
        "DELETE FROM {$wpdb->options}
         WHERE option_name LIKE '_transient_fw_ski_%'
            OR option_name LIKE '_transient_timeout_fw_ski_%'
            OR option_name LIKE '_transient_fw_geo_%'
            OR option_name LIKE '_transient_timeout_fw_geo_%'"
    );
}

function freshwind_xpath_literal($str) {
    if (strpos($str, "'") === false) return "'" . $str . "'";
    if (strpos($str, '"') === false) return '"' . $str . '"';

    $parts = explode("'", $str);
    $out = "concat(";
    foreach ($parts as $i => $p) {
        if ($i > 0) $out .= ", \"'\", ";
        $out .= "'" . $p . "'";
    }
    $out .= ")";
    return $out;
}

function freshwind_find_station_info_container(DOMXPath $xpath) {
    $anchors = array(
        'Cota máxima', 'Cota maxima',
        'Cota mínima', 'Cota minima',
        'Desnivel',
        'Km de pistas', 'Km esquiables',
        'Número de pistas', 'Numero de pistas',
        'Telesillas', 'Telecabinas', 'Telesquis', 'Telesquís',
        'Remontes'
    );

    $candidates = array();

    foreach ($anchors as $a) {
        $q = "//*[contains(translate(normalize-space(.), 'ÁÉÍÓÚáéíóú', 'AEIOUaeiou'), " . freshwind_xpath_literal(remove_accents($a)) . ")]";
        $list = $xpath->query($q);
        if (!$list) continue;

        for ($i = 0; $i < min(5, $list->length); $i++) {
            $n = $list->item($i);

            $ancestors = $xpath->query("ancestor-or-self::*[self::div or self::section or self::article][position()<=4]", $n);
            if ($ancestors && $ancestors->length > 0) {
                foreach ($ancestors as $an) {
                    $hash = spl_object_hash($an);
                    if (!isset($candidates[$hash])) $candidates[$hash] = array('node' => $an, 'score' => 0);
                }
            }
        }
    }

    if (empty($candidates)) {
        $body = $xpath->query("//body");
        return ($body && $body->length > 0) ? $body->item(0) : null;
    }

    foreach ($candidates as $hash => $c) {
        $txtN = remove_accents($c['node']->textContent);
        $score = 0;
        foreach ($anchors as $a) {
            if (stripos($txtN, remove_accents($a)) !== false) $score++;
        }
        $candidates[$hash]['score'] = $score;
    }

    usort($candidates, function($a, $b) {
        if ($a['score'] === $b['score']) {
            return strlen($a['node']->textContent) <=> strlen($b['node']->textContent);
        }
        return $b['score'] <=> $a['score'];
    });

    return $candidates[0]['node'];
}

function freshwind_extract_parte_nieve_url(DOMXPath $xpath) {
    $q = "//a[contains(translate(normalize-space(.), 'ÁÉÍÓÚáéíóú', 'AEIOUaeiou'), 'parte de nieve')]";
    $a = $xpath->query($q);
    if ($a && $a->length > 0) {
        $href = $a->item(0)->getAttribute('href');
        if ($href) return $href;
    }
    return '';
}

/**
 * Extrae nieve en cm desde un texto.
 * Devuelve array [min,max] o [null,null] si no encuentra.
 */
function freshwind_extract_snow_cm_from_text($text) {
    $text = strtolower(remove_accents((string)$text));
    $text = str_replace(array('–','—'), '-', $text);
    $text = preg_replace('/\s+/', ' ', $text);

    $kw = '(espesor(?: de nieve)?|nieve|nieve reciente|acumulacion|acumulacion de nieve|altura(?: de nieve)?|cm de nieve)';
    $range = '/'.$kw.'\s*[:\-]?\s*([0-9]{1,3}(?:[.,][0-9]+)?)\s*(?:\-|a)\s*([0-9]{1,3}(?:[.,][0-9]+)?)\s*cm/';
    $single = '/'.$kw.'\s*[:\-]?\s*([0-9]{1,3}(?:[.,][0-9]+)?)\s*cm/';

    if (preg_match($range, $text, $m)) {
        $min = (float) str_replace(',', '.', $m[2]);
        $max = (float) str_replace(',', '.', $m[3]);
        if ($min > $max) { $t=$min; $min=$max; $max=$t; }
        return array($min, $max);
    }

    if (preg_match($single, $text, $m)) {
        $val = (float) str_replace(',', '.', $m[2]);
        return array($val, $val);
    }

    if (preg_match_all('/\b([0-9]{1,3}(?:[.,][0-9]+)?)\s*cm\b/', $text, $mm)) {
        $vals = array();
        foreach ($mm[1] as $v) {
            $f = (float) str_replace(',', '.', $v);
            if ($f < 0 || $f > 400) continue;
            $vals[] = $f;
        }
        if (!empty($vals)) {
            return array(min($vals), max($vals));
        }
    }

    return array(null, null);
}

function freshwind_parse_station_data($html) {
    $html = preg_replace('~<br\s*/?>~i', "\n", $html);
    $html = preg_replace('~</p>\s*<p~i', "</p>\n<p", $html);
    $html = preg_replace('~</li>~i', "</li>\n", $html);
    $html = preg_replace('~</tr>~i', "</tr>\n", $html);

    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);
    $data  = array();

    $meta = $xpath->query("//meta[@property='og:title']/@content");
    if ($meta && $meta->length > 0) {
        $data['nombre_centro'] = trim($meta->item(0)->nodeValue);
    }

    $map = freshwind_field_map();

    $parte_url = freshwind_extract_parte_nieve_url($xpath);
    if ($parte_url) $data['parte_nieve_url'] = $parte_url;

    $bodyNode = $xpath->query("//body");
    $all_text = ($bodyNode && $bodyNode->length > 0) ? $bodyNode->item(0)->textContent : $dom->textContent;

    $all_text = remove_accents(strtolower($all_text));
    $all_text = preg_replace('/\s+/', ' ', $all_text);

    list($snow_min, $snow_max) = freshwind_extract_snow_cm_from_text($all_text);
    if ($snow_min !== null) {
        $data['snow_min_cm'] = $snow_min;
        $data['snow_max_cm'] = $snow_max;
    }

    if (!isset($data['desnivel']) && preg_match('/desnivel\s*[: ]*\s*([0-9]{2,5}(?:[.,][0-9]+)?)/', $all_text, $m)) {
        $data['desnivel'] = trim($m[1]) . ' m';
    }
    if (!isset($data['km_pistas']) && preg_match('/km\s+de\s+pistas\s*[: ]*\s*([0-9]{1,4}(?:[.,][0-9]+)?)/', $all_text, $m)) {
        $data['km_pistas'] = trim($m[1]) . ' km';
    }

    foreach (array('//script', '//style', '//noscript') as $q) {
        $list = $xpath->query($q);
        if ($list) {
            for ($i = $list->length - 1; $i >= 0; $i--) {
                $node = $list->item($i);
                if ($node && $node->parentNode) $node->parentNode->removeChild($node);
            }
        }
    }

    $container = freshwind_find_station_info_container($xpath);

    $container_text_check = $container ? remove_accents(strtolower($container->textContent)) : '';
    if (!$container || (strpos($container_text_check, 'desnivel') === false || strpos($container_text_check, 'km de pistas') === false)) {
        $body = $xpath->query("//body");
        if ($body && $body->length > 0) $container = $body->item(0);
    }

    if (!$container) return $data;

    $container_text = remove_accents(strtolower($container->textContent));
    $container_text = preg_replace('/\s+/', ' ', $container_text);

    if (!isset($data['snow_min_cm'])) {
        list($snow_min2, $snow_max2) = freshwind_extract_snow_cm_from_text($container_text);
        if ($snow_min2 !== null) {
            $data['snow_min_cm'] = $snow_min2;
            $data['snow_max_cm'] = $snow_max2;
        }
    }

    if (!isset($data['terreno_esquiable']) && preg_match('/terreno\s+esquiable\s*[: ]*\s*([0-9]{1,6}(?:[.,][0-9]+)?)/', $container_text, $m)) {
        $data['terreno_esquiable'] = trim($m[1]);
    }
    if (!isset($data['telefono']) && preg_match('/telefono\s*[: ]*\s*([0-9\+\s]{6,25})/', $container_text, $m)) {
        $data['telefono'] = trim(preg_replace('/\s+/', ' ', $m[1]));
    }

    $text = preg_replace('/\R+/', "\n", $container->textContent);
    $raw_lines = array_map('trim', explode("\n", $text));
    $lines = array();

    foreach ($raw_lines as $ln) {
        if ($ln === '') continue;
        $ln_l = strtolower($ln);

        if (strpos($ln_l, 'storage') !== false) continue;
        if (strpos($ln_l, 'analytics') !== false) continue;
        if (strpos($ln_l, 'metricool') !== false) continue;
        if (strpos($ln_l, 'addtoany') !== false) continue;
        if (strpos($ln_l, 'function') !== false && strpos($ln_l, 'load') !== false) continue;
        if (strpos($ln_l, 'script') !== false && strlen($ln_l) > 40) continue;

        if (preg_match('/\b\d{1,2}\/\d{1,2}\/\d{4}\b/', $ln)) continue;
        if (preg_match('/\b(19|20)\d{2}\b/', $ln) && strlen($ln) > 40) continue;

        if (preg_match('/\b\d+\s+of\s+\d+\b/i', $ln)) continue;
        if (strpos($ln_l, 'paginas') !== false) continue;

        if (strpos($ln_l, 'algun dato erroneo') !== false) continue;
        if (strpos($ln_l, 'contacte con los editores') !== false) continue;

        if (strlen($ln) > 180) continue;

        $lines[] = $ln;
    }

    $is_value_line = function($line) {
        if ($line === '') return false;
        if (preg_match('/^[\+\-]?\d/', $line)) return true;
        if (preg_match('/\b(\d+([.,]\d+)?\s*(m|km|kms|mts|%)|si|no)\b/i', $line)) return true;
        if (preg_match('/\b(cerrad|abiert|regular|buena|mala|polvo|dura)\b/i', $line)) return true;
        return false;
    };

    for ($i = 0; $i < count($lines); $i++) {
        $line = $lines[$i];
        if (strlen($line) < 2) continue;

        if (strpos($line, ':') !== false) {
            $parts = explode(':', $line, 2);
            $label = trim($parts[0]);
            $value = trim($parts[1]);

            if ($label !== '' && $value !== '') {
                $label_clean = freshwind_normalize_label($label);
                if (isset($map[$label_clean])) {
                    $data[$map[$label_clean]] = $value;
                }
            }
            continue;
        }

        if (preg_match('/^(.+?)\s+([\+\-]?\d[\d\.,]*\s*(m|km|kms|mts|%)?)$/i', $line, $m)) {
            $label = trim($m[1]);
            $value = trim($m[2]);

            $label_clean = freshwind_normalize_label($label);
            if (isset($map[$label_clean])) {
                $data[$map[$label_clean]] = $value;
            }
            continue;
        }

        if (!$is_value_line($line) && isset($lines[$i+1]) && $is_value_line($lines[$i+1])) {
            $label = $line;
            $value = $lines[$i+1];

            $label_clean = freshwind_normalize_label($label);
            if (isset($map[$label_clean])) {
                $data[$map[$label_clean]] = $value;
            }

            $i++;
            continue;
        }
    }

    return $data;
}

/* ============================================================
   SNAPSHOTS (guardar en tabla)
============================================================ */

function fw_to_float_or_null($val) {
    if ($val === null) return null;
    $s = trim((string)$val);
    if ($s === '') return null;

    $s = preg_replace('/[^0-9\.,\-]/', '', $s);
    if ($s === '' || $s === '-') return null;

    if (strpos($s, ',') !== false && strpos($s, '.') !== false) {
        $s = str_replace('.', '', $s);
        $s = str_replace(',', '.', $s);
    } else {
        $s = str_replace(',', '.', $s);
    }

    if (!is_numeric($s)) return null;
    return (float)$s;
}

function fw_calc_lifts_total($data) {
    $keys = array('telefericos','telecabinas','telesillas','telesquis','telecuerdas','alfombras_mecanicas');
    $sum = 0;
    $has_any = false;

    foreach ($keys as $k) {
        if (!isset($data[$k])) continue;
        $n = fw_to_float_or_null($data[$k]);
        if ($n === null) continue;
        $sum += (int)round($n);
        $has_any = true;
    }
    return $has_any ? $sum : null;
}

function fw_get_centers_list() {
    global $wpdb;
    $t_centers = freshwind_table('centers');

    $rows = $wpdb->get_results("SELECT id, post_id, source_slug FROM {$t_centers} ORDER BY id ASC", ARRAY_A);
    if (!$rows) return array();

    $out = array();
    foreach ($rows as $r) {
        $slug = isset($r['source_slug']) ? trim((string)$r['source_slug']) : '';
        $post_id = isset($r['post_id']) ? (int)$r['post_id'] : 0;

        $name = 'Centro #' . (int)$r['id'];
        if ($post_id) {
            $p = get_post($post_id);
            if ($p && !empty($p->post_title)) $name = $p->post_title;
        }

        $out[] = array(
            'id'   => (int)$r['id'],
            'slug' => $slug,
            'name' => $name,
        );
    }
    return $out;
}

function fw_save_snapshot_row($center_id, $data) {
    global $wpdb;

    $t_snapshot = freshwind_table('center_snapshot');

    $km_pistas   = isset($data['km_pistas']) ? fw_to_float_or_null($data['km_pistas']) : null;
    $desnivel    = isset($data['desnivel']) ? fw_to_float_or_null($data['desnivel']) : null;
    $snowparks   = isset($data['snowparks']) ? fw_to_float_or_null($data['snowparks']) : null;
    $phone       = isset($data['telefono']) ? trim((string)$data['telefono']) : null;

    $lifts_total = isset($data['lifts_total']) ? fw_to_float_or_null($data['lifts_total']) : null;
    if ($lifts_total === null) $lifts_total = fw_calc_lifts_total($data);

    $row = array(
        'center_id'   => (int)$center_id,
        'scraped_at'  => current_time('mysql'),
        'data_json'   => wp_json_encode($data, JSON_UNESCAPED_UNICODE),
        'km_pistas'   => $km_pistas,
        'desnivel'    => ($desnivel === null ? null : (int)round($desnivel)),
        'lifts_total' => ($lifts_total === null ? null : (int)round($lifts_total)),
        'snowparks'   => ($snowparks === null ? null : (int)round($snowparks)),
        'phone'       => $phone,
    );

    $ok = $wpdb->replace($t_snapshot, $row, array(
        '%d','%s','%s','%f','%d','%d','%d','%s'
    ));

    if ($ok === false) {
        return new WP_Error('db_replace_failed', $wpdb->last_error ? $wpdb->last_error : 'DB replace failed');
    }

    return true;
}

function freshwind_update_center_snapshot($center_id) {
    global $wpdb;

    $t_centers  = freshwind_table('centers');

    $center = $wpdb->get_row(
        $wpdb->prepare("SELECT * FROM $t_centers WHERE id = %d", (int)$center_id)
    );

    if (!$center || empty($center->source_slug)) return false;

    $data = freshwind_get_station_data($center->source_slug);
    if (!$data || !is_array($data) || empty($data)) return false;

    $saved = fw_save_snapshot_row((int)$center_id, $data);
    return !is_wp_error($saved);
}

function fw_handle_update_snapshots_batch() {
    if (!current_user_can('manage_options')) return;
    if (!isset($_POST['fw_update_snapshots_batch'])) return;
    check_admin_referer('fw_update_snapshots_batch_action');

    $centers = fw_get_centers_list();
    if (!$centers) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p><strong>No hay centros para procesar. Haz Sync CPT → CORE.</strong></p></div>';
        });
        return;
    }

    $ok = 0;
    $fail = 0;
    $errors = array();

    foreach ($centers as $c) {
        $slug = isset($c['slug']) ? trim($c['slug']) : '';
        if ($slug === '') {
            $fail++;
            $errors[] = ($c['name'] ?? 'Centro') . ': slug vacío';
            continue;
        }

        $data = freshwind_get_station_data($slug);
        if (!$data || !is_array($data) || empty($data)) {
            $fail++;
            $errors[] = ($c['name'] ?? 'Centro') . ' (' . $slug . '): sin datos';
            continue;
        }

        $saved = fw_save_snapshot_row($c['id'], $data);
        if (is_wp_error($saved)) {
            $fail++;
            $errors[] = ($c['name'] ?? 'Centro') . ' (' . $slug . '): ' . $saved->get_error_message();
            continue;
        }

        $ok++;
    }

    add_action('admin_notices', function () use ($ok, $fail, $errors) {
        echo '<div class="notice notice-success"><p><strong>Snapshots actualizados.</strong> OK: ' . intval($ok) . ' — Fallos: ' . intval($fail) . '</p></div>';

        if (!empty($errors)) {
            echo '<div class="notice notice-warning"><p><strong>Errores (primeros 10):</strong></p><ul style="margin-left:18px;">';
            foreach (array_slice($errors, 0, 10) as $e) {
                echo '<li>' . esc_html($e) . '</li>';
            }
            echo '</ul></div>';
        }
    });
}
add_action('admin_init', 'fw_handle_update_snapshots_batch');

/* =========================
   ADMIN: Herramientas → FreshWind Cache
========================= */
add_action('admin_menu', function () {
    add_submenu_page(
        'tools.php',
        'FreshWind Cache',
        'FreshWind Cache',
        'manage_options',
        'freshwind-cache',
        'freshwind_cache_admin_page'
    );
});

function freshwind_cache_admin_page() {
    if (!current_user_can('manage_options')) return;

    if (isset($_POST['freshwind_clear_cache']) && check_admin_referer('freshwind_clear_cache_action')) {
        freshwind_clear_cache();
        echo '<div class="updated notice"><p><strong>Cache limpiada.</strong></p></div>';
    }

    if (isset($_POST['fw_sync_centers_cache']) && check_admin_referer('fw_sync_centers_cache_action')) {
        $res = freshwind_sync_centers_from_cpt();
        echo '<div class="updated notice"><p><strong>Sync completado.</strong> Synced: '
            . intval($res['synced']) . ' | Skipped: ' . intval($res['skipped']) . '</p></div>';
    }

    if (isset($_POST['fw_update_first_snapshot']) && check_admin_referer('fw_update_first_snapshot_action')) {
        global $wpdb;

        $center_id = $wpdb->get_var(
            "SELECT id FROM " . freshwind_table('centers') . " ORDER BY id ASC LIMIT 1"
        );

        if ($center_id) {
            $ok = freshwind_update_center_snapshot($center_id);
            if ($ok) echo '<div class="updated notice"><p>Snapshot actualizado para el primer centro.</p></div>';
            else echo '<div class="notice notice-error"><p>No se pudo actualizar el snapshot (¿slug vacío o sin datos?).</p></div>';
        } else {
            echo '<div class="notice notice-error"><p>No hay centros en la base (¿hiciste Sync CPT → CORE?).</p></div>';
        }
    }

    echo '<div class="wrap">';
    echo '<h1>FreshWind – Cache</h1>';

    echo '<form method="post" style="margin-bottom:10px;">';
    wp_nonce_field('freshwind_clear_cache_action');
    echo '<p><button class="button button-primary" type="submit" name="freshwind_clear_cache" value="1">Limpiar cache</button></p>';
    echo '</form>';

    echo '<form method="post" style="margin-bottom:10px;">';
    wp_nonce_field('fw_sync_centers_cache_action');
    echo '<p><button class="button button-secondary" type="submit" name="fw_sync_centers_cache" value="1">Sincronizar centros (CPT → CORE)</button></p>';
    echo '</form>';

    echo '<form method="post" style="margin-bottom:10px;">';
    wp_nonce_field('fw_update_first_snapshot_action');
    echo '<p><button class="button" type="submit" name="fw_update_first_snapshot" value="1">Actualizar snapshot (1 centro)</button></p>';
    echo '</form>';

    echo '<form method="post">';
    wp_nonce_field('fw_update_snapshots_batch_action');
    echo '<p><button class="button button-primary" type="submit" name="fw_update_snapshots_batch" value="1">Actualizar snapshots (TODOS)</button></p>';
    echo '</form>';

    echo '</div>';
}

/* ============================================================
   SHORTCODES
============================================================ */

function freshwind_normalize_field_key($field) {
    $field = strtolower(trim(sanitize_text_field($field)));
    $field = str_replace('-', '_', $field);
    $field = preg_replace('/[^a-z0-9_]/', '', $field);
    return $field;
}

function freshwind_ski_data_shortcode($atts) {
    $atts = shortcode_atts(array(
        'station' => '',
        'field'   => ''
    ), $atts);

    if (!$atts['station'] || !$atts['field']) return '';

    $allowed = freshwind_allowed_ski_fields();
    $field   = freshwind_normalize_field_key($atts['field']);

    if (!isset($allowed[$field])) return '';

    $data = freshwind_get_station_data($atts['station']);
    if (!$data) return '';

    return isset($data[$field]) ? esc_html($data[$field]) : '';
}
add_shortcode('ski_data', 'freshwind_ski_data_shortcode');

function freshwind_ski_data_all_shortcode($atts) {
    $atts = shortcode_atts(array('station' => ''), $atts);
    if (!$atts['station']) return '';

    $data = freshwind_get_station_data($atts['station']);
    if (!$data) return 'Sin datos';

    $out = '<ul>';
    foreach ($data as $k => $v) {
        $out .= '<li><strong>' . esc_html($k) . ':</strong> ' . esc_html(is_scalar($v) ? $v : wp_json_encode($v)) . '</li>';
    }
    $out .= '</ul>';

    return $out;
}
add_shortcode('ski_data_all', 'freshwind_ski_data_all_shortcode');

/* ============================================================
   CPT: CENTROS DE SKI + META BOX (station_slug)
============================================================ */

function freshwind_register_ski_centers_cpt() {
    register_post_type('ski_center', array(
        'labels' => array(
            'name' => 'Centros de Ski',
            'singular_name' => 'Centro de Ski'
        ),
        'public'    => false,
        'show_ui'   => true,
        'menu_icon' => 'dashicons-location-alt',
        'supports'  => array('title')
    ));
}
add_action('init', 'freshwind_register_ski_centers_cpt');

function freshwind_add_station_slug_meta_box() {
    add_meta_box(
        'freshwind_station_slug',
        'Station Slug (LugaresDeNieve)',
        'freshwind_station_slug_meta_box_html',
        'ski_center'
    );
}
add_action('add_meta_boxes', 'freshwind_add_station_slug_meta_box');

function freshwind_station_slug_meta_box_html($post) {
    $value = get_post_meta($post->ID, 'station_slug', true);
    wp_nonce_field('freshwind_station_slug_save', 'freshwind_station_slug_nonce');

    echo '<input type="text" name="station_slug" value="' . esc_attr($value) . '" style="width:100%;" placeholder="ej: la-molina o la_molina">';
}

function freshwind_save_station_slug_meta($post_id) {
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
    if (!isset($_POST['freshwind_station_slug_nonce']) || !wp_verify_nonce($_POST['freshwind_station_slug_nonce'], 'freshwind_station_slug_save')) return;
    if (!current_user_can('edit_post', $post_id)) return;

    if (isset($_POST['station_slug'])) {
        update_post_meta($post_id, 'station_slug', sanitize_text_field($_POST['station_slug']));
    }
}
add_action('save_post_ski_center', 'freshwind_save_station_slug_meta');

/* ============================================================
   SHORTCODE BUSCADOR
============================================================ */

function freshwind_ski_center_search_shortcode() {
    $centers = get_posts(array(
        'post_type'      => 'ski_center',
        'posts_per_page' => -1,
        'orderby'        => 'title',
        'order'          => 'ASC'
    ));

    if (!$centers) return 'No hay centros de ski cargados.';

    $selected_id = isset($_GET['ski_center']) ? intval($_GET['ski_center']) : 0;

    ob_start();
    ?>
    <form method="get">
        <select name="ski_center" onchange="this.form.submit()">
            <option value="">Selecciona un centro</option>
            <?php foreach ($centers as $center): ?>
                <option value="<?php echo esc_attr($center->ID); ?>" <?php selected($selected_id, $center->ID); ?>>
                    <?php echo esc_html($center->post_title); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </form>
    <?php

    if ($selected_id) {
        $slug = get_post_meta($selected_id, 'station_slug', true);
        $slug = is_string($slug) ? trim($slug) : '';

        if ($slug === '') {
            $post_obj = get_post($selected_id);
            if ($post_obj) $slug = freshwind_slug_from_title_underscored($post_obj->post_title);
        } else {
            $slug = str_replace('-', '_', $slug);
        }

        if ($slug) {
            $fields = freshwind_allowed_ski_fields();
            $data   = freshwind_get_station_data($slug);

            echo '<div class="ski-center-data">';
            echo '<h2>' . esc_html(get_the_title($selected_id)) . '</h2>';

            if (!$data) {
                echo '<p>No se pudieron obtener los datos.</p>';
            } else {
                foreach ($fields as $field => $label) {
                    $val = isset($data[$field]) ? trim((string)$data[$field]) : '';
                    if ($val === '') continue;

                    if ($field === 'parte_nieve') {
                        $href = !empty($data['parte_nieve_url'])
                            ? $data['parte_nieve_url']
                            : ('https://www.lugaresdenieve.com/?q=es/estacion/' . urlencode(str_replace('_','-',$slug)));

                        echo '<p><strong>' . esc_html($label) . ':</strong> ';
                        echo '<a href="' . esc_url($href) . '" target="_blank" rel="noopener">Ver parte de nieve</a>';
                        echo '</p>';
                        continue;
                    }

                    echo '<p><strong>' . esc_html($label) . ':</strong> ' . esc_html($val) . '</p>';
                }
            }

            echo '</div>';
        }
    }

    return ob_get_clean();
}
add_shortcode('ski_center_search', 'freshwind_ski_center_search_shortcode');


/* ============================================================
   COMPARADOR (rápido): lee desde tablas fw_centers + fw_center_snapshot
   Shortcode: [ski_compare]
============================================================ */

function fw_get_centers_for_select() {
    global $wpdb;
    $t_centers = freshwind_table('centers');

    $rows = $wpdb->get_results("SELECT id, post_id FROM {$t_centers} ORDER BY id ASC", ARRAY_A);
    $out = array();

    foreach ((array)$rows as $r) {
        $post_id = (int)($r['post_id'] ?? 0);
        $name = $post_id ? get_the_title($post_id) : ('Centro #' . (int)$r['id']);
        $out[] = array(
            'id'   => (int)$r['id'],
            'name' => $name ?: ('Centro #' . (int)$r['id']),
        );
    }
    return $out;
}

function fw_get_snapshot_by_center_ids($center_ids) {
    global $wpdb;
    $t_snapshot = freshwind_table('center_snapshot');

    $center_ids = array_values(array_filter(array_map('intval', (array)$center_ids)));
    if (!$center_ids) return array();

    $placeholders = implode(',', array_fill(0, count($center_ids), '%d'));
    $sql = $wpdb->prepare("SELECT * FROM {$t_snapshot} WHERE center_id IN ($placeholders)", ...$center_ids);

    $rows = $wpdb->get_results($sql, ARRAY_A);
    $out = array();
    foreach ((array)$rows as $r) {
        $out[(int)$r['center_id']] = $r;
    }
    return $out;
}

function fw_ski_compare_shortcode($atts) {
    $atts = shortcode_atts(array(
        'max' => 3,
    ), $atts);

    $max = max(2, min(6, (int)$atts['max']));
    $centers = fw_get_centers_for_select();
    if (!$centers) return '<p>No hay centros en CORE. Primero: Sincronizar centros.</p>';

    $selected = array();
    for ($i = 1; $i <= $max; $i++) {
        $key = 'c' . $i;
        if (!empty($_GET[$key])) $selected[] = (int)$_GET[$key];
    }
    $selected = array_values(array_unique(array_filter($selected)));

    $snapshots = fw_get_snapshot_by_center_ids($selected);

    $fields = array(
        'km_pistas'   => 'Km de pistas',
        'desnivel'    => 'Desnivel',
        'lifts_total' => 'Remontes (total)',
        'snowparks'   => 'Snowparks',
        'phone'       => 'Teléfono',
        'scraped_at'  => 'Actualizado',
    );

    ob_start();

    echo '<form method="get" style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end;">';

    foreach ($_GET as $k => $v) {
        if (preg_match('/^c\d+$/', $k)) continue;
        echo '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr($v) . '">';
    }

    for ($i = 1; $i <= $max; $i++) {
        $key = 'c' . $i;
        $cur = isset($_GET[$key]) ? (int)$_GET[$key] : 0;

        echo '<div>';
        echo '<label style="display:block; font-size:12px; margin-bottom:4px;">Centro ' . $i . '</label>';
        echo '<select name="' . esc_attr($key) . '">';
        echo '<option value="">— elegir —</option>';
        foreach ($centers as $c) {
            echo '<option value="' . esc_attr($c['id']) . '" ' . selected($cur, (int)$c['id'], false) . '>'
                . esc_html($c['name']) . '</option>';
        }
        echo '</select>';
        echo '</div>';
    }

    echo '<div><button type="submit">Comparar</button></div>';
    echo '</form>';

    if (!$selected) {
        echo '<p style="margin-top:12px;">Seleccioná al menos 2 centros y tocá <strong>Comparar</strong>.</p>';
        return ob_get_clean();
    }

    echo '<div style="overflow:auto; margin-top:16px;">';
    echo '<table style="border-collapse:collapse; width:100%; min-width:700px;">';
    echo '<thead><tr>';
    echo '<th style="text-align:left; border-bottom:1px solid #ddd; padding:8px;">Métrica</th>';

    foreach ($selected as $cid) {
        $name = 'Centro #' . $cid;
        foreach ($centers as $c) {
            if ((int)$c['id'] === (int)$cid) { $name = $c['name']; break; }
        }
        echo '<th style="text-align:left; border-bottom:1px solid #ddd; padding:8px;">' . esc_html($name) . '</th>';
    }
    echo '</tr></thead>';

    echo '<tbody>';
    foreach ($fields as $field => $label) {
        echo '<tr>';
        echo '<td style="border-bottom:1px solid #eee; padding:8px;"><strong>' . esc_html($label) . '</strong></td>';

        foreach ($selected as $cid) {
            $row = $snapshots[$cid] ?? null;
            $val = $row[$field] ?? '';

            if ($field === 'scraped_at' && $val) {
                $val = date_i18n('Y-m-d H:i', strtotime($val));
            }

            if ($val === '' || $val === null) $val = '—';
            echo '<td style="border-bottom:1px solid #eee; padding:8px;">' . esc_html((string)$val) . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody>';

    echo '</table>';
    echo '</div>';

    echo '<p style="margin-top:10px; font-size:12px; opacity:0.8;">* Esto lee snapshots guardados (rápido). Para refrescar datos: Herramientas → FreshWind Cache → “Actualizar snapshots (TODOS)”.</p>';

    return ob_get_clean();
}
add_shortcode('ski_compare', 'fw_ski_compare_shortcode');


/* =========================
   CRON: Actualización automática diaria
========================= */

function fw_next_6am_timestamp() {
    $tz = wp_timezone();
    $now = new DateTime('now', $tz);
    $next = new DateTime('today 06:00:00', $tz);
    if ($next <= $now) $next->modify('+1 day');
    return $next->getTimestamp();
}

function fw_schedule_daily_updates() {
    if (!wp_next_scheduled('fw_daily_update_event')) {
        wp_schedule_event(
            fw_next_6am_timestamp(),
            'daily',
            'fw_daily_update_event'
        );
    }
}
add_action('init', 'fw_schedule_daily_updates');

function fw_clear_daily_updates() {
    wp_clear_scheduled_hook('fw_daily_update_event');
}
register_deactivation_hook(__FILE__, 'fw_clear_daily_updates');

function fw_handle_update_forecast_silent() {
    global $wpdb;
    $t_centers = freshwind_table('centers');

    $rows = $wpdb->get_results(
        "SELECT id FROM {$t_centers} WHERE lat IS NOT NULL AND lon IS NOT NULL ORDER BY id ASC"
    );

    if (!$rows) return;

    foreach ($rows as $r) {
        fw_update_forecast_for_center((int)$r->id);
        usleep(150000);
    }
}

function fw_run_daily_update() {
    $centers = fw_get_centers_list();
    if ($centers) {
        foreach ($centers as $c) {
            if (empty($c['slug'])) continue;

            $data = freshwind_get_station_data($c['slug']);
            if (!$data || !is_array($data)) continue;

            fw_save_snapshot_row($c['id'], $data);
        }
    }

    fw_handle_update_forecast_silent();
}
add_action('fw_daily_update_event', 'fw_run_daily_update');
