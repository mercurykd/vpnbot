#!/bin/sh
# Клиенты должны быть видны в AdGuard по своему IP, поэтому в контейнерах-шлюзах (wg/oc)
# для назначения 10.10.0.5 отключён NAT, а обратный маршрут держим здесь.
# Ключ — статический IP из docker-compose: маршрут ставится, даже если контейнер ещё не
# поднялся. Раньше было `route add ... gw oc` — при старте ad имя могло не резолвиться,
# маршрут молча не появлялся, и DNS-ответы уходили в дефолтный шлюз (nslookup — таймауты).
add_route() {
    ip route replace "$1" via "$2" 2>/dev/null \
        || ip route add "$1" via "$2" 2>/dev/null \
        || route add -net "$1" gw "$2" 2>/dev/null \
        || true
}
add_route 10.0.1.0/24  10.10.0.4    # wg:  клиенты wireguard / amneziawg
add_route 10.0.3.0/24  10.10.0.14   # wg1: клиенты второго wireguard
add_route 10.0.2.0/24  10.10.0.11   # oc:  прежний пул openconnect (совместимость)
add_route 10.10.2.0/24 10.10.0.11   # oc:  текущий пул openconnect

/opt/adguardhome/AdGuardHome --no-check-update --pidfile /opt/adguardhome/pid -c /config/AdGuardHome.yaml -h 0.0.0.0 -w /opt/adguardhome/work
tail -f /dev/null
