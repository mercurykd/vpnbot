#!/bin/sh

# turn-server держим под надзором: бот перегенерирует /config/turn.json и делает pkill,
# после чего процесс поднимется сам с новыми параметрами (порт и target берём из json).
(
    while true; do
        if [ -f /config/turn.json ]; then
            port=$(jq -r '.port // 56000' /config/turn.json 2>/dev/null)
            target=$(jq -r '.target // "wg:51820"' /config/turn.json 2>/dev/null)
            flag=""
            if [ "$(jq -r '.vless // false' /config/turn.json 2>/dev/null)" = "true" ]; then
                flag="-vless"
            fi
            if [ -n "$port" ] && [ -n "$target" ]; then
                # лог turn-server идёт в stdout контейнера: docker -> Vector -> Loki
                turn-server -listen "0.0.0.0:${port}" -connect "${target}" ${flag}
            fi
            sleep 5
        else
            sleep 3
        fi
    done
) &

tail -f /dev/null
