<?php
/**
 * Minimal admin UI to issue and manage license keys.
 * Access:  https://your-server/license-server/admin.php?token=YOUR_ADMIN_TOKEN
 *
 * Protect this file further at the web-server level (IP allow-list / basic auth)
 * for production.
 */

declare(strict_types=1);

require __DIR__ . '/config.php';
require __DIR__ . '/db.php';

$cfg   = wpps_ls_config();
$token = (string) ( $_REQUEST['token'] ?? '' );

if ( ! hash_equals( $cfg['admin_token'], $token ) || 'CHANGE_ME_to_a_long_random_string' === $cfg['admin_token'] ) {
	http_response_code( 403 );
	header( 'Content-Type: text/plain; charset=utf-8' );
	exit( 'Forbidden. Sai token, hoặc bạn chưa đổi admin_token trong config.php.' );
}

function wpps_ls_gen_key(): string {
	$raw = strtoupper( bin2hex( random_bytes( 10 ) ) ); // 20 hex chars
	return implode( '-', str_split( $raw, 5 ) );          // XXXXX-XXXXX-XXXXX-XXXXX
}

$pdo = wpps_ls_db();
$msg = '';

// Handle actions.
if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
	$act = $_POST['do'] ?? '';
	if ( 'create' === $act ) {
		$key = wpps_ls_gen_key();
		$st  = $pdo->prepare(
			'INSERT INTO licenses ( license_key, product, customer, status, expires, max_activations, note )
			 VALUES ( :k, :p, :c, "active", :e, :m, :n )'
		);
		$st->execute(
			array(
				':k' => $key,
				':p' => $cfg['product'],
				':c' => trim( (string) ( $_POST['customer'] ?? '' ) ),
				':e' => trim( (string) ( $_POST['expires'] ?? 'lifetime' ) ) ?: 'lifetime',
				':m' => max( 1, (int) ( $_POST['max_activations'] ?? 1 ) ),
				':n' => trim( (string) ( $_POST['note'] ?? '' ) ),
			)
		);
		$msg = 'Đã tạo key: ' . $key;
	} elseif ( 'toggle' === $act ) {
		$id  = (int) ( $_POST['id'] ?? 0 );
		$pdo->prepare( 'UPDATE licenses SET status = CASE status WHEN "active" THEN "disabled" ELSE "active" END WHERE id = ?' )->execute( array( $id ) );
		$msg = 'Đã đổi trạng thái key #' . $id;
	} elseif ( 'delete' === $act ) {
		$id  = (int) ( $_POST['id'] ?? 0 );
		$row = $pdo->prepare( 'SELECT license_key FROM licenses WHERE id = ?' );
		$row->execute( array( $id ) );
		$k = $row->fetch();
		if ( $k ) {
			$pdo->prepare( 'DELETE FROM activations WHERE license_key = ?' )->execute( array( $k['license_key'] ) );
			$pdo->prepare( 'DELETE FROM licenses WHERE id = ?' )->execute( array( $id ) );
			$msg = 'Đã xoá key #' . $id;
		}
	} elseif ( 'release' === $act ) {
		$pdo->prepare( 'DELETE FROM activations WHERE id = ?' )->execute( array( (int) ( $_POST['aid'] ?? 0 ) ) );
		$msg = 'Đã gỡ 1 kích hoạt.';
	}
}

$licenses = $pdo->query( 'SELECT * FROM licenses ORDER BY id DESC' )->fetchAll();

