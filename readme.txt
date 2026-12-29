=== WP Post Sync ===
Contributors: agilesoft
Tags: sync, multisite, rest-api, crosspost, custom-post-type
Requires at least: 5.6
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later

Đăng bài 1 nơi (HUB) → tự động đẩy sang nhiều site WordPress khác (push 1 chiều) qua REST API.

== Mô hình hoạt động ==

  [ SITE HUB (cài plugin này) ]
        | khi publish/update
        v   (WP REST API + Application Password)
  [ Site B ]  [ Site C ]  [ Site D ] ...

- Chỉ cài plugin ở site HUB (nơi bạn đăng bài).
- Site đích KHÔNG cần cài gì — chỉ cần bật Application Password.
- 1 chiều: sửa/xóa ở hub mới sync; sửa ở site đích sẽ bị ghi đè ở lần sync sau.

== Cài đặt ==

1. Copy thư mục `wp-post-sync` vào `wp-content/plugins/` của SITE HUB.
2. Vào Plugins → kích hoạt "WP Post Sync".
3. Vào Settings → WP Post Sync.

== Lấy Application Password ở MỖI site đích ==

1. Site đích phải chạy HTTPS (bắt buộc cho Application Passwords).
2. Đăng nhập site đích → Users → chọn user có quyền đăng bài (Editor/Admin).
3. Kéo xuống "Application Passwords" → đặt tên (vd: "sync-from-hub") → Add.
4. Copy chuỗi dạng `xxxx xxxx xxxx xxxx` (chỉ hiện 1 lần).

== Cấu hình ở HUB ==

1. Trong Settings → WP Post Sync, bấm "+ Thêm site đích".
2. Điền: Tên gợi nhớ, URL (https://siteb.com), Username, Application Password.
3. Tích "Bật" → Lưu cấu hình.
4. Bấm "Test" để kiểm tra kết nối (phải thấy ✅).
5. Chọn:
   - Post types cần sync (tích cả CPT nếu cần — CPT phải có show_in_rest=true).
   - Lọc theo chuyên mục (để trống = tất cả; chọn vd "news-press" để chỉ sync bài đó).
   - Bật/tắt sync media, category/tag.
   - Trạng thái ở site đích (publish/draft/pending).

== Cách dùng ==

- Cứ đăng/sửa bài như bình thường ở hub. Khi Publish, plugin đẩy sang các site đích (chạy nền qua WP-Cron).
- Trong màn soạn bài có hộp "WP Post Sync": tắt sync riêng 1 bài, hoặc bấm "Đồng bộ ngay".
- Tích "Chỉ hiển thị trên site đích (ẩn ở hub)" nếu khách không muốn bài hiện trên hub:
  bài vẫn đẩy sang site đích bình thường, nhưng hub sẽ ẩn nó khỏi trang chủ, chuyên mục,
  tìm kiếm, RSS feed và trả 404 khi mở link trực tiếp (người sửa được bài vẫn xem preview được).
  Lưu ý: nếu bài này sync lỗi thì nó sẽ không hiện ở đâu cả — nhớ kiểm tra "Nhật ký đồng bộ".
- Xóa (trash) bài ở hub sẽ chuyển bản copy ở site đích vào thùng rác.
- Xem kết quả ở bảng "Nhật ký đồng bộ" cuối trang Settings.

== Lưu ý kỹ thuật ==

- Sync chạy qua WP-Cron. Nếu site ít traffic, cài cron thật (crontab gọi wp-cron.php) để đẩy đúng giờ.
- Ảnh được upload 1 lần/site và cache lại (meta `_wpps_media_<destId>`), không upload trùng.
- Custom Post Type: REST base lấy từ `rest_base` của CPT; nếu không khai báo sẽ dùng chính slug post type.
- Mapping remote id lưu trong post meta `_wpps_remote_ids` nên update luôn trúng bài đã tạo trước đó.

== Giới hạn đã biết ==

- ACF / custom fields chưa được sync (có thể bổ sung ở bản sau qua REST meta hoặc ACF-to-REST).
- Chỉ push 1 chiều. Không giải quyết xung đột khi sửa ở site đích.
- Taxonomy custom (ngoài category/post_tag) chưa map tự động.

== Changelog ==

= 1.0.0 =
* Bản đầu: push 1 chiều, REST API + Application Password, sync media/term, lọc category, hỗ trợ CPT, meta box, log.
