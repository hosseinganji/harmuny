# A network namespace whose traffic all goes through a socks proxy (xray on the host), for Telegram's local
# Bot API server, which can't use a proxy itself. Built here: the published images don't come through the
# Iranian Docker Hub mirrors, GitHub releases do.
FROM alpine:3
ARG TUN2SOCKS_VERSION=v2.7.0
RUN apk add --no-cache iproute2 \
 && wget -qO /tmp/t.zip "https://github.com/xjasonlyu/tun2socks/releases/download/${TUN2SOCKS_VERSION}/tun2socks-linux-amd64.zip" \
 && unzip -q /tmp/t.zip -d /tmp && mv /tmp/tun2socks-linux-amd64 /usr/local/bin/tun2socks && chmod +x /usr/local/bin/tun2socks && rm /tmp/t.zip
COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh
ENTRYPOINT ["/entrypoint.sh"]
