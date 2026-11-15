<?php
/**
 * ErrorDetective module wiring.
 *
 * @package Ravnsight\Detective
 */

namespace Ravnsight\Detective\Modules\ErrorDetective;

use Ravnsight\Detective\Core\ModuleInterface;

defined( 'ABSPATH' ) || exit;

final class Module implements ModuleInterface {

	/**
	 * Module key.
	 *
	 * @return string
	 */
	public static function key() {
		return 'error_detective';
	}

	/**
	 * Arm the handlers.
	 */
	public function boot() {
		Handler::arm();
		// Keep the table→plugin attribution index fresh, off the front-end hot path.
		if ( is_admin() ) {
			\Ravnsight\Detective\Support\TableAttributor::register_maintenance();
		}
	}
}
