#!/usr/bin/env bash
# Backup DB (mysqldump) lalu migrasi Phinx. Dijalankan di server dari root proyek:
#   bash db/deploy_backup_migrate.sh [php_bin]
# Berhenti tanpa DDL bila baseline (phinxlog) belum ada atau backup gagal.
set -euo pipefail
PHP_BIN="${1:-php}"
cd "$(dirname "$0")/.."

"$PHP_BIN" db/deploy_migrate.php --check-baseline || {
  echo "Baseline belum ada (tabel phinxlog tidak ditemukan). Migrasi dibatalkan tanpa DDL." >&2; exit 3; }

# Tanpa process substitution: hosting (CageFS) tidak punya /dev/fd.
CNF_LINE="$("$PHP_BIN" db/deploy_migrate.php --write-cnf)"
CNF="${CNF_LINE%% *}"; DB="${CNF_LINE#* }"
trap 'rm -f -- "$CNF"' EXIT
umask 077
OUT="$HOME/deploy-backups/db-$(date -u +%Y%m%d-%H%M%S).sql.gz"
DUMP=$(command -v mariadb-dump || command -v mysqldump)
"$DUMP" --defaults-extra-file="$CNF" --single-transaction --routines --no-tablespaces "$DB" | gzip > "$OUT"
rm -f -- "$CNF"
if [ "$(stat -c %s "$OUT")" -lt 1000 ]; then rm -f -- "$OUT"; echo "Backup database gagal; migrasi dibatalkan." >&2; exit 4; fi
chmod 600 "$OUT"
echo "Backup DB: ~/deploy-backups/$(basename "$OUT")"
# Simpan 5 backup DB terakhir.
ls -1t "$HOME"/deploy-backups/db-*.sql.gz 2>/dev/null | tail -n +6 | while IFS= read -r f; do rm -f -- "$f"; done

"$PHP_BIN" db/deploy_migrate.php --migrate
