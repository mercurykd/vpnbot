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

# IPv4-only копия профиля: убираем IPv6-адрес и IPv6 в AllowedIPs
v4_profile() {
    (umask 077; grep -v -e '^Address[[:space:]]*=.*:' -e '^AllowedIPs[[:space:]]*=.*::' "$WGCF_CONF" > "$WGCF_V4") || return 1
    [ -s "$WGCF_V4" ]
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
        # --license-key привязывает текущее устройство к подписке, аккаунт не пересоздаётся
        if timeout 60 wgcf update --license-key "$key"; then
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
TRACE_DONE=0

while :; do
    now=$(date +%s)

    if ! warp_enabled; then
        if [ "$STATE" = "up" ]; then
            log "disabled in the bot menu: stopping tunnel and socks proxy"
            microsocks_stop
            tunnel_down
            STATE="down"
            LAST_UP_TRY=0 # чтобы включение из меню поднимало туннель сразу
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
        if [ ! -s "$WGCF_V4" ] || license_pending; then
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
        fi
    fi

    if [ "$busy" = "0" ] && [ "$STATE" != "up" ] && [ -s "$WGCF_V4" ] && [ $((now - LAST_UP_TRY)) -ge 60 ]; then
        LAST_UP_TRY=$now
        microsocks_stop
        if tunnel_up; then
            STATE="up"
            UNHEALTHY=0
            TRACE_DONE=0
        fi
    fi

    if [ "$STATE" = "up" ]; then
        if healthy; then
            UNHEALTHY=0
            microsocks_start
            if [ "$TRACE_DONE" = "0" ]; then
                TRACE_DONE=1
                trace=$(fetch_trace || true)
                if printf '%s' "$trace" | grep -qE 'warp=(on|plus)'; then
                    log "egress OK: $(printf '%s' "$trace" | grep -E '^(ip|loc|warp)=' | tr '\n' ' ')"
                else
                    log "WARNING: no IPv4 egress through WARP (endpoint blocked or handshake failed)"
                fi
            fi
        else
            # туннель есть, но рукопожатия нет: socks не поднимаем, чтобы трафик
            # «в warp» не ушёл напрямую; после нескольких попыток переподключаемся
            microsocks_stop
            UNHEALTHY=$((UNHEALTHY + 1))
            if [ "$UNHEALTHY" -ge 5 ]; then
                log "no handshake for ~$((UNHEALTHY * PERIOD))s: reconnect"
                tunnel_down
                STATE="down"
                UNHEALTHY=0
            fi
        fi
    fi

    sleep "$PERIOD"
done
