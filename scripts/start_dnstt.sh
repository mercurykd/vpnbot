#!/bin/sh
# sshd обязателен: dnstt-server форвардит DNS-туннель на 127.0.0.1:22 (см. Bot::dnsttStart)
ssh-keygen -A
# логи sshd и dnstt-server идут в stdout/stderr контейнера: docker -> Vector -> Loki
/usr/sbin/sshd -D -e &
tail -f /dev/null
