#!/usr/bin/env python3
"""Build a reproducible native plugin ZIP from committed Git blobs."""
import argparse
import hashlib
import json
from pathlib import Path
import subprocess
import zipfile

def git(root, *args):
    return subprocess.run(['git', '-C', str(root), *args], check=True, capture_output=True).stdout

def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--ref', default='HEAD')
    parser.add_argument('--output', default='dist')
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[1]
    commit = git(root, 'rev-parse', '--verify', args.ref+'^{commit}').decode().strip()
    tree = git(root, 'ls-tree', '-r', '-z', commit).split(b'\0')
    entries = []
    for record in tree:
        if not record:
            continue
        metadata, raw_path = record.split(b'\t', 1)
        mode, kind, blob = metadata.decode().split()
        path = raw_path.decode()
        if path.startswith('public/plugins/addon/six_recommend/'):
            if kind != 'blob' or mode not in ('100644', '100755'):
                raise SystemExit('Only regular committed payload files are allowed')
            relative = path[len('public/plugins/addon/six_recommend/'):]
            if relative.startswith('/') or '..' in Path(relative).parts:
                raise SystemExit('Invalid payload path')
            data = git(root, 'cat-file', 'blob', blob)
            entries.append(('six_recommend/'+relative, data))
    if not entries:
        raise SystemExit('Missing committed plugin payload')
    output = Path(args.output)
    output.mkdir(parents=True, exist_ok=True)
    archive = output/'six_recommend-4.0.1.zip'
    with zipfile.ZipFile(archive, 'w', compression=zipfile.ZIP_DEFLATED, compresslevel=9) as package:
        for name, data in sorted(entries):
            info = zipfile.ZipInfo(name, (2026, 1, 1, 0, 0, 0))
            info.create_system = 3
            info.external_attr = 0o100644 << 16
            info.compress_type = zipfile.ZIP_DEFLATED
            package.writestr(info, data, compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
    result = {
        'commit':commit, 'archive':archive.name,
        'sha256':hashlib.sha256(archive.read_bytes()).hexdigest(),
        'members':[{'path':name,'sha256':hashlib.sha256(data).hexdigest()} for name,data in sorted(entries)],
    }
    (output/'manifest.json').write_text(json.dumps(result, ensure_ascii=False, indent=2)+'\n')
    (output/'SHA256SUMS.txt').write_text(result['sha256']+'  '+archive.name+'\n')
    print(json.dumps({'commit':commit,'archive':str(archive),'sha256':result['sha256'],'files':len(entries)}))

if __name__ == '__main__':
    main()
