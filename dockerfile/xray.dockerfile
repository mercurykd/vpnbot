ARG image
ARG XRAY_VERSION=v26.11.9
FROM $image
ARG XRAY_VERSION
# openssl нужен боту для `openssl rand -hex 8` (shortId REALITY) внутри контейнера xr,
# jq читает /xray.json в start_xray.sh. curl не используется — не ставим.
RUN apk add --no-cache openssl jq \
    && wget -O /tmp/xray.zip https://github.com/XTLS/Xray-core/releases/download/${XRAY_VERSION}/Xray-linux-64.zip \
    && unzip -q /tmp/xray.zip -d /tmp/xray \
    && install -m 0755 /tmp/xray/xray /usr/bin/xray \
    && rm -rf /tmp/* /var/cache/apk/*
ENV ENV="/root/.ashrc"
