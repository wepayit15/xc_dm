#!/usr/bin/env python3
# Rebuild /home/xc_vm/bin/install/loadbalancer.tar.gz from this MAIN's current tree,
# exactly as the installer's build_lb_package() does (v015 installer_main.py).
import os, shutil, subprocess, sys
H = "/home/xc_vm"; I = f"{H}/bin/install"; M = f"{I}/lb/manifest.txt"
tmp = "/tmp/xc_vm_lb_build"; shutil.rmtree(tmp, ignore_errors=True); os.makedirs(tmp)
missing = []
for rel in [l.strip() for l in open(M) if l.strip()]:
    src, dst = os.path.join(H, rel), os.path.join(tmp, rel)
    if rel.endswith("/"):
        os.makedirs(dst, exist_ok=True)
    elif os.path.isfile(src):
        os.makedirs(os.path.dirname(dst), exist_ok=True); shutil.copy2(src, dst)
    else:
        missing.append(rel)
for name, rel in (("nginx.conf", "bin/nginx/conf/nginx.conf"), ("live.conf", "bin/nginx_rtmp/conf/live.conf")):
    src = f"{I}/lb/{name}"
    if os.path.exists(src):
        os.makedirs(os.path.dirname(os.path.join(tmp, rel)), exist_ok=True); shutil.copy2(src, os.path.join(tmp, rel))
# XC_DM v070: new load balancers come up with the fanout supervisor on (empty switch file).
os.makedirs(os.path.join(tmp, "bin/xc_fanout"), exist_ok=True); open(os.path.join(tmp, "bin/xc_fanout/supervise"), "w").close()
out = f"{I}/loadbalancer.tar.gz"
subprocess.run(f'tar -czf "{out}.new" -C "{tmp}" . && mv "{out}.new" "{out}" && chown xc_vm:xc_vm "{out}"', shell=True, check=True)
shutil.rmtree(tmp, ignore_errors=True)
print("missing from this tree:", len(missing)); [print("  ", m) for m in missing[:30]]
