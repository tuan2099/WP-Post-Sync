# WP Post Sync — License Server (PHP + SQLite)

Máy chủ license độc lập, không cần WordPress, không cần MySQL. Chỉ cần PHP 7.4+ với `pdo_sqlite` (bật sẵn ở gần như mọi hosting).

## Cài đặt (5 phút)

1. Upload cả thư mục `license-server/` lên hosting (vd: `https://your-server.com/license-server/`).
2. Copy cấu hình và sửa:
   ```bash
   cp config.sample.php config.php
   ```
   Trong `config.php` đổi `admin_token` thành chuỗi ngẫu nhiên dài:
   ```bash
   php -r "echo bin2hex(random_bytes(24)).PHP_EOL;"
   ```
3. Đảm bảo PHP ghi được vào thư mục `data/` (chmod 750). DB SQLite tự tạo ở lần chạy đầu.
4. Mở trang quản lý:
   ```
   https://your-server.com/license-server/admin.php?token=ADMIN_TOKEN
   ```
   Tạo key, đặt hạn (`lifetime` hoặc `YYYY-MM-DD`) và số site tối đa.

## Nối với plugin

Trong `wp-config.php` của **site hub** (nơi cài WP Post Sync):

```php
define( 'WPPS_LICENSE_API', 'https://your-server.com/license-server/index.php' );
```

Rồi vào site hub → Settings → WP Post Sync → nhập key → **Kích hoạt**.

## Hợp đồng API

`POST index.php` (form hoặc JSON):

| action | mô tả |
|---|---|
| `activate` | Gắn key vào domain (nếu còn slot). |
| `validate` | Kiểm tra định kỳ (plugin gọi mỗi ngày). |
| `deactivate` | Gỡ domain khỏi key. |

Trả về:
```json
{ "success": true, "status": "active", "expires": "2027-12-31", "message": "..." }
```
`status`: `active` · `expired` · `invalid` · `disabled`.

## Tạo key bằng dòng lệnh

```bash
php gen-key.php --customer="Khách A" --expires=2027-12-31 --max=3 --note="goi 3 site"
```

## Bảo mật

- `config.php`, `db.php`, file `.sqlite` và thư mục `data/` đều bị chặn truy cập web qua `.htaccess` (Apache). Với Nginx, tự chặn tương ứng (xem bên dưới).
- `admin.php` yêu cầu `admin_token` (so sánh constant-time). Nên chặn thêm bằng IP allow-list / HTTP Basic Auth.
- `config.php` và DB không được commit (đã có `.gitignore`).
- Luôn chạy qua **HTTPS**.

### Nginx (nếu không dùng Apache)

```nginx
location ~* \.(sqlite|sqlite-wal|sqlite-shm|db)$ { deny all; }
location = /license-server/config.php { deny all; }
location = /license-server/db.php     { deny all; }
location /license-server/data/        { deny all; }
```

## Chi phí

Mã nguồn miễn phí. Nếu bạn đã có hosting chạy PHP thì **không tốn thêm chi phí** để vận hành.
