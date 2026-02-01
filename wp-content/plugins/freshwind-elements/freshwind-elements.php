<?php
/**
 * Plugin Name: FreshWind Elements
 * Description: Core modular para ElemenTos (primera vertical: Ski/Nieve).
 * Version: 0.1.0
 * Author: FreshWind
 * Text Domain: freshwind-elements
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'FWE_VERSION', '0.1.0' );
define( 'FWE_PLUGIN_FILE', __FILE__ );
define( 'FWE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'FWE_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once FWE_PLUGIN_DIR . 'includes/class-plugin.php';

function freshwind_elements() {
	return FW_Elements_Plugin::instance();
}

freshwind_elements();
