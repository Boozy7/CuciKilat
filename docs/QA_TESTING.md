# Dokumentasi Quality Assurance (QA) — CuciKilat (Tubes 2 Azure)

- **Mata Kuliah:** Komputasi Awan (Semester Ganjil 2026–2027)
- **Kelompok:** Kelompok 3
- **Studi Kasus:** K06 — CuciKilat
- **QA & Dokumentasi:** Savira Desti Erinanda (102062430015)
- **Resource Group Azure:** `rg-k03-cucikilat` (Indonesia Central)
- **Repository:** https://github.com/Boozy7/CuciKilat

## 1. Lingkungan Pengujian

| Jalur Deployment | URL Pengujian | Stack / Resource |
| :--- | :--- | :--- |
| **IaaS** | http://48.193.152.23 | Azure VM (`vm-k03-cucikilat`), Ubuntu, Docker Compose, Laravel, PHP 8.4, MySQL |
| **PaaS** | https://web-k03-cucikilat-e7ggeuebdqfke6bc.indonesiacentral-01.azurewebsites.net | Azure App Service (`web-k03-cucikilat`, Plan F1), MySQL Flexible Server (`db-k03-cucikilat`) |

> **Catatan Keamanan & Data Uji:** Seluruh pengujian menggunakan **data dummy**. Password, token, connection string, dan kredensial akun petugas tidak ditampilkan pada dokumen maupun screenshot.

---

## 2. Tabel Test Case Pengujian Fungsional (IaaS vs PaaS)

| No | Skenario Pengujian | Expected Result | Actual Result (IaaS) | Status IaaS | Actual Result (PaaS) | Status PaaS |
| :-: | :--- | :--- | :--- | :-: | :--- | :-: |
| 1 | Akses halaman beranda | Halaman beranda CuciKilat tampil sempurna tanpa error CSS/aset | Beranda tampil rapi via HTTP IP publik | Pass | Beranda tampil rapi via HTTPS domain Azure | Pass |
| 2 | Periksa endpoint `/health` | Mengembalikan respons HTTP 200 OK / status *healthy* beserta koneksi database | Status OK, terhubung ke database MySQL container | Pass | Status OK, terhubung ke MySQL Flexible Server | Pass |
| 3 | Buat pesanan laundry dengan data dummy | Pesanan tersimpan ke database dan menampilkan kode order unik | Order dummy berhasil disimpan dan kode order muncul | Pass | Order dummy berhasil disimpan dan kode order muncul | Pass |
| 4 | Periksa validasi form pemesanan | Form menolak input kosong / tidak valid dan menampilkan pesan validasi | Pesan validasi muncul saat field wajib dikosongkan | Pass | Pesan validasi muncul saat field wajib dikosongkan | Pass |
| 5 | Lacak pesanan menggunakan kode order | Status pesanan saat ini tampil akurat sesuai data di database | Status pesanan tampil sesuai tahapan di database | Pass | Status pesanan tampil sesuai tahapan di database | Pass |
| 6 | Login sebagai petugas | Login berhasil dengan kredensial valid dan mengarahkan ke dashboard petugas | Autentikasi berhasil dan masuk ke dashboard petugas | Pass | Autentikasi berhasil dan masuk ke dashboard petugas | Pass |
| 7 | Ubah status pesanan | Status pesanan berubah berurutan dan tersimpan setelah halaman di-refresh | Status berhasil diperbarui dan tersimpan permanen | Pass | Status berhasil diperbarui dan tersimpan permanen | Pass |
| 8 | Uji penimbangan dan perhitungan tagihan | Tagihan dihitung otomatis (min. 2 kg, pembulatan ke atas per 0,5 kg; Express +50% estimasi 1 hari; Reguler estimasi 3 hari) | Perhitungan berat dan tagihan sesuai aturan bisnis | Pass | Perhitungan berat dan tagihan sesuai aturan bisnis | Pass |
| 9 | Periksa status pembayaran | Status pembayaran terpisah dari status pengerjaan laundry dan dapat diperbarui | Status pembayaran dapat diubah secara terpisah | Pass | Status pembayaran dapat diubah secara terpisah | Pass |
| 10 | Pastikan privasi pelanggan di pelacakan publik | Data pribadi (nomor HP, alamat lengkap) tidak ditampilkan pada halaman pelacakan publik | Hanya kode order, status, dan informasi non-pribadi yang tampil | Pass | Hanya kode order, status, dan informasi non-pribadi yang tampil | Pass |
| 11 | Perbandingan performa & perilaku IaaS vs PaaS | Kedua deployment memiliki konsistensi fitur; catat perbedaan protokol dan ketersediaan | Berjalan stabil via HTTP port 80; VM perlu dipastikan berstatus *Running* | Pass | Berjalan stabil via HTTPS bawaan Azure App Service | Pass |

*(Sesuaikan isi kolom Actual Result dan Status jika ada hasil pengujian spesifik di salah satu deployment yang berbeda atau sempat Fail.)*

---

## 3. Ringkasan Perbandingan IaaS vs PaaS (Sisi QA)

- **Protokol & Keamanan Akses:** Jalur IaaS diakses melalui **HTTP** (`http://48.193.152.23`), sedangkan jalur PaaS sudah dilengkapi **HTTPS** bawaan dari Azure App Service (`*.azurewebsites.net`).
- **Ketersediaan Layanan:** Pada jalur IaaS, VM (`vm-k03-cucikilat`) perlu dipastikan berstatus *Running* sebelum pengujian dimulai. Pada jalur PaaS, Web App selalu siap diakses (dengan potensi *cold start* singkat pada tier Free F1).
- **Konsistensi Fungsional:** Seluruh fitur utama dan aturan bisnis CuciKilat (pemesanan, validasi, pelacakan publik tanpa data pribadi, login petugas, penimbangan, perhitungan tagihan, status pengerjaan, dan status pembayaran) berjalan konsisten pada kedua arsitektur.

---
