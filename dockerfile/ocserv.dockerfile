ARG image
FROM $image
# ocserv: с 1.5+ сборка через meson/ninja (autotools больше нет)
ARG OCSERV_VERSION=1.6.1
RUN apk add --no-cache \
    iptables \
    gnutls \
    nettle \
    libev \
    linux-pam \
    lz4-libs \
    libseccomp \
    libnl3 \
    readline \
    protobuf-c \
    talloc \
    && apk add --no-cache --virtual .build-deps \
    meson \
    ninja \
    pkgconf \
    gnutls-dev \
    nettle-dev \
    libev-dev \
    linux-pam-dev \
    lz4-dev \
    libseccomp-dev \
    libnl3-dev \
    readline-dev \
    protobuf-c-dev \
    protobuf-c-compiler \
    talloc-dev \
    gperf \
    gcc \
    g++ \
    musl-dev \
    linux-headers \
    git \
    tar \
    && git clone --depth 1 --branch ${OCSERV_VERSION} --recurse-submodules --shallow-submodules https://gitlab.com/openconnect/ocserv.git \
    && cd /ocserv \
    && meson setup build \
        --prefix=/usr \
        --buildtype=release \
        -Dtests=false \
        -Dfirewall-script=iptables \
        -Dassume-glibc=false \
    && ninja -C build \
    && ninja -C build install \
    && cd / \
    && rm -rf /ocserv \
    && (strip /usr/sbin/ocserv /usr/bin/occtl /usr/bin/ocpasswd || true) \
    && ocserv --version \
    && apk del .build-deps
