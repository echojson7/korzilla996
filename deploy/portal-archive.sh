#!/usr/bin/env bash
# Упаковать портал Korzilla 996 со всеми данными в ~/korzilla996-archive.
#   deploy/portal-archive.sh            — снимок базы на ходу (VACUUM INTO), портал работает
#   deploy/portal-archive.sh --stopped  — служба уже остановлена: берём сам файл базы
# Ничего не удаляет. Восстановление: ~/korzilla996-archive/restore.sh
set -euo pipefail
H="$HOME"; OUT="${ARCHIVE_DIR:-$H/korzilla996-archive}"; PHP="$H/korzilla996-env/bin/php"
DB="$H/korzilla996/database/database.sqlite"
mkdir -p "$OUT"; cd "$H"
ZST=(zstd -T0 -6 -q)

# База первой: временный снимок (~1,4 ГБ) живёт, пока архива файлов ещё нет.
echo "== база"
if [ "${1:-}" = "--stopped" ]; then
  if systemctl --user is-active -q korzilla996-web; then echo "служба ещё работает" >&2; exit 1; fi
  # После штатной остановки WAL пуст; на всякий случай вливаем его в файл.
  "$PHP" -r '$p=new PDO("sqlite:".$argv[1]); $p->exec("PRAGMA wal_checkpoint(TRUNCATE)");' "$DB"
  SRC="$DB"
else
  SRC="$OUT/.db-snapshot.sqlite"; rm -f "$SRC"
  "$PHP" -r '$p=new PDO("sqlite:".$argv[1]); $p->exec("VACUUM INTO ".$p->quote($argv[2]));' "$DB" "$SRC"
fi
"${ZST[@]}" -f "$SRC" -o "$OUT/database.sqlite.zst.part"
mv -f "$OUT/database.sqlite.zst.part" "$OUT/database.sqlite.zst"
[ "$SRC" = "$DB" ] || rm -f "$SRC"

echo "== файлы (код, storage, окружение, службы, выгрузка Б24)"
# Повторный прогон: старую копию убираем заранее, двух копий диск не вместит.
rm -f "$OUT/portal-files.tar.zst" "$OUT/portal-files.tar.zst.part"
# Код 1 у tar — «файл менялся при чтении» (логи на работающем портале), это не ошибка.
{ tar --create --file - --warning=no-file-changed \
  --exclude='korzilla996/database/database.sqlite' \
  --exclude='korzilla996/database/database.sqlite-wal' \
  --exclude='korzilla996/database/database.sqlite-shm' \
  korzilla996 korzilla996-env \
  .config/systemd/user/korzilla996-web.service \
  .config/systemd/user/korzilla996-schedule.service \
  .config/systemd/user/korzilla996-schedule.timer \
  korzillax-env/k996-staff.secret korzillax-env/bitrix24-export \
  || [ $? -eq 1 ]; } | "${ZST[@]}" -o "$OUT/portal-files.tar.zst.part" -f
mv -f "$OUT/portal-files.tar.zst.part" "$OUT/portal-files.tar.zst"

cp -f "$H/korzilla996/deploy/portal-restore.sh" "$OUT/restore.sh"; chmod +x "$OUT/restore.sh"
cp -f "$H/korzilla996/docs/archive-restore.md" "$OUT/README.md"
(cd "$OUT" && sha256sum portal-files.tar.zst database.sqlite.zst > SHA256SUMS)
date -u '+%F %T UTC' > "$OUT/CREATED"
du -smc korzilla996 korzilla996-env | awk 'END{print $1}' > "$OUT/UNPACKED_MB"
echo "== проверка"; "$OUT/restore.sh" --check
ls -lh "$OUT"
