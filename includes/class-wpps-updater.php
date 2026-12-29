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

 * Auto-update client: checks the license server for new versions and lets the
 * plugin update from wp-admin. Downloads are gated by the license server (a
 * fresh, short-lived ticket is fetched the moment the user updates).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPS_Updater {

	private static $instance = null;
	private $basename;
	private $slug = 'wp-post-sync';

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->basename = plugin_basename( WPPS_FILE );

		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'pre_download' ), 10, 3 );
		add_action( 'upgrader_process_complete', array( $this, 'flush_cache' ), 10, 0 );
	}

	/** Update endpoint = sibling of the license API (index.php -> update.php). */
	private function update_endpoint() {
		$api = WPPS_License::api_url();
		return preg_replace( '#/[^/]+$#', '/update.php', $api );
	}

	/**
	 * Ask the license server about the latest version. Cached in a transient.
	 *
	 * @param bool $force Bypass cache (used right before downloading).
	 * @return object|null {version, download_url, sha256, changelog, requires, requires_php, tested}
	 */
	private function get_remote( $force = false ) {
		$cache_key = 'wpps_update_info';
		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( false !== $cached ) {
				return $cached ?: null;
			}
		}

		$lic = WPPS_License::instance()->get_status();
		if ( empty( $lic['key'] ) ) {
			set_transient( $cache_key, 0, 2 * HOUR_IN_SECONDS );
			return null;
		}

		$response = wp_remote_post(
			$this->update_endpoint(),
			array(
				'timeout' => 20,
				'headers' => array( 'Accept' => 'application/json' ),
				'body'    => array(
					'license_key' => $lic['key'],
					'domain'      => WPPS_License::domain(),
					'product'     => $this->slug,
					'version'     => WPPS_VERSION,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return null; // transient: do not cache failures hard
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || empty( $body['success'] ) || empty( $body['version'] ) ) {
			set_transient( $cache_key, 0, 2 * HOUR_IN_SECONDS );
			return null;
		}

		$info = (object) array(
			'version'      => $body['version'],
			'download_url' => $body['download_url'] ?? '',
			'sha256'       => $body['sha256'] ?? '',
			'changelog'    => $body['changelog'] ?? '',
			'requires'     => $body['requires'] ?? '5.6',
			'requires_php' => $body['requires_php'] ?? '7.4',
			'tested'       => $body['tested'] ?? '',
		);
		set_transient( $cache_key, $info, 6 * HOUR_IN_SECONDS );
		return $info;
	}

	public function flush_cache() {
		delete_transient( 'wpps_update_info' );
	}

	/** Tell WordPress an update is available. */
	public function inject_update( $transient ) {
		if ( empty( $transient->checked ) ) {
			return $transient;
		}
		$info = $this->get_remote();
		if ( $info && version_compare( WPPS_VERSION, $info->version, '<' ) ) {
			$transient->response[ $this->basename ] = (object) array(
				'slug'         => $this->slug,
				'plugin'       => $this->basename,
				'new_version'  => $info->version,
				'tested'       => $info->tested,
				'requires'     => $info->requires,
				'requires_php' => $info->requires_php,
				// Marker URL our pre_download handler recognises (fresh ticket fetched then).
				'package'      => add_query_arg( 'wpps_pkg', '1', $this->update_endpoint() ),
				'url'          => home_url(),
			);
		} else {
			unset( $transient->response[ $this->basename ] );
		}
		return $transient;
	}

	/** Details popup ("View version details"). */
	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || $args->slug !== $this->slug ) {
			return $result;
		}
		$info = $this->get_remote();
		if ( ! $info ) {
			return $result;
		}
		return (object) array(
			'name'          => 'WP Post Sync',
			'slug'          => $this->slug,
			'version'       => $info->version,
			'requires'      => $info->requires,
			'requires_php'  => $info->requires_php,
			'tested'        => $info->tested,
			'sections'      => array(
				'changelog' => wpautop( esc_html( $info->changelog ) ),
			),
		);
	}

	/**
	 * Right before download: fetch a FRESH ticket and download the zip ourselves,
	 * so the package link is never stale and never public.
	 */
	public function pre_download( $reply, $package, $upgrader ) {
		if ( false === strpos( (string) $package, 'wpps_pkg=1' ) ) {
			return $reply; // not ours
		}
		$info = $this->get_remote( true );
		if ( ! $info || empty( $info->download_url ) ) {
			return new WP_Error( 'wpps_no_package', 'Không lấy được gói cập nhật (license không hợp lệ hoặc hết hạn).' );
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp = download_url( $info->download_url, 60 );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		// Optional integrity check.
		if ( ! empty( $info->sha256 ) ) {
			$got = hash_file( 'sha256', $tmp );
			if ( ! hash_equals( strtolower( $info->sha256 ), strtolower( (string) $got ) ) ) {
				@unlink( $tmp );
				return new WP_Error( 'wpps_bad_hash', 'Gói cập nhật không khớp chữ ký (SHA-256). Đã huỷ để an toàn.' );
			}
		}
		return $tmp;
	}
}
