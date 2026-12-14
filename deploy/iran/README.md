# Running Harmony on a server in Iran

Users get a domestic server (fast on every operator, domestic traffic); everything that has to leave Iran
(Telegram, Deezer, push services, GitHub API) goes through xray built from the v2ray links in `/root/v2ray.txt`.

- **xray** runs on the host (`/etc/systemd/system/xray.service`, `/opt/xray`). `deploy/iran/xray-config.py` turns
  the links into one balancer that sends traffic through the quickest server that answers. It listens on
  127.0.0.1 and on docker's bridge (172.17.0.1), ports 10808 (socks) and 10809 (http), never on a public address.
  New links: put them in `/root/v2ray.txt`, then
  `python3 /opt/xray/xray-config.py /root/v2ray.txt /opt/xray/config.json 127.0.0.1,172.17.0.1 && systemctl restart xray`.
- **Docker images** come from the Iranian Docker Hub mirrors in `/etc/docker/daemon.json` (Docker Hub itself is
  closed to Iran, and the links are Cloudflare workers, which can't reach Cloudflare-hosted files).
- **The app** reaches foreign services through the proxy: in `.env`,
  `TELEGRAM_PROXY=socks5h://host.docker.internal:10808`, `HTTPS_PROXY=http://host.docker.internal:10809` and
  `NO_PROXY=localhost,127.0.0.1,mysql,telegram-bot-api,app`.
- **Telegram's local Bot API server** can't use a proxy, so `docker-compose.override.yml` (this folder's copy)
  puts it behind a tun2socks tunnel.
- **Deploys** are pulled, not pushed: GitHub Actions can't SSH in (Iran's filtering stalls SSH handshakes from
  abroad), so cron runs `smart-music-autodeploy` (this folder) every minute, which runs `smart-music-deploy`
  (`deploy/deploy.sh`) whenever main has moved on GitHub. Log: `/var/log/smart-music-deploy.log`.
- **xray refresh**: `xray-refresh` (cron, 04:15) speed-tests every link in `/root/v2ray.txt` (vless, vmess,
  trojan, shadowsocks) and keeps xray on the ten fastest.
