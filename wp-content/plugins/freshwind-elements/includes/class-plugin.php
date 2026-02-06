<?php
if ( ! defined( 'ABSPATH' ) ) exit;

final class FW_Elements_Plugin {

	private static $instance = null;

	/** @var FW_Elements_DB */
	public $db;

	/** @var FW_Elements_Status */
	public $status;

	/** @var FW_Elements_Cron */
	public $cron;

	private function __construct() {
		$this->includes();
		$this->init();
	}

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function includes() {
		require_once FWE_PLUGIN_DIR . 'includes/helpers.php';
		require_once FWE_PLUGIN_DIR . 'includes/class-db.php';
		require_once FWE_PLUGIN_DIR . 'includes/class-cpt.php';
		require_once FWE_PLUGIN_DIR . 'includes/class-admin-core.php';
		require_once FWE_PLUGIN_DIR . 'includes/class-geocode.php';
		require_once __DIR__ . '/class-rest.php';
		require_once FWE_PLUGIN_DIR . 'includes/class-frontend.php';
		require_once FWE_PLUGIN_DIR . 'includes/class-ui-centers.php';
		require_once FWE_PLUGIN_DIR . 'includes/class-forecast.php';
		require_once FWE_PLUGIN_DIR . 'includes/class-status.php';
		require_once FWE_PLUGIN_DIR . 'includes/class-cron.php';
	}

	private function init() {
		$this->db = new FW_Elements_DB();
		
		// Forecast
		$forecast = new FW_Elements_Forecast( $this->db );
		
		// Status (core del MVP)
		$this->status = new FW_Elements_Status( $this->db, $forecast );

		// Cron (refresh automático de forecasts)
		$this->cron = new FW_Elements_Cron( $this->db, $forecast );

		new FW_Elements_Frontend( $this->db );

		new FW_Elements_UI_Centers();

		// REST API
		new FW_Elements_REST( $this->db );

		// CPT + metabox
		new FW_Elements_CPT();

		// Admin
		if ( is_admin() ) {
			new FW_Elements_Admin_Core( $this->db );
		}

		register_activation_hook( FWE_PLUGIN_FILE, array( $this, 'activate' ) );
		register_deactivation_hook( FWE_PLUGIN_FILE, array( $this, 'deactivate' ) );
	}

	public function activate() {
		if ( $this->db ) {
			$this->db->create_or_update_tables();
		}
		if ( $this->cron ) {
			$this->cron->schedule();
		}
	}

	public function deactivate() {
		if ( $this->cron ) {
			$this->cron->unschedule();
		}
	}
}
