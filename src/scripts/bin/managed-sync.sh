#!/bin/bash
set -euo pipefail

# Managed sync script for handling database, theme, files, plugins, and uploads operations

payload=$(jq -nr --arg data "$1" '$data | @base64d | fromjson')
operation="$2"
source_path=$(jq -r '.source.path' <<< "$payload")
source_host=$(jq -r '.source.ssh.host' <<< "$payload")
source_port=$(jq -r '.source.ssh.port' <<< "$payload")
source_key=$(jq -r '.source.ssh.key' <<< "$payload")
source_known=$(jq -r '.source.ssh.known_hosts' <<< "$payload")
source_ssh=(ssh -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=$source_known" -o GlobalKnownHostsFile=/dev/null -i "$source_key" -p "$source_port" "$source_host")

if [ "$operation" = connect ]; then
    exec "${source_ssh[@]}" -t "cd '$source_path' && exec \"\$SHELL\" --login"
fi

dest_path=$(jq -r '.destination.path' <<< "$payload")
dest_host=$(jq -r '.destination.ssh.host' <<< "$payload")
dest_port=$(jq -r '.destination.ssh.port' <<< "$payload")
dest_key=$(jq -r '.destination.ssh.key' <<< "$payload")
dest_known=$(jq -r '.destination.ssh.known_hosts' <<< "$payload")
dest_ssh=(ssh -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o "UserKnownHostsFile=$dest_known" -o GlobalKnownHostsFile=/dev/null -i "$dest_key" -p "$dest_port" "$dest_host")

if [ "$operation" = db ]; then
    tables=()
    while IFS= read -r table; do
        [ -n "$table" ] && tables+=("$table")
    done < <(jq -r '.policy.tables[]' <<< "$payload")
    if [ "${#tables[@]}" -gt 0 ]; then
        source_prefix=$("${source_ssh[@]}" "wp db prefix --path='$source_path' --skip-themes --skip-plugins")
        dest_prefix=$("${dest_ssh[@]}" "wp db prefix --path='$dest_path' --skip-themes --skip-plugins")
        [[ "$source_prefix" =~ ^[A-Za-z0-9_]+$ && "$dest_prefix" =~ ^[A-Za-z0-9_]+$ ]] || { echo "Invalid database prefix." >&2; exit 1; }
        source_tables=()
        dest_tables=()
        for table in "${tables[@]}"; do
            source_tables+=("${source_prefix}${table}")
            dest_tables+=("${dest_prefix}${table}")
        done
        joined=$(IFS=,; echo "${source_tables[*]}")
        drop=''
        [ "$(jq -r '.flags.drop_tables' <<< "$payload")" = true ] && drop='--add-drop-table'
        work=$(mktemp -d)
        trap 'rm -rf "$work"' EXIT
        "${source_ssh[@]}" "wp db export - --path='$source_path' --skip-themes --skip-plugins --tables='$joined' $drop" \
            | sed "s/\`$source_prefix/\`$dest_prefix/g" > "$work/export.sql"
        [ -s "$work/export.sql" ] || { echo "Database export is empty." >&2; exit 1; }
        "${dest_ssh[@]}" "wp db import - --path='$dest_path' --skip-themes --skip-plugins" < "$work/export.sql"
        if [ "$(jq -r '.flags.search_replace' <<< "$payload")" = true ]; then
            source_url=$(jq -r '.source.url' <<< "$payload")
            dest_url=$(jq -r '.destination.url' <<< "$payload")
            table_args=$(printf " '%s'" "${dest_tables[@]}")
            "${dest_ssh[@]}" "wp search-replace '$source_url' '$dest_url'$table_args --path='$dest_path' --skip-themes --skip-plugins --quiet"
        fi
    fi
    while IFS= read -r option; do
        [ -z "$option" ] && continue
        "${source_ssh[@]}" "wp option get '$option' --format=json --path='$source_path' --skip-themes --skip-plugins" \
            | "${dest_ssh[@]}" "wp option update '$option' --format=json --path='$dest_path' --skip-themes --skip-plugins"
    done < <(jq -r '.policy.options[]' <<< "$payload")
    while IFS= read -r option; do
        [ -z "$option" ] && continue
        jq -c --arg key "$option" '.destination.options[$key]' <<< "$payload" \
            | "${dest_ssh[@]}" "wp option update '$option' --format=json --path='$dest_path' --skip-themes --skip-plugins"
    done < <(jq -r '.destination.options // {} | keys[]' <<< "$payload")
    exit 0
fi

case "$operation" in
    theme)
        slug=$(jq -r '.flags.theme_slug' <<< "$payload")
        [[ "$slug" =~ ^[A-Za-z0-9][A-Za-z0-9_-]*$ ]] || { echo "Invalid theme slug." >&2; exit 1; }
        relative="wp-content/themes/$slug"
        ;;
    files) relative='wp-content' ;;
    plugins) relative='wp-content/plugins' ;;
    uploads) relative='wp-content/uploads' ;;
    *) echo "Invalid managed operation." >&2; exit 1 ;;
