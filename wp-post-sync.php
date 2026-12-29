<?php
/**
 * Plugin Name:       WP Post Sync
 * Plugin URI:        https://agilesoft.vn/
 * Description:        Đăng bài 1 nơi (hub) và tự động đẩy (push 1 chiều) sang nhiều site WordPress khác qua REST API. Hỗ trợ custom post type, sync ảnh/media, category/tag và lọc theo category.
 * Version:           1.0.2
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            Agilesoft
 * Author URI:        https://agilesoft.vn/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-post-sync
 *
 * Copyright (C) 2026 Agilesoft (https://agilesoft.vn/). All rights reserved.
 *
 * Mô hình: site NÀY là HUB (nơi đăng bài). Các site ĐÍCH chỉ cần bật
 * Application Password cho 1 user có quyền đăng bài. Không cần cài plugin ở site đích.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPPS_VERSION', '1.0.2' );
define( 'WPPS_FILE', __FILE__ );
define( 'WPPS_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPPS_URL', plugin_dir_url( __FILE__ ) );
define( 'WPPS_OPTION_KEY', 'wpps_settings' );
define( 'WPPS_META_REMOTE', '_wpps_remote_ids' ); // map: destination_id => remote post id

require_once WPPS_DIR . 'includes/class-wpps-security.php';
require_once WPPS_DIR . 'includes/class-wpps-license.php';
require_once WPPS_DIR . 'includes/class-wpps-settings.php';
require_once WPPS_DIR . 'includes/class-wpps-rest-client.php';
require_once WPPS_DIR . 'includes/class-wpps-sync.php';
require_once WPPS_DIR . 'includes/class-wpps-logger.php';
require_once WPPS_DIR . 'includes/class-wpps-visibility.php';
require_once WPPS_DIR . 'includes/class-wpps-updater.php';

/**
 * Bootstrap.
 */
function wpps_init() {
	WPPS_License::instance();
	WPPS_Settings::instance();
	WPPS_Sync::instance();
	WPPS_Visibility::instance();
	if ( is_admin() ) {
		WPPS_Updater::instance();
	}
}
add_action( 'plugins_loaded', 'wpps_init' );

/**
 * Default options on activation.
 */
function wpps_activate() {
	$defaults = array(
		'destinations'    => array(), // array of ['id','label','url','user','app_password','enabled']
		'post_types'      => array( 'post' ),
		'category_filter' => array(), // empty = all categories
		'sync_media'      => 1,
		'sync_terms'      => 1,
		'default_status'  => 'publish', // status to set on destination
		'content_format'  => 'blocks',  // blocks | html
		'sync_mode'       => 'manual',  // manual (chỉ khi bấm nút) | auto (tự đẩy khi publish/update)
	);
	if ( false === get_option( WPPS_OPTION_KEY ) ) {
		add_option( WPPS_OPTION_KEY, $defaults );
	}
}
register_activation_hook( __FILE__, 'wpps_activate' );

/**
 * Clean up scheduled events on deactivation.
 */
function wpps_deactivate() {
	require_once WPPS_DIR . 'includes/class-wpps-license.php';
	WPPS_License::deactivate_cron();
	wp_clear_scheduled_hook( 'wpps_do_sync' );
}
register_deactivation_hook( __FILE__, 'wpps_deactivate' );
