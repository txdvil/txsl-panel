# TXDVIL Status Layanan – Panel

Plugin WordPress untuk **website pengelola**. Panel pusat untuk mengatur status layanan website klien yang memakai plugin [Status Layanan](https://github.com/txdvil/status-layanan).

- Daftar klien: status, jatuh tempo, sisa hari, cek-in terakhir, peringatan bila kode dipakai di domain lain.
- Aksi cepat: **Lunas +1 th**, **Tangguhkan**, **Buka**, **Otomatis**.
- Per klien: hari peringatan, masa tenggang, kontak, pesan penangguhan khusus, catatan internal.
- Mode otomatis: aktif → segera jatuh tempo → lewat jatuh tempo (masa tenggang) → ditangguhkan.
- Endpoint: `POST /wp-json/txsl/v1/status` (HMAC-SHA256).

## Cara pakai

1. Pasang lewat TXDVIL Plugin Hub atau upload zip dari Releases, di website milik Anda sendiri.
2. Menu **Status Layanan → Tambah klien**, isi data, simpan.
3. Salin **kode koneksi** ke Settings → Status Layanan di website klien.

## Rilis

Naikkan `Version:` dan `const VER` di `txsl-panel.php`, lalu push ke `main`.
