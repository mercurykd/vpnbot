# whitelist-bypass (MIT): туннель через полноценное участие в звонке VK/Телемост/WB/DION/Bitrix/Blink.
# На сервере нужны ТОЛЬКО creator'ы: joiner'ы работают на телефоне/ПК пользователя,
# а headless-vk-bot — это Telegram-бот проекта (нам не нужен).
ARG WLB_VERSION=v0.5.3

FROM alpine:3.23 AS fetch

ARG WLB_VERSION

RUN apk add --no-cache curl unzip \
 && curl -fsSL -o /tmp/wlb.zip \
        "https://github.com/kulikov0/whitelist-bypass/releases/download/${WLB_VERSION}/whitelist-bypass-cli-linux-x64.zip" \
 && mkdir -p /opt/wlb /out \
 && unzip -q /tmp/wlb.zip -d /opt/wlb \
 && find /opt/wlb -type f -name 'headless-*-creator' -exec cp {} /out/ \; \
 && chmod +x /out/*

FROM alpine:3.23

# jq читает /config/call.json, unzip распаковывает cookies.zip, pkill — busybox
RUN apk add --no-cache ca-certificates jq unzip

COPY --from=fetch /out/ /usr/local/bin/

ENV PATH="/usr/local/bin:$PATH"

CMD ["/bin/sh", "/start_call.sh"]
