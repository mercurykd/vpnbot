# whitelist-bypass (MIT): туннель через полноценное участие в звонке VK/Телемост/WB/DION/Bitrix/Blink.
# Headless creator живёт на VPS, join-ссылку забирает joiner на телефоне.
# Релизы есть — качаем готовый linux-архив, Go-сборка не нужна.
ARG WLB_VERSION=v0.5.3

FROM alpine:3.20 AS fetch

ARG WLB_VERSION

RUN apk add --no-cache curl unzip \
 && curl -fsSL -o /tmp/wlb.zip \
        "https://github.com/kulikov0/whitelist-bypass/releases/download/${WLB_VERSION}/whitelist-bypass-cli-linux-x64.zip" \
 && mkdir -p /opt/wlb \
 && unzip -q /tmp/wlb.zip -d /opt/wlb \
 && mkdir -p /out \
 && find /opt/wlb -type f \( -name 'headless-*' -o -name '*-creator' -o -name '*-joiner' \) -exec cp {} /out/ \; \
 && chmod +x /out/*

FROM alpine:3.20

# jq читает /config/call.json, unzip распаковывает cookies.zip, procps-free pkill есть в busybox
RUN apk add --no-cache ca-certificates jq unzip

COPY --from=fetch /out/ /usr/local/bin/

ENV PATH="/usr/local/bin:$PATH"

CMD ["/bin/sh", "/start_call.sh"]
