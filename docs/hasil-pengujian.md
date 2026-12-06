# Dokumentasi Hasil Pengujian QA — CuciKilat

- **Peran:** QA Engineer & Tech Writer (Savira Desti Erinanda)
- **Repository:** `Boozy7/CuciKilat`
- **Studi Kasus:** Kelompok 3 — K06 CuciKilat
- **Stack Uji:** Laravel 13, PHP 8.4, PHPUnit (`php artisan test`), SQLite in-memory & MySQL 8.0

---

## 1. Hasil Pengujian Otomatis (`php artisan test`)

- **Total Test:** 24 tests (`Unit` dan `Feature`)
- **Total Assertions:** 195 assertions
- **Status:** Lulus (`PASS`)

Cakupan utama pengujian otomatis:
- **Kalkulator & Aturan Tarif (`OrderPricingCalculatorTest`):** batas minimum berat 2 kg, pembulatan ke atas per 0,5 kg, tarif Reguler (Rp7.000/kg, estimasi 3 hari), tambahan biaya Express 50% (estimasi 1 hari), dan tarif Satuan per item.
- **Alur Order & Pelacakan (`OrderWorkflowTest` & `BladeUiTest`):** pembuatan order jemput dengan kode unik & tagihan awal kosong, penolakan layanan nonaktif, urutan status berurutan, kewajiban penimbangan sebelum diproses, penguncian order setelah `delivered`, snapshot tarif lama, serta pelacakan publik tanpa mengekspos data pribadi (PII).
- **Manajemen Layanan & Laporan Harian (`StaffServiceManagementTest` & `DailyRevenueReportTest`):** proteksi endpoint petugas, CRUD layanan, penonaktifan (`is_active = false`) layanan yang sudah dipakai transaksi, penolakan pembayaran sebelum order ditagih, dan rekap pendapatan harian `paid` sesuai batas tanggal WIB (`Asia/Jakarta`).
- **Endpoint Health Check (`HealthCheckTest`):** respons `HTTP 200` saat database sehat, `HTTP 503` tanpa detail sensitif saat database gagal, dan sifat `stateless` tanpa middleware session `web`.

---

## 2. Pengujian Fungsional & Endpoint Health

| No | Skenario / Pemeriksaan | Hasil Pengujian | Status |
| :--- | :--- | :--- | :--- |
| 1 | Pemesanan Jemput Pelanggan | Order berhasil dibuat dan menghasilkan kode order unik (mis. `CK-20261205-GG6B69`) | Lulus |
| 2 | Validasi Urutan Status & Penimbangan | Status berjalan berurutan dan berat minimum 2 kg menghasilkan tagihan Rp14.000 pada layanan Reguler | Lulus |
| 3 | Pembaruan Status & Pembayaran | Perubahan status pengerjaan dan status pembayaran (`Sudah dibayar`) tersimpan sesuai alur | Lulus |
| 4 | Pelacakan Publik | Menampilkan status, tagihan, dan estimasi tanpa menampilkan nama, nomor HP, maupun alamat | Lulus |
| 5 | Laporan Pendapatan Harian (WIB) | Menghitung akumulasi order berstatus lunas (`paid`) sesuai tanggal zona waktu WIB | Lulus |
| 6 | Endpoint `GET /health` | Mengembalikan `HTTP/1.1 200 OK` dengan respons `{"status":"ok","database":"ok"}` | Lulus |

---

## 3. Catatan Uji Gagal–Pulih Pipeline (Quality Gate)

1. **Tantangan Stage Lint (Laravel Pint):** Pelanggaran aturan gaya kode `concat_space` pada `AuthController.php` menghentikan pipeline pada stage `Lint` sebelum masuk ke tahap berikutnya, lalu kembali hijau setelah format diperbaiki.
2. **Uji Gagal–Pulih Stage Test:** Perubahan sementara batas minimum berat dari 2 kg menjadi 1 kg memicu kegagalan assertion pada stage `Test` tanpa menghentikan aplikasi lama yang sedang berjalan, dan kembali lulus (`24 passed, 195 assertions`) setelah batas 2 kg dipulihkan.
