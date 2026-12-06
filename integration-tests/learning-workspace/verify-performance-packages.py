"""Verify the release catalog, SHA-256, CRC, and selected shipped implementations."""
import argparse
from hashlib import sha256
from pathlib import Path
import json
import zipfile

ROOT = Path(__file__).resolve().parents[2]
EXPECTED = {
    'oj-platform': ('2.10.1', ['modules/Groups/Application/GroupWorkspaceAssessments.php', 'modules/Migration/Infrastructure/WordPress/LegacySourceLocator.php']),
    'oj-ai-dashboard': ('1.5.3', ['src/Reporting/Report/Infrastructure/Workspace_Assignments.php', 'src/Platform/Addon_Runtime_Bridge.php']),
    'oj-code-lab': ('1.12.0-rc.4', ['src/Database/Installer.php']),
    'oj-essay-interview': ('2.6.3', ['src/LearningWorkspace.php']),
    'oj-primm': ('1.3.3', ['src/Addon/LearningWorkspace.php']),
    'oj-physical-computing': ('1.0.0-rc.15', ['src/Addon/LearningWorkspace.php','src/Assessment/Service.php','src/Assessment/Store.php']),
    'learning-materials': ('1.1.7', ['src/Materials/Material_Repository.php','src/Addon/Workspace_Provider.php']),
    'readcontents-library': ('3.4.2', ['src/ReadContents/Library/Addon/WorkspaceProvider.php','src/ReadContents/Library/Editor/Storage/ContentRepository.php']),
}

STUDIO = {
    'oj-platform': ('2.11.0', ['modules/Classes/Presentation/ClassBlockEditor.php', 'resources/features/class-blocks/editor.js',
        'modules/Groups/Presentation/WorkspaceAssessmentView.php', 'modules/Groups/Application/GroupWorkspaceAssessments.php', 'resources/ui/css/oj-ui-system.css']),
    'oj-ai-dashboard': ('1.6.0', ['resources/js/submission-studio.js', 'src/Submission/Teacher/Presentation/Submission_Receipt_View.php']),
    'oj-code-lab': ('1.12.0-rc.5', ['resources/js/projects-admin.js']),
    'oj-essay-interview': ('2.7.0', ['assets/teacher.js', 'src/Deployment.php']),
    'oj-primm': ('1.3.4', ['resources/js/primm.js', 'src/Application/ActivityManagement.php']),
    'oj-physical-computing': ('1.0.0-rc.16', ['resources/js/physical-assessment.js', 'src/Assessment/Store.php']),
    'oj-ml-playgrounds': ('1.20.0', ['resources/js/addon.js', 'resources/js/results-workspace.js', 'src/Application/AssignmentService.php']),
    'focus-tracker': ('1.4.0', ['resources/js/observation-workspace.js','src/Database/Observation_Design.php']),
}

def digest(path):
    with path.open('rb') as stream:
        result = sha256()
        for chunk in iter(lambda: stream.read(1024 * 1024), b''):
            result.update(chunk)
        return result.hexdigest()

def verify(expected):
    latest = ROOT / '_releases/latest'
    registry = {p['id']: p for p in json.loads((ROOT/'_release-kit/plugins.json').read_text(encoding='utf-8'))['plugins']}
    catalog = {p['id']: p for p in json.loads((latest/'release-set.json').read_text(encoding='utf-8'))['plugins']}
    for name,(version,paths) in expected.items():
        entry = catalog[name]
        if entry['version'] != version or not entry['files']:
            raise ValueError(f'{name}: expected {version}, not ready')
        filename = entry['files'][0]
        archive = latest/'packages'/filename
        original = ROOT/'_releases'/name/version/filename
        if digest(archive) != entry['sha256'][0].lower() or digest(original) != digest(archive):
            raise ValueError(f'{name}: checksum mismatch')
        with zipfile.ZipFile(archive) as z:
            if z.testzip() is not None:
                raise ValueError(f'{name}: CRC mismatch')
            for path in paths + [registry[name]['mainFile']]:
                shipped = z.read(f'{name}/{path}').replace(b'\r\n',b'\n')
                source = (ROOT/registry[name]['source']/path).read_bytes().replace(b'\r\n',b'\n')
                if shipped != source:
                    raise ValueError(f'{name}: stale source in {path}')
        print(f'{name} {version}: {filename} OK')

if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--assessment-studio', action='store_true', help='Check the eight teacher workspace packages instead of the query performance release.')
    verify(STUDIO if parser.parse_args().assessment_studio else EXPECTED)
