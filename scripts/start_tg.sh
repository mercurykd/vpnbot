#!/bin/sh

mkdir -p /config/telemt/tlsfront

# telemt держим под надзором: после pkill (бот перегенерировал config.toml) он поднимется сам.
# Один процесс обслуживает ee (tls), dd (secure), plain (classic) и WEB-листенер для web-mtproto.
(
    while true; do
        if [ -f /config/telemt/config.toml ]; then
            # лог telemt идёт в stdout контейнера: docker -> Vector -> Loki
            telemt /config/telemt/config.toml
            # короткая пауза: бот ждёт подъём процесса в меню, 5 сек ощутимо тормозили UI
            sleep 1
        else
            sleep 3
        fi
    done
) &

tail -f /dev/null
