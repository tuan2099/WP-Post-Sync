<?php
/**
 * WP Post Sync — License Server (PHP + SQLite).
 *
 * Single endpoint. Accepts POST with:
 *   action      = activate | deactivate | validate
 *   license_key = the key
 *   domain      = requesting site host
 *   product     = product slug
 *   version     = plugin version (informational)
 *
 * Responds JSON:
 *   { success: bool, status: active|expired|invalid|disabled,
 *     expires: "YYYY-MM-DD"|"lifetime"|null, message: string }
 *
 * This matches WPPS_License in the plugin. Point WPPS_LICENSE_API at this file's URL.
 */

declare(strict_types=1);

header( 'Content-Type: application/json; charset=utf-8' );
header( 'X-Content-Type-Options: nosniff' );
header( 'Referrer-Policy: no-referrer' );

$config_file = __DIR__ . '/config.php';
if ( ! is_file( $config_file ) ) {
	http_response_code( 500 );
	echo json_encode( array( 'success' => false, 'status' => 'invalid', 'message' => 'Server chưa cấu hình (thiếu config.php).' ) );
	exit;
}
require $config_file;
require __DIR__ . '/db.php';

/** JSON response helper. */
function wpps_ls_respond( bool $success, string $status, $expires, string $message, int $code = 200 ): void {
	http_response_code( $code );
	echo json_encode(
		array(
			'success' => $success,
			'status'  => $status,
			'expires' => $expires,
			'message' => $message,
		)
	);
	exit;
}

if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
	wpps_ls_respond( false, 'invalid', null, 'Chỉ chấp nhận POST.', 405 );
}

$cfg = wpps_ls_config();

// Optional referrer allow-list.
if ( ! empty( $cfg['allowed_referrer_hosts'] ) ) {
	$ref  = $_SERVER['HTTP_REFERER'] ?? '';
	$host = $ref ? parse_url( $ref, PHP_URL_HOST ) : '';
	if ( ! in_array( $host, $cfg['allowed_referrer_hosts'], true ) ) {
		wpps_ls_respond( false, 'invalid', null, 'Nguồn không được phép.', 403 );
	}
}

// Accept form-encoded (wp_remote_post default) or JSON body.
$in = $_POST;
if ( empty( $in ) ) {
	$raw = file_get_contents( 'php://input' );
	$j   = json_decode( (string) $raw, true );
	if ( is_array( $j ) ) {
		$in = $j;
	}
}

$action  = preg_replace( '/[^a-z]/', '', strtolower( (string) ( $in['action'] ?? '' ) ) );
$key     = trim( (string) ( $in['license_key'] ?? '' ) );
$domain  = strtolower( trim( (string) ( $in['domain'] ?? '' ) ) );
$product = preg_replace( '/[^a-z0-9\-]/', '', (string) ( $in['product'] ?? $cfg['product'] ) );

// Normalise domain (strip scheme / path if a URL was sent).
if ( false !== strpos( $domain, '/' ) ) {
	$domain = (string) parse_url( ( strpos( $domain, 'http' ) === 0 ? '' : 'http://' ) . $domain, PHP_URL_HOST );
}

if ( '' === $key || '' === $domain || '' === $product ) {
	wpps_ls_respond( false, 'invalid', null, 'Thiếu tham số bắt buộc.', 400 );
}
if ( ! in_array( $action, array( 'activate', 'deactivate', 'validate' ), true ) ) {
	wpps_ls_respond( false, 'invalid', null, 'Hành động không hợp lệ.', 400 );
}

$lic = wpps_ls_find( $key, $product );

if ( null === $lic ) {
	wpps_ls_respond( false, 'invalid', null, 'License key không tồn tại.' );
}
if ( 'disabled' === $lic['status'] ) {
	wpps_ls_respond( false, 'disabled', $lic['expires'], 'License đã bị vô hiệu hoá.' );
}
if ( wpps_ls_is_expired( $lic['expires'] ) ) {
	wpps_ls_respond( false, 'expired', $lic['expires'], 'License đã hết hạn (' . $lic['expires'] . ').' );
}

switch ( $action ) {

	case 'activate':
		if ( ! wpps_ls_has_domain( $key, $domain ) ) {
			$used = wpps_ls_active_count( $key );
			if ( $used >= (int) $lic['max_activations'] ) {
				wpps_ls_respond(
					false,
					'invalid',
					$lic['expires'],
					'Đã đạt giới hạn kích hoạt (' . $lic['max_activations'] . ' site). Gỡ bớt domain cũ trước.'
				);
			}
			wpps_ls_add_activation( $key, $domain, $product );
		} else {
			wpps_ls_touch( $key, $domain );
		}
		wpps_ls_respond( true, 'active', $lic['expires'], 'Kích hoạt thành công.' );
		break;

	case 'validate':
		if ( ! wpps_ls_has_domain( $key, $domain ) ) {
			wpps_ls_respond( false, 'invalid', $lic['expires'], 'Domain chưa được kích hoạt.' );
		}
		wpps_ls_touch( $key, $domain );
		wpps_ls_respond( true, 'active', $lic['expires'], 'License hợp lệ.' );
		break;

	case 'deactivate':
		wpps_ls_remove_activation( $key, $domain );
		wpps_ls_respond( true, 'inactive', $lic['expires'], 'Đã gỡ kích hoạt domain này.' );
		break;
}
