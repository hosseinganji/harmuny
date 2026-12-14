#!/usr/bin/env python3
"""Build an xray config from a file of v2ray links (one per line: vless://, vmess://, trojan://, ss://; others are
skipped): every server becomes an outbound, a balancer sends traffic through the quickest one that answers, and
the observatory keeps checking them all.
Usage: xray-config.py LINKS_FILE OUT_JSON LISTEN_ADDR[,LISTEN_ADDR…] [SPEEDS_JSON]
With SPEEDS_JSON (from xray-speedtest.py), only the ten fastest servers that passed real data are kept: the
balancer picks by ping, and a quick ping says nothing about how much a server can carry.
Outbound tags are derived from the link itself, so they stay the same when the file changes."""
import base64, hashlib, json, os, sys, urllib.parse as up


def b64(s):
    s = s.strip().replace('-', '+').replace('_', '/')
    return base64.b64decode(s + '=' * (-len(s) % 4)).decode()


def stream(net, security, host, path, sni, fp='', alpn='', service='', pbk='', sid='', spx=''):
    """streamSettings for the transports and security layers these links use."""
    s = {'network': net or 'tcp', 'security': security or 'none'}
    if security == 'tls':
        s['tlsSettings'] = {'serverName': sni, 'allowInsecure': False, **({'fingerprint': fp} if fp else {}),
                            **({'alpn': alpn.split(',')} if alpn else {})}
    elif security == 'reality':
        s['realitySettings'] = {'serverName': sni, 'fingerprint': fp or 'chrome', 'publicKey': pbk, 'shortId': sid,
                                **({'spiderX': spx} if spx else {})}
    if s['network'] == 'ws':
        s['wsSettings'] = {'path': path or '/', **({'headers': {'Host': host}} if host else {})}
    elif s['network'] == 'grpc':
        s['grpcSettings'] = {'serviceName': service}
    elif s['network'] in ('httpupgrade', 'xhttp'):
        s[s['network'] + 'Settings'] = {'path': path or '/', **({'host': host} if host else {})}
    elif s['network'] != 'tcp':
        raise ValueError('transport ' + s['network'])
    return s


def parse(line):
    scheme = line.split('://', 1)[0]
    if scheme in ('vless', 'trojan'):
        p = up.urlparse(line)
        q = dict(up.parse_qsl(p.query))
        net, sec = q.get('type', 'tcp'), q.get('security', 'tls' if scheme == 'trojan' else 'none')
        host = q.get('host', '')
        st = stream(net, sec, host, up.unquote(q.get('path', '')), q.get('sni') or host or p.hostname, q.get('fp', ''),
                    q.get('alpn', ''), q.get('serviceName', ''), q.get('pbk', ''), q.get('sid', ''), q.get('spx', ''))
        user = up.unquote(p.username or '')
        if scheme == 'vless':
            u = {'id': user, 'encryption': 'none', **({'flow': q['flow']} if q.get('flow') else {})}
            return 'vless', p.hostname, p.port or 443, {'vnext': [{'address': p.hostname, 'port': p.port or 443, 'users': [u]}]}, st
        return 'trojan', p.hostname, p.port or 443, {'servers': [{'address': p.hostname, 'port': p.port or 443, 'password': user}]}, st
    if scheme == 'vmess':
        v = json.loads(b64(line[8:].split('#')[0]))
        host, port = v['add'], int(v['port'])
        if v.get('type') not in (None, '', 'none'):
            raise ValueError('header type')
        st = stream(v.get('net', 'tcp'), 'tls' if v.get('tls') == 'tls' else 'none', v.get('host', ''), v.get('path', ''),
                    v.get('sni') or v.get('host') or host, v.get('fp', ''), v.get('alpn', ''), v.get('path', ''))
        u = {'id': v['id'], 'alterId': int(v.get('aid') or 0), 'security': v.get('scy') or 'auto'}
        return 'vmess', host, port, {'vnext': [{'address': host, 'port': port, 'users': [u]}]}, st
    if scheme == 'ss':
        body = line[5:].split('#')[0]
        body, _, query = body.partition('?')
        if 'plugin' in up.parse_qs(query):
            raise ValueError('plugin')
        if '@' in body:
            cred, hostport = body.rsplit('@', 1)
            cred = up.unquote(cred)
            if ':' not in cred:
                cred = b64(cred)
        else:
            cred, hostport = b64(body).rsplit('@', 1)
        method, password = cred.split(':', 1)
        host, port = hostport.rstrip('/').rsplit(':', 1)
        host = host.strip('[]')
        return 'shadowsocks', host, int(port), {'servers': [{'address': host, 'port': int(port), 'method': method, 'password': password}]}, {'network': 'tcp'}
    raise ValueError('scheme ' + scheme)


def outbounds_from(links_file):
    outbounds, seen = [], set()
    for line in open(links_file, errors='replace'):
        line = line.strip()
        try:
            protocol, address, port, settings, st = parse(line)
        except Exception:
            continue
        key = json.dumps([protocol, settings, st], sort_keys=True)
        if not address or key in seen:
            continue
        seen.add(key)
        outbounds.append({'tag': 'n' + hashlib.sha1(key.encode()).hexdigest()[:10], 'protocol': protocol,
                          'settings': settings, 'streamSettings': st, '_address': address})
    return outbounds


if __name__ == '__main__':
    links_file, out, listen = sys.argv[1], sys.argv[2], sys.argv[3]
    speeds = sys.argv[4] if len(sys.argv) > 4 and os.path.exists(sys.argv[4]) else None
    outbounds = outbounds_from(links_file)
    if speeds:
        by_tag = {x['tag']: x['speed'] for x in json.load(open(speeds))}
        fast = sorted((o for o in outbounds if by_tag.get(o['tag'], 0) > 30 * 1024), key=lambda o: -by_tag[o['tag']])[:10]
        if fast:
            outbounds = fast
    for o in outbounds:
        del o['_address']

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
            'balancers': [{'tag': 'auto', 'selector': ['n'], 'strategy': {'type': 'leastPing'}, 'fallbackTag': outbounds[0]['tag']}],
            # Everything through the balancer (only foreign traffic is sent to this proxy in the first place).
            'rules': [{'type': 'field', 'network': 'tcp,udp', 'balancerTag': 'auto'}],
        },
    }
    json.dump(config, open(out, 'w'), indent=1)
    print(f'{len(outbounds)} servers')
