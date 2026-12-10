"""Offline Bash/helper regression tests; APT and systemd are always mocked.

Root/platform checks and lock-file opening are replaced only after sourcing the
real helper in this test process. The shipped helper has no bypass environment.
This does not certify a real Ubuntu/Debian package installation or FPM restart.
"""
from __future__ import annotations

import argparse
import os
from pathlib import Path
import shutil
import subprocess
import tempfile


MOCK = r'''#!/usr/bin/env bash
set -eu
name=${0##*/}
printf '%s' "$name" >>"$OJ_TEST_LOG"
printf '\t%s' "$@" >>"$OJ_TEST_LOG"
if [[ $name == apt-get ]]; then printf '\tDEBIAN_FRONTEND=%s\tNEEDRESTART_MODE=%s' "${DEBIAN_FRONTEND:-}" "${NEEDRESTART_MODE:-}" >>"$OJ_TEST_LOG"; fi
printf '\n' >>"$OJ_TEST_LOG"
case "$name" in
  uname) printf 'MINGW64_NT-test\n' ;;
  flock) [[ ${OJ_TEST_FAIL:-} != flock ]] ;;
  apt-get)
    if [[ $1 == update ]]; then [[ ${OJ_TEST_FAIL:-} != apt-update ]];
    elif [[ $* == *' install '* ]]; then
      [[ ${OJ_TEST_FAIL:-} != apt-install ]] || exit 1
      : >"$OJ_TEST_STATE/installed"
    else exit 91; fi ;;
  phpenmod)
    [[ $1 == -v && $2 == 8.3 && $3 == -s && $5 == mbstring && $6 == simplexml ]] || exit 92
    [[ ${OJ_TEST_FAIL:-} != "enable-$4" ]] ;;
  systemctl)
    [[ ${*: -1} == php8.3-fpm.service ]] || exit 93
    case "$1" in
      show) [[ ${OJ_TEST_FAIL:-} != service-show ]] || exit 1; printf '%s\n' "${OJ_TEST_LOADED:-loaded}" ;;
      is-active)
        [[ ${OJ_TEST_ACTIVE:-1} == 1 ]] || exit 1
        [[ ! -e $OJ_TEST_STATE/restarted || ${OJ_TEST_FAIL:-} != inactive-after ]] ;;
      restart) [[ ${OJ_TEST_FAIL:-} != restart ]] || exit 1; : >"$OJ_TEST_STATE/restarted" ;;
      *) exit 94 ;;
    esac ;;
  php8.3|php-fpm8.3)
    case "$1" in
      -v)
        if [[ $name == php-fpm8.3 ]]; then printf 'PHP %s.9 (fpm-fcgi)\n' "${OJ_TEST_FPM_VERSION:-8.3}";
        else printf 'PHP %s.9 (cli)\n' "${OJ_TEST_CLI_VERSION:-8.3}"; fi ;;
      -m)
        [[ ${OJ_TEST_FAIL:-} != "inspect-$name" ]] || exit 1
        printf '[PHP Modules]\nCore\nlibxml\n'
        if [[ ${OJ_TEST_READY:-0} == 1 || -e $OJ_TEST_STATE/installed ]]; then
          [[ ${OJ_TEST_FAIL:-} == "module-$name" ]] || printf 'mbstring\nSimpleXML\n'
        fi ;;
      -t)
        [[ $name == php-fpm8.3 && ${OJ_TEST_FAIL:-} != initial-fpm-test ]] || exit 1
        [[ ${OJ_TEST_FAIL:-} != fpm-test || ! -e $OJ_TEST_STATE/installed ]] ;;
      *) exit 95 ;;
    esac ;;
  *) exit 96 ;;
esac
'''

