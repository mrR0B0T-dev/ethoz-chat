#!/bin/sh
# Disiapkan setiap kali kontainer menyala, sebelum server menerima permintaan.
set -eu

cd /var/www/html

if [ -z "${APP_KEY:-}" ]; then
  echo "APP_KEY belum diisi. Buat dengan 'php artisan key:generate --show', lalu isi di Railway > Variables." >&2
  exit 1
fi

# Database Railway kadang baru siap beberapa detik setelah kontainer menyala.
attempt=1
until php artisan migrate --force; do
  if [ "$attempt" -ge 10 ]; then
    echo "Migrasi gagal setelah $attempt percobaan. Periksa variabel DB_*." >&2
    exit 1
  fi
  echo "Database belum siap, mencoba lagi dalam 5 detik ($attempt/10)..."
  attempt=$((attempt + 1))
  sleep 5
done

# Cache konfigurasi, rute, view, dan event untuk produksi.
php artisan optimize

# Admin pertama dari variabel lingkungan. Dengan --if-missing, akun yang sudah
# ada (termasuk yang kata sandinya sudah diganti) tidak disentuh.
if [ -n "${CHATBOT_ADMIN_EMAIL:-}" ] && [ -n "${CHATBOT_ADMIN_PASSWORD:-}" ]; then
  php artisan chatbot:user "$CHATBOT_ADMIN_EMAIL" \
    --name="${CHATBOT_ADMIN_NAME:-Admin Ethoz Chat}" \
    --role=admin \
    --password-env=CHATBOT_ADMIN_PASSWORD \
    --if-missing
fi

# Penjadwal Laravel (sapu harian dokumen kedaluwarsa) di latar.
php artisan schedule:work &

exec "$@"
