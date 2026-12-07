#!/bin/bash
set -e

WGCF_DIR="/etc/warp"
WGCF_CONF="$WGCF_DIR/wgcf-profile.conf"
WGCF_V4="$WGCF_DIR/wgcf-profile-v4.conf"
WGCF_TOML="$WGCF_DIR/wgcf-account.toml"
SOCKS_PORT="${SOCKS_PORT:-1080}"
WARP_TRACE="https://1.1.1.1/cdn-cgi/trace"

WARP_LICENSE_KEY=$(cat /config/pac.json | jq -r '.warp // empty')

mkdir -p "$WGCF_DIR"
cd "$WGCF_DIR"

if [ ! -f "$WGCF_CONF" ]; then
    echo "[warp] Registering WARP account..."
    rm -f "$WGCF_TOML"
    wgcf register --accept-tos
    if [ -n "$WARP_LICENSE_KEY" ]; then
        echo "[warp] Applying license key..."
        # Заменяем license_key в wgcf-account.toml на WARP_LICENSE_KEY
        if grep -q '^license_key' "$WGCF_TOML"; then
            sed -i "s/^license_key.*/license_key = \"$WARP_LICENSE_KEY\"/" "$WGCF_TOML"
        fi
        wgcf update
    fi
    echo "[warp] Generating WireGuard profile..."
    wgcf generate
fi

# WARP работаем ТОЛЬКО по IPv4: IPv6 в туннеле на большинстве VPS недоступен (пакеты уходят
# в никуда, а Go/curl по умолчанию выбирают AAAA и висят до таймаута). IPv4 полностью
# покрывает задачи, а IPv6-маршрут только вредит. Вернуть IPv6: убрать фильтрацию ниже.
v4_profile() {
    (umask 077; grep -v -e '^Address[[:space:]]*=.*:' -e '^AllowedIPs[[:space:]]*=.*::' "$WGCF_CONF" > "$WGCF_V4") || true
}

# wg-quick в контейнере не может управлять /etc/resolv.conf: Docker монтирует его сам,
# resolvconf падает с "signature mismatch" и wg-quick откатывает интерфейс (exit 1).
# поэтому выкидываем DNS из профиля — microsocks и socks5 не требуют DNS на интерфейсе.
echo "[warp] Stripping DNS from profile..."
sed -i '/^DNS.*=/d' "$WGCF_CONF"
v4_profile

# снимаем возможный интерфейс от прошлого запуска (имя = basename конфига)
wg-quick down "$WGCF_CONF" >/dev/null 2>&1 || true
wg-quick down "$WGCF_V4" >/dev/null 2>&1 || true

echo "[warp] Starting WireGuard (WARP, IPv4 only)..."
wg-quick up "$WGCF_V4"

# контрольная проба: curl -4 (без DNS и без AAAA, жёсткие таймауты); wget — если curl ещё нет в образе
fetch_trace() {
    if command -v curl >/dev/null 2>&1; then
        curl -4 -s --connect-timeout 4 --max-time 8 "$WARP_TRACE"
    else
        wget -q -O - -T 8 "$WARP_TRACE"
    fi
}

trace=$(fetch_trace || true)
if printf '%s' "$trace" | grep -q 'warp=on'; then
    echo "[warp] IPv4 egress OK: $(printf '%s' "$trace" | grep -E '^(ip|loc)=' | tr '\n' ' ')"
else
    echo "[warp] WARNING: no IPv4 egress through WARP (endpoint blocked or handshake failed)"
fi

echo "[warp] Starting microsocks on port $SOCKS_PORT..."
exec microsocks -p "$SOCKS_PORT"
