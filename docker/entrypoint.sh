#!/bin/bash
set -euo pipefail

PUID="${PUID:-33}"
PGID="${PGID:-33}"
WORK_DIR="/tmp/svopt-work"
VAAPI_DEVICE="${VAAPI_DEVICE:-/dev/dri/renderD128}"

log_info() {
    echo "[$(date -u '+%Y-%m-%dT%H:%M:%SZ')] [INFO] [entrypoint] $*"
}

log_warn() {
    echo "[$(date -u '+%Y-%m-%dT%H:%M:%SZ')] [WARN] [entrypoint] $*" >&2
}

collect_mounted_uploads_dirs() {
    local var_name=""
    local site_dir=""
    for var_name in "${!WP_SITE_@}"; do
        case "$var_name" in
            WP_SITE_*_UPLOADS_DIR)
                site_dir="${!var_name}"
                if [ -n "$site_dir" ] && [ -d "$site_dir" ]; then
                    printf '%s\n' "$site_dir"
                fi
                ;;
        esac
    done
}

if [ "$(id -u)" -eq 0 ]; then
    # Ensure target group exists for PGID
    if ! getent group "$PGID" >/dev/null 2>&1; then
        groupadd -g "$PGID" svopt
    fi

    # Ensure svopt user exists with PUID:PGID
    if id -u svopt >/dev/null 2>&1; then
        usermod -o -u "$PUID" -g "$PGID" svopt >/dev/null 2>&1 || true
    elif getent passwd "$PUID" >/dev/null 2>&1; then
        EXISTING_USER="$(getent passwd "$PUID" | cut -d: -f1)"
        log_info "Using existing user $EXISTING_USER ($PUID:$PGID)"
        usermod -g "$PGID" "$EXISTING_USER" >/dev/null 2>&1 || true
    else
        useradd -o -u "$PUID" -g "$PGID" -M -s /bin/bash svopt
    fi

    RUN_USER="svopt"
    if ! id -u svopt >/dev/null 2>&1 && getent passwd "$PUID" >/dev/null 2>&1; then
        RUN_USER="$(getent passwd "$PUID" | cut -d: -f1)"
    fi

    # Grant access to VAAPI render node group without requiring privileged mode
    if [ -e "$VAAPI_DEVICE" ]; then
        DRI_GID="$(stat -c '%g' "$VAAPI_DEVICE" 2>/dev/null || true)"
        if [ -n "$DRI_GID" ] && [ "$DRI_GID" != "0" ]; then
            if getent group "$DRI_GID" >/dev/null 2>&1; then
                DRI_GROUP="$(getent group "$DRI_GID" | cut -d: -f1)"
            else
                DRI_GROUP="svopt-render"
                groupadd -g "$DRI_GID" "$DRI_GROUP" >/dev/null 2>&1 || true
            fi
            if [ -n "${DRI_GROUP:-}" ]; then
                usermod -aG "$DRI_GROUP" "$RUN_USER" >/dev/null 2>&1 || true
                log_info "Added $RUN_USER to device group $DRI_GROUP (GID $DRI_GID) for $VAAPI_DEVICE"
            fi
        fi
    fi

    if [ ! -d "$WORK_DIR" ]; then
        mkdir -p "$WORK_DIR"
    fi
    if ! gosu "$RUN_USER" test -w "$WORK_DIR"; then
        chown "$PUID:$PGID" "$WORK_DIR" || true
    fi
    if ! gosu "$RUN_USER" test -w "$WORK_DIR"; then
        log_warn "WORK_DIR $WORK_DIR is not writable by UID=$PUID GID=$PGID; check permissions."
    fi

    # Only check permissions for configured WP_SITE_*_UPLOADS_DIR paths that are mounted; never create missing mounts.
    while IFS= read -r site_dir; do
        [ -n "$site_dir" ] || continue
        if ! gosu "$RUN_USER" test -w "$site_dir"; then
            log_info "$site_dir is not writable by $RUN_USER ($PUID:$PGID); adjusting directory ownership..."
            chown "$PUID:$PGID" "$site_dir" || true
        fi

        if ! gosu "$RUN_USER" test -w "$site_dir"; then
            log_warn "$site_dir is still not writable by UID=$PUID GID=$PGID; check host/volume permissions."
        fi
    done < <(collect_mounted_uploads_dirs)

    log_info "Dropping privileges to $RUN_USER ($PUID:$PGID)"
    if [ $# -eq 0 ] || [ "$1" = "/usr/local/bin/watch-videos.sh" ]; then
        exec gosu "$RUN_USER" python3 /usr/local/bin/remote-worker.py
    fi
    exec gosu "$RUN_USER" "$@"
else
    log_info "Running as non-root UID=$(id -u) GID=$(id -g)"
    if [ ! -d "$WORK_DIR" ]; then
        mkdir -p "$WORK_DIR" || true
    fi
    if [ ! -w "$WORK_DIR" ]; then
        log_warn "WORK_DIR $WORK_DIR is not writable by UID=$(id -u) GID=$(id -g)."
    fi
    while IFS= read -r site_dir; do
        [ -n "$site_dir" ] || continue
        if [ ! -w "$site_dir" ]; then
            log_warn "$site_dir is not writable by UID=$(id -u) GID=$(id -g)."
        fi
    done < <(collect_mounted_uploads_dirs)
    if [ $# -eq 0 ] || [ "$1" = "/usr/local/bin/watch-videos.sh" ]; then
        exec python3 /usr/local/bin/remote-worker.py
    fi
    exec "$@"
fi
