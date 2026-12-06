"""Offline triage: unresolved host tokens can invalidate a whole border/background."""
import json
import re
import zipfile
from collections import defaultdict
from pathlib import Path

root=Path(__file__).resolve().parents[2]
latest=root/'_releases/latest'
out=root/'_notes/documents/control-appearance-20261129'
items=json.loads((latest/'release-set.json').read_text(encoding='utf8'))['plugins']
defined,uses={},{}
control=re.compile(r'(?i)(?:\b(?:button|select|input|textarea)\b|[-_](?:btn|button|select|control|input|dropdown|picker)(?:[-_: .,\[>#]|$))')
for p in items:
    key=p['id']; defined[key]=set(); uses[key]=[]
    with zipfile.ZipFile(latest/'packages'/p['files'][0]) as z:
        for n in z.namelist():
            if not n.endswith(('.css','.php','.js','.html')): continue
            s=z.read(n).decode('utf8','replace')
            defined[key].update(re.findall(r'(--ojp-[\w-]+)\s*:',s))
            defined[key].update(re.findall(r'setProperty\(\s*["\x27](--ojp-[\w-]+)',s))
            if not n.endswith('.css') or not '--ojp-' in s:continue
            s=re.sub(r'/\*.*?\*/',lambda m:'\n'*m[0].count('\n'),s,flags=re.S)
            for m in re.finditer(r'([^{}]+)\{([^{}]*)\}',s):
                selector=m[1].strip()
                if not control.search(selector):continue
                for d in re.finditer(r'(?:^|;)\s*([\w-]+)\s*:\s*([^;{}]+)',m[2]):
                    prop=d[1]
                    if prop.startswith('--'):continue
                    for token in re.findall(r'var\(\s*(--ojp-[\w-]+)\s*\)',d[2]):
                        uses[key].append((token,prop,n,s.count('\n',0,m.start(2)+d.start(2))+1,selector[:280]))
results={}
for key, rows in uses.items():
    defs=defined[key]|(defined['oj-platform'] if key not in ('oj-platform-judge0','oj-platform-standalone') else set())
    results[key]=[dict(token=t,property=p,file=n,line=l,selector=s) for t,p,n,l,s in rows if t not in defs]
(out/'token-candidates.json').write_text(json.dumps(results,ensure_ascii=False,indent=2)+'\n',encoding='utf8')
for k,rows in results.items():
    if rows:print(k,len(rows),'|',', '.join(sorted({i['token'] for i in rows})[:12]))
