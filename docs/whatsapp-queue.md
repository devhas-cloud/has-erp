# Antrian WhatsApp (Outbox + Supervisor)

Semua pesan WhatsApp aplikasi tidak lagi dikirim langsung di tengah request.
Pesan dicatat dulu di tabel `whatsapp_messages` (outbox), lalu dikirim satu per
satu oleh worker antrian yang dijalankan Supervisor.

```
Aksi user / cron
   │  (dalam transaksi DB)
   ▼
whatsapp_messages  ←── catatan permanen (outbox)
   │  afterCommit → dispatch SendWhatsAppMessage
   ▼
tabel jobs: wa-high (notif langsung) · wa-low (ringkasan & pengingat)
   │
   ▼
Supervisor ── program has-erp-wa (1 proses)
   │  queue:work --queue=wa-high,wa-low
   ▼
SendWhatsAppMessage → cek rem → cek kedaluwarsa → kunci global → kirim ke waBaileys
                                                      └ jeda 3 dtk + acak 0–2 dtk
```

## Komponen

| Bagian | Berkas |
|---|---|
| Pintu kirim (dipakai semua notifier) | `app/Services/WhatsAppOutbox.php` (`toUser`, `toNumber`, `toGroup`, `pause`, `resume`, `resend`) |
| Job pengirim | `app/Jobs/SendWhatsAppMessage.php` |
| Transport ke gateway | `app/Services/WhatsAppService.php` (`deliver()` → `WhatsAppResult`) |
| Model + retensi 90 hari | `app/Models/WhatsAppMessage.php` |
| Pemantauan | `php artisan whatsapp:monitor` (scheduler tiap 5 menit) |
| Halaman | Master Data → **WhatsApp Outbox** (`MOD_WHATSAPP_OUTBOX`) |

## Aturan pengiriman

| Hasil dari gateway | Tindakan |
|---|---|
| Sukses | `sent`, ID pesan WA disimpan |
| 429 / gagal tersambung / 5xx | dicoba lagi 1 → 5 → 15 → 60 menit, maks. 5×, lalu `failed` |
| 503 (sesi bot terputus) | ditunda 60 dtk, jatah coba ulang tidak berkurang |
| 400 (nomor/isi salah) | `failed` langsung |
| 401 / 404 (API key / sesi salah) | **rem**: semua pesan `held`, Admin diberi notifikasi |
| 403 + code 463 (nomor dibatasi WhatsApp) | **rem**: semua pesan `held`, Admin diberi notifikasi |
| Timeout setelah request terkirim | `unknown` (*Needs check*) — tidak diulang otomatis supaya tidak dobel |

- Rem hanya dilepas manual oleh Admin (tombol **Resume Sending**). Pesan `held` yang
  belum kedaluwarsa lalu diantrikan lagi.
- Masa berlaku: notifikasi langsung 24 jam; ringkasan & pengingat terjadwal sampai
  akhir hari. Lewat dari itu → `expired`, tidak dikirim.
- Pesan identik ke tujuan yang sama dalam 60 detik dianggap dobel (klik ganda).
- Pesan dicatat di dalam transaksi aksi: bila aksi gagal (rollback), pesan ikut batal.
- Tidak ada jam tenang: pesan keluar sesuai waktu kejadiannya.

## Pemasangan di server (sekali)

1. Backup database, lalu migrasi:
   ```bash
   php artisan migrate --force
   ```
   (membuat tabel `whatsapp_messages` dan modul *WhatsApp Outbox*). Instalasi baru:
   `php artisan db:seed --class=ModulesTableSeeder`.

2. Pastikan cron scheduler ada (juga dipakai pengingat lain):
   ```
   * * * * * cd /var/www/html/has-erp && php artisan schedule:run >> /dev/null 2>&1
   ```

