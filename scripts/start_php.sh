if [[ ! -s "/certs/self_private" || ! -s "/certs/self_public" ]]; then
    openssl req -newkey rsa:2048 -sha256 -nodes -x509 -days 365 -keyout /certs/self_private -out /certs/self_public -subj "/C=NN/ST=N/L=N/O=N/CN=$IP"
fi
# unitd пишет лог в stderr контейнера: docker -> Vector -> Loki
unitd --control 0.0.0.0:8080 --log /dev/stderr
curl -X PUT --data-binary @/config/unit.json http://127.0.0.1:8080/config
php init.php
