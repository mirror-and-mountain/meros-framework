#!/bin/bash
set -e

# ---------------------------------------------------------------------
# Parameters
# ---------------------------------------------------------------------
THEME_SLUG="$1"
DEST_ENV="$2"
DEST_URL="$3"
DEST_PATH="$4"
DEST_SSH_HOST="$5"
DEST_SSH_PORT="$6"
DEST_SSH_KEY="$7"

SOURCE_ENV="$8"
SOURCE_URL="$9"
SOURCE_PATH="${10}"
SOURCE_SSH_HOST="${11:-""}"
SOURCE_SSH_PORT="${12:-""}"
SOURCE_SSH_KEY="${13:-""}"

COMPOSER_UPDATE="${14:-"FALSE"}"

if [ "$SOURCE_ENV" != 'local_dev' ] || [ -z "$DEST_ENV" ] || [ "$DEST_ENV" = 'local_dev' ] || [ "$DEST_ENV" = 'local' ]; then
    echo "Theme sync requires a local source and a remote destination." >&2
    exit 1
fi

PHPUNIT_EXCLUDES=(
    --exclude='/tests/'
    --exclude='/tools/testing/'
    --exclude='/vendor/mirror-and-mountain/**/tests/'
    --exclude='.phpunit.cache/'
    --exclude='.phpunit.result.cache'
    --exclude='phpunit*.xml*'
)

# ---------------------------------------------------------------------
# Sync Operation - From Local to Remote
# ---------------------------------------------------------------------
if [ "$SOURCE_ENV" = 'local_dev' ]; then
    # Ensure theme directory exists on destination
    ssh -i "${DEST_SSH_KEY}" -p "${DEST_SSH_PORT}" "${DEST_SSH_HOST}" -o StrictHostKeyChecking=no \
        "[ -d '${DEST_PATH}/wp-content/themes/${THEME_SLUG}' ] || { \
            echo 'Destination theme directory does not exist. Creating...'; \
            mkdir -p '${DEST_PATH}/wp-content/themes/${THEME_SLUG}' || { \
                echo 'Error: Failed to create destination theme directory.'; \
                exit 1; \
            }; \
        }" || { \
        echo "Error: Failed to ensure destination theme directory on ${DEST_ENV}"; \
        exit 1; \
    }

    # Clear laravel caches
    wp meros:views clear --path="${SOURCE_PATH}" --quiet || true
    wp meros:cache clear --path="${SOURCE_PATH}" --quiet || true

    rsync -avz \
        -e "ssh -i ${DEST_SSH_KEY} -p ${DEST_SSH_PORT} -o StrictHostKeyChecking=no" \
        "${SOURCE_PATH}/wp-content/themes/${THEME_SLUG}/" \
        "${DEST_SSH_HOST}:${DEST_PATH}/wp-content/themes/${THEME_SLUG}/" \
            "${PHPUNIT_EXCLUDES[@]}" \
            --exclude='/.devcontainer/' \
            --exclude='/.git/' \
            --exclude='/.vscode/' \
            --exclude='/node_modules/' \
            --exclude='/.DS_Store' \
            --exclude='/.gitattributes' \
            --exclude='/.gitignore' \
            --exclude='/package.json' \
            --exclude='/package-lock.json' \
            --exclude='/webpack.assets.config.js' \
            --exclude='/config/environments.php' \
            --exclude='/storage/logs/laravel.log' \
            --exclude='/vendor/mirror-and-mountain/.DS_Store' \
            --exclude='/vendor/mirror-and-mountain/**/.DS_Store' \
            --exclude='/vendor/mirror-and-mountain/**/.git/' \
            --exclude='/vendor/mirror-and-mountain/**/.gitattributes' \
            --exclude='/vendor/mirror-and-mountain/**/.gitignore' \
            --exclude='/vendor/mirror-and-mountain/**/package.json' \
            --exclude='/vendor/mirror-and-mountain/**/package-lock.json' \
            --exclude='/vendor/mirror-and-mountain/**/node_modules/' \
            --exclude='/vendor/mirror-and-mountain/**/webpack.assets.config.js' \
            --exclude='/vendor/mirror-and-mountain/meros-framework/src/scripts/EnvironmentCommands.php' \
            --exclude='/vendor/mirror-and-mountain/meros-framework/src/scripts/EnvironmentManager.php' \
            --exclude='/vendor/mirror-and-mountain/meros-framework/src/scripts/bin/' \
            --delete \
            --delete-excluded

    if [ "$COMPOSER_UPDATE" = 'TRUE' ]; then
        echo "Updating Composer dependencies for theme '${THEME_SLUG}' on destination..."
        ssh -i "${DEST_SSH_KEY}" -p "${DEST_SSH_PORT}" "${DEST_SSH_HOST}" -o StrictHostKeyChecking=no \
            "rm -rf '${DEST_PATH}/wp-content/themes/${THEME_SLUG}/vendor' && \
            cd '${DEST_PATH}/wp-content/themes/${THEME_SLUG}' && \
            composer update"
    fi

    echo "Activating theme '${THEME_SLUG}' on destination..."
    ssh -i "${DEST_SSH_KEY}" -p "${DEST_SSH_PORT}" "${DEST_SSH_HOST}" -o StrictHostKeyChecking=no \
        "wp theme activate '${THEME_SLUG}' --url='${DEST_URL}' --path='${DEST_PATH}' --quiet"
    
fi
