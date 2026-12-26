#!/usr/bin/env bash
# Standalone CLI regression suite. Network journeys and the LDAP lab have separate fixtures.
set -euo pipefail
umask 077
cd "$(dirname -- "$0")/.."
if [[ ! -f framework/vendor/autoload.php ]]; then
    echo "Install the locked Composer dependencies in framework first." >&2
    exit 1
fi

report=$(mktemp)
trap 'rm -f -- "$report"' EXIT
passed=0
run_test() {
    local script=$1
    shift
    if ! php -d error_reporting=-1 -d display_errors=stderr "$script" "$@" >"$report" 2>&1 ||
        grep -Eq '^(PHP )?(Fatal error|Warning|Deprecated|Notice|Parse error):' "$report"; then
        printf 'FAIL %s\n' "$script" >&2
        cat "$report" >&2
        exit 1
    fi
    printf 'PASS %s\n' "$script"
    passed=$((passed + 1))
}

php -r 'printf("PHP %s, SQLite %s\n", PHP_VERSION, PDO::connect("sqlite::memory:")->getAttribute(PDO::ATTR_SERVER_VERSION));'
for script in tests/*.php; do
    # The HTTP fixture seeder belongs only to a newly provisioned test server.
    [[ "$script" == tests/seed.php ]] && continue
    run_test "$script"
done
for proof in issued-token-profile ldap-provider-contract sqlite-writes; do
    run_test "framework/tools/prove-$proof.php"
done
for script in framework/tools/rehearse-*.php; do
    case "$script" in
        */rehearse-mcp.php) continue ;; # tests/mcp_journey.py supplies its own isolated environment
        */rehearse-fresh-installation.php|*/rehearse-vacation-planning-admission.php)
            run_test "$script" --disposable-new ;;
        */rehearse-report-projection.php)
            for operation in days conflicts period; do
                run_test "$script" "$PWD" 1000 "$operation"
            done ;;
        *) run_test "$script" ;;
    esac
done
printf 'Passed %d CLI checks.\n' "$passed"
