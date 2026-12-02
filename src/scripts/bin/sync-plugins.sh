#!/bin/bash
set -e

# ---------------------------------------------------------------------
# Parameters
# ---------------------------------------------------------------------
DEST_ENV="$1"
DEST_URL="$2"
DEST_PATH="$3"
DEST_SSH_HOST="$4"
DEST_SSH_PORT="$5"
DEST_SSH_KEY="$6"

PLUGINS="$7"

SOURCE_ENV="$8"
SOURCE_URL="$9"
SOURCE_PATH="${10}"
SOURCE_SSH_HOST="${11:-""}"
SOURCE_SSH_PORT="${12:-""}"
SOURCE_SSH_KEY="${13:-""}"

ACTIVATE_PLUGINS="${14:-"true"}"

if [ -z "$SOURCE_ENV" ] || [ -z "$DEST_ENV" ] || [ "$SOURCE_ENV" = 'local' ] || [ "$DEST_ENV" = 'local' ] || \
    { [ "$SOURCE_ENV" = 'local_dev' ] && [ "$DEST_ENV" = 'local_dev' ]; } || \
    { [ "$SOURCE_ENV" != 'local_dev' ] && [ "$DEST_ENV" != 'local_dev' ]; }; then
    echo "Sync requires exactly one local and one remote environment." >&2
    exit 1
fi

# ---------------------------------------------------------------------
# Sync Operation - From Local to Remote
# ---------------------------------------------------------------------
if [ "$SOURCE_ENV" = 'local_dev' ]; then
    # Ensure plugins directory exists on destination
    ssh -i "${DEST_SSH_KEY}" -p "${DEST_SSH_PORT}" "${DEST_SSH_HOST}" -o StrictHostKeyChecking=no \
        "[ -d '${DEST_PATH}/wp-content/plugins' ] || { \
            echo 'Destination plugin directory does not exist. Creating...'; \
            mkdir -p '${DEST_PATH}/wp-content/plugins' || { \
                echo 'Error: Failed to create destination plugin directory.'; \
                exit 1; \
            }; \
        }" || { \
        echo "Error: Failed to ensure destination plugin directory on ${DEST_ENV}"; \
        exit 1; \
    }

    if [ "$PLUGINS" = "all" ]; then
        rsync -avz \
            -e "ssh -i ${DEST_SSH_KEY} -p ${DEST_SSH_PORT} -o StrictHostKeyChecking=no" \
            "${SOURCE_PATH}/wp-content/plugins/" \
            "${DEST_SSH_HOST}:${DEST_PATH}/wp-content/plugins/" \
            --delete
    else
        IFS=',' read -ra PLUGINS_ARRAY <<< "$PLUGINS"
        for plugin in "${PLUGINS_ARRAY[@]}"; do
            plugin=$(echo "$plugin" | xargs)  # trim whitespace
            rsync -avz \
                -e "ssh -i ${DEST_SSH_KEY} -p ${DEST_SSH_PORT} -o StrictHostKeyChecking=no" \
                "${SOURCE_PATH}/wp-content/plugins/${plugin}/" \
                "${DEST_SSH_HOST}:${DEST_PATH}/wp-content/plugins/${plugin}/" \
                --delete
        done
    fi

    echo "Activating plugins on destination..."
    if [ "$ACTIVATE_PLUGINS" = "true" ]; then
        if [ "$PLUGINS" = "all" ]; then
            ssh -i "${DEST_SSH_KEY}" -p "${DEST_SSH_PORT}" "${DEST_SSH_HOST}" -o StrictHostKeyChecking=no \
                "wp plugin activate --all --path='${DEST_PATH}'"
        else
            IFS=',' read -ra PLUGINS <<< "$PLUGINS"
            for plugin in "${PLUGINS[@]}"; do
                ssh -i "${DEST_SSH_KEY}" -p "${DEST_SSH_PORT}" "${DEST_SSH_HOST}" -o StrictHostKeyChecking=no \
                    "wp plugin activate '$plugin' --path='${DEST_PATH}'"
            done
        fi
    fi

# ---------------------------------------------------------------------
# Sync Operation - From Remote to Local
# ---------------------------------------------------------------------
elif [ "$DEST_ENV" = 'local_dev' ]; then
    mkdir -p "${DEST_PATH}/wp-content/plugins"

    if [ "$PLUGINS" = "all" ]; then
        rsync -avz \
            -e "ssh -i ${SOURCE_SSH_KEY} -p ${SOURCE_SSH_PORT} -o StrictHostKeyChecking=no" \
            "${SOURCE_SSH_HOST}:${SOURCE_PATH}/wp-content/plugins/" \
            "${DEST_PATH}/wp-content/plugins/" \
            --delete
    else
        IFS=',' read -ra PLUGINS_ARRAY <<< "$PLUGINS"
        for plugin in "${PLUGINS_ARRAY[@]}"; do
            plugin=$(echo "$plugin" | xargs)  # trim whitespace
            mkdir -p "${DEST_PATH}/wp-content/plugins/${plugin}"
            rsync -avz \
                -e "ssh -i ${SOURCE_SSH_KEY} -p ${SOURCE_SSH_PORT} -o StrictHostKeyChecking=no" \
                "${SOURCE_SSH_HOST}:${SOURCE_PATH}/wp-content/plugins/${plugin}/" \
                "${DEST_PATH}/wp-content/plugins/${plugin}/" \
                --delete
        done
    fi

    echo "Activating plugins on destination..."
    if [ "$ACTIVATE_PLUGINS" = "true" ]; then
        if [ "$PLUGINS" = "all" ]; then
            wp plugin activate --all --path="${DEST_PATH}"
        else
            IFS=',' read -ra PLUGINS_ARRAY <<< "$PLUGINS"
            for plugin in "${PLUGINS_ARRAY[@]}"; do
                plugin=$(echo "$plugin" | xargs)  # trim whitespace
                wp plugin activate "$plugin" --path="${DEST_PATH}"
            done
        fi
    fi

fi
