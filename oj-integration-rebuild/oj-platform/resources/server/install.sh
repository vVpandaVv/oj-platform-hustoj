#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
trap 'printf "Installation stopped at line %s. Resolve the error and rerun the same command.\n" "$LINENO" >&2' ERR

fail() { printf '%s\n' "$*" >&2; exit 1; }
usage='Usage: sudo bash install.sh capture /absolute/wordpress PHP_VERSION --apply; or realtime /absolute/wordpress PHP_VERSION --apply --addon APP [--update|/absolute/nginx/site]'
task=${1:-}
case "$task" in
  capture) [[ $# == 4 && $4 == --apply ]] || fail "$usage" ;;
  realtime) [[ ( $# == 6 || $# == 7 ) && $4 == --apply && $5 == --addon ]] || fail "$usage" ;;
  *) fail "$usage" ;;
esac
root_arg=$2
version=$3
[[ $version =~ ^8\.[0-9]+$ ]] || fail 'PHP version must be 8.x (the web PHP version).'
[[ $(uname -s) == Linux && $EUID == 0 ]] || fail 'Run with sudo on the WordPress Linux server.'
[[ -f /etc/debian_version ]] || fail 'This installer supports Ubuntu/Debian.'
[[ $root_arg == /* && $root_arg != *$'\n'* ]] || fail 'An absolute WordPress path is required.'
root=$(realpath -e -- "$root_arg")
[[ -f $root/wp-settings.php && -f $root/wp-config.php && ! -L $root/wp-config.php ]] || fail 'WordPress root or regular wp-config.php not found.'
id www-data >/dev/null 2>&1 || fail 'www-data was not found.'

if [[ $task == realtime ]]; then
  addon=$6
  case "$addon" in
    oj-code-arena) relative_installer=game-server/install.sh ;;
    edu-games|teaching-tools) relative_installer=realtime-server/install.sh ;;
    *) fail 'Unknown realtime addon. Choose oj-code-arena, edu-games or teaching-tools.' ;;
  esac
  plugin="$root/wp-content/plugins/$addon"
  [[ -d $plugin && ! -L $plugin ]] || fail 'Install the selected addon ZIP before registering its realtime module.'
  [[ $(realpath -e -- "$plugin") == "$plugin" ]] || fail 'Linked addon installation paths are not supported.'
  manifest="$plugin/realtime-addon.json"
  installer="$plugin/$relative_installer"
  [[ -f $manifest && ! -L $manifest && -f $installer && ! -L $installer ]] || fail 'The selected addon runtime or manifest is missing.'
  [[ $(realpath -e -- "$installer") == "$installer" ]] || fail 'Linked addon installer paths are not supported.'
  php_bin=$(command -v "php$version") || fail 'The matching PHP CLI is required to verify the selected addon manifest.'
  "$php_bin" -r 'try {$m=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);if(($m["protocol"]??null)!==1||($m["app"]??null)!==$argv[2])exit(1);}catch(Throwable){exit(1);}' "$manifest" "$addon" || fail 'The realtime manifest does not match the selected addon.'
  forwarded=()
  if [[ $# == 7 ]]; then
    [[ $7 == --update || ( $7 == /* && $7 != *$'\n'* ) ]] || fail 'Use --update or an absolute nginx site file path.'
    forwarded+=("$7")
  fi
  printf 'OJ Realtime Hub | module: %s | service: oj-realtime-hub.service\n' "$addon"
  # The compatibility wrapper owns runtime selection and reads setup secrets from stdin/tty.
  exec bash "$installer" "${forwarded[@]}"
fi

command -v flock >/dev/null || fail 'flock is required (util-linux).'
exec 9>/run/oj-server-prepare.lock
flock -n 9 || fail 'Another server preparation is running. Try again later.'

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
base=$(dirname -- "$root")
[[ $root != /home/judge/src/web ]] || base=/home/judge
directory=/home/judge/data/_capture
getent group judge >/dev/null || fail "judge group was not found."

if [[ -n $directory ]]; then
  [[ -d $(dirname -- "$directory") && ! -L $directory ]] || fail "Storage parent missing or path is a symlink: $directory"
  [[ ! -e $directory || -d $directory ]] || fail 'Storage path is not a directory.'
  resolved=$(realpath -m -- "$directory")
  [[ $resolved != "$root" && $resolved != "$root/"* ]] || fail 'Private storage must be outside the web root.'
  mkdir -p -- "$directory"
  chown www-data:judge -- "$directory"
  chmod 2775 -- "$directory"
fi

printf 'Preparation complete. Refresh the installation screen and check the plugin status.\n'
