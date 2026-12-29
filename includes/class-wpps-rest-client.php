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

 * Thin REST client for a single destination site.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPS_Rest_Client {

	private $base;
	private $user;
	private $password;

	/**
	 * @param string $url      Destination site base URL (e.g. https://site.com).
	 * @param string $user     Destination username.
	 * @param string $password Application Password.
	 */
	public function __construct( $url, $user, $password ) {
		$this->base     = untrailingslashit( esc_url_raw( $url ) );
		$this->user     = $user;
		$this->password = $password;
	}

	private function auth_header() {
		return 'Basic ' . base64_encode( $this->user . ':' . $this->password );
	}

	private function endpoint( $path ) {
		return $this->base . '/wp-json/wp/v2/' . ltrim( $path, '/' );
	}

	/**
	 * Generic request. Returns decoded body array or WP_Error.
	 */
	public function request( $method, $path, $body = null, $extra_headers = array() ) {
		$args = array(
			'method'  => $method,
			'timeout' => 30,
			'headers' => array_merge(
				array(
					'Authorization' => $this->auth_header(),
					'Accept'        => 'application/json',
				),
				$extra_headers
			),
		);

		if ( null !== $body && ! isset( $extra_headers['Content-Type'] ) ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		} elseif ( null !== $body ) {
			$args['body'] = $body; // raw (e.g. media upload)
		}

		$response = wp_remote_request( $this->endpoint( $path ), $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$msg = isset( $data['message'] ) ? $data['message'] : 'HTTP ' . $code;
			return new WP_Error( 'wpps_http_' . $code, $msg, $data );
		}

		return $data;
	}

	/**
	 * Verify connectivity + auth. Returns true or WP_Error.
	 */
	public function test() {
		$me = $this->request( 'GET', 'users/me?context=edit' );
		if ( is_wp_error( $me ) ) {
			return $me;
		}
		return true;
	}

	/**
	 * Find or create a term by name in a taxonomy. Returns remote term id or WP_Error.
	 */
	public function ensure_term( $taxonomy_rest_base, $name ) {
		$found = $this->request( 'GET', $taxonomy_rest_base . '?search=' . rawurlencode( $name ) . '&per_page=100' );
		if ( ! is_wp_error( $found ) && is_array( $found ) ) {
			foreach ( $found as $term ) {
				if ( isset( $term['name'] ) && strtolower( $term['name'] ) === strtolower( $name ) ) {
					return (int) $term['id'];
				}
			}
		}
		$created = $this->request( 'POST', $taxonomy_rest_base, array( 'name' => $name ) );
		if ( is_wp_error( $created ) ) {
			// Term may already exist (race / slug clash) -> term_exists carries id.
			$data = $created->get_error_data();
			if ( is_array( $data ) && isset( $data['data']['term_id'] ) ) {
				return (int) $data['data']['term_id'];
			}
			return $created;
		}
		return (int) $created['id'];
	}

	/**
	 * Upload a media file from a local path. Returns remote attachment id or WP_Error.
	 */
	public function upload_media( $file_path, $filename, $mime ) {
		$body = file_get_contents( $file_path ); // phpcs:ignore
		if ( false === $body ) {
			return new WP_Error( 'wpps_read_fail', 'Không đọc được file media: ' . $file_path );
		}
		$created = $this->request(
			'POST',
			'media',
			$body,
			array(
				'Content-Type'        => $mime,
				'Content-Disposition' => 'attachment; filename="' . $filename . '"',
			)
		);
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		return (int) $created['id'];
	}

	public function create_post( $rest_base, $data ) {
		return $this->request( 'POST', $rest_base, $data );
	}

	public function update_post( $rest_base, $remote_id, $data ) {
		return $this->request( 'POST', $rest_base . '/' . (int) $remote_id, $data );
	}

	public function get_post( $rest_base, $remote_id ) {
		return $this->request( 'GET', $rest_base . '/' . (int) $remote_id . '?context=edit' );
	}

	public function delete_post( $rest_base, $remote_id, $force = false ) {
		return $this->request( 'DELETE', $rest_base . '/' . (int) $remote_id . ( $force ? '?force=true' : '' ) );
	}
}
