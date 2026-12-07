# vk-turn-proxy (GPL-3.0) — тонкий UDP-мост: клиент подключается к TURN-серверам VK
# (или Телемоста), платформа пересылает DTLS-поток на наш UDP-порт, а отсюда трафик
# уходит в уже существующий wg/xray. Релизов у проекта нет — фиксируем commit.
ARG TURN_COMMIT=e8a96967dc66f3dbd631596ea6a8b9fe03f9be69

FROM golang:1.25-alpine AS builder

ARG TURN_COMMIT

# go.mod апстрима требует свежий Go (сейчас >= 1.25.5): при следующем подъёме
# версии toolchain подтянется сам, сборка не сломается
ENV GOTOOLCHAIN=auto

RUN apk add --no-cache git \
 && git clone https://github.com/cacggghp/vk-turn-proxy /src \
 && cd /src && git checkout "${TURN_COMMIT}"

WORKDIR /src
RUN CGO_ENABLED=0 go build -trimpath -ldflags "-s -w" -o /src/turn-server ./server

# Runtime — минимальный alpine: нужен только jq для чтения /config/turn.json
FROM alpine:3.23

RUN apk add --no-cache ca-certificates jq

COPY --from=builder /src/turn-server /usr/local/bin/turn-server

ENV PATH="/usr/local/bin:$PATH"

CMD ["/bin/sh", "/start_turn.sh"]
