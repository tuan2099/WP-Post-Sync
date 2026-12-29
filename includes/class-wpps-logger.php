<?php
/**
 * Part of WP Post Sync.
 *
 * @package   WP_Post_Sync
 * @author    Agilesoft <https://agilesoft.vn/>
 * @copyright 2026 Agilesoft (https://agilesoft.vn/)
 * @license   GPL-2.0-or-later
 */

/**

 * Lightweight logger stored in an option (ring buffer, last 200 entries).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPS_Logger {

	const OPTION = 'wpps_log';
	const MAX    = 200;

	/**
	 * @param string $level info|success|error
	 */
	public static function log( $message, $level = 'info', $context = array() ) {
		$log   = get_option( self::OPTION, array() );
		$log[] = array(
			'time'    => current_time( 'mysql' ),
			'level'   => $level,
			'message' => $message,
			'context' => $context,
		);
		if ( count( $log ) > self::MAX ) {
			$log = array_slice( $log, -self::MAX );
		}
		update_option( self::OPTION, $log, false );
	}

	public static function get() {
		return array_reverse( get_option( self::OPTION, array() ) );
	}

	public static function clear() {
		delete_option( self::OPTION );
	}
}
