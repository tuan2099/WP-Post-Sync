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

 * License manager: domain-locked key activation against a remote license server.
 *
 * The license server URL is defined by the constant WPPS_LICENSE_API (override in
 * wp-config.php) and can be filtered via `wpps_license_api`. Expected JSON contract:
 *
 *   POST {api}/
 *     body: { action: activate|deactivate|validate,
 *             license_key, domain, product, version }
 *     200 : { success: bool, status: active|expired|invalid|disabled,
 *             expires: "YYYY-MM-DD"|"lifetime"|null, message: string }
 *
 * Core syncing is gated on is_active(). Settings stay reachable so a key can be
 * entered. Status is cached and re-validated daily via cron.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPS_License {

	const OPTION   = 'wpps_license';
	const PRODUCT  = 'wp-post-sync';
	const CRON     = 'wpps_license_check';

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( self::CRON, array( $this, 'validate' ) );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CRON );
		}
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
	}

	/* ------------------------------------------------------------------ */

	public static function api_url() {
		$url = defined( 'WPPS_LICENSE_API' ) ? WPPS_LICENSE_API : 'https://your-license-server.example/wp-json/wpps-license/v1/check';
		return apply_filters( 'wpps_license_api', $url );
	}

	private function data() {
		return wp_parse_args(
			(array) get_option( self::OPTION, array() ),
			array(
				'key'        => '',
				'status'     => 'inactive', // active|expired|invalid|disabled|inactive
				'expires'    => null,
				'domain'     => '',
				'last_check' => 0,
				'message'    => '',
			)
		);
	}

	private function save( $data ) {
		update_option( self::OPTION, $data, false );
	}

	public static function domain() {
		return wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/**
	 * Is the license currently good enough to allow syncing?
	 */
	public static function is_active() {
		$self = self::instance();
		$d    = $self->data();
		if ( 'active' !== $d['status'] ) {
			return false;
		}
		if ( ! empty( $d['expires'] ) && 'lifetime' !== $d['expires'] ) {
			if ( strtotime( $d['expires'] ) < time() ) {
				return false;
			}
		}
		// Domain must match where it was activated.
		if ( ! empty( $d['domain'] ) && $d['domain'] !== self::domain() ) {
			return false;
		}
		return (bool) apply_filters( 'wpps_license_is_active', true, $d );
	}

	public function get_status() {
		return $this->data();
	}

	/* ------------------------------------------------------------------ */
	/* Remote calls                                                        */
	/* ------------------------------------------------------------------ */

	private function remote( $action, $key ) {
		$response = wp_remote_post(
			self::api_url(),
			array(
				'timeout' => 20,
				'headers' => array( 'Accept' => 'application/json' ),
				'body'    => array(
					'action'      => $action,
					'license_key' => $key,
					'domain'      => self::domain(),
					'product'     => self::PRODUCT,
					'version'     => defined( 'WPPS_VERSION' ) ? WPPS_VERSION : '',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'wpps_license_bad_response', 'Máy chủ license trả về dữ liệu không hợp lệ.' );
		}
		return $body;
	}

	public function activate( $key ) {
		$key = sanitize_text_field( $key );
		if ( '' === $key ) {
			return new WP_Error( 'wpps_license_empty', 'Vui lòng nhập license key.' );
		}
		$res = $this->remote( 'activate', $key );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$status = isset( $res['status'] ) ? sanitize_key( $res['status'] ) : ( ! empty( $res['success'] ) ? 'active' : 'invalid' );
		$this->save(
			array(
				'key'        => $key,
				'status'     => $status,
				'expires'    => isset( $res['expires'] ) ? sanitize_text_field( $res['expires'] ) : null,
				'domain'     => self::domain(),
				'last_check' => time(),
				'message'    => isset( $res['message'] ) ? sanitize_text_field( $res['message'] ) : '',
			)
		);
		return 'active' === $status ? true : new WP_Error( 'wpps_license_' . $status, $res['message'] ?? 'Kích hoạt thất bại.' );
	}

	public function deactivate() {
		$d = $this->data();
		if ( ! empty( $d['key'] ) ) {
			$this->remote( 'deactivate', $d['key'] ); // best effort
		}
		$this->save(
			array(
				'key'        => '',
				'status'     => 'inactive',
				'expires'    => null,
				'domain'     => '',
				'last_check' => time(),
				'message'    => '',
			)
		);
		return true;
	}

	/**
	 * Daily re-validation (cron).
	 */
	public function validate() {
		$d = $this->data();
		if ( empty( $d['key'] ) ) {
			return;
		}
		$res = $this->remote( 'validate', $d['key'] );
		if ( is_wp_error( $res ) ) {
			// Network blip: keep current status but note it. Grace period handled by expiry.
			$d['last_check'] = time();
			$d['message']    = 'Không kiểm tra được license: ' . $res->get_error_message();
			$this->save( $d );
			return;
		}
		$d['status']     = isset( $res['status'] ) ? sanitize_key( $res['status'] ) : 'invalid';
		$d['expires']    = isset( $res['expires'] ) ? sanitize_text_field( $res['expires'] ) : $d['expires'];
		$d['last_check'] = time();
		$d['message']    = isset( $res['message'] ) ? sanitize_text_field( $res['message'] ) : '';
		$this->save( $d );
	}

	/* ------------------------------------------------------------------ */
	/* Admin form handling                                                 */
	/* ------------------------------------------------------------------ */

	public function handle_actions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( isset( $_POST['wpps_license_activate'] ) && check_admin_referer( 'wpps_license' ) ) {
			$res = $this->activate( wp_unslash( $_POST['wpps_license_key'] ?? '' ) );
			$msg = is_wp_error( $res ) ? '❌ ' . $res->get_error_message() : '✅ Đã kích hoạt license.';
			set_transient( 'wpps_notice', $msg, 30 );
			wp_safe_redirect( admin_url( 'options-general.php?page=wpps' ) );
			exit;
		}
		if ( isset( $_POST['wpps_license_deactivate'] ) && check_admin_referer( 'wpps_license' ) ) {
			$this->deactivate();
			set_transient( 'wpps_notice', 'Đã gỡ kích hoạt license trên domain này.', 30 );
			wp_safe_redirect( admin_url( 'options-general.php?page=wpps' ) );
			exit;
		}
	}

	public static function deactivate_cron() {
		$ts = wp_next_scheduled( self::CRON );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON );
		}
	}
}
