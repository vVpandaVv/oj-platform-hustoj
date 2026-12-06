"""Compare the six-role browser observations; no WP data or network access."""
import hashlib,json,zipfile
from pathlib import Path

out=Path(__file__).resolve().parents[2]/'_notes/documents/plugin-audit-20261128/class-providers'
read=lambda path: json.loads((out/path).read_text(encoding='utf8'))
public={'oj-logic-lab','oj-network-lab','oj-concept-lab','oj-os-lab','readcontents-library'}
free=public|{'focus-tracker'}
individual={'oj-ml-playgrounds','teaching-tools','oj-essay-interview'}
roles={'teacher','member','group_peer','class_only','linked_only','outsider'}
summary={}
for variant in ['baseline','candidate']:
    b=read(variant+'/browser.json')
    r=read(variant+'/resolution.json')['providers']
    active=read(variant+'/activation.json')
    assert len(r)==16 and len(active['active'])==17 and not active['failures']
    assert set(b)==roles and not r['oj-ai-dashboard']['ref']
    available=set(r)-{'oj-ai-dashboard'}
    assert all(r[k]['ref'] for k in available)
    t=b['teacher']; management=[l['href'] for l in t['links'] if l['href'].startswith('/oj-console/')]
    assert all(actor['http']==200 for actor in b.values())
    for role in roles-{'teacher'}:
        shown={k for k,v in b[role]['targets'].items() if v.get('shown') and v.get('http')==200 and v.get('visible')}
        if role=='member': expected=available
        elif role=='group_peer':expected=available-individual
        elif role=='class_only':expected=free|({'oj-code-arena'} if variant=='baseline' else set())
        else:expected=set()
        assert shown==expected,(variant,role,shown^expected)
        assert len(b[role]['links'])==len(expected)
        assert not any(l['href'].startswith('/oj-console/') for l in b[role]['links'])
    assert b['outsider']['groupOnly']=={'http':403,'links':[]}
    assert b['linked_only']['groupOnly']['http']==200 and b['linked_only']['groupOnly']['links']
    if variant=='candidate':
        assert not management and set(t['publicBlocks'])==available
        live={k for k,v in t['publicBlocks'].items() if v.get('url')}
        assert live==public and all(t['publicBlocks'][k]['http']==200 for k in live)
        assert r['oj-code-arena']['ref'].startswith('arena:session:')
    else:
        assert len(t['links'])==15 and management and r['oj-code-arena']['ref']=='workbench'
    summary[variant]={'core':read(variant+'/packages.json')['oj-platform']['file'],
        'providers':len(r),'linked_resources':len(available),'public_class_links':{k:len(v['links']) for k,v in b.items()},
        'teacher_console_links':len(management),'group_only_linked_student':len(b['linked_only']['groupOnly']['links']),
        'group_only_outsider_http':b['outsider']['groupOnly']['http'],'positive_unassigned_title_checks':[
            [role,slug] for role,actor in b.items() for slug,probe in actor['unassigned'].items() if probe['originalTitleInDocument']]}
before=read('candidate/arena-before.json');after=read('candidate/arena-after.json')
assert before['session']==after['session'] and before['stored']==after['stored']
assert not before['teacher']['listed'] and after['teacher']['listed']
assert not any(before['member'].values()) and all(after['member'].values()) and not any(after['outsider'].values())
arena=out.parents[3]/'_releases/oj-code-arena'
def package(version):return arena/version/('oj-code-arena-'+version+'.zip')
final=package('1.7.3')
if final.is_file():
    digest=hashlib.sha256(final.read_bytes()).hexdigest()
    assert digest==Path(str(final)+'.sha256').read_text().split()[0].lower()
    overlay=read('candidate/arena-overlay.json')
    with zipfile.ZipFile(package('1.7.2')) as old,zipfile.ZipFile(final) as new:
        assert set(old.namelist())==set(new.namelist())
        changes=[f.split('/',1)[1] for f in new.namelist() if new.read(f)!=old.read(f)]
        assert set(changes)==set(overlay)|{'CHANGELOG.md'}
        assert all(hashlib.sha256(new.read('oj-code-arena/'+f)).hexdigest()==h for f,h in overlay.items())
    summary['arena_final_zip']={'sha256':digest,'changed_entries':sorted(changes),'overlay_matches':True}
(out/'comparison.json').write_text(json.dumps(summary,indent=2)+'\n',encoding='utf8')
