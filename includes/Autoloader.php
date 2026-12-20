<?php
/**
 * PSR-4 style autoloader: LLMPulse\Admin\Pages\Overview => includes/Admin/Pages/Overview.php.
 *
 * @package LLMPulse
 */

namespace LLMPulse;

defined( 'ABSPATH' ) || exit;

/**
 * Class autoloader for the plugin namespace.
 */
final class Autoloader {

	/**
	 * Registers the autoloader once.
	 */
	public static function register() {
		spl_autoload_register( array( __CLASS__, 'load' ) );
	}

	/**
	 * Loads one class of the LLMPulse namespace.
	 *
	 * @param string $class_name Fully qualified class name.
	 */
	public static function load( $class_name ) {
		if ( 0 !== strpos( $class_name, 'LLMPulse\\' ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( 'LLMPulse\\' ) );
		$file     = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
}
