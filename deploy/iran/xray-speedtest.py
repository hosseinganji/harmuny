#!/usr/bin/env python3
"""Speed-test every outbound of an xray config. One xray process gives each outbound its own socks port; a quick
connection check drops the dead ones, then a real download goes through each live one.
Writes /opt/xray/speeds.json (tag, address, speed in bytes/s) and prints the fastest.
Usage: xray-speedtest.py CONFIG URL [PARALLEL]"""
import json, os, subprocess, sys, tempfile, time
from concurrent.futures import ThreadPoolExecutor

config_path, url = sys.argv[1], sys.argv[2]
parallel = int(sys.argv[3]) if len(sys.argv) > 3 else 6
outbounds = [o for o in json.load(open(config_path))['outbounds'] if o['tag'].startswith('n')]
BASE = 20000

cfg = {
    'log': {'loglevel': 'none'},
    'inbounds': [{'tag': f'i{i}', 'listen': '127.0.0.1', 'port': BASE + i, 'protocol': 'socks'} for i in range(len(outbounds))],
    'outbounds': outbounds,
    'routing': {'rules': [{'type': 'field', 'inboundTag': [f'i{i}'], 'outboundTag': o['tag']} for i, o in enumerate(outbounds)]},
}
with tempfile.NamedTemporaryFile('w', suffix='.json', delete=False) as f:
    json.dump(cfg, f)
proc = subprocess.Popen(['/opt/xray/xray', 'run', '-c', f.name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(3 + len(outbounds) / 500)


def curl(i, target, seconds):
    try:
        out = subprocess.run(['curl', '-sL', '-o', '/dev/null', '--max-time', str(seconds), '-w', '%{http_code} %{speed_download} %{size_download}',
                              '-x', f'socks5h://127.0.0.1:{BASE + i}', target], capture_output=True, text=True).stdout.split()
        return int(out[0]), float(out[1]), int(out[2])
    except Exception:
        return 0, 0.0, 0


def address(o):
    s = o['settings']
    return (s.get('vnext') or s.get('servers'))[0]['address']


try:
    # 1. Which ones connect at all (most public links are dead).
    with ThreadPoolExecutor(48) as pool:
        alive = [i for i, r in zip(range(len(outbounds)), pool.map(lambda i: curl(i, 'https://www.gstatic.com/generate_204', 8), range(len(outbounds)))) if r[0] == 204]
    print(f'{len(alive)} of {len(outbounds)} servers connect')
    # 2. How much the live ones carry.
    speeds = {}
    with ThreadPoolExecutor(parallel) as pool:
        for i, (code, speed, size) in zip(alive, pool.map(lambda i: curl(i, url, 15), alive)):
            speeds[i] = speed if size > 0 else 0.0
finally:
    proc.kill()
    os.unlink(f.name)

results = sorted(({'tag': o['tag'], 'address': address(o), 'protocol': o['protocol'], 'speed': speeds.get(i, 0.0)}
                  for i, o in enumerate(outbounds)), key=lambda x: -x['speed'])
for r in results[:15]:
    print(f"{r['tag']:12} {r['protocol']:12} {r['address'][:30]:30} {r['speed'] / 1024:8.1f} KB/s")
json.dump(results, open('/opt/xray/speeds.json', 'w'))
