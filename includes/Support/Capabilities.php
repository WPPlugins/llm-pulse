<?php
/**
 * Plugin capabilities, granted to roles on activation.
 *
 * - llmpulse_view: read the reports (administrators, editors).
 * - llmpulse_write: GEO Writer, optimize content, annotations (administrators, editors).
 * - llmpulse_manage: connection, prompts, competitors, settings, webhooks, team, keys (administrators).
 *
 * @package LLMPulse
 */

namespace LLMPulse\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Capability names and role mapping.
 */
final class Capabilities {

	const VIEW   = 'llmpulse_view';
	const WRITE  = 'llmpulse_write';
	const MANAGE = 'llmpulse_manage';

	/**
	 * Role => capabilities granted by default.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'administrator' => array( self::VIEW, self::WRITE, self::MANAGE ),
			'editor'        => array( self::VIEW, self::WRITE ),
			'shop_manager'  => array( self::VIEW, self::WRITE ),
		);
	}

	/**
	 * Adds the capabilities to the default roles.
	 */
	public static function grant() {
		$granted = array();
		foreach ( self::defaults() as $role_name => $caps ) {
			$role = get_role( $role_name );
			if ( ! $role ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				$role->add_cap( $cap );
			}
			$granted[] = $role_name;
		}
		update_option( 'llmpulse_cap_roles', $granted, true );
	}

	/**
	 * Grants the capabilities to default roles created after activation, once
	 * per role: WooCommerce's shop_manager when WooCommerce is activated after
	 * LLM Pulse (bulk activation runs llm-pulse first). A role granted before
	 * is left alone, so capabilities removed on purpose stay removed.
	 */
	public static function grant_new_roles() {
		$done  = (array) get_option( 'llmpulse_cap_roles', array() );
		$added = false;
		foreach ( self::defaults() as $role_name => $caps ) {
			$role = in_array( $role_name, $done, true ) ? null : get_role( $role_name );
			if ( ! $role ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				$role->add_cap( $cap );
			}
			$done[] = $role_name;
			$added  = true;
		}
		if ( $added ) {
			update_option( 'llmpulse_cap_roles', $done, true );
			wp_get_current_user()->get_role_caps(); // Effective on this request already.
		}
	}

	/**
	 * Removes the capabilities from every role.
	 */
	public static function revoke() {
		global $wp_roles;
		if ( ! $wp_roles instanceof \WP_Roles ) {
			return;
		}
		foreach ( $wp_roles->role_objects as $role ) {
			foreach ( array( self::VIEW, self::WRITE, self::MANAGE ) as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}

	/**
	 * Current user can view.
	 *
	 * @return bool
	 */
	public static function can_view() {
		return current_user_can( self::VIEW ) || current_user_can( 'manage_options' );
	}

	/**
	 * Current user can write content through LLM Pulse.
	 *
	 * @return bool
	 */
	public static function can_write() {
		return current_user_can( self::WRITE ) || current_user_can( 'manage_options' );
	}

	/**
	 * Current user can manage the integration.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( self::MANAGE ) || current_user_can( 'manage_options' );
	}
}
