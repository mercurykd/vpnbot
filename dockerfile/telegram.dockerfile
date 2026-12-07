# telemt (MTProxy на Rust) — релизный musl-бинарник, статический (`ldd`: "statically linked"),
# поэтому рантайму не нужны glibc/libssl/zlib: хватает alpine + CA-бандл для TLS-fronting.
# Один процесс закрывает classic (plain), secure (dd) и FakeTLS (ee) + нативный WEB-листенер.
ARG TELEMT_VERSION=3.5.17

FROM alpine:3.23 AS builder

RUN apk add --no-cache curl ca-certificates tar

ARG TELEMT_VERSION
ARG TARGETARCH

RUN set -eux; \
    case "${TARGETARCH:-amd64}" in \
        amd64) asset="telemt-x86_64-linux-musl" ;; \
        arm64) asset="telemt-aarch64-linux-musl" ;; \
        *) echo "unsupported arch: ${TARGETARCH}" && exit 1 ;; \
    esac; \
    curl -fsSL -o /tmp/telemt.tar.gz \
        "https://github.com/telemt/telemt/releases/download/${TELEMT_VERSION}/${asset}.tar.gz"; \
    mkdir -p /out; \
    tar -xzf /tmp/telemt.tar.gz -C /tmp; \
    install -m 0755 /tmp/telemt /out/telemt

# ── рантайм: только статический бинарник и CA-сертификаты ─────────────────────
FROM alpine:3.23

RUN apk add --no-cache ca-certificates curl

COPY --from=builder /out/telemt /usr/local/bin/telemt

ENV PATH="/usr/local/bin:$PATH"
