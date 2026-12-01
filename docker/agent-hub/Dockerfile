# syntax=docker/dockerfile:1.7
# agenthub_source is the pinned upstream AgentHub checkout supplied by the build.
FROM rust:1.99.1-alpine AS build
RUN apk add --no-cache build-base
WORKDIR /src
COPY --from=agenthub_source Cargo.toml Cargo.lock ./
COPY --from=agenthub_source crates crates
COPY --from=agenthub_source migrations migrations
COPY --from=agenthub_source config config
COPY --from=agenthub_source assets assets
RUN RUSTFLAGS="-C target-feature=+crt-static" cargo build --release --locked --bin agenthub-server

FROM alpine:3.23 AS sandbox
RUN apk add --no-cache bubblewrap ca-certificates \
    && mkdir -p /var/lib/agenthub \
    && chown 1000:1000 /var/lib/agenthub

FROM scratch
COPY --from=sandbox /lib/ /lib/
COPY --from=sandbox /bin/busybox /bin/sh
COPY --from=sandbox /bin/busybox /usr/bin/true
COPY --from=sandbox /usr/bin/bwrap /usr/bin/bwrap
COPY --from=sandbox /usr/lib/ /usr/lib/
COPY --from=sandbox /etc/ssl/certs/ca-certificates.crt /etc/ssl/certs/
COPY --from=sandbox --chown=1000:1000 /var/lib/agenthub/ /var/lib/agenthub/
COPY --from=build /src/target/release/agenthub-server /usr/local/bin/
COPY --from=build /src/config/seed_presets /etc/agenthub/seed_presets
COPY --from=build /src/config/schemas /etc/agenthub/schemas
COPY --from=build /src/config/skills /etc/agenthub/skills
COPY config.toml /etc/agenthub/agenthub.toml
COPY --chmod=0555 entrypoint.sh /entrypoint.sh
ENV HOME=/var/lib/agenthub
USER 1000:1000
STOPSIGNAL SIGTERM
ENTRYPOINT ["/entrypoint.sh"]
CMD ["serve", "--config", "/etc/agenthub/agenthub.toml"]
