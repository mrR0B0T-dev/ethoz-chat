# syntax=docker/dockerfile:1
#
# Ethoz Chat — satu image berisi backend Laravel, konsol admin, dan klien
# Flutter web pegawai (disajikan di /app/). Railway membangunnya otomatis dari
# berkas ini; langkah lengkapnya ada di DEPLOY-RAILWAY.md.
#
# Uji di komputer sendiri (opsional):
#   docker build -t ethoz-chat .
#   docker run --rm -p 8080:8080 --env-file backend/.env ethoz-chat

# Versi Flutter untuk membangun klien web. Samakan dengan `flutter --version`
# di komputermu bila ingin hasil yang persis sama (minimal yang membawa
# Dart 3.12.2, sesuai pubspec.yaml).
ARG FLUTTER_VERSION=3.50.2

# ── 1. Klien Flutter web pegawai ────────────────────────────────────────────
FROM debian:bookworm-slim AS flutter
ARG FLUTTER_VERSION
RUN apt-get update \
 && apt-get install -y --no-install-recommends ca-certificates curl git unzip xz-utils \
 && rm -rf /var/lib/apt/lists/*
# Langsung dari repositori resmi Flutter, dikloning per TAG (bukan cabang):
# kloning dangkal per cabang membuat versi Flutter terbaca "0.0.0-unknown"
# dan pemeriksaan versi SDK di `pub get` gagal.
RUN git clone --depth 1 --branch "${FLUTTER_VERSION}" https://github.com/flutter/flutter.git /opt/flutter
ENV PATH="/opt/flutter/bin:${PATH}"
RUN flutter precache --web
WORKDIR /src
COPY mobile/ethoz_chat/ ./
# ETHOZ_SAME_ORIGIN: aplikasi memanggil API di domain yang sama dengan
# halamannya, jadi tidak ada alamat server yang tertanam dan tidak perlu CORS.
RUN flutter pub get \
 && flutter build web --release --base-href /app/ --dart-define=ETHOZ_SAME_ORIGIN=true

# ── 2. Aset konsol admin (Vite + Tailwind) ──────────────────────────────────
FROM node:22-bookworm-slim AS assets
WORKDIR /src
COPY backend/package.json backend/package-lock.json backend/.npmrc ./
RUN npm ci
COPY backend/ ./
RUN npm run build

# ── 3. Runtime: Laravel di FrankenPHP ───────────────────────────────────────
FROM dunglas/frankenphp:1-php8.4-bookworm

# Ekstensi PHP: pdo_mysql (MySQL Railway), zip (membaca DOCX), pcntl
# (queue:work), opcache.
# Paket sistem: tesseract + poppler untuk OCR PDF hasil pindai, dan tini
# sebagai init agar proses latar (penjadwal, pekerja antrean) dirapikan.
RUN install-php-extensions pdo_mysql zip pcntl opcache \
 && apt-get update \
 && apt-get install -y --no-install-recommends tesseract-ocr tesseract-ocr-ind poppler-utils tini \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Dependensi lebih dulu: lapisan ini tetap tersimpan selama composer.lock
# tidak berubah, jadi build berikutnya lebih cepat.
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY backend/ ./
COPY --from=assets /src/public/build ./public/build
COPY --from=flutter /src/build/web ./public/app

RUN composer dump-autoload --optimize --no-dev --no-interaction \
 && mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions \
             storage/framework/views storage/logs bootstrap/cache

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-ethoz.ini
COPY docker/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/entrypoint.sh /usr/local/bin/ethoz-entrypoint
RUN chmod +x /usr/local/bin/ethoz-entrypoint

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    PORT=8080

EXPOSE 8080
ENTRYPOINT ["tini", "--", "ethoz-entrypoint"]
CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
