#!/usr/bin/env bash
# One-command new local installation; never reset or adopt existing data.
set -euo pipefail
umask 077
chrono_root="$(dirname -- "$(realpath -e -- "${BASH_SOURCE[0]}")")"
chrono_uid="$(id -u)"
[ "$chrono_uid" -ne 0 ] || { echo 'Run as your normal Docker-enabled user.' >&2; exit 1; }
if [ -z "${CHRONO_DATA_DIR:-}" ] && [ -f "$chrono_root/.chrono-data-dir" ]; then
    IFS= read -r CHRONO_DATA_DIR < "$chrono_root/.chrono-data-dir"
fi
chrono_data="${CHRONO_DATA_DIR:-$HOME/.local/share/quodara-chrono}"
case "$chrono_data" in /*) ;; *) echo 'CHRONO_DATA_DIR must be absolute.' >&2; exit 1;; esac
# Resolve existing parent links and .. before creating anything. Keep the
# canonical path as the Compose bind source, including on an existing install.
IFS= read -r -d '' chrono_data < <(realpath -zm -- "$chrono_data")
case "$chrono_data/" in
    "$chrono_root/"*) echo 'Private data must be outside the checkout.' >&2; exit 1;;
    *$'\n'*|*$'\r'*) echo 'Private data path must fit on one line.' >&2; exit 1;;
esac
check_chrono_data_directory() {
    if [ ! -d "$chrono_data" ] || [ "$(realpath -e -- "$chrono_data")" != "$chrono_data" ]; then
        echo 'Private data directory changed during startup.' >&2
        exit 1
    fi
    if [ "$(stat -c '%u:%a' -- "$chrono_data")" != "$chrono_uid:700" ]; then
        echo 'Private data directory must belong to the current user and have mode 700.' >&2
        exit 1
    fi
}
mkdir -p -- "$chrono_data"
check_chrono_data_directory
export CHRONO_LARAVEL_PRIVATE_PARENT="$chrono_data"
chrono_env="$chrono_data/local.env"
chrono_image="${CHRONO_LARAVEL_IMAGE:-chrono-laravel:local}"
if [ -e "$chrono_env" ] && [ ! -f "$chrono_data/installation-ready" ]; then
    echo 'An incomplete installation exists. Inspect it; nothing has been reset or retried.' >&2; exit 1
fi
chrono_build_network="${CHRONO_BUILD_NETWORK:-default}"
case "$chrono_build_network" in default|host|none) ;; *) echo "Unsupported CHRONO_BUILD_NETWORK." >&2; exit 1;; esac
chrono_build_options=(--network "$chrono_build_network")
if [ -n "${CHRONO_COMPOSER_CAFILE:-}" ]; then
    if [[ ! -f "$CHRONO_COMPOSER_CAFILE" || ! -r "$CHRONO_COMPOSER_CAFILE" || "$CHRONO_COMPOSER_CAFILE" == *,* ]]; then
        echo 'CHRONO_COMPOSER_CAFILE must name a readable CA bundle without commas in the path.' >&2
        exit 1
    fi
    chrono_build_options+=(--secret "id=composer_ca,src=$CHRONO_COMPOSER_CAFILE")
fi
docker build "${chrono_build_options[@]}" -t "$chrono_image" "$chrono_root"
check_chrono_data_directory
if [ ! -e "$chrono_env" ]; then
    [ -z "$(find "$chrono_data" -mindepth 1 -maxdepth 1 -print -quit)" ] || { echo "Nonempty private directory without local.env: refusing adoption." >&2; exit 1; }
    mkdir "$chrono_data/.installing" || exit 1
    trap 'rmdir "$chrono_data/.installing" 2>/dev/null || true' EXIT
    chrono_host="${CHRONO_HOST:-}"
    if [ -z "$chrono_host" ]; then
        chrono_host="$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="src") {print $(i+1);exit}}' || true)"
    fi
    chrono_host="${chrono_host:-localhost}"
    chrono_port="${CHRONO_HTTP_PORT:-8080}"
    [[ "$chrono_port" =~ ^[1-9][0-9]{0,4}$ ]] && [ "$chrono_port" -le 65535 ] || { echo 'HTTP port must be between 1 and 65535.' >&2; exit 1; }
    chrono_default_origin="http://$chrono_host"
    if [ "$chrono_port" != 80 ]; then chrono_default_origin="$chrono_default_origin:$chrono_port"; fi
    chrono_origin="${CHRONO_ORIGIN:-$chrono_default_origin}"
    printf '%s\n' "CHRONO_LARAVEL_UID=$(id -u)" "CHRONO_LARAVEL_GID=$(id -g)" \
      "CHRONO_LARAVEL_PRIVATE_PARENT=$chrono_data" "CHRONO_LARAVEL_IMAGE=$chrono_image" \
      "CHRONO_LARAVEL_INSTANCE=" "CHRONO_LARAVEL_ORIGIN=$chrono_origin" \
      "CHRONO_HTTP_PORT=$chrono_port" "CHRONO_BIND_ADDRESS=${CHRONO_BIND_ADDRESS:-0.0.0.0}" \
      "CHRONO_PROJECT_NAME=${CHRONO_PROJECT_NAME:-chrono}" > "$chrono_env"
    docker compose --env-file "$chrono_env" -f "$chrono_root/deploy/laravel/compose.yaml" run --rm operator chrono:prepare-fresh --private-parent=/var/lib/chrono-laravel --new-only --local-browser-first-admin > "$chrono_data/preparation-receipt.json"
    chrono_instance="$(sed -n 's#.*"directory": "/var/lib/chrono-laravel/\(chrono-fresh-[a-f0-9]*\)".*#\1#p' "$chrono_data/preparation-receipt.json")"
    [[ "$chrono_instance" =~ ^chrono-fresh-[a-f0-9]{24}$ ]] || { echo 'Preparation unconfirmed. Inspect the private receipt.' >&2; exit 1; }
    sed -i "s/^CHRONO_LARAVEL_INSTANCE=$/CHRONO_LARAVEL_INSTANCE=$chrono_instance/" "$chrono_env"
    docker compose --env-file "$chrono_env" -f "$chrono_root/deploy/laravel/compose.yaml" run --rm operator chrono:application-key --instance="/var/lib/chrono-laravel/$chrono_instance" --new-only --stopped
    docker compose --env-file "$chrono_env" -f "$chrono_root/deploy/laravel/compose.yaml" run --rm --entrypoint php -v "$chrono_root/deploy/laravel/prepare-terminal.php:/run/prepare-terminal.php:ro" operator /run/prepare-terminal.php "/var/lib/chrono-laravel/$chrono_instance"
    : > "$chrono_data/installation-ready"
fi
# The supported local profile has one web consumer. Stop it before identity checks.
docker compose --env-file "$chrono_env" -f "$chrono_root/compose.yaml" stop web
chrono_existing_instance="$(sed -n 's/^CHRONO_LARAVEL_INSTANCE=//p' "$chrono_env")"
[[ "$chrono_existing_instance" =~ ^chrono-fresh-[a-f0-9]{24}$ ]] || { echo "Invalid local instance." >&2; exit 1; }
# An unclosed first-user setup retains its existing NEW-only startup path.
if [ -f "$chrono_data/$chrono_existing_instance/setup-closed" ]; then
    docker compose --env-file "$chrono_env" -f "$chrono_root/deploy/laravel/compose.yaml" run --rm --entrypoint php operator /opt/chrono/deploy/laravel/rebind-device.php "/var/lib/chrono-laravel/$chrono_existing_instance" --offline
fi
docker compose --env-file "$chrono_env" -f "$chrono_root/compose.yaml" up -d --wait --wait-timeout 90
# Private compiled views survive container replacement; source mtimes alone are insufficient.
docker compose --env-file "$chrono_env" -f "$chrono_root/compose.yaml" exec -T web php artisan view:clear
chrono_pointer="$(mktemp -- "$chrono_root/.chrono-data-dir.XXXXXXXX")"
printf '%s\n' "$chrono_data" > "$chrono_pointer"
mv -fT -- "$chrono_pointer" "$chrono_root/.chrono-data-dir"
sed -n 's/^CHRONO_LARAVEL_ORIGIN=/Open: /p' "$chrono_env"
