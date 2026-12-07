ARG image
FROM $image
# нужны только сервер и локальный клиент (+v2ray-plugin для ws),
# ssmanager/ssservice/ssurl в боте не используются. git тоже не нужен — был лишним.
RUN apk add --no-cache --virtual .unpack xz \
    && wget -O /tmp/ss.tar.xz "$(wget -q -O - https://api.github.com/repos/shadowsocks/shadowsocks-rust/releases/latest | grep browser_download_url | cut -d'"' -f4 | egrep '.x86_64-unknown-linux-musl.tar.xz$')" \
    && tar -xJf /tmp/ss.tar.xz -C /tmp \
    && install -m 0755 /tmp/ssserver /tmp/sslocal /usr/bin/ \
    && wget -O /tmp/v2p.tar.gz "$(wget -q -O - https://api.github.com/repos/teddysun/v2ray-plugin/releases/latest | grep browser_download_url | cut -d'"' -f4 | egrep 'v2ray-plugin-linux-amd64')" \
    && tar -xzf /tmp/v2p.tar.gz -C /tmp \
    && install -m 0755 /tmp/v2ray-plugin_linux_amd64 /usr/bin/v2ray-plugin \
    && apk del .unpack \
    && rm -rf /tmp/* /var/cache/apk/*
ENV ENV="/root/.ashrc"
