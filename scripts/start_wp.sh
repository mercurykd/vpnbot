#!/bin/bash
# WARP-туннель и microsocks под одним супервизором: скрипт — главный процесс контейнера wp
# и не завершается. Раньше туннель поднимался один раз при старте, а microsocks работал
# всегда, поэтому выключенный (флаг warpoff) или упавший WARP продолжал выпускать трафик
# «в warp» напрямую через реальный IP сервера.
#
# Что здесь важно:
# - флаг pac.json `warpoff` (кнопка warp on/off в боте) снимает туннель и гасит microsocks;
# - microsocks работает только при живом туннеле и биндится к адресу WARP (-b): когда
#   туннель снят, адреса нет и соединения физически не могут уйти мимо WARP;
# - ошибки регистрации/лицензии не роняют контейнер: пишем в лог, старый профиль и
#   туннель остаются рабочими, повторяем позже;
# - профиль всегда IPv4-only (как и написано в меню): IPv6 на VPS обычно чёрный;
# - ключ применяется к существующей регистрации (wgcf update --license-key), аккаунт
#   не пересоздаётся;
# - бот после «set key» трогает /etc/warp/.reconnect — туннель переподнимется с новым
#   профилем; изменение самого профиля тоже замечается (md5). На время работы бота
#   лежит /etc/warp/.busy, чтобы не читать недописанный профиль.

WGCF_DIR="/etc/warp"
WGCF_CONF="$WGCF_DIR/wgcf-profile.conf"  # dual-stack профиль от wgcf
WGCF_V4="$WGCF_DIR/wgcf-profile-v4.conf" # то, что реально поднимаем
WGCF_TOML="$WGCF_DIR/wgcf-account.toml"
LICENSE_FILE="$WGCF_DIR/.license" # ключ, уже применённый к аккаунту
BUSY_FILE="$WGCF_DIR/.busy"       # бот сейчас правит профиль
RECONNECT="$WGCF_DIR/.reconnect"  # просьба бота переподнять туннель
PAC="/config/pac.json"
SOCKS_PORT="${SOCKS_PORT:-1080}"
WARP_IFACE="wgcf-profile-v4"
WARP_TRACE="https://1.1.1.1/cdn-cgi/trace"
# WARP-эндпоинты. Официальный «универсальный» адрес — домен engage.cloudflareclient.com
# (его и пишет wgcf в профиль), но резолвится он в один IP из anycast-пула, поэтому для
# перебора нужен и список адресов. Домен резолвится при старте и его IPv4 добавляется в
# пул автоматически (см. ниже) — если Cloudflare сменит адреса, править код не придётся.
# Список можно переопределить переменной окружения — например, чтобы проверить другой
# порт: WARP_ENDPOINTS="162.159.192.1:500 188.114.96.1:500" (тогда домен не добавляется)
WARP_HOST="${WARP_HOST:-engage.cloudflareclient.com}"
WARP_PORT="${WARP_PORT:-2408}"
WARP_ENDPOINTS_ENV="$WARP_ENDPOINTS"
WARP_ENDPOINTS="${WARP_ENDPOINTS:-162.159.192.1:2408 162.159.193.1:2408 162.159.204.1:2408 188.114.96.1:2408 188.114.97.1:2408 188.114.98.1:2408 188.114.99.1:2408}"
EP_FILE="$WGCF_DIR/.endpoint"
PERIOD=3

log() {
    echo "[warp] $*"
}

# pac.json бот переписывает на месте (без rename), поэтому читаем с повтором: частично
# записанный файл не должен выглядеть как «warp выключен» или «ключ сброшен»
pac_get() {
    local i raw
    i=0
    while [ "$i" -lt 3 ]; do
        raw=$(cat "$PAC" 2>/dev/null)
        if printf '%s' "$raw" | jq -e . >/dev/null 2>&1; then
            printf '%s' "$raw" | jq -r "$1 // empty" 2>/dev/null
            return 0
        fi
        i=$((i + 1))
        sleep 0.2
    done
    return 1
}

