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

 * Admin settings UI: destinations, filters, connection test, log, meta box.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPS_Settings {

	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_save' ) );
		add_action( 'admin_init', array( $this, 'maybe_test' ) );

		// Per-post meta box.
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_meta_box' ) );
	}

	public function menu() {
		add_options_page(
			'WP Post Sync',
			'WP Post Sync',
			'manage_options',
			'wpps',
			array( $this, 'render_page' )
		);
	}

	private function get() {
		return get_option( WPPS_OPTION_KEY, array() );
	}

	/* ------------------------------------------------------------------ */
	/* Save settings                                                       */
	/* ------------------------------------------------------------------ */

	public function maybe_save() {
		if ( ! isset( $_POST['wpps_save'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'wpps_save_settings' ) ) {
			return;
		}

		$settings = $this->get();

		// Destinations.
		$destinations = array();
		$rows         = isset( $_POST['dest'] ) ? (array) wp_unslash( $_POST['dest'] ) : array();
		foreach ( $rows as $row ) {
			$label = sanitize_text_field( $row['label'] ?? '' );
			$url   = esc_url_raw( trim( $row['url'] ?? '' ) );
			if ( empty( $url ) && empty( $label ) ) {
				continue; // skip empty row
			}
			$id = ! empty( $row['id'] ) ? sanitize_key( $row['id'] ) : 'd' . wp_generate_password( 6, false, false );

			// Preserve existing password if the field was left blank.
			$existing_pw = '';
			foreach ( (array) ( $settings['destinations'] ?? array() ) as $old ) {
				if ( ( $old['id'] ?? '' ) === $id ) {
					$existing_pw = $old['app_password'] ?? '';
				}
			}
			$pw = trim( $row['app_password'] ?? '' );
			// New password typed -> encrypt at rest. Blank -> keep existing (already encrypted).
			$stored_pw = '' !== $pw ? WPPS_Security::encrypt( $pw ) : $existing_pw;

			if ( '' !== $url && ! WPPS_Security::is_secure_url( $url ) ) {
				add_settings_error( 'wpps', 'insecure', 'Cảnh báo: ' . esc_html( $url ) . ' không dùng HTTPS. Application Password yêu cầu HTTPS.', 'error' );
			}

			$destinations[] = array(
				'id'           => $id,
				'label'        => $label ? $label : $url,
				'url'          => $url,
				'user'         => sanitize_text_field( $row['user'] ?? '' ),
				'app_password' => $stored_pw,
				'enabled'      => ! empty( $row['enabled'] ) ? 1 : 0,
			);
		}
		$settings['destinations'] = $destinations;

		$settings['post_types']      = isset( $_POST['post_types'] ) ? array_map( 'sanitize_key', (array) $_POST['post_types'] ) : array();
		$settings['category_filter'] = isset( $_POST['category_filter'] ) ? array_map( 'intval', (array) $_POST['category_filter'] ) : array();
		$settings['sync_media']      = ! empty( $_POST['sync_media'] ) ? 1 : 0;
		$settings['sync_terms']      = ! empty( $_POST['sync_terms'] ) ? 1 : 0;
		$settings['default_status']  = sanitize_key( $_POST['default_status'] ?? 'publish' );
		$settings['content_format']  = ( 'html' === ( $_POST['content_format'] ?? '' ) ) ? 'html' : 'blocks';
		$settings['sync_mode']       = ( 'auto' === ( $_POST['sync_mode'] ?? '' ) ) ? 'auto' : 'manual';

		update_option( WPPS_OPTION_KEY, $settings );

		add_settings_error( 'wpps', 'saved', 'Đã lưu cấu hình.', 'updated' );
		set_transient( 'wpps_notice', 'Đã lưu cấu hình.', 30 );
		wp_safe_redirect( admin_url( 'options-general.php?page=wpps&saved=1' ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Test connection                                                     */
	/* ------------------------------------------------------------------ */

	public function maybe_test() {
		if ( ! isset( $_GET['wpps_test'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'wpps_test' );
		$id       = sanitize_key( $_GET['wpps_test'] );
		$settings = $this->get();
		foreach ( (array) ( $settings['destinations'] ?? array() ) as $dest ) {
			if ( $dest['id'] === $id ) {
				$client = new WPPS_Rest_Client( $dest['url'], $dest['user'], WPPS_Security::decrypt( $dest['app_password'] ) );
				$res    = $client->test();
				$msg    = is_wp_error( $res )
					? '❌ ' . $dest['label'] . ': ' . $res->get_error_message()
					: '✅ ' . $dest['label'] . ': kết nối OK';
				set_transient( 'wpps_notice', $msg, 30 );
				break;
			}
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=wpps' ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Render                                                              */
	/* ------------------------------------------------------------------ */

	public function render_page() {
		$s            = $this->get();
		$destinations = (array) ( $s['destinations'] ?? array() );
		$notice       = get_transient( 'wpps_notice' );
		if ( $notice ) {
			delete_transient( 'wpps_notice' );
		}
		?>
		<div class="wrap">
			<h1>WP Post Sync</h1>
			<p>Site này là <strong>HUB</strong>: đăng bài ở đây sẽ tự động đẩy (push 1 chiều) sang các site đích bên dưới.</p>

			<?php if ( $notice ) : ?>
				<div class="notice notice-info is-dismissible"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>

			<?php $this->render_license_box(); ?>

			<form method="post" action="">
				<?php wp_nonce_field( 'wpps_save_settings' ); ?>

				<h2>Site đích</h2>
				<p class="description">Mỗi site đích chỉ cần 1 user có quyền đăng bài + 1 <em>Application Password</em>
					(Users → Profile → Application Passwords ở site đích). Không cần cài plugin ở site đích.</p>

				<table class="widefat striped" id="wpps-dest-table">
					<thead>
						<tr>
							<th>Bật</th><th>Tên gợi nhớ</th><th>URL site đích</th>
							<th>Username</th><th>Application Password</th><th></th>
						</tr>
					</thead>
					<tbody>
						<?php
						$rows = $destinations ? $destinations : array( array() );
						foreach ( $rows as $i => $d ) :
							?>
							<tr>
								<td><input type="checkbox" name="dest[<?php echo $i; ?>][enabled]" value="1" <?php checked( ! empty( $d['enabled'] ) ); ?>></td>
								<td><input type="hidden" name="dest[<?php echo $i; ?>][id]" value="<?php echo esc_attr( $d['id'] ?? '' ); ?>">
									<input type="text" name="dest[<?php echo $i; ?>][label]" value="<?php echo esc_attr( $d['label'] ?? '' ); ?>" placeholder="Site B"></td>
								<td><input type="url" class="regular-text" name="dest[<?php echo $i; ?>][url]" value="<?php echo esc_attr( $d['url'] ?? '' ); ?>" placeholder="https://siteb.com"></td>
								<td><input type="text" name="dest[<?php echo $i; ?>][user]" value="<?php echo esc_attr( $d['user'] ?? '' ); ?>" placeholder="admin"></td>
								<td><input type="text" name="dest[<?php echo $i; ?>][app_password]" value="" placeholder="<?php echo ! empty( $d['app_password'] ) ? '•••• (giữ nguyên)' : 'xxxx xxxx xxxx xxxx'; ?>" autocomplete="off"></td>
								<td>
									<?php if ( ! empty( $d['id'] ) ) : ?>
										<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'options-general.php?page=wpps&wpps_test=' . $d['id'] ), 'wpps_test' ) ); ?>">Test</a>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p><button type="button" class="button" onclick="wppsAddRow()">+ Thêm site đích</button></p>

				<h2>Phạm vi đồng bộ</h2>
				<table class="form-table">
					<tr>
						<th scope="row">Chế độ đồng bộ</th>
						<td>
							<?php $mode = ! empty( $s['sync_mode'] ) ? $s['sync_mode'] : 'manual'; ?>
							<label style="display:block;margin-bottom:6px;">
								<input type="radio" name="sync_mode" value="manual" <?php checked( 'manual', $mode ); ?>>
								<strong>Thủ công (mặc định)</strong> — không tự đẩy. Chỉ đồng bộ bài nào khi bạn mở bài và bấm nút <em>"Đồng bộ ngay"</em>.
							</label>
							<label style="display:block;">
								<input type="radio" name="sync_mode" value="auto" <?php checked( 'auto', $mode ); ?>>
								<strong>Tự động</strong> — tự đẩy mỗi khi đăng/cập nhật bài (theo bộ lọc bên dưới).
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Loại nội dung (post types)</th>
						<td>
							<?php
							$pts      = get_post_types( array( 'public' => true ), 'objects' );
							$selected = (array) ( $s['post_types'] ?? array( 'post' ) );
							foreach ( $pts as $pt ) :
								if ( 'attachment' === $pt->name ) {
									continue;
								}
								?>
								<label style="display:inline-block;margin-right:12px;">
									<input type="checkbox" name="post_types[]" value="<?php echo esc_attr( $pt->name ); ?>" <?php checked( in_array( $pt->name, $selected, true ) ); ?>>
									<?php echo esc_html( $pt->labels->singular_name . ' (' . $pt->name . ')' ); ?>
								</label>
							<?php endforeach; ?>
							<p class="description">Tích cả Custom Post Type nếu muốn sync CPT (CPT cần bật <code>show_in_rest</code>).</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Lọc theo chuyên mục</th>
						<td>
							<?php
							$cats   = get_categories( array( 'hide_empty' => false ) );
							$chosen = (array) ( $s['category_filter'] ?? array() );
							?>
							<select name="category_filter[]" multiple size="6" style="min-width:260px;">
								<?php foreach ( $cats as $cat ) : ?>
									<option value="<?php echo (int) $cat->term_id; ?>" <?php echo in_array( $cat->term_id, array_map( 'intval', $chosen ), true ) ? 'selected' : ''; ?>>
										<?php echo esc_html( $cat->name ); ?>
									</option>
								<?php endforeach; ?>
							</select>
							<p class="description">Để trống = sync tất cả. Chọn 1 hoặc nhiều chuyên mục để chỉ sync bài thuộc chúng (vd: <em>news-press</em>).</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Tùy chọn</th>
						<td>
							<label><input type="checkbox" name="sync_media" value="1" <?php checked( ! empty( $s['sync_media'] ) ); ?>> Sync ảnh đại diện & ảnh trong bài</label><br>
							<label><input type="checkbox" name="sync_terms" value="1" <?php checked( ! empty( $s['sync_terms'] ) ); ?>> Sync Category & Tag (tạo mới nếu chưa có)</label>
						</td>
					</tr>
					<tr>
						<th scope="row">Trạng thái ở site đích</th>
						<td>
							<select name="default_status">
								<?php foreach ( array( 'publish' => 'Xuất bản ngay', 'draft' => 'Nháp', 'pending' => 'Chờ duyệt' ) as $k => $v ) : ?>
									<option value="<?php echo esc_attr( $k ); ?>" <?php selected( ( $s['default_status'] ?? 'publish' ), $k ); ?>><?php echo esc_html( $v ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">Định dạng nội dung</th>
						<td>
							<?php $fmt = ! empty( $s['content_format'] ) ? $s['content_format'] : 'blocks'; ?>
							<label style="display:block;margin-bottom:6px;">
								<input type="radio" name="content_format" value="blocks" <?php checked( 'blocks', $fmt ); ?>>
								<strong>Block (giữ nguyên)</strong> — gửi nguyên block Gutenberg. Dùng khi hub và site đích cùng bộ plugin/block.
							</label>
							<label style="display:block;">
								<input type="radio" name="content_format" value="html" <?php checked( 'html', $fmt ); ?>>
								<strong>HTML thuần (khuyến nghị khi khác plugin)</strong> — render sẵn thành HTML, bỏ block markup. Tránh lỗi "editor has crashed" ở site đích khi site đích không có block của hub.
							</label>
						</td>
					</tr>
				</table>

				<p><button type="submit" name="wpps_save" class="button button-primary">Lưu cấu hình</button></p>
			</form>

			<hr>
			<h2>Nhật ký đồng bộ</h2>
			<table class="widefat striped">
				<thead><tr><th style="width:160px;">Thời gian</th><th style="width:90px;">Mức</th><th>Thông điệp</th></tr></thead>
				<tbody>
					<?php
					$log = WPPS_Logger::get();
					if ( empty( $log ) ) {
						echo '<tr><td colspan="3">Chưa có log.</td></tr>';
					} else {
						foreach ( array_slice( $log, 0, 50 ) as $entry ) {
							$color = 'error' === $entry['level'] ? '#b32d2e' : ( 'success' === $entry['level'] ? '#2271b1' : '#555' );
							printf(
								'<tr><td>%s</td><td style="color:%s;font-weight:600;">%s</td><td>%s</td></tr>',
								esc_html( $entry['time'] ),
								esc_attr( $color ),
								esc_html( $entry['level'] ),
								esc_html( $entry['message'] )
							);
						}
					}
					?>
				</tbody>
			</table>
		</div>

		<script>
		function wppsAddRow() {
			var tbody = document.querySelector('#wpps-dest-table tbody');
			var i = tbody.querySelectorAll('tr').length;
			var tr = document.createElement('tr');
			tr.innerHTML =
				'<td><input type="checkbox" name="dest['+i+'][enabled]" value="1" checked></td>' +
				'<td><input type="hidden" name="dest['+i+'][id]" value=""><input type="text" name="dest['+i+'][label]" placeholder="Site"></td>' +
				'<td><input type="url" class="regular-text" name="dest['+i+'][url]" placeholder="https://site.com"></td>' +
				'<td><input type="text" name="dest['+i+'][user]" placeholder="admin"></td>' +
				'<td><input type="text" name="dest['+i+'][app_password]" placeholder="xxxx xxxx xxxx xxxx" autocomplete="off"></td>' +
				'<td></td>';
			tbody.appendChild(tr);
		}
		</script>
		<?php
	}

	/**
	 * License activation box.
	 */
	private function render_license_box() {
		$lic    = WPPS_License::instance()->get_status();
		$active = WPPS_License::is_active();
		$color  = $active ? '#2271b1' : '#b32d2e';
		?>
		<div class="card" style="max-width:720px;border-left:4px solid <?php echo esc_attr( $color ); ?>;padding:12px 16px;">
			<h2 style="margin-top:0;">License</h2>
			<form method="post" action="">
				<?php wp_nonce_field( 'wpps_license' ); ?>
				<p>
					Trạng thái:
					<strong style="color:<?php echo esc_attr( $color ); ?>;"><?php echo esc_html( strtoupper( $lic['status'] ) ); ?></strong>
					<?php if ( ! empty( $lic['expires'] ) ) : ?>
						&nbsp;·&nbsp; Hết hạn: <strong><?php echo esc_html( $lic['expires'] ); ?></strong>
					<?php endif; ?>
					<?php if ( ! empty( $lic['domain'] ) ) : ?>
						&nbsp;·&nbsp; Domain: <code><?php echo esc_html( $lic['domain'] ); ?></code>
					<?php endif; ?>
				</p>
				<?php if ( ! empty( $lic['message'] ) ) : ?>
					<p class="description"><?php echo esc_html( $lic['message'] ); ?></p>
				<?php endif; ?>

				<?php if ( $active ) : ?>
					<p>License đang hoạt động cho domain này.</p>
					<button type="submit" name="wpps_license_deactivate" class="button">Gỡ kích hoạt</button>
				<?php else : ?>
					<p><input type="text" name="wpps_license_key" class="regular-text" value="<?php echo esc_attr( $lic['key'] ); ?>" placeholder="Nhập license key" autocomplete="off"></p>
					<button type="submit" name="wpps_license_activate" class="button button-primary">Kích hoạt</button>
					<p class="description" style="color:#b32d2e;">⚠ Chức năng đồng bộ chỉ chạy khi license đã kích hoạt hợp lệ.</p>
				<?php endif; ?>
			</form>
		</div>
		<br>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Per-post meta box                                                   */
	/* ------------------------------------------------------------------ */

	public function add_meta_box() {
		$s   = $this->get();
		$pts = (array) ( $s['post_types'] ?? array( 'post' ) );
		foreach ( $pts as $pt ) {
			add_meta_box( 'wpps_box', 'WP Post Sync', array( $this, 'render_meta_box' ), $pt, 'side' );
		}
	}

	public function render_meta_box( $post ) {
		wp_nonce_field( 'wpps_meta', 'wpps_meta_nonce' );
		echo '<input type="hidden" name="wpps_meta_submitted" value="1">';
		$s         = $this->get();
		$exclude   = get_post_meta( $post->ID, '_wpps_exclude', true );
		$last      = get_post_meta( $post->ID, '_wpps_last_sync', true );
		$remote    = get_post_meta( $post->ID, WPPS_META_REMOTE, true );
		$sync_link = wp_nonce_url( admin_url( 'admin-post.php?action=wpps_manual_sync&post=' . $post->ID ), 'wpps_manual_' . $post->ID );
		?>
		<?php $hub_hidden = get_post_meta( $post->ID, '_wpps_hub_hidden', true ); ?>
		<p><label><input type="checkbox" name="wpps_exclude" value="1" <?php checked( $exclude ); ?>> Không đồng bộ bài này</label></p>
		<p style="padding-top:6px;border-top:1px solid #eee;">
			<label><input type="checkbox" name="wpps_hub_hidden" value="1" <?php checked( $hub_hidden ); ?>> <strong>Chỉ hiển thị trên site đích</strong> (ẩn ở hub)</label>
			<span class="description" style="display:block;margin-top:4px;">Bài vẫn được đẩy sang site đích, nhưng không hiện ở trang chủ / chuyên mục / tìm kiếm / feed của site này.</span>
		</p>
		<?php
		// Per-post destination selection.
		$all_dests = array_filter(
			(array) ( $s['destinations'] ?? array() ),
			static function ( $d ) {
				return ! empty( $d['enabled'] ) && ! empty( $d['url'] );
			}
		);
		$chosen = get_post_meta( $post->ID, '_wpps_targets', true );
		$has_sel = is_array( $chosen );
		if ( $all_dests ) :
			?>
			<div style="padding-top:6px;border-top:1px solid #eee;margin-top:6px;">
				<strong>Đẩy sang site:</strong>
				<span class="description" style="display:block;margin:2px 0 6px;">Bỏ trống = tất cả site bên dưới.</span>
				<?php foreach ( $all_dests as $d ) : ?>
					<label style="display:block;">
						<input type="checkbox" name="wpps_targets[]" value="<?php echo esc_attr( $d['id'] ); ?>"
							<?php checked( ! $has_sel || in_array( (string) $d['id'], array_map( 'strval', $chosen ), true ) ); ?>>
						<?php echo esc_html( $d['label'] ); ?>
					</label>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<?php if ( $last ) : ?>
			<p>Lần sync cuối: <strong><?php echo esc_html( $last ); ?></strong></p>
		<?php endif; ?>
		<?php if ( is_array( $remote ) && $remote ) : ?>
			<p>Đã sync tới <?php echo count( $remote ); ?> site.</p>
		<?php endif; ?>
		<?php if ( 'publish' === $post->post_status ) : ?>
			<p><a href="<?php echo esc_url( $sync_link ); ?>" class="button">Đồng bộ ngay</a></p>
		<?php endif; ?>
		<?php
	}

	public function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['wpps_meta_nonce'] ) || ! wp_verify_nonce( $_POST['wpps_meta_nonce'], 'wpps_meta' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if ( ! empty( $_POST['wpps_exclude'] ) ) {
			update_post_meta( $post_id, '_wpps_exclude', 1 );
		} else {
			delete_post_meta( $post_id, '_wpps_exclude' );
		}

		WPPS_Visibility::save( $post_id, ! empty( $_POST['wpps_hub_hidden'] ) );

		// Per-post destination targets. Only store valid, configured destination ids.
		if ( isset( $_POST['wpps_meta_submitted'] ) || isset( $_POST['wpps_targets'] ) ) {
			$s        = $this->get();
			$valid    = array();
			foreach ( (array) ( $s['destinations'] ?? array() ) as $d ) {
				if ( ! empty( $d['id'] ) ) {
					$valid[] = (string) $d['id'];
				}
			}
			$posted = isset( $_POST['wpps_targets'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['wpps_targets'] ) ) : array();
			$targets = array_values( array_intersect( $valid, $posted ) );
			update_post_meta( $post_id, '_wpps_targets', $targets );
		}
	}
}