WRAPPER = r'''
set -Eeuo pipefail
source "$1"
mock_bin=$(cd -- "$2" && pwd -P)
export PATH="$mock_bin:$PATH"
if [[ ${OJ_TEST_UNSUPPORTED:-0} != 1 ]]; then ojwz_check_platform() { :; }; fi
ojwz_check_root() { [[ ${OJ_TEST_ROOT:-1} == 1 ]] || { ojwz_fail 'Test process is not root.'; return 1; }; }
ojwz_acquire_lock() { printf 'lock\t/run/oj-server-prepare.lock\n' >>"$OJ_TEST_LOG"; flock -n 9; }
shift 2
if [[ ${1:-} == --source-only ]]; then exit 0; fi
ojwz_main "$@"
'''


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument('--bash', default='')
    args = parser.parse_args()
    addon = Path(__file__).resolve().parents[1]
    script = addon / 'resources/server/install.sh'
    candidate = args.bash or os.environ.get('BASH_BINARY', '')
    if not candidate:
        git_bash = Path('C:/Program Files/Git/bin/bash.exe')
        candidate = str(git_bash) if git_bash.is_file() else shutil.which('bash')
    if not candidate:
        raise RuntimeError('Bash is required. Set BASH_BINARY or pass --bash.')
    bash = str(Path(candidate).resolve())
    source = script.read_bytes()
    if source.startswith(b'\xef\xbb\xbf') or b'\r' in source:
        raise RuntimeError('Server helper must use UTF-8 without BOM and LF line endings.')
    source.decode('utf-8', errors='strict')
    if b'exec 9>/run/oj-server-prepare.lock' not in source:
        raise RuntimeError('The server helper must use the shared fixed lock.')
    flags = getattr(subprocess, 'CREATE_NO_WINDOW', 0)
    syntax = subprocess.run([bash, '--noprofile', '--norc', '-n', str(script)], capture_output=True, creationflags=flags)
    if syntax.returncode:
        raise RuntimeError('Bash syntax failed: ' + syntax.stderr.decode(errors='replace'))
    temporary_root = (addon.parent / '_notes/tmp').resolve()
    temporary_root.mkdir(parents=True, exist_ok=True)
    checks = 0
    with tempfile.TemporaryDirectory(prefix='oj-webzine-server-test-', dir=temporary_root) as temporary:
        work = Path(temporary).resolve()
        if work.parent != temporary_root or not work.name.startswith('oj-webzine-server-test-'):
            raise RuntimeError('Test directory escaped the workspace temporary root.')
        mock_bin = work / 'mock bin'
        mock_bin.mkdir()
        for name in ('apt-get', 'phpenmod', 'systemctl', 'flock', 'php8.3', 'php-fpm8.3', 'uname'):
            command = mock_bin / name
            command.write_text(MOCK, encoding='utf-8', newline='\n')
            command.chmod(0o755)
        wp = work / "WordPress 'quoted' $(must-not-run) site"
        wp.mkdir()
        for name in ('wp-settings.php', 'wp-load.php', 'wp-config.php'):
            (wp / name).write_text('<?php // offline fixture\n', encoding='utf-8')
        # Convert only fixture arguments using Bash's own path rules; no shell text
        # is built from a path, even when the path includes quotes or dollar signs.
        normalized = subprocess.run([bash, '--noprofile', '--norc', '-c', 'cd -- "$1" && pwd -P', 'fixture', wp.as_posix()], capture_output=True, creationflags=flags, check=True)
        wp_path = normalized.stdout.decode('utf-8').strip()

        def run(label: str, argv: list[str], expected: int, *, state: Path | None = None, **settings: str) -> tuple[list[list[str]], str]:
            nonlocal checks
            state = state or (work / ('state-' + str(checks)))
            state.mkdir(exist_ok=True)
            log = state / 'calls.log'
            log.write_text('', encoding='utf-8')
            env = os.environ.copy()
            env.update(OJ_TEST_LOG=log.as_posix(), OJ_TEST_STATE=state.as_posix())
            env.update(settings)
            result = subprocess.run([bash, '--noprofile', '--norc', '-c', WRAPPER, 'fixture', script.as_posix(), mock_bin.as_posix(), *argv], cwd=addon, env=env, capture_output=True, creationflags=flags, timeout=15)
            output = (result.stdout + result.stderr).decode('utf-8', errors='replace')
            if result.returncode != expected:
                raise RuntimeError(label + ': expected exit ' + str(expected) + ', got ' + str(result.returncode) + '\n' + output)
            checks += 1
            return [line.split('\t') for line in log.read_text(encoding='utf-8').splitlines()], output

        def no_mutation(calls: list[list[str]]) -> None:
            if any(call[0] in ('apt-get', 'phpenmod', 'flock', 'lock') or call[:2] == ['systemctl', 'restart'] for call in calls):
                raise RuntimeError('Read-only/rejected invocation reached a mutation: ' + repr(calls))

        for argv in (['--source-only'], ['--help'], ['webzine', wp_path, '8.3', '--help']):
            calls, _ = run('source/help are inert', argv, 0)
            no_mutation(calls)
        for argv in ([], ['webzine', wp_path, '8.3'], ['webzine', wp_path, '8.3', '--unknown'], ['other', wp_path, '8.3', '--apply']):
            calls, _ = run('explicit mode required', argv, 2)
            no_mutation(calls)
        for version in ('7.4', '8.2', '9.0', '8.3.1', '8.3;touch forbidden'):
            calls, _ = run('unsupported PHP version', ['webzine', wp_path, version, '--apply'], 2)
            no_mutation(calls)
        base = ['webzine', wp_path, '8.3']
        for settings in ({'OJ_TEST_ROOT': '0'}, {'OJ_TEST_UNSUPPORTED': '1'}, {'OJ_TEST_LOADED': 'not-found'}, {'OJ_TEST_ACTIVE': '0'}, {'OJ_TEST_FPM_VERSION': '8.2'}, {'OJ_TEST_FAIL': 'service-show'}, {'OJ_TEST_FAIL': 'initial-fpm-test'}):
            calls, _ = run('apply preflight rejects unsupported state', [*base, '--apply'], 1, **settings)
            no_mutation(calls)
        for invalid_path in ('relative/path', wp_path + '/missing', wp_path + '\nignored'):
            calls, _ = run('invalid WordPress root', ['webzine', invalid_path, '8.3', '--apply'], 1)
            no_mutation(calls)
        calls, _ = run('read-only ready check does not require root', [*base, '--check'], 0, OJ_TEST_READY='1', OJ_TEST_ROOT='0')
        no_mutation(calls)
        calls, _ = run('read-only missing modules', [*base, '--check'], 1)
        no_mutation(calls)
        for failure in ('flock', 'apt-update', 'apt-install', 'enable-cli', 'enable-fpm', 'module-php8.3', 'module-php-fpm8.3', 'inspect-php-fpm8.3', 'fpm-test'):
            calls, _ = run('stop before restart: ' + failure, [*base, '--apply'], 1, OJ_TEST_FAIL=failure)
            if ['systemctl', 'restart', 'php8.3-fpm.service'] in calls:
                raise RuntimeError('Restart followed an earlier failure: ' + failure)
            if failure in ('flock', 'apt-update', 'apt-install') and any(call[0] == 'phpenmod' for call in calls):
                raise RuntimeError('Extension enabling followed a lock/package failure.')
            if failure == 'apt-update' and sum(call[0] == 'apt-get' for call in calls) != 1:
                raise RuntimeError('Package installation followed an update failure.')
        for failure in ('restart', 'inactive-after'):
            run('restart failure is reported: ' + failure, [*base, '--apply'], 1, OJ_TEST_FAIL=failure)
        calls, output = run('quoted path and successful apply', [*base, '--apply'], 0)
        if wp_path not in output:
            raise RuntimeError('Quoted WordPress path changed.')
        install = next(call for call in calls if call[0] == 'apt-get' and 'install' in call)
        for package in ('php8.3-cli', 'php8.3-mbstring', 'php8.3-xml'):
            if package not in install:
                raise RuntimeError('Missing same-version package: ' + package)
        if any('fpm' in arg for arg in install) or any(call[0] == 'apt-get' and ('NEEDRESTART_MODE=l' not in call or 'DEBIAN_FRONTEND=noninteractive' not in call) for call in calls):
            raise RuntimeError('APT changed the FPM scope or enabled automatic global restarts.')
        for sapi in ('cli', 'fpm'):
            if ['phpenmod', '-v', '8.3', '-s', sapi, 'mbstring', 'simplexml'] not in calls:
                raise RuntimeError('Missing explicit SAPI extension enabling.')
        restart = calls.index(['systemctl', 'restart', 'php8.3-fpm.service'])
        config_tests = [index for index, call in enumerate(calls) if call == ['php-fpm8.3', '-t']]
        apt_start = next(index for index, call in enumerate(calls) if call[0] == 'apt-get')
        if len(config_tests) != 2 or config_tests[0] > apt_start or config_tests[-1] > restart or calls[-1] != ['systemctl', 'is-active', '--quiet', 'php8.3-fpm.service']:
            raise RuntimeError('FPM validation/restart/active sequence is incorrect.')
        if any(call[0] not in ('systemctl', 'php-fpm8.3', 'php8.3', 'lock', 'flock', 'apt-get', 'phpenmod') for call in calls):
            raise RuntimeError('Unexpected mutation command in the helper.')
        shared = work / 'repeat-state'
        run('first apply', [*base, '--apply'], 0, state=shared)
        run('repeat same apply', [*base, '--apply'], 0, state=shared)
        calls, _ = run('ready check after apply', [*base, '--check'], 0, state=shared)
        no_mutation(calls)
    print(f'PASS: server helper Bash syntax, UTF-8/LF and {checks} offline mock scenarios (no real APT/systemd/FPM installation).')


if __name__ == '__main__':
    main()
