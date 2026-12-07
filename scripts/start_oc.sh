INTERFACE=$(route | grep '^default' | grep -o '[^ ]*$')
iptables -t nat -A POSTROUTING --destination 10.10.0.5 -j ACCEPT
iptables -t nat -A POSTROUTING -o $INTERFACE -j MASQUERADE
# MSS clamp: без него крупные пакеты упираются в MTU туннеля (PMTUD blackhole) и страницы «висят»
iptables -t mangle -A FORWARD -p tcp --tcp-flags SYN,RST SYN -j TCPMSS --clamp-mss-to-pmtu
ocserv -c /etc/ocserv/ocserv.conf
tail -f /dev/null
