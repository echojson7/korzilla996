# Портал в архиве: как развернуть обратно

Портал Korzilla 996 на vdska можно целиком убрать в архив, чтобы освободить
диск, и потом вернуть на тот же адрес http://185.9.25.61:8996/ одной командой.

## Восстановить

```bash
~/korzilla996-archive/restore.sh
```

Скрипт проверяет контрольные суммы и целостность архива, распаковывает файлы
в домашнюю папку, кладёт базу на место, включает службы systemd --user
`korzilla996-web` и таймер `korzilla996-schedule` и проверяет, что :8996
отвечает. Если `~/korzilla996` уже существует, он ничего не делает.
Нужно около 9 ГБ свободного места (точная цифра — в `UNPACKED_MB`).
Если правило ufw для порта удаляли (`sudo ufw delete allow 8996/tcp`), перед
восстановлением верните его: `sudo ufw allow 8996/tcp` (sudo есть только у
пользователя, скрипт этого не делает).

Только проверить архив, ничего не распаковывая:

```bash
~/korzilla996-archive/restore.sh --check
```

После восстановления: при свежих коммитах в main — обычная выкладка
(`git -C ~/korzilla996 pull --ff-only`, `artisan migrate`,
`systemctl --user restart korzilla996-web`). Архив удалить вручную, когда
убедитесь, что всё на месте.

## Что лежит в ~/korzilla996-archive

| Файл | Что внутри |
|---|---|
| `database.sqlite.zst` | база SQLite (`~/korzilla996/database/database.sqlite`) |
| `portal-files.tar.zst` | `~/korzilla996` целиком (код, .git со stash, `.env` и его копии, `vendor`, `storage` — вложения задач, Диск, договоры, мессенджер, логи), `~/korzilla996-env` (FrankenPHP, Caddyfile, логи, бэкапы базы, `k996-staff.secret`), юниты `~/.config/systemd/user/korzilla996-*`, копия `~/korzillax-env/k996-staff.secret` и `~/korzillax-env/bitrix24-export` |
| `SHA256SUMS`, `CREATED`, `UNPACKED_MB` | контрольные суммы, дата упаковки, объём после распаковки |
| `restore.sh`, `README.md` | этот скрипт и эта инструкция (копии `deploy/portal-restore.sh` и `docs/archive-restore.md`) |

Пароли и ключи (`.env`, `*.secret`, Caddyfile с ключом Mercure) есть только
в архиве, в репозиторий они не попадают.

## Упаковать заново

```bash
systemctl --user disable --now korzilla996-web.service korzilla996-schedule.timer
~/korzilla996/deploy/portal-archive.sh --stopped
```

Без `--stopped` база снимается на ходу через `VACUUM INTO` (портал работает),
это годится для пробного архива. Скрипт ничего не удаляет: исходные папки
`~/korzilla996` и `~/korzilla996-env` после проверки архива удаляют вручную.
