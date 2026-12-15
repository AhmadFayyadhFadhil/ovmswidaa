# PRODUCT REQUIREMENTS & CONTINUITY DOCUMENT (PRD)
## OPERATIONAL VEHICLE MANAGEMENT SYSTEM (OVMS) - PT WIDATRA BHAKTI

---

> **Dokumen Kontinuitas Sistem, Arsitektur, Hak Akses, Riwayat Fitur, dan SOP Pengembangan**  
> **Terakhir Diperbarui:** 15 Desember 2026  
> **Target Branch Aktif:** `dev` (Local & Remote) — *Catatan: perubahan 15 Des 2026 diuji di `dev` sebelum merge ke `main`.*

---

## 1. Informasi Arsitektur & Lingkungan Server (DEV vs LIVE)

| Komponen / Konfigurasi | Server DEV (Development) | Server LIVE (Production) |
| :--- | :--- | :--- |
| **Domain Frontend** | `https://ovmsdev.widatra.com` (Port 8282 / 443 SSL) | `https://ovms.widatra.com` (Port 80 / 443 SSL) |
| **Path Root Frontend** | `/www/wwwroot/ovmsdev.widatra.com/frontend` | `/www/wwwroot/OVMS/frontend` |
| **Path Dist Frontend** | `/www/wwwroot/ovmsdev.widatra.com/frontend/dist` | `/www/wwwroot/OVMS/frontend/dist` |
| **Backend REST API Local** | `http://127.0.0.1:8383` | `http://127.0.0.1:8080` |
| **Path Backend Server** | `/www/wwwroot/api.ovmsdev.widatra.com/backend` | `/www/wwwroot/OVMS/backend` |
| **Nginx Reverse Proxy** | `/api -> 8383`, `/storage -> 8383` | `/api -> 8080`, `/storage -> 8080` |
| **Penanganan Build Dist** | Folder `dist/` dikompilasi secara lokal dan ikut di-commit ke Git. Cukup `git pull origin dev` di server. | `git pull origin main` |

---

## 2. Status Repositori & Git Branching (per 15 Desember 2026)

1. **Repositori Backend**: `AhmadFayyadhFadhil/ovmswidaa`
   * **Path Lokal**: `d:\ovmswida2`
   * **Branch Aktif**: `dev` (Base sebelumnya: `b5cb0ed`; pembaruan terbaru: pre-submit slot availability check endpoint + tests)
   * **Aturan**: Seluruh modifikasi backend dimulai dan diuji di branch `dev`. Merge ke `main` hanya saat siap rilis produksi.
2. **Repositori Frontend**: `AhmadFayyadhFadhil/ovmswidaafe`
   * **Path Lokal**: `D:\OVMS`
   * **Branch Aktif**: `dev` (Base sebelumnya: `7f8ac4f`; pembaruan terbaru: `FullSlotWarningModal`, fix `TimeInput24` & itinerary layout, serta responsive audit lintas role)
   * **Aturan**: Seluruh modifikasi UI/UX diuji via `npx tsc --noEmit` dan `npm run build` (termasuk update `dist/`) sebelum di-push ke remote `origin/dev`.

---

## 3. Matriks Peran, Akun Utama, & Hak Akses Khusus

### 1. Akun GA Lead (Bu Melodi)
* **Identitas**: `Melodi Bella Astria` (Email/Nama mengandung keyword `melodi`).
* **Otoritas Khusus**:
  * Mengelola Master Data Pejabat Penyetujui GA (tombol *"Kelola Master Penyetujui"* aktif di header).
  * Bypass validasi H-1 untuk membuat permohonan kendaraan mendadak hari-H.
  * Penerima notifikasi hasil evaluasi bintang/rating permohonan.

### 2. Akun GA Team Backup ("GATEAM")
* **Identitas**: `gateam@widatra.com` (NIK: `GATEAM`, Nama: `GA Team`).
* **Fungsi**: Akun operasional bersama GA saat Bu Melodi berhalangan.
* **Aturan Otoritas**:
  * Saat menyetujui jadwal di modal, **wajib** memilih nama pejabat yang diwakili (*"Atas Nama"*) melalui dropdown/input manual.
  * **DILARANG dan TERKUNCI**: Tidak dapat mengakses *"Kelola Master Data"* (tombol kelola master disembunyikan total).

