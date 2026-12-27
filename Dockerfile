# Multi-Stage Minimal Docker Image für WARP Engine v3 (optionaler Modus A)
FROM rust:1-alpine AS builder
RUN apk add --no-cache musl-dev
WORKDIR /src
COPY . .
RUN cargo build --release --bin warp

FROM alpine:3.21
RUN addgroup -S warp && adduser -S warp -G warp
WORKDIR /app
COPY --from=builder /src/target/release/warp /usr/local/bin/warp
RUN mkdir -p /app/storage /app/apps /app/public && chown -R warp:warp /app
USER warp
EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=3s CMD wget -qO- http://127.0.0.1:8080/api/v1/health || exit 1
ENTRYPOINT ["warp", "serve", "--bind", "0.0.0.0:8080", "--db", "/app/storage/.ht_warp_vault.sqlite", "--key", "/app/storage/.ht_master.key", "--apps", "/app/apps", "--uploads", "/app/storage/uploads", "--static", "/app/public"]
