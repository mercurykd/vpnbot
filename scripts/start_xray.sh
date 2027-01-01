#!/bin/sh
# запускаем ядро только если клиент настроен, дальше его перезапускает бот после изменения конфига
uuid=$(jq -r '.inbounds[0].settings.clients[0].id // empty' /xray.json 2>/dev/null)
if [ -n "$uuid" ]; then
    # лог ядра (access/error) идёт в stdout контейнера: docker -> Vector -> Loki
    xray run -config /xray.json &
fi
tail -f /dev/null
