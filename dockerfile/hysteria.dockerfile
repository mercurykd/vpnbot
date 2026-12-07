ARG image
ARG HYSTERIA_VERSION=v2.14.0
FROM $image
ARG HYSTERIA_VERSION
# hysteria2 — статический Go-бинарник, поэтому тяжёлый апстрим-образ не нужен:
# alpine + CA-сертификаты (masquerade/ACME) и сам бинарь.
RUN apk add --no-cache ca-certificates \
    && wget -O /usr/local/bin/hysteria "https://github.com/apernet/hysteria/releases/download/app/${HYSTERIA_VERSION}/hysteria-linux-amd64" \
    && chmod +x /usr/local/bin/hysteria \
    && rm -rf /var/cache/apk/*
ENV ENV="/root/.ashrc"
ENTRYPOINT []
