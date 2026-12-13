#!/usr/bin/env python3
"""Speed-test every outbound of an xray config: one xray per outbound on its own socks port, then a real
download through each. Prints the fastest. Usage: xray-speedtest.py CONFIG URL [PARALLEL]"""
import json, subprocess, sys, tempfile, time, os
from concurrent.futures import ThreadPoolExecutor

config_path, url = sys.argv[1], sys.argv[2]
parallel = int(sys.argv[3]) if len(sys.argv) > 3 else 12
outbounds = [o for o in json.load(open(config_path))['outbounds'] if o['protocol'] == 'vless']

def test(i_o):
    i, o = i_o
    port = 21000 + i
    cfg = {'log': {'loglevel': 'none'}, 'inbounds': [{'listen': '127.0.0.1', 'port': port, 'protocol': 'socks'}], 'outbounds': [o]}
    with tempfile.NamedTemporaryFile('w', suffix='.json', delete=False) as f:
        json.dump(cfg, f)
    proc = subprocess.Popen(['/opt/xray/xray', 'run', '-c', f.name], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    time.sleep(1.5)
    try:
        out = subprocess.run(['curl', '-s', '-o', '/dev/null', '--max-time', '15', '-w', '%{speed_download} %{size_download}',
                              '-x', f'socks5h://127.0.0.1:{port}', url], capture_output=True, text=True).stdout.split()
        speed, size = float(out[0]), int(out[1])
    except Exception:
        speed, size = 0.0, 0
    proc.kill()
    os.unlink(f.name)
    return speed, size, o['tag'], o['settings']['vnext'][0]['address']

with ThreadPoolExecutor(parallel) as pool:
    results = sorted(pool.map(test, enumerate(outbounds)), reverse=True)
ok = [r for r in results if r[1] > 0]
print(f'{len(ok)} of {len(results)} servers answered')
for speed, size, tag, addr in results[:15]:
    print(f'{tag:5} {addr:28} {speed/1024:8.1f} KB/s  {size} B')
json.dump([{'tag': t, 'address': a, 'speed': s} for s, z, t, a in results], open('/opt/xray/speeds.json', 'w'))
