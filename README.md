# WP Post Sync

Đăng bài ở **một site hub** và tự động đẩy (push một chiều) sang **nhiều site WordPress khác** qua WP REST API. Hỗ trợ custom post type, đồng bộ ảnh/media, category/tag, lọc theo chuyên mục, và chế độ "chỉ hiển thị trên site đích".

```
  [ SITE HUB (cài plugin) ]
        │ khi publish / update
        ▼  WP REST API + Application Password
  [ Site B ]   [ Site C ]   [ Site D ] …
```

## Tính năng

- **Push một chiều** hub → nhiều site đích. Site đích không cần cài plugin.
- **WP REST API + Application Password** (không lộ mật khẩu đăng nhập).
- Đồng bộ **ảnh đại diện + ảnh trong bài** (upload một lần, cache lại, tự thay URL).
- Đồng bộ **Category & Tag** (tạo mới ở site đích nếu chưa có).
- **Lọc theo chuyên mục** — chỉ sync bài thuộc category được chọn.
- Hỗ trợ **Custom Post Type** (cần `show_in_rest = true`).
- Chế độ **"Chỉ hiển thị trên site đích"** — ẩn bài khỏi mặt tiền hub nhưng vẫn đẩy đi.
- **License key** theo domain, kiểm tra định kỳ.
- **Bảo mật**: mã hoá Application Password khi lưu, bắt buộc HTTPS, nonce + kiểm tra quyền, chặn truy cập trực tiếp, dọn sạch dữ liệu khi gỡ.
- **Nhật ký đồng bộ** trong admin.

## Cài đặt (bản build)

Khách hàng cài **bản build** (`wp-post-sync-x.y.z.zip`), không phải mã nguồn repo:

1. Plugins → Add New → Upload Plugin → chọn file zip → Install → Activate.
2. Settings → WP Post Sync → nhập **license key** → Kích hoạt.
3. Thêm site đích (URL, username, Application Password) → **Test** → Lưu.
4. Chọn post types, chuyên mục cần lọc, tuỳ chọn media/term.

Lấy Application Password ở mỗi site đích: Users → Profile → **Application Passwords** (site đích phải chạy HTTPS).

## Build từ mã nguồn

Bản ship được **strip comment + whitespace** và loại toàn bộ file dev:

```bash
bash build/build.sh
# hoặc
php build/build.php
# → build/dist/wp-post-sync-<version>.zip
```

> `php_strip_whitespace` làm code khó đọc nhưng **không phải mã hoá thật**. Muốn bảo vệ mạnh, nối thêm ionCube/SourceGuardian vào bước STRIP trong `build/build.php`.

## License server (hợp đồng API)

Plugin gọi `WPPS_LICENSE_API` (định nghĩa trong `wp-config.php`):

```
POST {api}
  body: { action: activate|deactivate|validate, license_key, domain, product, version }
  200 : { success: bool, status: active|expired|invalid|disabled,
          expires: "YYYY-MM-DD"|"lifetime"|null, message: string }
```

```php
// wp-config.php
define( 'WPPS_LICENSE_API', 'https://your-server.com/wp-json/wpps-license/v1/check' );
```

## Bảo mật

- Application Password mã hoá AES-256-GCM (fallback AES-256-CBC + HMAC), khoá dẫn xuất từ WordPress salts.
- Mọi thao tác admin kiểm tra `current_user_can` + nonce.
- Tất cả output đều escape; input đều sanitize.
- Bắt buộc HTTPS cho site đích.
- `uninstall.php` xoá sạch options, post meta, cron khi gỡ plugin.

## Bản quyền & Giấy phép

© 2026 **Agilesoft** — https://agilesoft.vn/

Code: **GPLv2-or-later**. Kích hoạt đồng bộ + cập nhật + hỗ trợ cần **license key** trả phí do Agilesoft cấp (xem [LICENSE](LICENSE)).
