INTERFACE=$(route | grep '^default' | grep -o '[^ ]*$')
sysctl -w net.ipv4.ip_forward=1 >/dev/null 2>&1 || true
# DNS к AdGuard (10.10.0.5) НЕ NATим: так клиент виден в AdGuard по своему IP (10.10.2.x),
# а не как адрес контейнера. Обратный маршрут к подсети клиентов держит контейнер ad
# (scripts/start_ad.sh), поэтому NAT здесь не нужен.
iptables -t nat -A POSTROUTING --destination 10.10.0.5 -j ACCEPT
iptables -t nat -A POSTROUTING -o $INTERFACE -j MASQUERADE
# MSS clamp: без него крупные пакеты упираются в MTU туннеля (PMTUD blackhole) и страницы «висят»
iptables -t mangle -A FORWARD -p tcp --tcp-flags SYN,RST SYN -j TCPMSS --clamp-mss-to-pmtu
ocserv -c /etc/ocserv/ocserv.conf
tail -f /dev/null