### 3. Akun Koordinator Driver (Bp Winaryo)
* **Identitas**: Bp Winaryo (Koordinator Pengemudi).
* **Fungsi & Hak Akses**:
  * Mengelola penugasan supir (*driver assignment*), plotting armada internal, dan pengalokasian rental sewa eksternal.
  * Mengisi rincian biaya rental eksternal (`third_party_cost`).
  * Memiliki modul **Buat Permohonan** dan **Permohonan Saya** langsung dari akun Koordinator.
  * Bypass validasi pengajuan H-1 (dapat mengajukan hari-H).
  * **Merangkap Driver Operasional**: Terhitung sebagai bagian dari kapasitas driver aktif lapangan (role `Driver` + `Driver Coordinator`) selama status aktif, tidak *off-duty*, dan SIM berlaku.
  * Penerima notifikasi evaluasi/rating dari pemohon setelah perjalanan selesai.

### 4. Akun Bersama Pos Security Gerbang
* **Identitas**: Akun pos gerbang (`security` / NIK: `SECURITY`).
* **Fungsi**:
  * Melakukan scan QR Code / input ID saat check-out (keluar gerbang) dan check-in (kembali gerbang).
  * Verifikasi nama petugas security jaga (disimpan otomatis di localStorage perangkat pos).
  * Pencatatan angka spidometer KM awal dan akhir (khusus armada internal perusahaan).
  * Pencatatan catatan penumpang tambahan hari-H (*hybrid text & search karyawan internal*).
  * Bypass validasi KM untuk armada sewa eksternal (langsung menandai status `COMPLETED` saat kembali).
  * Tampilan Buku Log Riwayat Scan Security secara default langsung menyaring data **Hari Ini (Today)**.

### 5. Akun Pemohon / Employee
* Mengajukan permohonan kendaraan dinas operasional dan muatan logistik/barang.
* Opsi *"Tanpa Penumpang"* untuk pengiriman khusus kargo logistik tanpa membawa orang.
* Mengisi penilaian ulasan bintang (rating 1–5 & catatan feedback) setelah permohonan berstatus `COMPLETED`.

---

## 4. Log Fitur & Perbaikan Besar yang Telah Tuntas

### A. Fitur Fundamental & Stabilitas Sistem
1. **Pembatasan Hak Akses Master Penyetujui Akun GATEAM**: Menghapus tombol kelola master dari modal alokasi untuk akun GATEAM; akses dikunci khusus Bu Melodi dan Administrator.
2. **Master Data Departemen Khusus**: Menambahkan departemen *"Outsource / Tamu"* dan *"Plant Management"* pada database, filtering audit log, user management, form permohonan, dan layout.
3. **Standarisasi Cetak & Unduh Surat Tugas (PDF Clean Printing)**: 1 tombol resmi *"Unduh Surat Tugas (PDF)"* dengan QR code verifikasi pos security dan penghapusan margin/header default browser.
4. **Pencegahan Error 500 Polling Notifikasi**: Integrasi enum `RequestStatus` pada NotificationController dan VehicleController backend.
5. **Modal Log Keamanan Pos Gerbang yang Akurat**: Menghilangkan teks otomatis palsu; menampilkan riwayat satpam riil, log multi-trip, dan catatan pos yang akurat.
6. **Sistem Upload Avatar & Berkas Anti-Finfo**: Menggunakan Pure Native PHP Binary Stream ganda (`storage/app/public/` & `public/storage/`) untuk server tanpa ekstensi PHP `fileinfo`.
7. **Sistem Notifikasi Enterprise**: Polling latar belakang senyap (SWR), persistent read/delete state berbasis event token `req-{id}-{status}`, dan role-aware filtering.

### B. 12 Poin Revisi Operasional OVMS (Status: 12 Selesai, 0 Pending)

