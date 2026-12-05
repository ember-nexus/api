# Go builds the Expr engine of the playground (lib/Expr/cmd/expr-wasm) as WebAssembly, see
# docs/scripts/build-expr-wasm.mjs; same version as the Go binaries of the API image
ARG GO_VERSION='1.27.4'
FROM golang:${GO_VERSION}-alpine AS golang

FROM alpine:3.24 AS docs

COPY --from=golang /usr/local/go /usr/local/go
ENV PATH="/usr/local/go/bin:${PATH}"
RUN apk add nodejs npm pnpm git && \
    addgroup -S astro && adduser -S astro -G astro -u 1000 && \
    mkdir /docs && \
    chmod 777 /docs

FROM docs AS development
RUN apk add bash

FROM docs AS production-build
ARG VERSION=dev
WORKDIR /docs
COPY docs .
# the sources of the playground's WebAssembly module, at ../lib/Expr like in a checkout
COPY lib/Expr /lib/Expr
ENV CI=true
ENV VERSION=${VERSION}
RUN pnpm install && pnpm run build

FROM caddy:2.11.9-alpine AS production
COPY --from=production-build /docs/dist /srv
COPY ./docker/docs/Caddyfile /etc/caddy/Caddyfile
EXPOSE 80