# включён, пока в pac.json нет warpoff (кнопка warp on/off)
warp_enabled() {
    [ -z "$(pac_get '.warpoff')" ]
}

license_pending() {
    local key applied
    key=$(pac_get '.warp')
    applied=$(cat "$LICENSE_FILE" 2>/dev/null || true)
    [ -n "$key" ] && [ "$key" != "$applied" ]
}

# IPv4-адрес хоста: wg резолвит Endpoint сам и может выбрать AAAA (IPv6 в контейнере
# нет — handshake молча не проходит). getent есть не везде, поэтому nslookup/ping как fallback
resolve_v4() {
    local host out
    host="$1"
    if command -v getent >/dev/null 2>&1; then
        out=$(getent ahostsv4 "$host" 2>/dev/null | awk 'NR==1{print $1}')
        [ -n "$out" ] && {
            printf '%s' "$out"
            return 0
        }
    fi
    out=$(nslookup "$host" 2>/dev/null | awk '/^Address: [0-9]+\.[0-9]+\.[0-9]+\.[0-9]+/{print $2; exit}')
    [ -n "$out" ] && {
        printf '%s' "$out"
        return 0
    }
    out=$(ping -c1 -W2 "$host" 2>/dev/null | sed -n 's/.*(\([0-9][0-9.]*\)).*/\1/p' | head -1)
    [ -n "$out" ] && printf '%s' "$out"
}

# следующий endpoint из списка: отдельные IP могут быть недоступны с конкретного хостера
rotate_endpoint() {
    local cur i n ep
    cur=$(sed -n 's/^Endpoint[[:space:]]*=[[:space:]]*//p' "$WGCF_V4" 2>/dev/null | head -1)
    i=$(cat "$EP_FILE" 2>/dev/null || echo 0)
    case "$i" in '' | *[!0-9]*) i=0 ;; esac
    set -- $WARP_ENDPOINTS
    n=$#
    [ "$n" -gt 0 ] || return 1
    i=$(((i + 1) % n))
    printf '%s' "$i" > "$EP_FILE"
    eval "ep=\${$((i + 1))}"
    [ -n "$ep" ] || return 1
    sed -i "s|^Endpoint[[:space:]]*=.*|Endpoint = $ep|" "$WGCF_V4"
    log "switching WARP endpoint: $cur -> $ep"
}

