#!/bin/sh

# whitelist-bypass: один creator-процесс на устройство (1 creator = 1 joiner).
# Конфиг /config/call.json пишет бот; после pkill набор поднимается заново.

while true; do
    if [ ! -f /config/call.json ]; then
        sleep 3
        continue
    fi

    # внешний creator: процессы тут не нужны, ссылки создаются на своём ПК и пастятся в бота
    external=$(jq -r '.external // false' /config/call.json 2>/dev/null)
    if [ "$external" = "true" ]; then
        sleep 5
        continue
    fi

    plat=$(jq -r '.platform // "vk"' /config/call.json 2>/dev/null)
    count=$(jq -r '.devices | length' /config/call.json 2>/dev/null)
    resources=$(jq -r '.resources // "moderate"' /config/call.json 2>/dev/null)
    [ -n "$count" ] || count=0

    case "$plat" in
        vk)       bin=headless-vk-creator;       linkflag=--vk-link ;;
        telemost) bin=headless-telemost-creator; linkflag=--tm-link ;;
        wbstream) bin=headless-wbstream-creator; linkflag=--room ;;
        dion)     bin=headless-dion-creator;     linkflag=--room ;;
        bitrix)   bin=headless-bitrix-creator;   linkflag=--room ;;
        blink)    bin=headless-blink-creator;    linkflag=--room ;;
        *)        bin=headless-vk-creator;       linkflag=--vk-link ;;
    esac

    # cookies: путь из конфига, иначе распакованный архив/единственный json
    if [ -f /config/call/cookies.zip ]; then
        mkdir -p /config/call/cookies
        unzip -o -q /config/call/cookies.zip -d /config/call/cookies 2>/dev/null
    fi
    cookies=$(jq -r '.cookies // ""' /config/call.json 2>/dev/null)
    # --cookies должен быть json: архив сначала распаковываем (см. выше)
    case "$cookies" in
        *.json) ;;
        *) cookies="" ;;
    esac
    if [ ! -f "$cookies" ]; then
        cookies=""
        for f in /config/call/cookies/*"$plat"*.json /config/call/cookies.json /config/call/cookies/*.json; do
            if [ -f "$f" ]; then
                cookies="$f"
                break
            fi
        done
    fi

    mkdir -p /config/call/links
    pids=""
    i=0
    while [ "$i" -lt "$count" ]; do
        link_file=/config/call/links/$i.txt
        : > "$link_file"
        link=$(jq -r ".devices[$i].link // \"\"" /config/call.json 2>/dev/null)
        args="--write-file $link_file"
        [ -n "$resources" ] && args="$args --resources $resources"
        [ -n "$cookies" ] && args="$args --cookies $cookies"
        [ -n "$link" ] && args="$args $linkflag $link"
        # логи идут в stdout/stderr контейнера: docker -> Vector -> Loki
        $bin $args &
        pids="$pids $!"
        i=$((i + 1))
    done

    if [ -z "$pids" ]; then
        sleep 5
        continue
    fi

    # держим набор живым: как только любой creator завершился — перезапускаем все
    while true; do
        alive=0
        for p in $pids; do
            if kill -0 "$p" 2>/dev/null; then
                alive=1
            fi
        done
        [ "$alive" = "1" ] || break
        sleep 2
    done
    kill $pids 2>/dev/null
    sleep 5
done &

tail -f /dev/null
