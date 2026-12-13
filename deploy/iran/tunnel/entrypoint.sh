#!/bin/sh
# Route everything through tun0 (and so through the proxy), except docker's own networks: the app reaching
# this container, and xray on the host.
set -e
ip tuntap add mode tun dev tun0 2>/dev/null || true
ip addr replace 198.18.0.1/15 dev tun0
ip link set dev tun0 up
gateway=$(ip route | awk '/^default/ {print $3; exit}')
ip route replace 172.16.0.0/12 via "$gateway"
ip route replace default dev tun0
exec tun2socks --device tun://tun0 --proxy "${PROXY:?set PROXY}" --loglevel "${LOGLEVEL:-warning}"
