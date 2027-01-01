#!/bin/sh
# лог caddy идёт в stdout/stderr контейнера (docker -> Vector -> Loki): редирект в
# /dev/null убран вместе с переходом на stdout-логирование
caddy run -c /config/Caddyfile &
tail -f /dev/null
