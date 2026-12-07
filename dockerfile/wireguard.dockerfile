ARG image

# ── сборка: Go-тулчейн, SDK и все кеши остаются в этом stage ──────────────────
FROM golang:1.25-alpine AS build

RUN apk add --no-cache alpine-sdk git linux-headers

RUN git clone --depth 1 --branch v3.1.20260828 https://github.com/amnezia-vpn/amneziawg-go /src/amneziawg-go \
    && git clone --depth 1 --branch v3.1.20260812 https://github.com/amnezia-vpn/amneziawg-tools /src/amneziawg-tools \
    && git clone --depth 1 https://github.com/rofl0r/microsocks /src/microsocks \
    && make -C /src/amneziawg-go install DESTDIR=/out \
    && make -C /src/amneziawg-tools/src install WITH_WGQUICK=yes DESTDIR=/out \
    && make -C /src/microsocks \
    && install -D -m 0755 /src/microsocks/microsocks /out/usr/bin/microsocks

# ── рантайм: только то, что нужно для работы (без Go, SDK и кешей) ────────────
FROM $image

RUN apk add --no-cache iproute2 iptables xtables-addons wireguard-tools jq bash curl unzip ca-certificates

COPY --from=build /out/ /

RUN wget -O /tmp/tun2socks.zip https://github.com/xjasonlyu/tun2socks/releases/download/v2.6.0/tun2socks-linux-amd64.zip \
    && unzip -o /tmp/tun2socks.zip -d /tmp \
    && mv /tmp/tun2socks-linux-amd64 /usr/bin/tun2socks \
    && chmod +x /usr/bin/tun2socks \
    && rm -rf /tmp/tun2socks* \
    && wget -O /usr/bin/wgcf https://github.com/ViRb3/wgcf/releases/download/v2.2.22/wgcf_2.2.22_linux_amd64 \
    && chmod +x /usr/bin/wgcf \
    && sed -i 's/sysctl -q net\.ipv4\.conf\.all\.src_valid_mark=1/echo "skip sysctl src_valid_mark"/' $(which wg-quick) \
    && rm -rf /root/.cache /tmp/* /var/cache/apk/*
