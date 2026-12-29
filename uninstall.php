<?php
/**
 * Uninstall cleanup. Runs only when the plugin is deleted from wp-admin.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Remove plugin options (settings contain encrypted secrets).
delete_option( 'wpps_settings' );
delete_option( 'wpps_license' );
delete_option( 'wpps_log' );

// Remove per-post meta created by the plugin.
global $wpdb;
$wpdb->query(
	"DELETE FROM {$wpdb->postmeta}
	 WHERE meta_key = '_wpps_remote_ids'
	    OR meta_key = '_wpps_exclude'
	    OR meta_key = '_wpps_hub_hidden'
	    OR meta_key = '_wpps_last_sync'
	    OR meta_key LIKE '\_wpps\_media\_%'"
);

// Clear any scheduled events.
wp_clear_scheduled_hook( 'wpps_do_sync' );
wp_clear_scheduled_hook( 'wpps_license_check' );
