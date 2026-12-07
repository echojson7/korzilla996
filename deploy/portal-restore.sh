#!/usr/bin/env bash
# Развернуть портал Korzilla 996 из архива обратно на http://<сервер>:8996/.
#   ~/korzilla996-archive/restore.sh          — распаковать и запустить
#   ~/korzilla996-archive/restore.sh --check  — только проверить архив
# Существующие файлы не перезаписывает (tar --skip-old-files). Если ~/korzilla996
# уже есть — останавливается, чтобы не смешать старое и новое.
set -euo pipefail
A="$(cd "$(dirname "$0")" && pwd)"; H="$HOME"
cd "$A"
echo "== контрольные суммы"; sha256sum -c SHA256SUMS
zstd -tq portal-files.tar.zst database.sqlite.zst
zstd -dc portal-files.tar.zst | tar -t >/dev/null
echo "архив цел"
[ "${1:-}" = "--check" ] && exit 0

if [ -e "$H/korzilla996" ]; then echo "$H/korzilla996 уже существует — восстановление прервано" >&2; exit 1; fi
need=$(cat UNPACKED_MB 2>/dev/null || echo 0)
free=$(( $(df -Pk "$H" | awk 'NR==2{print $4}') / 1024 ))
echo "нужно ~${need} МБ, свободно ${free} МБ"
[ "$need" -eq 0 ] || [ "$free" -gt "$need" ] || { echo "мало места" >&2; exit 1; }

echo "== распаковка файлов"
zstd -dc portal-files.tar.zst | tar -x -C "$H" --skip-old-files
echo "== база"
zstd -dc database.sqlite.zst > "$H/korzilla996/database/database.sqlite"

echo "== службы"
systemctl --user daemon-reload
systemctl --user enable --now korzilla996-web.service korzilla996-schedule.timer
sleep 3
code=$(curl -s -o /dev/null -w '%{http_code}' http://127.0.0.1:8996/ || true)
echo "http://127.0.0.1:8996/ → $code"
systemctl --user --no-pager status korzilla996-web | head -5
echo "Снаружи не открывается? Проверьте ufw: sudo ufw allow 8996/tcp"
echo "Готово. Архив можно удалить вручную, когда убедитесь, что всё работает: rm -r $A"
