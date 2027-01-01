#!/bin/sh

# /logs больше не общий том с хостом: логи nginx идут в stdout (Vector -> Loki).
# Каталог всё же создаём и кладём ссылки на /dev/stdout для старых имён: в локальных
# config/location.conf и config/override.conf могут остаться access_log/error_log в /logs/...
# — без этого nginx не стартует (open() failed: No such file or directory).
mkdir -p /logs
for f in nginx_error nginx_gatus_access nginx_adguard_access nginx_certbot_access nginx_ip_access \
    nginx_tlgrm_access nginx_webapp_access nginx_pac_access nginx_v2ray_access nginx_tgweb_access \
    nginx_tg_access nginx_doh_access nginx_default_access nginx_domain_access; do
    [ -e "/logs/$f" ] || ln -s /dev/stdout "/logs/$f"
done

nginx -g "daemon off;"

