<?php
/**
 * Uninstall: removes every option, transient, table, capability, schedule and
 * post meta the plugin created, on every site of a network. Data in LLM Pulse
 * itself is never touched.
 *
 * @package LLMPulse
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Cleans one site.
 */
function llmpulse_uninstall_site() {
	global $wpdb;

	$options = array( 'llmpulse_settings', 'llmpulse_api_key', 'llmpulse_oauth', 'llmpulse_account_snapshot', 'llmpulse_cache_gen', 'llmpulse_last_refresh', 'llmpulse_db_version', 'llmpulse_installed_at', 'llmpulse_llms_txt', 'llmpulse_webhooks', 'llmpulse_citation_sync', 'llmpulse_drain_last', 'llmpulse_kpi_snapshot', 'llmpulse_open_alerts', 'llmpulse_last_geo_alert', 'llmpulse_url_list_id', 'llmpulse_tech_batch', 'llmpulse_annotation_error' );
	foreach ( $options as $option ) {
		delete_option( $option );
	}
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- uninstall cleanup of the plugin's own rows.
	// SEO data the site owner wrote (titles, descriptions, redirects...) is kept
	// unless they chose otherwise in SEO > Overview, like Yoast SEO and Rank Math do.
	$seo  = get_option( 'llmpulse_seo', array() );
	// Kept unless the owner unticked the option (SEO fields written by GEO Writer
	// imports count too, even on sites that never opened the SEO screen).
	$keep           = ! ( is_array( $seo ) && array_key_exists( 'keep_on_uninstall', $seo ) && empty( $seo['keep_on_uninstall'] ) );
	$transient_like = $wpdb->esc_like( '_transient_llmpulse_' ) . '%';
	$timeout_like   = $wpdb->esc_like( '_transient_timeout_llmpulse_' ) . '%';
	$option_like    = $wpdb->esc_like( 'llmpulse_' ) . '%';
	if ( $keep ) {
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR ( option_name LIKE %s AND option_name <> %s )",
				$transient_like,
				$timeout_like,
				$option_like,
				'llmpulse_seo'
			)
		);
	} else {
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$transient_like,
				$timeout_like,
				$option_like
			)
		);
	}
	$meta_like = $wpdb->esc_like( '_llmpulse_' ) . '%';
	if ( $keep ) {
		$seo_meta     = array( '_llmpulse_seo_title', '_llmpulse_meta_description', '_llmpulse_noindex', '_llmpulse_nofollow', '_llmpulse_canonical', '_llmpulse_og_image', '_llmpulse_schema_type', '_llmpulse_schema', '_llmpulse_focus' );
		$placeholders = implode( ', ', array_fill( 0, count( $seo_meta ), '%s' ) );
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s AND meta_key NOT IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- dynamic IN () placeholders built from fixed array count.
				array_merge( array( $meta_like ), $seo_meta )
			)
		);
	} else {
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
				$meta_like
			)
		);
	}
	$tables = array( 'llmpulse_bot_hits', 'llmpulse_referrals', 'llmpulse_events', 'llmpulse_404s' );
	if ( ! $keep ) {
		$tables[] = 'llmpulse_redirects';
	}
	foreach ( $tables as $table ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- plugin uninstall table drop.
	}
	// phpcs:enable

	foreach ( array( 'llmpulse_cron_drain', 'llmpulse_cron_hourly', 'llmpulse_cron_daily', 'llmpulse_cron_weekly', 'llmpulse_citation_sync', 'llmpulse_create_annotation', 'llmpulse_indexnow_flush' ) as $hook ) {
		wp_unschedule_hook( $hook );
	}

	global $wp_roles;
	if ( class_exists( 'WP_Roles' ) && ! $wp_roles instanceof WP_Roles ) {
		$wp_roles = new WP_Roles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- load roles during uninstall.
	}
	if ( $wp_roles instanceof WP_Roles ) {
		foreach ( $wp_roles->role_objects as $role ) {
			foreach ( array( 'llmpulse_view', 'llmpulse_write', 'llmpulse_manage' ) as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $llmpulse_site_id ) {
		switch_to_blog( $llmpulse_site_id );
		llmpulse_uninstall_site();
		restore_current_blog();
	}
} else {
	llmpulse_uninstall_site();
}