# IPv4-only копия профиля. wgcf (2.3+) пишет адрес и AllowedIPs одной строкой через
# запятую — `Address = 172.16.0.2/32, 2606:4700:110:.../128` и
# `AllowedIPs = 0.0.0.0/0, ::/0`, — поэтому строку нельзя выкидывать целиком (как делал
# прежний `grep -v '.*:'`): он удалял и Address, и AllowedIPs, wg-quick поднимал интерфейс
# без адреса и без маршрута в туннель, и трафик шёл мимо WARP. Оставляем только IPv4-части.
# DNS не переносим: wg-quick в контейнере не может править /etc/resolv.conf.
v4_profile() {
    local ep host port ip
    (umask 077; awk -F'=' '
        /^[[:space:]]*(Address|AllowedIPs)[[:space:]]*=/ {
            v4 = ""
            n = split($2, items, ",")
            for (i = 1; i <= n; i++) {
                item = items[i]
                gsub(/^[[:space:]]+|[[:space:]]+$/, "", item)
                if (item != "" && item !~ /:/) v4 = (v4 == "" ? item : v4 ", " item)
            }
            if (v4 != "") {
                k = $1
                gsub(/[[:space:]]+$/, "", k)
                print k " = " v4
            }
            next
        }
        /^[[:space:]]*DNS[[:space:]]*=/ { next }
        { print }
    ' "$WGCF_CONF" > "$WGCF_V4") || return 1
    [ -s "$WGCF_V4" ] || return 1
    ep=$(sed -n 's/^Endpoint[[:space:]]*=[[:space:]]*//p' "$WGCF_V4" | head -1)
    if [ -n "$ep" ]; then
        port=${ep##*:}
        host=${ep%:*}
        case "$host" in
            *[!0-9.]*)
                ip=$(resolve_v4 "$host")
                if [ -n "$ip" ]; then
                    sed -i "s|^Endpoint[[:space:]]*=.*|Endpoint = $ip:$port|" "$WGCF_V4"
                    log "endpoint: $host -> $ip:$port"
                else
                    log "WARNING: cannot resolve $host to IPv4, keeping the hostname"
                fi
                ;;
        esac
    fi
    # PersistentKeepalive нужен, чтобы WG сам начинал handshake (без трафика он молчит,
    # а проверка живости ждёт handshake) и чтобы docker-NAT не терял сессию; в профиле
    # wgcf [Peer] — последняя секция, поэтому строка просто дописывается в конец
    if ! grep -q '^PersistentKeepalive' "$WGCF_V4"; then
        printf 'PersistentKeepalive = 25\n' >> "$WGCF_V4"
    fi
    # профиль мог быть прочитан в момент, когда его пересоздавали (bot set key / wgcf):
    # wg-quick без Address и AllowedIPs поднимает интерфейс без адреса и без маршрутов,
    # ошибки не возвращает, и туннель «есть», но handshake не идёт — такой профиль
    # в работу не отдаём, соберём заново через минуту
    if ! grep -q '^Address[[:space:]]*=' "$WGCF_V4" || ! grep -q '^AllowedIPs[[:space:]]*=' "$WGCF_V4"; then
        log "WARNING: profile is incomplete (Address/AllowedIPs missing), rebuilding later"
        rm -f "$WGCF_V4"
        return 1
    fi
    return 0
}

# аккаунт и профиль: без пересоздания существующей регистрации, без падений контейнера
ensure_profile() {
    mkdir -p "$WGCF_DIR"
    cd "$WGCF_DIR" || return 1

    if [ ! -s "$WGCF_TOML" ]; then
        log "registering WARP account..."
        if ! timeout 60 wgcf register --accept-tos; then
            log "WARNING: registration failed (network or Cloudflare limit), retry later"
            return 1
        fi
    fi

    local key
    key=$(pac_get '.warp')
    if [ -n "$key" ] && [ "$key" != "$(cat "$LICENSE_FILE" 2>/dev/null || true)" ]; then
        log "applying license key to the current registration..."
        # wgcf 2.2.22 (в образе) не знает `update --license-key`: ключ кладём в
        # wgcf-account.toml, update сам привязывает устройство к лицензии
        if grep -q '^license_key' "$WGCF_TOML" 2>/dev/null; then
            sed -i "s|^license_key.*|license_key = \"$key\"|" "$WGCF_TOML"
        else
            printf 'license_key = "%s"\n' "$key" >> "$WGCF_TOML"
        fi
        if timeout 60 wgcf update; then
            printf '%s' "$key" > "$LICENSE_FILE"
        else
            log "WARNING: license key not applied (Cloudflare error), keeping current profile"
        fi
    fi

    if [ ! -s "$WGCF_CONF" ]; then
        log "generating WireGuard profile..."
        if ! timeout 60 wgcf generate; then
            log "WARNING: profile generation failed, retry later"
            return 1
        fi
    fi

    # wg-quick в контейнере не может управлять /etc/resolv.conf (его монтирует Docker):
    # resolvconf падает, wg-quick откатывает интерфейс — поэтому убираем DNS из профиля
    sed -i '/^DNS.*=/d' "$WGCF_CONF"
    v4_profile || {
        log "WARNING: cannot build ipv4 profile"
        return 1
    }
    log "profile ready (ipv4 only)"
    return 0
}

iface_ip() {
    ip -4 -o addr show dev "$1" 2>/dev/null | awk '{print $4}' | cut -d/ -f1 | head -1
}

tunnel_down() {
    wg-quick down "$WGCF_V4" >/dev/null 2>&1 || true
    wg-quick down "$WGCF_CONF" >/dev/null 2>&1 || true
}

tunnel_up() {
    local out
    log "starting WireGuard (WARP, IPv4 only)..."
    tunnel_down
    if ! out=$(wg-quick up "$WGCF_V4" 2>&1); then
        printf '%s\n' "$out" | grep -v 'skip sysctl'
        log "WARNING: wg-quick up failed, retry later"
        return 1
    fi
    printf '%s\n' "$out" | grep -v 'skip sysctl'
    # wg-quick возвращает успех и на «пустом» профиле (был прочитан недописанным):
    # интерфейс поднялся, адреса и маршрутов нет, handshake молча не идёт — проверяем
    if [ -z "$(iface_ip "$WARP_IFACE")" ]; then
        log "WARNING: $WARP_IFACE came up without an address, treating as failure"
        tunnel_down
        return 1
    fi
    return 0
}

handshake_epoch() {
    # самый свежий handshake по всем интерфейсам (пусто — рукопожатия ещё не было)
    wg show all latest-handshakes 2>/dev/null | awk '$3 > 0 && $3 > a {a = $3} END {if (a > 0) print a}'
}

# туннель живой: интерфейс есть и handshake не старше 180 с
healthy() {
    local hs
    ip link show "$WARP_IFACE" >/dev/null 2>&1 || return 1
    hs=$(handshake_epoch)
    [ -n "$hs" ] || return 1
    [ $(($(date +%s) - hs)) -lt 180 ]
}

# контрольная проба egress: curl -4 (без DNS и AAAA), wget — если curl ещё нет в образе
fetch_trace() {
    if command -v curl >/dev/null 2>&1; then
        curl -4 -s --connect-timeout 4 --max-time 8 "$WARP_TRACE"
    else
        wget -q -O - -T 8 "$WARP_TRACE"
    fi
}

# живость WARP = trace отдаёт warp=on|plus. Одного handshake мало: туннель может быть
# поднят, а egress не работать (тогда socks поднимать нельзя — трафик уйдёт напрямую).
# Проверяем не чаще TRACE_PERIOD секунд, чтобы не дёргать сеть на каждом тике
TRACE_OK=0
TRACE_TIME=0
TRACE_PERIOD=30
TRACE_INFO=""

egress_ok() {
    local now trace
    now=$(date +%s)
    if [ $((now - TRACE_TIME)) -lt "$TRACE_PERIOD" ]; then
        [ "$TRACE_OK" = "1" ]
        return
    fi
    TRACE_TIME=$now
    trace=$(fetch_trace || true)
    if printf '%s' "$trace" | grep -qE 'warp=(on|plus)'; then
        TRACE_OK=1
        TRACE_INFO=$(printf '%s' "$trace" | grep -E '^(ip|loc|warp)=' | tr '\n' ' ')
        log "egress OK: $TRACE_INFO"
        return 0
    fi
    if [ "$TRACE_OK" = "1" ]; then
        log "WARNING: WARP egress lost (trace: $(printf '%s' "$trace" | grep -E '^warp=' || echo 'no answer'))"
    fi
    TRACE_OK=0
    TRACE_INFO=""
    return 1
}

MS_PID=""

microsocks_stop() {
    # без своего pid ничего не добиваем: pkill на каждом тике в цикле — лишние процессы
    # (orphan'ы от прошлых версий снимаются в microsocks_start перед запуском)
    [ -n "$MS_PID" ] || return 0
    if kill -0 "$MS_PID" 2>/dev/null; then
        kill "$MS_PID" 2>/dev/null
        wait "$MS_PID" 2>/dev/null
        log "socks proxy stopped"
    fi
    MS_PID=""
}

microsocks_start() {
    local ip
    if [ -n "$MS_PID" ] && kill -0 "$MS_PID" 2>/dev/null; then
        return 0
    fi
    MS_PID=""
    pkill -f "microsocks -p $SOCKS_PORT" 2>/dev/null && sleep 0.2
    ip=$(iface_ip "$WARP_IFACE")
    if [ -z "$ip" ]; then
        log "WARNING: no WARP address yet, socks proxy stays off"
        return 1
    fi
    # -b: исходящие соединения биндятся к адресу WARP, поэтому при снятом туннеле они
    # падают (адреса нет), а не уходят напрямую через IP сервера
    microsocks -p "$SOCKS_PORT" -b "$ip" &
    MS_PID=$!
    log "socks proxy on port $SOCKS_PORT (bind $ip)"
}

cleanup() {
    microsocks_stop
    tunnel_down
    exit 0
}

trap cleanup TERM INT

mkdir -p "$WGCF_DIR"
cd "$WGCF_DIR" || exit 1

STATE="down" # up|down
PROFILE_HASH=""
LAST_PROFILE_TRY=0
LAST_UP_TRY=0
UNHEALTHY=0
# сколько раз подряд переключили эндпоинт без handshake, и пауза между попытками:
# если молчат все эндпоинты подряд, дёргать сеть каждую минуту бессмысленно
ROTATIONS=0
UP_WAIT=60

# живой адрес официального домена WARP добавляем в пул первым: anycast-пул Cloudflare
# меняется, а зашитые адреса могут устареть; при своём WARP_ENDPOINTS список не трогаем
if [ -z "$WARP_ENDPOINTS_ENV" ]; then
    WARP_DNS_IP=$(resolve_v4 "$WARP_HOST")
    if [ -n "$WARP_DNS_IP" ]; then
        case " $WARP_ENDPOINTS " in
            *" $WARP_DNS_IP:$WARP_PORT "*) ;;
            *) WARP_ENDPOINTS="$WARP_DNS_IP:$WARP_PORT $WARP_ENDPOINTS" ;;
        esac
    else
        log "WARNING: cannot resolve $WARP_HOST, using the built-in endpoint list only"
    fi
