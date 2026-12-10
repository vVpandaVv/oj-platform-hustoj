#!/usr/bin/env bash
# Prepare only the PHP extensions used by the uploaded webzine plugin.
# Sourcing defines functions; it never runs package or service commands.

ojwz_fail() { printf 'Webzine preparation: %s\n' "$*" >&2; return 1; }

ojwz_usage() {
    cat <<'USAGE'
Usage:
  sudo bash '<plugin>/resources/server/install.sh' webzine '<WordPress ABSPATH>' '8.3' --check
  sudo bash '<plugin>/resources/server/install.sh' webzine '<WordPress ABSPATH>' '8.3' --apply
  bash '<plugin>/resources/server/install.sh' --help

Ubuntu/Debian only. Select the existing site's PHP 8.x version (8.3 or newer).
The matching PHP-FPM service must already be loaded and active.
--check inspects the site, service, CLI/FPM modules and FPM configuration.
--apply requires root, installs matching CLI/mbstring/xml packages, enables
mbstring/SimpleXML in CLI and FPM, and restarts only the selected FPM service.
No action runs without --check or --apply. Activate/configure the plugin in OJ.
USAGE
}

ojwz_check_platform() {
    [[ $(uname -s) == Linux && -r /etc/os-release ]] || { ojwz_fail 'Use the WordPress Linux server running Ubuntu or Debian.'; return 1; }
    local ID=''
    # This is the operating system's root-owned identity file, not plugin input.
    . /etc/os-release
    case "$ID" in ubuntu|debian) ;; *) ojwz_fail 'Only Ubuntu and Debian are supported.'; return 1 ;; esac
}

ojwz_check_root() {
    [[ $EUID == 0 ]] || { ojwz_fail '--apply requires root; rerun with sudo.'; return 1; }
}

ojwz_require_command() {
    command -v "$1" >/dev/null 2>&1 || { ojwz_fail "Required command not found: $1"; return 1; }
}

ojwz_wordpress_root() {
    local candidate=$1 resolved
    [[ $candidate == /* && $candidate != *$'\n'* && $candidate != *$'\r'* ]] || { ojwz_fail 'Supply the actual absolute WordPress ABSPATH.'; return 1; }
    resolved=$(realpath -e -- "$candidate") || { ojwz_fail 'WordPress directory does not exist.'; return 1; }
    [[ -d $resolved && -f $resolved/wp-settings.php && -f $resolved/wp-load.php
        && -f $resolved/wp-config.php && ! -L $resolved/wp-config.php ]] || { ojwz_fail 'Existing WordPress files and a regular wp-config.php are required.'; return 1; }
    printf '%s\n' "$resolved"
}

ojwz_binary_version() {
    local binary=$1 expected=$2 output
    output=$("$binary" -v) || { ojwz_fail "Cannot inspect PHP version: $binary"; return 1; }
    [[ $output == "PHP $expected."* || $output == "PHP $expected "* ]] || { ojwz_fail "PHP version does not match $expected: $binary"; return 1; }
}

ojwz_fpm_ready() {
    local version=$1 service="php$1-fpm.service" load
    ojwz_require_command systemctl || return 1
    ojwz_require_command "php-fpm$version" || return 1
    load=$(systemctl show --property=LoadState --value "$service") || { ojwz_fail "Cannot inspect $service."; return 1; }
    [[ $load == loaded ]] || { ojwz_fail "Existing service is not loaded: $service. No PHP-FPM will be installed or switched."; return 1; }
    systemctl is-active --quiet "$service" || { ojwz_fail "Existing service is not active: $service. Check the site's actual PHP version."; return 1; }
    ojwz_binary_version "php-fpm$version" "$version" || return 1
    "php-fpm$version" -t || { ojwz_fail 'Existing FPM configuration is invalid; no packages were installed.'; return 1; }
}

ojwz_modules() {
    local binary=$1 modules extension
    modules=$("$binary" -m) || { ojwz_fail "Cannot inspect modules: $binary"; return 1; }
    for extension in mbstring SimpleXML; do
        grep -Fiqx "$extension" <<<"$modules" || { ojwz_fail "$extension is not enabled in $binary."; return 1; }
    done
}

ojwz_verify_php() {
    local version=$1
    ojwz_require_command "php$version" || return 1
    ojwz_binary_version "php$version" "$version" || return 1
    ojwz_modules "php$version" || return 1
    ojwz_modules "php-fpm$version" || return 1
    "php-fpm$version" -t || { ojwz_fail 'FPM configuration validation failed; FPM was not restarted.'; return 1; }
}

ojwz_acquire_lock() {
    # Shared with OJ Platform server preparation. --check never opens this file.
    exec 9>/run/oj-server-prepare.lock || { ojwz_fail 'Cannot open the shared server preparation lock.'; return 1; }
    flock -n 9 || { ojwz_fail 'Another server preparation is running. Try again later.'; return 1; }
}

ojwz_apply() {
    local version=$1 service="php$1-fpm.service"
    ojwz_require_command apt-get || return 1
    ojwz_require_command phpenmod || return 1
    ojwz_require_command flock || return 1
    ojwz_acquire_lock || return 1
    # List restart candidates; never authorize needrestart to restart all services.
    DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l apt-get update || { ojwz_fail 'Package index update failed. Resolve it and rerun the same command.'; return 1; }
    DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l apt-get -o Dpkg::Options::=--force-confold install -y --no-install-recommends "php$version-cli" "php$version-mbstring" "php$version-xml" || { ojwz_fail 'PHP extension package installation failed. Resolve it and rerun the same command.'; return 1; }
    phpenmod -v "$version" -s cli mbstring simplexml || { ojwz_fail 'CLI extension activation failed.'; return 1; }
    phpenmod -v "$version" -s fpm mbstring simplexml || { ojwz_fail 'FPM extension activation failed.'; return 1; }
    ojwz_verify_php "$version" || return 1
    systemctl restart "$service" || { ojwz_fail "Restart failed: $service. Check the service journal before retrying."; return 1; }
    systemctl is-active --quiet "$service" || { ojwz_fail "The restarted service is not active: $service. Check the service journal."; return 1; }
}

ojwz_main() {
    if [[ $# == 1 && $1 == --help ]] || [[ $# == 4 && $1 == webzine && $4 == --help ]]; then ojwz_usage; return 0; fi
    if [[ $# != 4 || ${1:-} != webzine || ( ${4:-} != --check && ${4:-} != --apply ) ]]; then ojwz_usage >&2; return 2; fi
    local root_arg=$2 version=$3 mode=$4 wordpress
    [[ $version =~ ^8\.([3-9]|[1-9][0-9]+)$ ]] || { ojwz_fail 'Choose PHP 8.x, version 8.3 or newer (for example 8.3).' || :; return 2; }
    ojwz_check_platform || return 1
    if [[ $mode == --apply ]]; then ojwz_check_root || return 1; fi
    ojwz_require_command realpath || return 1
    ojwz_require_command grep || return 1
    wordpress=$(ojwz_wordpress_root "$root_arg") || return 1
    ojwz_fpm_ready "$version" || return 1
    printf 'Webzine PHP preparation | WordPress: %s | PHP: %s | %s\n' "$wordpress" "$version" "$mode"
    if [[ $mode == --check ]]; then
        ojwz_verify_php "$version" || return 1
        printf 'Check passed. No packages, settings or services were changed.\n'
        return 0
    fi
    ojwz_apply "$version" || return 1
    printf 'PHP preparation complete. Refresh OJ, then activate/configure the webzine plugin in the console.\n'
}

if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
    set -Eeuo pipefail
    umask 077
    ojwz_main "$@"
fi
