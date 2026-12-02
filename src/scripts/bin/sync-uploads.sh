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

SOURCE_ENV="$7"
SOURCE_URL="$8"
SOURCE_PATH="${9}"
SOURCE_SSH_HOST="${10:-""}"
SOURCE_SSH_PORT="${11:-""}"
SOURCE_SSH_KEY="${12:-""}"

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
    # Ensure uploads directory exists on destination
    ssh -i "${DEST_SSH_KEY}" -p "${DEST_SSH_PORT}" "${DEST_SSH_HOST}" -o StrictHostKeyChecking=no \
        "[ -d '${DEST_PATH}/wp-content/uploads' ] || { \
            echo 'Destination uploads directory does not exist. Creating...'; \
            mkdir -p '${DEST_PATH}/wp-content/uploads' || {
                echo 'Error: Failed to create destination uploads directory.'; \
                exit 1; \
            }; \
        }" || { \
        echo "Error: Failed to ensure destination uploads directory on ${DEST_ENV}"; \
        exit 1; \
    }

    rsync -avz \
        -e "ssh -i ${DEST_SSH_KEY} -p ${DEST_SSH_PORT} -o StrictHostKeyChecking=no" \
        "${SOURCE_PATH}/wp-content/uploads/" \
        "${DEST_SSH_HOST}:${DEST_PATH}/wp-content/uploads/" \
            --delete

# ---------------------------------------------------------------------
# Sync Operation - From Remote to Local
# ---------------------------------------------------------------------
elif [ "$DEST_ENV" = 'local_dev' ]; then
    mkdir -p "${DEST_PATH}/wp-content/uploads"

    rsync -avz \
        -e "ssh -i ${SOURCE_SSH_KEY} -p ${SOURCE_SSH_PORT} -o StrictHostKeyChecking=no" \
        "${SOURCE_SSH_HOST}:${SOURCE_PATH}/wp-content/uploads/" \
        "${DEST_PATH}/wp-content/uploads/" \
        --delete

fi