3. Pasang Supervisor dan program worker:
   ```bash
   sudo apt install supervisor
   sudo nano /etc/supervisor/conf.d/has-erp-wa.conf
   ```
   ```ini
   [program:has-erp-wa]
   command=/usr/bin/php /var/www/html/has-erp/artisan queue:work database --queue=wa-high,wa-low --sleep=3 --timeout=60 --tries=1 --max-time=3600 --max-jobs=500 --memory=128
   directory=/var/www/html/has-erp
   user=<pemilik folder storage>
   numprocs=1
   autostart=true
   autorestart=true
   startsecs=5
   stopwaitsecs=90
   stopasgroup=true
   killasgroup=true
   redirect_stderr=true
   stdout_logfile=/var/www/html/has-erp/storage/logs/wa-worker.log
   stdout_logfile_maxbytes=10MB
   stdout_logfile_backups=5
   ```
   ```bash
   sudo supervisorctl reread
   sudo supervisorctl update
   sudo supervisorctl status has-erp-wa
   ```

4. Buka **WhatsApp Outbox**, klik **Send Test Message** ke nomor sendiri. Kartu
   *Queue worker* harus "Running" dan pesan uji berstatus *Sent*.

### Catatan konfigurasi

- `user=` harus sama dengan pemilik `storage/` (cek `stat -c %U storage`). Jangan
  root: file log/cache milik root membuat web gagal menulis.
- `numprocs=1` wajib. Pengiriman harus berurutan agar di bawah batas gateway
  (30 pesan/menit). Job juga memakai kunci global sebagai pengaman kedua.
- Urutan waktu wajib `--timeout` (60) < `retry_after` (`DB_QUEUE_RETRY_AFTER`, default 90);
  bila terbalik, job yang masih berjalan bisa diambil lagi dan pesan terkirim dobel.
- `stopwaitsecs=90` memberi waktu pesan yang sedang dikirim selesai saat restart.
- Antrian `default` sengaja tidak ikut. Bila nanti ada job lain, buat program kedua
  (`has-erp-default`, `--queue=default`) supaya jeda WA tidak menghambatnya.
- Jeda bisa diatur di `.env`: `WABAILEYS_GAP_SECONDS` (3), `WABAILEYS_GAP_JITTER_SECONDS` (2).

## Setiap deploy kode baru

```bash
php artisan migrate --force      # bila ada migration
php artisan queue:restart        # worker selesai mengirim pesan berjalan, lalu Supervisor menyalakan kode baru
```

Tanpa `queue:restart`, worker tetap menjalankan kode lama.

## Pemantauan & perawatan (otomatis via scheduler)

| Jadwal | Isi |
|---|---|
| tiap 5 menit `whatsapp:monitor` | `sending` > 5 menit → `unknown`; antri/ditahan lewat masa berlaku → `expired`; antrian tidak diproses > 10 menit → notif Admin; sesi bot putus > 15 menit → notif Admin (maks. sekali per jam per jenis) |
| 02:30 `model:prune` | hapus riwayat outbox > 90 hari |
| 02:40 `queue:prune-failed --hours=720` | hapus job gagal > 30 hari |

## Penanganan masalah

| Gejala | Langkah |
|---|---|
| Kartu *Queue worker* "Not running" | `sudo supervisorctl status has-erp-wa`; lihat `storage/logs/wa-worker.log`; `sudo supervisorctl restart has-erp-wa` |
| Kartu *Gateway* "Disconnected" | sesi nomor bot putus: tunggu reconnect otomatis gateway; bila > 15 menit restart container waBaileys / pasangkan ulang nomor |
| Banner "Sending is paused" karena 463 | nomor bot dibatasi WhatsApp: hentikan, ganti/pulihkan nomor, baru **Resume Sending** |
| Banner "Sending is paused" karena 401/404 | periksa `WABAILEYS_API_KEY` / `WABAILEYS_SENDER_PHONE`, `php artisan config:clear`, lalu **Resume Sending** |
| Pesan *Needs check* | tanyakan ke penerima apakah sudah diterima; bila belum, **Resend** |