esac

rules=(--exclude='/.env' --exclude='/config/environments.php' --exclude='/.devcontainer/' --exclude='/.git/')
if [ "$operation" = files ]; then
    rules+=(--exclude='/themes/' --exclude='/plugins/' --exclude='/uploads/')
fi
while IFS= read -r pattern; do
    [ -z "$pattern" ] && continue
    if [ "$operation" = plugins ]; then
        rules+=("--exclude=/$pattern/***")
    else
        rules+=("--exclude=$pattern")
    fi
done < <(jq -r --arg operation "$operation" '.policy[$operation] | if type == "object" then .exclude[] else empty end' <<< "$payload")

include_count=$(jq -r --arg operation "$operation" '.policy[$operation] | if type == "object" then (.include | length) else 0 end' <<< "$payload")
if [ "$include_count" -gt 0 ]; then
    if [ "$operation" != plugins ]; then
        rules+=(--include='*/')
    fi
    while IFS= read -r pattern; do
        if [ "$operation" = plugins ]; then
            rules+=("--include=/$pattern/" "--include=/$pattern/***")
        else
            rules+=("--include=$pattern")
        fi
    done < <(jq -r --arg operation "$operation" '.policy[$operation].include[]' <<< "$payload")
    rules+=(--exclude='*')
fi

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
source_transport="ssh -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$source_known -o GlobalKnownHostsFile=/dev/null -i $source_key -p $source_port"
dest_transport="ssh -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$dest_known -o GlobalKnownHostsFile=/dev/null -i $dest_key -p $dest_port"
rsync -az --no-links "${rules[@]}" -e "$source_transport" "$source_host:$source_path/$relative/" "$work/"
if [ -z "$(find "$work" -type f -print -quit)" ]; then
    echo "Managed $operation selection matched no files; refusing to write to the destination." >&2
    exit 1
fi
"${dest_ssh[@]}" "mkdir -p '$dest_path/$relative'"
rsync -az --no-links "${rules[@]}" -e "$dest_transport" "$work/" "$dest_host:$dest_path/$relative/"

if [ "$operation" = theme ]; then
    if [ "$(jq -r '.flags.composer_update' <<< "$payload")" = true ]; then
        "${dest_ssh[@]}" "cd '$dest_path/$relative' && composer update"
    fi
    "${dest_ssh[@]}" "wp theme activate '$slug' --path='$dest_path'"
elif [ "$operation" = plugins ] && [ "$(jq -r '.flags.activate_plugins' <<< "$payload")" = true ]; then
    if [ "$include_count" -gt 0 ]; then
        while IFS= read -r plugin; do
            "${dest_ssh[@]}" "wp plugin activate '$plugin' --path='$dest_path'"
        done < <(jq -r '.policy.plugins as $p | $p.include[] | select(. as $slug | ($p.exclude | index($slug)) == null)' <<< "$payload")
    elif [ "$(jq -r '.policy.plugins | if type == "object" then (.exclude | length) else 0 end' <<< "$payload")" -eq 0 ]; then
        "${dest_ssh[@]}" "wp plugin activate --all --path='$dest_path'"
    else
        echo "Plugin activation skipped because the policy excludes plugins."
    fi
fi
