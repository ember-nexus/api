# Images with the WebDAV clients of tests/WebDavClientTests, one build target per client, see run.sh.
FROM debian:trixie-slim AS base
RUN apt-get update && apt-get install -y --no-install-recommends bash ca-certificates curl jq && rm -rf /var/lib/apt/lists/*

FROM base AS curl

FROM rclone/rclone:1.76.1 AS rclone-binary

FROM base AS rclone
COPY --from=rclone-binary /usr/local/bin/rclone /usr/local/bin/rclone

# gio needs the daemons of gvfs, which talk over a D-Bus session
FROM base AS gio
RUN apt-get update && apt-get install -y --no-install-recommends dbus dbus-daemon gvfs-backends gvfs-daemons libglib2.0-bin && rm -rf /var/lib/apt/lists/*

FROM base AS kioclient
RUN apt-get update && apt-get install -y --no-install-recommends dbus dbus-daemon kde-cli-tools kio6 && rm -rf /var/lib/apt/lists/*
ENV QT_QPA_PLATFORM=offscreen

FROM base AS hurl
ARG HURL_VERSION=8.1.0
RUN apt-get update \
    && curl -fsSL -o /tmp/hurl.deb "https://github.com/Orange-OpenSource/hurl/releases/download/${HURL_VERSION}/hurl_${HURL_VERSION}_$(dpkg --print-architecture).deb" \
    && apt-get install -y --no-install-recommends /tmp/hurl.deb \
    && rm -rf /tmp/hurl.deb /var/lib/apt/lists/*
