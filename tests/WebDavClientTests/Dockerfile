# Images with the WebDAV clients of tests/WebDavClientTests, one build target per client, see run.sh.
FROM debian:trixie-slim AS base
RUN apt-get update && apt-get install -y --no-install-recommends bash ca-certificates curl jq && rm -rf /var/lib/apt/lists/*

FROM base AS curl

# litmus, the compliance test suite of the neon library, built from the source tarball of the project: the Debian package
# is version 0.13, the tests of newer versions are stricter. Changing the version or the checksum invalidates the build
# layer, nothing else does, which is what the layer cache of the CI builder relies on.
FROM base AS litmus-build
ARG LITMUS_VERSION=0.18
ARG LITMUS_SHA256=efb3a1b91472760f66f2fcb4ca2b58af19c024fb0263ca725f1f1b44182fd8ca
RUN apt-get update && apt-get install -y --no-install-recommends build-essential libxml2-dev libssl-dev pkg-config \
    && rm -rf /var/lib/apt/lists/*
RUN curl -fsSL "https://notroj.github.io/litmus/litmus-${LITMUS_VERSION}.tar.gz" -o /tmp/litmus.tar.gz \
    && echo "${LITMUS_SHA256}  /tmp/litmus.tar.gz" | sha256sum -c - \
    && tar -xzf /tmp/litmus.tar.gz -C /tmp \
    && cd "/tmp/litmus-${LITMUS_VERSION}" \
    && ./configure --prefix=/opt/litmus \
    && make -j"$(nproc)" \
    && make install

FROM base AS litmus
RUN apt-get update && apt-get install -y --no-install-recommends libxml2 libssl3t64 && rm -rf /var/lib/apt/lists/*
COPY --from=litmus-build /opt/litmus /opt/litmus
ENV PATH="/opt/litmus/bin:${PATH}"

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
