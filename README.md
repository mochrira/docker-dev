# docker-dev

Kumpulan image pengembangan PHP-FPM + Apache berbasis Alpine dengan nama image `mochrira/dev:<tag>`. Setiap image menjalankan PHP-FPM, Apache (PHP ditangani lewat `proxy:fcgi://127.0.0.1:9000`), dan `crond` di bawah `supervisord`, dengan user non-root `devuser` (UID/GID 1000) yang memiliki sudo tanpa password.

## Varian Image

| Tag | PHP | Alpine | Ekstensi PHP | ImageMagick / imagick | Snuffleupagus | Catatan |
| --- | --- | --- | --- | --- | --- | --- |
| `8.3-fpm-alpine3.21` | 8.3 | 3.21 | mysqli, pdo_mysql, intl, gd (webp, avif, jpeg, freetype), zip, sockets, pcntl | build dari sumber 7.1.1-39 + imagick 3.8.1 (PECL) | - | Varian utama |
| `8.3-fpm-secure-alpine3.21` | 8.3 | 3.21 | sama dengan `8.3-fpm-alpine3.21` | sama dengan `8.3-fpm-alpine3.21` | v0.15.0 (aktif) | Turunan `8.3-fpm-alpine3.21` + Snuffleupagus, aturan global, `rules_generator.php`, dan ModSecurity + CRS |
| `8.4-fpm-alpine3.20` | 8.4 | 3.20 | mysqli, pdo_mysql, intl, gd, zip, sockets, pcntl | paket apk `imagemagick` + `pecl install imagick` | v0.11.0 | Varian lama; tanpa `pgsql` dan tanpa hook `before_startup.sh` |
| `8.4-fpm-alpine3.21` | 8.4 | 3.21 | mysqli, pdo_mysql, pgsql, intl, gd (webp, avif, jpeg, freetype), zip, sockets, pcntl | build dari sumber 7.1.1-39 + imagick master | - | Mendukung PostgreSQL |
| `8.4-fpm-secure-alpine3.21` | 8.4 | 3.21 | sama dengan `8.4-fpm-alpine3.21` | sama dengan `8.4-fpm-alpine3.21` | v0.15.0 (aktif) | Turunan `8.4-fpm-alpine3.21` + Snuffleupagus, aturan global, `rules_generator.php`, dan ModSecurity + CRS |
| `8.5-fpm-alpine3.24` | 8.5 | 3.24 | mysqli, pdo_mysql, pgsql, intl, gd (webp, avif, jpeg, freetype), zip, sockets, pcntl | build dari sumber 7.1.1-39 + imagick master | - | Sama dengan `8.4-fpm-alpine3.21`, untuk PHP 8.5 |
| `8.5-fpm-secure-alpine3.24` | 8.5 | 3.24 | sama dengan `8.5-fpm-alpine3.24` | sama dengan `8.5-fpm-alpine3.24` | v0.15.0 (aktif) | Turunan `8.5-fpm-alpine3.24` + Snuffleupagus, aturan global, `rules_generator.php`, dan ModSecurity + CRS |

Semua varian juga menyertakan Node.js + npm, Composer 2.8.8 (`/usr/local/bin/composer`), dan `supervisor`. Varian secure (`8.3-fpm-secure-alpine3.21`, `8.4-fpm-secure-alpine3.21`, `8.5-fpm-secure-alpine3.24`) menambahkan ekstensi **Snuffleupagus** v0.15.0 di atas varian dasarnya dengan struktur aturan `/etc/snuffleupagus/rules/` serta `/etc/snuffleupagus/<versi>/{cli,fpm}/`. `8.4-fpm-alpine3.20` (v0.11.0) masih mengompilasi Snuffleupagus; varian dasar lain tidak lagi menyertakannya.

## Struktur Proyek

Setiap folder varian berdiri sendiri sebagai build context:

