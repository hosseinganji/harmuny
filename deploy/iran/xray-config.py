#!/usr/bin/env python3
"""Build an xray config from a file of vless:// links (one per line): every server becomes an outbound, a
balancer sends traffic through the quickest one that answers, and the observatory keeps checking them all.
Usage: xray-config.py LINKS_FILE OUT_JSON LISTEN_ADDR[,LISTEN_ADDR…] [SPEEDS_JSON]
With SPEEDS_JSON (from xray-speedtest.py), only the ten fastest servers that passed real data are kept: the
balancer picks by ping, and a quick ping says nothing about how much a server can carry."""
import json, os, sys, urllib.parse as up

links_file, out, listen = sys.argv[1], sys.argv[2], sys.argv[3]
speeds = sys.argv[4] if len(sys.argv) > 4 and os.path.exists(sys.argv[4]) else None
outbounds = []
for line in open(links_file):
    line = line.strip()
    if not line.startswith('vless://'):
        continue
    p = up.urlparse(line)
    q = dict(up.parse_qsl(p.query))
    if q.get('type', 'tcp') != 'ws':
        continue
    tag = f'n{len(outbounds)}'
    tls = {'serverName': q.get('sni') or q.get('host') or p.hostname, 'allowInsecure': False}
    if q.get('alpn'):
        tls['alpn'] = q['alpn'].split(',')
    if q.get('fp'):
        tls['fingerprint'] = q['fp']
    outbounds.append({
        'tag': tag,
        'protocol': 'vless',
        'settings': {'vnext': [{'address': p.hostname, 'port': p.port or 443, 'users': [{'id': up.unquote(p.username or ''), 'encryption': 'none'}]}]},
        'streamSettings': {
            'network': 'ws',
            'security': q.get('security', 'none'),
            **({'tlsSettings': tls} if q.get('security') == 'tls' else {}),
            'wsSettings': {'path': up.unquote(q.get('path', '/')), 'headers': {'Host': q.get('host') or tls['serverName']}},
        },
    })

if speeds:
    by_address = {x['address']: x['speed'] for x in json.load(open(speeds))}
    fast = sorted((o for o in outbounds if by_address.get(o['settings']['vnext'][0]['address'], 0) > 30 * 1024),
                  key=lambda o: -by_address[o['settings']['vnext'][0]['address']])[:10]
    if fast:
        outbounds = fast

config = {
    'log': {'loglevel': 'warning'},
    # One socks and one http inbound per listen address (comma separated: the host, and docker's bridge for containers).
    'inbounds': [inbound for i, addr in enumerate(listen.split(',')) for inbound in (
        {'tag': f'socks{i}', 'listen': addr, 'port': 10808, 'protocol': 'socks', 'settings': {'udp': True}, 'sniffing': {'enabled': True, 'destOverride': ['http', 'tls']}},
        {'tag': f'http{i}', 'listen': addr, 'port': 10809, 'protocol': 'http'},
    )],
    'outbounds': outbounds + [{'tag': 'direct', 'protocol': 'freedom'}],
    'observatory': {'subjectSelector': ['n'], 'probeUrl': 'https://www.gstatic.com/generate_204', 'probeInterval': '3m', 'enableConcurrency': True},
    'routing': {
        'domainStrategy': 'AsIs',
        'balancers': [{'tag': 'auto', 'selector': ['n'], 'strategy': {'type': 'leastPing'}, 'fallbackTag': 'n0'}],
        # Everything through the balancer (only foreign traffic is sent to this proxy in the first place).
        'rules': [{'type': 'field', 'network': 'tcp,udp', 'balancerTag': 'auto'}],
    },
}
json.dump(config, open(out, 'w'), indent=1)
print(f'{len(outbounds)} servers')