| No | Poin Revisi | Status | Keterangan Implementasi |
| :---: | :--- | :---: | :--- |
| **1** | Modul *Buat Permohonan* & *Permohonan Saya* untuk Driver Coordinator | **SUDAH** | Bp Winaryo dapat mengajukan permohonan langsung dan memantau statusnya di sidebar/dashboard layout. |
| **2** | Tanda bintang merah mandatory (`*`) pada form pengajuan | **SUDAH** | Indikator visual field wajib (`*` merah) di seluruh input pengajuan [createrequest](file:///D:/OVMS/src/pages/employee/createrequest/index.tsx). |
| **3** | Rekapitulasi riwayat & sinkronisasi status trip gabungan (*merged trip*) | **SUDAH** | Implementasi Multi-Request Pooling / Shared Ride: Master QR tunggal, sinkronisasi status transaksional gerbang, dan rekapitulasi rombongan di GA, Driver, dan Security. |
| **4** | Catatan Penumpang Tambahan Hari-H di Pos Security | **SUDAH** | Sistem hybrid: input teks nama bebas dan/atau pencarian autocomplete karyawan internal dari `/users-search` di modal scan checkout security. |
| **5** | Penjadwalan & Multi-trip Driver | **SUDAH** | Penjadwalan multi-request dan Auto-Chaining KM antar-trip penjemputan bertahap tanpa perlu supir mengetik ulang speedometer. |
| **6** | Bypass validasi H-1 untuk GA & Driver Coordinator | **SUDAH** | Tim GA dan Koordinator Driver dapat membuat permohonan armada untuk hari-H (tanpa terblokir validasi H-1). |
| **7** | Akun bersama Pos Security & penyesuaian login | **SUDAH** | Label login diubah menjadi *"NIK / Username / Email"* dan mendukung akun pos security bersama (`security` / NIK: `SECURITY`). |
| **8** | Opsi *"Tanpa Penumpang"* untuk muatan logistik / barang / dokumen | **SUDAH** | Checkbox *"Tanpa Penumpang"* menonaktifkan validasi wajib daftar penumpang saat pengajuan khusus kargo barang. |
| **9** | Penanganan Armada Pihak Ketiga (Sewa Rental Eksternal) | **SUDAH** | Form input biaya rental (`third_party_cost`) untuk Koordinator Driver, tanpa validasi KM di Security check-out/check-in, dan otomatis completed saat check-in. |
| **10** | Export Laporan (Excel & PDF) Biaya Rental & Filter Departemen | **SUDAH** | Menambahkan rincian biaya rental eksternal, vendor sewa, penumpang tambahan hari-H, Dropdown Filter Departemen pemohon, serta modul cetak **PDF Tabular Landscape resmi** (`exportReportToPDF`). |
| **11** | Filter tanggal riwayat security default Hari Ini (*Today*) | **SUDAH** | Riwayat Security default menyaring data **Hari Ini (Today)**, dilengkapi pilihan periode (Minggu Ini, Bulan Ini, Semua, Kustom), sinkronisasi kartu statistik, dan auto-expand handling. |
| **12** | Notifikasi Evaluasi Bintang / Rating Pemohon ke Koordinator & GA | **SUDAH** | Ulasan bintang (1–5) dan catatan pemohon mengirim notifikasi evaluasi berstatus `rated` (`req-{$id}-rated`) ke Bp Winaryo dan Tim GA. |

### C. Fitur & Penyempurnaan Siklus Hidup Split Trip (Dual-Session Drop & Pickup)
1. **Lifecycle Dua Sesi Terpisah (Sesi 1 Antar vs Sesi 2 Jemput)**:
   - Dukungan penugasan armada dan pengemudi yang berbeda secara independen untuk Sesi Pengantaran (Sesi 1) dan Sesi Penjemputan (Sesi 2).
   - Penambahan kolom database terpisah: `departure_total_km`, `return_total_km`, `return_start_km`, `return_end_km`, `return_checked_out_at`, `return_checked_in_at`, dsb.
   - Akumulasi kalkulasi total jarak tempuh permohonan gabungan: `departure_total_km + return_total_km`.
2. **Rekonsiliasi Status Permohonan & Ketersediaan Armada Otomatis**:
   - Begitu Sesi 1 Antar discan check-in gerbang kembali ke pabrik: Mobil 1 otomatis dipulihkan menjadi **`Tersedia` (Available)** dan Driver 1 kembali `Standby`. Status permohonan otomatis berpindah menjadi **`Terjadwal Jemput`**.
   - Stepper permohonan pada Permohonan Saya (`employee/myrequests`) menampilkan tahap aktif biru: **`TERJADWAL JEMPUT`**.
   - Begitu Sesi 2 Jemput discan check-out keluar gerbang: Mobil 2 menjadi `In Use`, Driver 2 `On Trip`, dan status permohonan menjadi `Sedang Menjemput` / `Sedang Berjalan`.
   - Begitu Sesi 2 Jemput discan check-in masuk gerbang pabrik: Mobil 2 kembali `Tersedia`, Driver 2 menginput KM Akhir di Portal Driver untuk menandai permohonan tuntas menjadi **`COMPLETED`**.
3. **Penyempurnaan Pos Gerbang (Security Dashboard Scan & History)**:
   - Tampilan multi-sesi mandiri untuk Sesi 1 dan Sesi 2 dengan indikator badge sesi, pencatatan odometer keluar/masuk per sesi, dan pencegahan tabrakan status scan gerbang.
4. **Pencegahan Fatal Crash & Retensi Portal Driver**:
   - Null-safety guard menyeluruh pada `assignedVehicleObj`, `partnerDriverName`, `partnerVehicleObj`, `displayDestination`, dan `displayTime` di `src/pages/driver/dasboard/index.tsx`.
   - Tiket penugasan driver penjemputan tetap dipertahankan pada `activeTrips` sampai driver menyelesaikan input KM akhir, memunculkan prompt aksi pengisian KM akhir secara presisi setelah gerbang discan satpam.
5. **Standarisasi Visual & Pembersihan Emoticon**:
   - Seluruh icon/emoticon tidak relevan (seperti icon pesawat `✈️`) dan emoji non-korporat telah dibersihkan total dan digantikan oleh Google Material Icons resmi (`directions_car`, `sync`, `schedule`, `check_circle`) dengan nuansa enterprise yang bersih dan formal.

### D. Fitur Multi-Request Pooling / Shared Ride & Auto-Chaining KM (November 2026)
1. **Zero Effort Penumpang**: Penumpang tidak perlu memindai kode atau membuka aplikasi di gerbang satpam. Seluruh proses otentikasi keluar gerbang ditangani supir via Master QR.
2. **Driver Master QR (`POOL-QR-...`)**: Supir memegang 1 Master QR pada dashboard yang secara otomatis merangkum seluruh penumpang dan tujuan yang digabungkan.
3. **Gate Security One-Click Checkout**: Satpam memindai 1 Master QR, menampilkan daftar seluruh rombongan, dan tombol *"Konfirmasi Berangkat Rombongan"* langsung mengubah seluruh tiket menjadi `ON_GOING` serta mencatat KM Awal yang sama secara transaksional dalam 1 kali aksi.
4. **Asynchronous Returns & Auto-Chaining KM**:
   - Jika kepulangan bertahap (jam berbeda): Tiket kloter pertama check-in -> KM Akhir tercatat -> tiket pertama selesai -> gembok ketersediaan kendaraan terbuka.
   - Saat supir berangkat menjemput tiket kedua, KM awal otomatis mengambil KM akhir tiket pertama via tombol Auto-Chain tanpa supir perlu mengetik manual speedometer.
   - Jika penjemputan ditugaskan ke supir berbeda, jadwal penjemputan otomatis muncul di akun supir penjemput yang bersangkutan.
5. **Komponen Backend**:
   - Migrasi: `2026_11_16_000001_add_pooling_fields_to_requests_table.php` (`pool_group_id`, `is_pooled`, `master_pool_qr`, `chained_from_request_id`).
   - Action: `AssignDriverAction::poolRequests()`.
   - Guard: `TripAvailabilityGuardService` mendukung parameter `$excludePoolGroupId`.
   - Controller: `SecurityController` (Master QR support, synchronized checkout) & `AssignmentController@poolStore`.
6. **Komponen Frontend**:
   - GA/HRD Request List: Multi-select checkbox, Floating Action Bar, dan Modal Gabung Jadwal.
   - Driver Dashboard: Hero Card Rombongan, daftar penumpang pooled, Master QR, dan tombol Auto-Chain KM.
   - Security Dashboard: Banner Rombongan Perjalanan Gabungan dan tombol Konfirmasi Berangkat Rombongan.

### E. Pembaruan Keandalan, Revisi Trial, & UX (Akhir November – 15 Desember 2026)
1. **Return Pooling (Penjemputan Gabungan) & Pengingat KM Akhir 5 Menit**:
   - Dukungan menggabungkan penjemputan (`POST /api/requests/pool-return`) untuk tiket berbeda via `AssignDriverAction::poolReturnTrips()`.
   - Pengingat email otomatis jika kendaraan sudah check-in gerbang namun Driver belum input KM Akhir setelah 5 menit, disertai banner peringatan in-app di Portal Driver.
2. **Hardening Keamanan & Anti-Race-Condition**:
   - **Odometer Anomaly Guard (> 1.000 KM)**: Konfirmasi eksplisit (`force_confirm`) jika selisih KM melebihi 1.000 KM pada Driver & Security.
   - **Pessimistic Locking & Split-Trip Conflict Isolation**: `lockForUpdate()` saat plotting driver/kendaraan; Sesi 2 (Jemput) yang belum checkout bersifat tentatif sehingga pengajuan/plotting baru diprioritaskan dan memunculkan toast pengingat penggantian supir jemput (`reassignReturnTrip`).
   - **Admin Multi-Stage Approval**: Admin dapat menyetujui/menolak di semua tahapan alur.
3. **Hasil Revisi Meeting Operasional (11 Desember 2026)**:
   - Penyelarasan redaksional mode *Antar & Jemput Terpisah* di role Driver, filter role Security di Manajemen Pengguna Admin, penonaktifan auto-popup panduan saat login (akses manual lewat tombol `? Panduan`), penyempurnaan navbar mobile (`Topbar`), fungsionalitas filter rentang tanggal (Driver & Karyawan), serta kartu statistik clickable dengan hitungan akurat di halaman Permohonan Saya.
4. **Pre-Submit Peringatan Jadwal Armada / Driver Penuh (15 Desember 2026)**:
   - Endpoint `POST /api/requests/check-availability` (`TripAvailabilityGuardService::checkSlotAvailability()`) mengecek kapasitas real-time kendaraan internal & driver aktif (`Driver` + `Driver Coordinator` aktif & SIM valid) terhadap booking ter-plot maupun antrean `SUBMITTED`/`APPROVED_DEPARTMENT`/`WAITING_DRIVER` di rentang jam yang sama (mengecualikan `is_external`, menghitung rombongan `Car Pooling` sebagai 1 unit, dan memisahkan sesi `split_drop_pickup`).
   - Di `createrequest` & modal tambah `admin/requests`: jika jadwal **aman** → lanjut modal konfirmasi biasa; jika jadwal **penuh** → muncul [FullSlotWarningModal](file:///D:/OVMS/src/components/ui/FullSlotWarningModal.tsx) (pesan jadwal penuh + konfirmasi tetap lanjut submit untuk disesuaikan Koordinator Driver).
5. **Perbaikan Input Itinerary Terpotong & Audit Responsive Lintas Role (15 Desember 2026)**:
   - Perbaikan [TimeInput24](file:///D:/OVMS/src/components/ui/TimeInput24.tsx) (`wrapperClassName` & `w-full min-w-0`) dan layout `Rincian Itinerary Per-Hari` di `createrequest` agar input jam tidak lagi menutupi/memotong input Tujuan.
   - Perbaikan responsive grid & scrollable modal pada `admin/users` (`lg:col-span-7` / `lg:col-span-5`), `employee/myrequests` (`col-span-2 sm:col-span-3`), `admin/settings` (`overflow-x-auto` Master Data Purpose & Kota), `admin/vehicles`, `approver/requests`, dan `admin/requests`.

---

## 5. Standar Operasional Prosedur (SOP) Development & Deployment

### A. Aturan Git & Branching
1. Seluruh pekerjaan pengembangan **WAJIB** berada di branch `dev`.
2. Jangan melakukan commit langsung ke branch `main`.
3. Sebelum melakukan commit frontend, pastikan lolos type-check dan build:
   ```bash
   npm run build
   ```
4. Sebelum melakukan commit backend, pastikan sintaks bebas dari error:
   ```bash
   php -l <nama-file-yang-diubah>
   ```

### B. Prosedur Deploy ke Server DEV
* **Backend DEV**:
  ```bash
  cd /www/wwwroot/api.ovmsdev.widatra.com/backend && git reset --hard && git pull origin dev && php artisan optimize:clear
  # Jika ada migration baru:
  php artisan migrate --force
  ```
* **Frontend DEV**:
  ```bash
  cd /www/wwwroot/ovmsdev.widatra.com/frontend && git reset --hard && git pull origin dev && rm -f .env .env.production .env.local && npx vite build
  ```
  *(Catatan alternatif: jika folder `dist/` sudah otomatis ter-compile dan di-push dari lokal, cukup `git reset --hard && git pull origin dev`).*

### C. Prosedur Rilis ke Server LIVE (Production)
Setelah fitur diuji tuntas di lingkungan DEV:
1. Merge branch `dev` ke branch `main` pada Git lokal:
   ```bash
   git checkout main
   git merge dev
   git push origin main
   git checkout dev
   ```
2. **Backend LIVE**:
   ```bash
   cd /www/wwwroot/OVMS/backend && git reset --hard && git pull origin main && php artisan optimize:clear
   # Jika ada migration:
   php artisan migrate --force
   ```
3. **Frontend LIVE**:
   ```bash
   cd /www/wwwroot/OVMS/frontend && git reset --hard && git pull origin main && rm -f .env .env.production .env.local && npx vite build
   ```
