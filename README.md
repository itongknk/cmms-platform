# Enterprise Maintenance & Service Management System (Phase 1 Starter v3 - Ready to Run)

## Quick Start
1. Extract this archive into `H:\cmms-platform` (replace existing files).
2. Run:
   ```powershell
   cd H:\cmms-platform
   docker compose up -d
   docker compose ps
   ```
3. Open `http://localhost:8080` in your browser to verify PostgreSQL and PHP-FPM status.

---

## Google Drive Integration (ต่อยอด)

- **การรับรองสิทธิ์ (Auth):** รองรับ OAuth2 refresh_token, Service Account JWT และ access_token ตรงผ่าน `cmms_drive_obtain_access_token`
- **หน้าเว็บและสิทธิ์:** ตั้งค่าผ่าน `settings.php` ซิงก์และดูสถานะไฟล์แนบผ่าน `work_orders.php` และพิมพ์เอกสารผ่าน `print_work_order.php` ตามสิทธิ์และขอบเขตสาขา (`user_branch_scopes`)
- **ตรวจฐานข้อมูล:** ตรวจตาราง `google_drive_configs` และคอลัมน์ `drive_*` ใน `work_order_attachments` บนฐานข้อมูล `cmmsdb`
