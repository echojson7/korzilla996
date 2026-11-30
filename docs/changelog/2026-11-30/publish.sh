#!/bin/sh
# Записи Changelog за 26.11 (после 13:40) — 30.11: что вышло после первой серии.
# Только добавляет, ничего не удаляет. Запускать один раз из корня портала:
#   sh docs/changelog/2026-11-30/publish.sh ~/korzilla996-env/bin/php
# Время — UTC (в портале показывается по местному).
set -e
PHP="${1:-php}"
D="$(dirname "$0")"
"$PHP" artisan changelog:post "$D/01-tasks.md" --at="2026-11-26 15:00"
"$PHP" artisan changelog:post "$D/02-pins-reactions.md" --at="2026-11-26 15:15"
"$PHP" artisan changelog:post "$D/03-crm-bitrix.md" --at="2026-11-26 23:55"
"$PHP" artisan changelog:post "$D/04-login-logo.md" --at="2026-11-27 08:20"
"$PHP" artisan changelog:post "$D/05-chat-menu.md" --at="2026-11-27 19:40"
"$PHP" artisan changelog:post "$D/06-sidebar-folders.md" --at="2026-11-30 12:20"
"$PHP" artisan changelog:post "$D/07-text-shadows.md" --at="2026-11-30 12:35"