fi
EP_COUNT=$(set -- $WARP_ENDPOINTS; echo $#)
log "endpoint pool: $WARP_ENDPOINTS"

while :; do
    now=$(date +%s)

    if ! warp_enabled; then
        if [ "$STATE" = "up" ]; then
            log "disabled in the bot menu: stopping tunnel and socks proxy"
            microsocks_stop
            tunnel_down
            STATE="down"
            LAST_UP_TRY=0 # чтобы включение из меню поднимало туннель сразу
            ROTATIONS=0
            UP_WAIT=60
            TRACE_OK=0
            TRACE_TIME=0
        fi
        sleep "$PERIOD"
        continue
    fi

    # бот правит профиль (set key): не трогаем файлы и не переподнимаем туннель под ним;
    # совсем старый лок (бот упал между touch и unlink) снимаем через 2 минуты
    busy=0
    if [ -f "$BUSY_FILE" ]; then
        if [ -n "$(find "$BUSY_FILE" -mmin +2 2>/dev/null)" ]; then
            rm -f "$BUSY_FILE"
        else
            busy=1
        fi
    fi

    if [ "$busy" = "0" ]; then
        # профиль нужен заново, если его нет, если он остался «пустым» от прежней версии
        # (без Address/AllowedIPs — туннель поднимался без адреса и маршрута), если ждёт
        # ключ, или если wgcf перегенерировал исходный профиль (set key / новый аккаунт)
        if [ ! -s "$WGCF_V4" ] || license_pending \
            || ! grep -q '^Address[[:space:]]*=' "$WGCF_V4" 2>/dev/null \
            || ! grep -q '^AllowedIPs[[:space:]]*=' "$WGCF_V4" 2>/dev/null \
            || { [ -s "$WGCF_CONF" ] && [ "$WGCF_CONF" -nt "$WGCF_V4" ]; }; then
            if [ $((now - LAST_PROFILE_TRY)) -ge 60 ]; then
                LAST_PROFILE_TRY=$now
                ensure_profile || true
            fi
        fi

        new_hash=$(md5sum "$WGCF_V4" 2>/dev/null | awk '{print $1}')
        if [ -n "$new_hash" ] && [ "$new_hash" != "$PROFILE_HASH" ]; then
            if [ "$STATE" = "up" ]; then
                log "profile changed: reconnect"
                microsocks_stop
                tunnel_down
                STATE="down"
                LAST_UP_TRY=0 # новый профиль поднимаем сразу, а не через минуту
                ROTATIONS=0
                UP_WAIT=60
            fi
            PROFILE_HASH="$new_hash"
        fi

        if [ -f "$RECONNECT" ]; then
            rm -f "$RECONNECT"
            log "reconnect requested by the bot"
            microsocks_stop
            tunnel_down
            STATE="down"
            LAST_UP_TRY=0
            # после set key / нового аккаунта перебираем эндпоинты заново и сразу
            ROTATIONS=0
            UP_WAIT=60
            # профиль мог быть пересоздан ботом — ipv4-копию собираем сразу, а не через минуту
            LAST_PROFILE_TRY=0
        fi
    fi

    if [ "$busy" = "0" ] && [ "$STATE" != "up" ] && [ -s "$WGCF_V4" ] && [ $((now - LAST_UP_TRY)) -ge "$UP_WAIT" ]; then
        LAST_UP_TRY=$now
        microsocks_stop
        if tunnel_up; then
            STATE="up"
            UNHEALTHY=0
            # сразу проверяем egress: socks поднимется только при warp=on|plus
            TRACE_OK=0
            TRACE_TIME=0
        fi
    fi

    if [ "$STATE" = "up" ]; then
        if healthy; then
            # handshake есть — эндпоинт рабочий, счётчик неудач сбрасываем
            ROTATIONS=0
            UP_WAIT=60
            if egress_ok; then
                UNHEALTHY=0
                microsocks_start
            else
                # туннель есть, но warp=off/no answer: socks не поднимаем, чтобы трафик
                # «в warp» не ушёл напрямую; после нескольких проверок переподключаемся
                microsocks_stop
                UNHEALTHY=$((UNHEALTHY + 1))
                if [ "$UNHEALTHY" -ge 5 ]; then
                    log "no WARP egress (trace warp=off) for ~$((UNHEALTHY * PERIOD))s: reconnect"
                    tunnel_down
                    STATE="down"
                    UNHEALTHY=0
                    TRACE_OK=0
                    TRACE_TIME=0
                fi
            fi
        else
            # туннель есть, но рукопожатия нет — тоже не живой
            microsocks_stop
            UNHEALTHY=$((UNHEALTHY + 1))
            if [ "$UNHEALTHY" -ge 5 ]; then
                log "no handshake for ~$((UNHEALTHY * PERIOD))s: reconnect"
                # диагностика: endpoint и трафик wg (0 B received = ответов от WARP нет)
                log "diagnostics: profile endpoint=$(sed -n 's/^Endpoint[[:space:]]*=[[:space:]]*//p' "$WGCF_V4" 2>/dev/null | head -1); $(wg show 2>/dev/null | grep -E 'endpoint:|transfer:|latest handshake' | tr '\n' ' ')"
                rotate_endpoint
                ROTATIONS=$((ROTATIONS + 1))
                # полный круг по всем эндпоинтам без handshake: ответов от WARP нет вообще
                # (в диагностике `transfer: 0 B received`), т.е. дело не в аккаунте и не в
                # ключе, а в сети — режем перебор, чтобы не спамить в лог каждую минуту
                if [ "$ROTATIONS" -ge "$EP_COUNT" ] && [ "$UP_WAIT" -lt 180 ]; then
                    log "WARNING: no handshake on any of $EP_COUNT WARP endpoints: wg sends and gets nothing back, so UDP 2408 is most likely filtered by the provider (check on the host: tcpdump -ni any udp port 2408); continuing at a slower pace"
                    UP_WAIT=180
                elif [ "$ROTATIONS" -ge "$((EP_COUNT * 3))" ] && [ "$UP_WAIT" -lt 300 ]; then
                    log "WARNING: WARP is still unreachable after $ROTATIONS endpoint switches; next attempts every 300s"
                    UP_WAIT=300
                fi
                tunnel_down
                STATE="down"
                UNHEALTHY=0
                TRACE_OK=0
                TRACE_TIME=0
            fi
        fi
    fi

    sleep "$PERIOD"
done
