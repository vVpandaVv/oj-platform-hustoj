<?php
/**
 * Worksheet report detail rest module.
 *
 * @package OJAI\Dashboard
 */

declare(strict_types=1);

namespace OJAI\Dashboard\Reporting\Report\Presentation;

use OJAI\Dashboard\Contracts\Module_Interface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Worksheet report detail rest module.
 */
final class Worksheet_Report_Detail_Rest_Module implements Module_Interface {
	/**
	 * Registered.
	 *
	 * @var bool
	 */
	private bool $registered = false;

	/**
	 * Initialize worksheet report detail rest module dependencies and state.
	 *
	 * @param Worksheet_Report_Detail_Rest_Controller $controller Controller.
	 * @param Assignment_Report_Rest_Controller|null  $records Optional private assignment record routes.
	 */
	public function __construct( private Worksheet_Report_Detail_Rest_Controller $controller, private ?Assignment_Report_Rest_Controller $records = null ) {
	}

	/**
	 * Register.
	 *
	 * @return void
	 */
	public function register() {
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;
		add_action( 'rest_api_init', array( $this->controller, 'register_routes' ) );
		if ( null !== $this->records ) {
			add_action( 'rest_api_init', array( $this->records, 'register_routes' ) );
		}
	}
}