function h( $s ): string {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}
$t = h( $token );
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>WP Post Sync — License Admin</title>
<style>
	body{font:14px/1.5 system-ui,Segoe UI,Roboto,sans-serif;max-width:1000px;margin:24px auto;padding:0 16px;color:#1d2327}
	h1{font-size:20px}
	table{border-collapse:collapse;width:100%;margin-top:12px}
	th,td{border:1px solid #dcdcde;padding:6px 8px;text-align:left;vertical-align:top}
	th{background:#f6f7f7}
	code{background:#f0f0f1;padding:1px 5px;border-radius:3px}
	.card{border:1px solid #dcdcde;border-radius:6px;padding:16px;margin:16px 0;background:#fff}
	input,button{font:inherit;padding:6px 8px}
	button{cursor:pointer}
	.muted{color:#646970;font-size:12px}
	.ok{color:#007017}.off{color:#b32d2e}
	.msg{background:#e6f4ea;border:1px solid #b7dfc3;padding:8px 12px;border-radius:4px}
</style>
</head>
<body>
	<h1>WP Post Sync — License Admin</h1>
	<?php if ( $msg ) : ?><p class="msg"><?php echo h( $msg ); ?></p><?php endif; ?>

	<div class="card">
		<h2 style="margin-top:0">Tạo license key</h2>
		<form method="post">
			<input type="hidden" name="token" value="<?php echo $t; ?>">
			<input type="hidden" name="do" value="create">
			<p>Khách hàng: <input name="customer" placeholder="Tên / email"></p>
			<p>Hết hạn: <input name="expires" placeholder="lifetime hoặc 2027-12-31" value="lifetime">
			&nbsp; Số site tối đa: <input name="max_activations" type="number" min="1" value="1" style="width:70px">
			&nbsp; Ghi chú: <input name="note" placeholder="tuỳ chọn"></p>
			<button type="submit">+ Tạo key</button>
		</form>
	</div>

	<h2>Danh sách key (<?php echo count( $licenses ); ?>)</h2>
	<table>
		<thead><tr><th>#</th><th>Key</th><th>Khách</th><th>Trạng thái</th><th>Hết hạn</th><th>Kích hoạt</th><th>Hành động</th></tr></thead>
		<tbody>
		<?php foreach ( $licenses as $l ) : ?>
			<?php
			$acts = $pdo->prepare( 'SELECT * FROM activations WHERE license_key = ? ORDER BY id' );
			$acts->execute( array( $l['license_key'] ) );
			$acts = $acts->fetchAll();
			?>
			<tr>
				<td><?php echo (int) $l['id']; ?></td>
				<td><code><?php echo h( $l['license_key'] ); ?></code><br><span class="muted"><?php echo h( $l['note'] ); ?></span></td>
				<td><?php echo h( $l['customer'] ); ?></td>
				<td class="<?php echo 'active' === $l['status'] ? 'ok' : 'off'; ?>"><?php echo h( strtoupper( $l['status'] ) ); ?></td>
				<td><?php echo h( $l['expires'] ); ?></td>
				<td>
					<?php echo count( $acts ); ?>/<?php echo (int) $l['max_activations']; ?>
					<?php foreach ( $acts as $a ) : ?>
						<div class="muted">
							<?php echo h( $a['domain'] ); ?>
							<form method="post" style="display:inline">
								<input type="hidden" name="token" value="<?php echo $t; ?>">
								<input type="hidden" name="do" value="release">
								<input type="hidden" name="aid" value="<?php echo (int) $a['id']; ?>">
								<button title="Gỡ domain này" style="padding:0 5px">×</button>
							</form>
						</div>
					<?php endforeach; ?>
				</td>
				<td>
					<form method="post" style="display:inline">
						<input type="hidden" name="token" value="<?php echo $t; ?>">
						<input type="hidden" name="do" value="toggle">
						<input type="hidden" name="id" value="<?php echo (int) $l['id']; ?>">
						<button><?php echo 'active' === $l['status'] ? 'Vô hiệu' : 'Bật lại'; ?></button>
					</form>
					<form method="post" style="display:inline" onsubmit="return confirm('Xoá hẳn key này?')">
						<input type="hidden" name="token" value="<?php echo $t; ?>">
						<input type="hidden" name="do" value="delete">
						<input type="hidden" name="id" value="<?php echo (int) $l['id']; ?>">
						<button class="off">Xoá</button>
					</form>
				</td>
			</tr>
		<?php endforeach; ?>
		<?php if ( empty( $licenses ) ) : ?>
			<tr><td colspan="7">Chưa có key nào.</td></tr>
		<?php endif; ?>
		</tbody>
	</table>
	<p class="muted">Endpoint API: <code><?php echo h( ( isset( $_SERVER['HTTPS'] ) ? 'https' : 'http' ) . '://' . ( $_SERVER['HTTP_HOST'] ?? '' ) . dirname( $_SERVER['SCRIPT_NAME'] ?? '' ) ); ?>/index.php</code> — đặt vào <code>WPPS_LICENSE_API</code> ở plugin.</p>
</body>
</html>
