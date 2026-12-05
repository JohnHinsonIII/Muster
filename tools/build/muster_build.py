#!/usr/bin/env python3
"""Split index.php into its two parts for editing, and join them back.

  python3 tools/build/muster_build.py split index.php src/      # writes src/backend.php and src/page.html
  python3 tools/build/muster_build.py join  src/ index.php      # checks, then writes index.php

index.php is the server code, then the marker line "__halt_compiler();", then the whole browser page.
The page must stay plain ASCII: write other characters as \\uXXXX inside scripts or &#x...; in HTML.
"""
import os, subprocess, sys

MARK = b"\n__halt_" + b"compiler();"

def split(src, out):
    data = open(src, 'rb').read(); i = data.rfind(MARK)
    if i < 0: sys.exit('marker not found in ' + src)
    os.makedirs(out, exist_ok=True)
    open(os.path.join(out, 'backend.php'), 'wb').write(data[:i])
    open(os.path.join(out, 'page.html'), 'wb').write(data[i + len(MARK):])
    print('wrote', os.path.join(out, 'backend.php'), 'and', os.path.join(out, 'page.html'))

def join(src, out):
    back = open(os.path.join(src, 'backend.php'), 'rb').read(); page = open(os.path.join(src, 'page.html'), 'rb').read()
    bad = [i for i, c in enumerate(page) if c > 127]
    if bad: sys.exit(f'page.html has {len(bad)} non-ASCII bytes; first at offset {bad[0]}: {page[max(0, bad[0]-40):bad[0]+20]!r}')
    if MARK in page: sys.exit('page.html must not contain the marker')
    if b'{{NONCE}}' not in page or b'{{MODULES}}' not in page: sys.exit('page.html lost the {{NONCE}} or {{MODULES}} placeholder')
    open(out, 'wb').write(back + MARK + page)
    try:
        r = subprocess.run(['php', '-l', out], capture_output=True, text=True)
        print(r.stdout.strip() or r.stderr.strip())
        if r.returncode: sys.exit(1)
    except FileNotFoundError:
        print('php not found: syntax not checked')
    print('wrote', out)

if __name__ == '__main__':
    if len(sys.argv) != 4 or sys.argv[1] not in ('split', 'join'): sys.exit(__doc__)
    (split if sys.argv[1] == 'split' else join)(sys.argv[2], sys.argv[3])