```
8.3-fpm-alpine3.21/
├── dockerfile        # definisi image
├── compose.yaml      # contoh orkestrasi (port 8080 -> 80)
├── httpd.conf        # konfigurasi Apache, DocumentRoot /workspace/www
├── supervisor.ini    # proses: php-fpm, httpd, crond
├── entrypoint.sh     # skrip startup
├── snuffleupagus.ini # konfigurasi ekstensi Snuffleupagus
└── examples/         # contoh aplikasi (di-.gitignore)
```

## Cara Menggunakan

### Docker Compose

```sh
cd 8.3-fpm-alpine3.21
mkdir -p examples/www
# letakkan aplikasi PHP di examples/www
docker compose up -d --build
```

Aplikasi dapat diakses di `http://localhost:8080`. Untuk `8.4-fpm-alpine3.21` dan `8.5-fpm-alpine3.24`, compose me-mount `./examples/workspace` ke `/workspace`, sehingga aplikasi diletakkan di `examples/workspace/www`.

### Docker langsung

```sh
docker build -t mochrira/dev:8.3-fpm-alpine3.21 8.3-fpm-alpine3.21
docker run --rm -p 8080:80 \
  -v "$PWD/8.3-fpm-alpine3.21/examples/www:/workspace/www" \
  mochrira/dev:8.3-fpm-alpine3.21
```

### Variabel Lingkungan

| Variabel | Default | Keterangan |
| --- | --- | --- |
| `NG_INSTALL` | `NO` | Set `YES` untuk memasang Angular CLI global saat startup |
| `NG_VERSION` | `15.2` | Versi `@angular/cli` yang dipasang (compose memakai `17`) |

### Hook Startup

Pada `8.3-fpm-alpine3.21`, `8.4-fpm-alpine3.21`, dan `8.5-fpm-alpine3.24`, skrip `/before_startup.sh` (jika ada) dijalankan sebelum `supervisord`:

```yaml
volumes:
  - ./examples:/workspace
  - ./examples/before_startup.sh:/before_startup.sh
```

## Catatan

- Image mengekspos port 80 di dalam container; compose memetakan `8080:80` dengan nama container `docker_dev`.
- `8.4-fpm-alpine3.20` tidak memiliki hook `/before_startup.sh`, tidak memasang `pgsql`, dan memakai ImageMagick dari paket Alpine.
- `8.3-fpm-secure-alpine3.21` menyertakan ModSecurity v2.9.7 + OWASP CRS v3.3.5 untuk Apache (`SecRuleEngine On`), dengan konfigurasi di `/etc/modsecurity/`, aturan CRS di `/usr/share/modsecurity-crs/`, dan audit log di `/var/log/apache2/modsec_audit.log`. Aturan kustom dapat diletakkan di `/etc/modsecurity/rules/*.conf` dan dimuat otomatis setelah CRS tanpa mengubah `modsecurity.conf`. Varian lain belum menyertakan ModSecurity.
- `git` hanya terpasang di `8.3-fpm-alpine3.21` dan `8.5-fpm-alpine3.24`.
- `8.3-fpm-secure-alpine3.21` mengaktifkan Snuffleupagus per SAPI (`/etc/php/8.3/{cli,fpm}/conf.d/snuffleupagus.ini`) dengan `sp.allow_broken_configuration=off`. Aturan global ada di `/etc/snuffleupagus/rules/99-global.rules` (aturan default upstream + daftar drop dari penelitian) dan di-symlink ke direktori CLI/FPM. Compose-nya memakai port `8081`.
- `8.3-fpm-secure-alpine3.21` sengaja tidak membuat aturan aplikasi secara otomatis saat startup; developer dapat melihat error/drop Snuffleupagus terlebih dahulu lalu meracik aturannya sendiri atau menjalankan `/utils/rules_generator.php` secara manual.
- Varian lain yang mengompilasi Snuffleupagus masih memiliki `snuffleupagus.ini` kosong.
