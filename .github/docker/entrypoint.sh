#!/bin/sh
set -e

# Persistent path in the storage volume
ENV_STORAGE_DIR="/var/www/html/storage/app/config"
ENV_STORAGE_FILE="${ENV_STORAGE_DIR}/.env"
ENV_EXAMPLE="/var/www/html/.env.example"
# Link path in the app root
ENV_ROOT_LINK="/var/www/html/.env"

# Built-in defaults snapshot baked into the image
DEFAULTS_DIR="/opt/billmora-defaults"
DEFAULTS_MANIFEST_SRC="${DEFAULTS_DIR}/.manifest"
DEFAULTS_MANIFEST_DST="${ENV_STORAGE_DIR}/.defaults-manifest"

sync_dir_children() {
    src_root="$1"
    dst_root="$2"

    [ -d "${src_root}" ] || return 0
    mkdir -p "${dst_root}"

    for group_dir in "${src_root}"/*; do
        [ -d "${group_dir}" ] || continue
        group_name="$(basename "${group_dir}")"
        mkdir -p "${dst_root}/${group_name}"

        for item_dir in "${group_dir}"/*; do
            [ -d "${item_dir}" ] || continue
            item_name="$(basename "${item_dir}")"
            target="${dst_root}/${group_name}/${item_name}"
            rm -rf "${target}"
            cp -a "${item_dir}" "${target}"
            chown -R www-data:www-data "${target}"
        done
    done
}

# 1. Ensure the persistent storage directory exists and fix volume ownership
mkdir -p "${ENV_STORAGE_DIR}"
chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

# 2. Seed .env from example if it doesn't exist in the persistent storage
if [ ! -f "${ENV_STORAGE_FILE}" ]; then
    if [ -f "${ENV_EXAMPLE}" ]; then
        cp "${ENV_EXAMPLE}" "${ENV_STORAGE_FILE}"
        echo "[billmora] .env created from .env.example"
    else
        touch "${ENV_STORAGE_FILE}"
        echo "[billmora] empty .env created"
    fi
fi

# 3. Ensure proper permissions for the original file
chown www-data:www-data "${ENV_STORAGE_FILE}"
chmod 664 "${ENV_STORAGE_FILE}"

# 4. Cleanup and Symlink
if [ -d "${ENV_ROOT_LINK}" ]; then
    rm -rf "${ENV_ROOT_LINK}"
    echo "[billmora] cleaned up old .env directory"
fi

ln -sf "${ENV_STORAGE_FILE}" "${ENV_ROOT_LINK}"
chown -h www-data:www-data "${ENV_ROOT_LINK}"
echo "[billmora] .env symlinked to storage successfully"

# 5. Refresh built-in plugins & themes when the image changes (custom add-ons stay untouched)
if [ "${BILLMORA_SYNC_DEFAULTS:-${AUTORUN_ENABLED:-true}}" = "true" ] && [ -d "${DEFAULTS_DIR}" ]; then
    image_manifest=""
    volume_manifest=""
    [ -f "${DEFAULTS_MANIFEST_SRC}" ] && image_manifest="$(cat "${DEFAULTS_MANIFEST_SRC}")"
    [ -f "${DEFAULTS_MANIFEST_DST}" ] && volume_manifest="$(cat "${DEFAULTS_MANIFEST_DST}")"

    if [ -n "${image_manifest}" ] && [ "${image_manifest}" != "${volume_manifest}" ]; then
        echo "[billmora] syncing built-in plugins and themes from image..."
        sync_dir_children "${DEFAULTS_DIR}/plugin" "/var/www/html/plugin"
        sync_dir_children "${DEFAULTS_DIR}/resources/themes" "/var/www/html/resources/themes"
        sync_dir_children "${DEFAULTS_DIR}/public/themes" "/var/www/html/public/themes"
        rm -f /var/www/html/storage/framework/views/*.php
        printf '%s\n' "${image_manifest}" > "${DEFAULTS_MANIFEST_DST}"
        chown www-data:www-data "${DEFAULTS_MANIFEST_DST}"
        echo "[billmora] built-in plugins and themes synced"
    fi
fi
