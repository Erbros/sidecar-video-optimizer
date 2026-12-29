#!/bin/bash
set -u

UPLOADS_DIR="${UPLOADS_DIR:-/uploads}"
STATE_DIR="${STATE_DIR:-${UPLOADS_DIR}/.svopt}"
CONFIG_FILE="${CONFIG_FILE:-${STATE_DIR}/config.json}"
QUEUE_FILE="${QUEUE_FILE:-${STATE_DIR}/queue}"
PROCESSED_LOG="${PROCESSED_LOG:-${STATE_DIR}/processed.log}"
STATUS_FILE="${STATUS_FILE:-${STATE_DIR}/status.json}"
SCAN_TRIGGER_FILE="${SCAN_TRIGGER_FILE:-${STATE_DIR}/scan}"
SETTLE_SECONDS="${SETTLE_SECONDS:-2}"

VAAPI_DEVICE="${VAAPI_DEVICE:-/dev/dri/renderD128}"
ENABLE_VAAPI="${ENABLE_VAAPI:-true}"
ENABLE_NVENC="${ENABLE_NVENC:-auto}"
CPU_CORES="${CPU_CORES:-}"
NICE_LEVEL="${NICE_LEVEL:-19}"
LOG_LEVEL="${LOG_LEVEL:-info}"

# Internal container constants and built-in fallbacks when config.json is absent.
# WordPress Settings -> Sidecar Video Optimizer manages all transcode/format/poster/scan options.
HEARTBEAT_INTERVAL=15
NVENC_PRESET="p4"
VAAPI_STALL_SECONDS=30
DEFAULT_MAX_WIDTH=1920
DEFAULT_MAX_HEIGHT=1080
DEFAULT_MAX_BITRATE=6000000
DEFAULT_TRANSCODE_MAX_BITRATE=6000000
DEFAULT_CRF=23
DEFAULT_VAAPI_QP=24
DEFAULT_AUDIO_BITRATE="128k"
DEFAULT_MAX_FPS=0
DEFAULT_ENCODE_PRESET="balanced"
DEFAULT_REMOVE_AUDIO="false"
DEFAULT_ALLOWED_EXTENSIONS="mp4,mov,m4v,webm,mkv,avi,3gp,3g2,wmv,ogv,mpg,mpeg,flv"
DEFAULT_GENERATE_POSTER="true"
DEFAULT_POSTER_POSITION_PERCENT=25
DEFAULT_SCAN_EXISTING_ON_START="false"

# Normalize UPLOADS_DIR without trailing slash (except root "/")
if [ "$UPLOADS_DIR" != "/" ]; then
    UPLOADS_DIR="${UPLOADS_DIR%/}"
fi

ACTIVE_TMP_FILES=()
WATCHER_STARTED_AT=""
HEARTBEAT_PID=""
IS_SCANNING="false"
LAST_COMPLETED_FILE=""
LAST_COMPLETED_STATUS=""
LAST_COMPLETED_AT="0"
LAST_ERROR=""
VAAPI_AVAILABLE="false"
VAAPI_VENDOR="unknown"
VAAPI_DRIVER_LINE=""
VAAPI_RC_MODE=""
VAAPI_DRIVER_MODE=""
NVENC_AVAILABLE="false"
NVENC_PROBED="false"
HW_ACCEL_LABEL="CPU libx264"
CONFIG_LAST_SIG=""

log_msg() {
    local level="$1"
    shift
    if [ "$level" = "DEBUG" ] && [ "$LOG_LEVEL" != "debug" ]; then
        return 0
    fi
    echo "[$(date -u '+%Y-%m-%dT%H:%M:%SZ')] [$level] $*"
}

to_lower() {
    printf '%s' "$1" | tr '[:upper:]' '[:lower:]'
}

trim_ws() {
    printf '%s' "$1" | sed 's/^[[:space:]]*//;s/[[:space:]]*$//'
}

cleanup_tmp() {
    local f
    if [ "${#ACTIVE_TMP_FILES[@]}" -gt 0 ]; then
        for f in "${ACTIVE_TMP_FILES[@]}"; do
            if [ -n "$f" ] && [ -e "$f" ]; then
                rm -f "$f"
            fi
        done
    fi
    ACTIVE_TMP_FILES=()
}

cleanup_orphaned_tmp_files() {
    local removed=0
    local orphan
    while IFS= read -r -d '' orphan; do
        if rm -f "$orphan" 2>/dev/null; then
            removed=$(( removed + 1 ))
        fi
    done < <(find "$UPLOADS_DIR" -type f \( -name '*.svopt.tmp' -o -name '*.svopt.tmp.remux' -o -name '*.wpvo.tmp' \) -print0 2>/dev/null)
    if [ "$removed" -gt 0 ]; then
        log_msg "INFO" "Removed ${removed} orphaned temporary file(s) from $UPLOADS_DIR"
    fi
}

stop_heartbeat() {
    if [ -n "${HEARTBEAT_PID:-}" ]; then
        kill "$HEARTBEAT_PID" 2>/dev/null || true
        wait "$HEARTBEAT_PID" 2>/dev/null || true
        HEARTBEAT_PID=""
    fi
}

start_heartbeat() {
    stop_heartbeat
    (
        while sleep "$HEARTBEAT_INTERVAL"; do
            if [ -f "$STATUS_FILE" ]; then
                touch "$STATUS_FILE" 2>/dev/null || true
            fi
        done
    ) &
    HEARTBEAT_PID="$!"
}

detect_vaapi_vendor() {
    if [ "$VAAPI_AVAILABLE" != "true" ]; then
        VAAPI_VENDOR="unknown"
        return 0
    fi
    if [ -n "$VAAPI_DRIVER_LINE" ]; then
        return 0
    fi
    if ! command -v vainfo >/dev/null 2>&1; then
        VAAPI_VENDOR="generic"
        return 0
    fi

    local vainfo_out driver_line driver_lower
    if command -v timeout >/dev/null 2>&1; then
        vainfo_out="$(timeout 5 vainfo --display drm --device "$VAAPI_DEVICE" 2>&1 || true)"
    else
        vainfo_out="$(vainfo --display drm --device "$VAAPI_DEVICE" 2>&1 || true)"
    fi

    driver_line="$(printf '%s\n' "$vainfo_out" | grep -i "Driver version:" | head -n 1 | sed 's/^[[:space:]]*//')"
    VAAPI_DRIVER_LINE="$driver_line"
    driver_lower="$(to_lower "$driver_line")"

    case "$driver_lower" in
        *intel*|*ihd*|*i965*)
            VAAPI_VENDOR="intel"
            ;;
        *amd*|*radeon*|*"mesa gallium"*)
            VAAPI_VENDOR="amd"
            ;;
        "")
            VAAPI_VENDOR="generic"
            ;;
        *)
            VAAPI_VENDOR="generic"
            ;;
    esac
}

detect_vaapi_available() {
    if [ "$ENABLE_VAAPI" = "true" ] && [ -r "$VAAPI_DEVICE" ] && [ -w "$VAAPI_DEVICE" ]; then
        VAAPI_AVAILABLE="true"
        detect_vaapi_vendor
    else
        VAAPI_AVAILABLE="false"
        VAAPI_VENDOR="unknown"
    fi
}

detect_nvenc_available() {
    local force_mode
    force_mode="$(to_lower "${ENABLE_NVENC:-auto}")"

    if [ "$force_mode" = "false" ] || [ "$force_mode" = "0" ] || [ "$force_mode" = "no" ]; then
        NVENC_AVAILABLE="false"
        NVENC_PROBED="true"
        return 0
    fi

    if [ "$NVENC_PROBED" = "true" ]; then
        return 0
    fi
    NVENC_PROBED="true"
    NVENC_AVAILABLE="false"

    if [ "$force_mode" = "auto" ]; then
        local has_nvidia_hint="false"
        if [ -e /dev/nvidia0 ] || [ -e /dev/nvidiactl ]; then
            has_nvidia_hint="true"
        elif [ -n "${NVIDIA_VISIBLE_DEVICES:-}" ] && [ "${NVIDIA_VISIBLE_DEVICES}" != "none" ] && [ "${NVIDIA_VISIBLE_DEVICES}" != "void" ]; then
            has_nvidia_hint="true"
        fi
        if [ "$has_nvidia_hint" != "true" ]; then
            return 0
        fi
    fi

    if ! ffmpeg -hide_banner -encoders 2>/dev/null | grep -q 'h264_nvenc'; then
        return 0
    fi

    if ffmpeg -nostdin -v error -f lavfi -i "color=c=black:s=256x256:d=0.1:r=10" -frames:v 1 -pix_fmt yuv420p -c:v h264_nvenc -f null - >/dev/null 2>&1; then
        NVENC_AVAILABLE="true"
    fi
}

compute_hw_accel_label() {
    if [ "$NVENC_AVAILABLE" = "true" ]; then
        HW_ACCEL_LABEL="NVIDIA NVENC"
    elif [ "$VAAPI_AVAILABLE" = "true" ]; then
        case "$VAAPI_VENDOR" in
            intel)
                HW_ACCEL_LABEL="Intel VAAPI"
                ;;
            amd)
                HW_ACCEL_LABEL="AMD VAAPI"
                ;;
            *)
                HW_ACCEL_LABEL="VAAPI"
                ;;
        esac
    else
        HW_ACCEL_LABEL="CPU libx264"
    fi
}

write_status() {
    local state="${1:-idle}"
    local current_file="${2:-}"
    local current_codec="${3:-}"
    local now_epoch status_dir tmp_status vaapi_json nvenc_json

    detect_vaapi_available
    detect_nvenc_available
    compute_hw_accel_label
    now_epoch="$(date +%s)"
    status_dir="$(dirname "$STATUS_FILE")"
    mkdir -p "$status_dir" 2>/dev/null || true
    tmp_status="${STATUS_FILE}.svopt.tmp"
    vaapi_json="false"
    [ "$VAAPI_AVAILABLE" = "true" ] && vaapi_json="true"
    nvenc_json="false"
    [ "$NVENC_AVAILABLE" = "true" ] && nvenc_json="true"

    if jq -cn \
        --arg state "$state" \
        --arg current_file "$current_file" \
        --arg current_codec "$current_codec" \
        --argjson vaapi_available "$vaapi_json" \
        --arg vaapi_vendor "$VAAPI_VENDOR" \
        --argjson nvenc_available "$nvenc_json" \
        --arg hw_accel_label "$HW_ACCEL_LABEL" \
        --arg vaapi_device "$VAAPI_DEVICE" \
        --arg cpu_cores "${CPU_CORES:-all}" \
        --argjson started_at "${WATCHER_STARTED_AT:-0}" \
        --argjson updated_at "${now_epoch:-0}" \
        --arg last_completed_file "$LAST_COMPLETED_FILE" \
        --arg last_completed_status "$LAST_COMPLETED_STATUS" \
        --argjson last_completed_at "${LAST_COMPLETED_AT:-0}" \
        --arg last_error "$LAST_ERROR" \
        '{
            state: $state,
            current_file: $current_file,
            current_codec: $current_codec,
            vaapi_available: $vaapi_available,
            vaapi_vendor: $vaapi_vendor,
            nvenc_available: $nvenc_available,
            hw_accel_label: $hw_accel_label,
            vaapi_device: $vaapi_device,
            cpu_cores: $cpu_cores,
            started_at: $started_at,
            updated_at: $updated_at,
            last_completed_file: $last_completed_file,
            last_completed_status: $last_completed_status,
            last_completed_at: $last_completed_at,
            last_error: $last_error
        }' > "$tmp_status" 2>/dev/null; then
        mv -f "$tmp_status" "$STATUS_FILE" 2>/dev/null || rm -f "$tmp_status"
    else
        rm -f "$tmp_status"
    fi
}

handle_signal() {
    log_msg "INFO" "Received termination signal, cleaning up..."
    stop_heartbeat
    pkill -P $$ inotifywait 2>/dev/null || true
    write_status "stopped" "" "" || true
    cleanup_tmp
    exit 0
}

trap handle_signal SIGTERM SIGINT

register_tmp() {
    ACTIVE_TMP_FILES+=("$1")
}

get_file_size() {
    local file="$1"
    if stat -c '%s' -- "$file" >/dev/null 2>&1; then
        stat -c '%s' -- "$file"
    else
        stat -f '%z' -- "$file"
    fi
}

get_file_mtime() {
    local file="$1"
    if stat -c '%Y' -- "$file" >/dev/null 2>&1; then
        stat -c '%Y' -- "$file"
    else
        stat -f '%m' -- "$file"
    fi
}

get_file_sig() {
    local file="$1"
    if stat -c '%i:%s:%Y' -- "$file" >/dev/null 2>&1; then
        stat -c '%i:%s:%Y' -- "$file"
    else
        stat -f '%i:%z:%m' -- "$file"
    fi
}

sanitize_number() {
    local raw="$1"
    local cleaned
    cleaned="$(printf '%s' "$raw" | tr -cd '0-9.-')"
    case "$cleaned" in
        ""|"-"|"."|"-.") printf '0' ;;
        *) printf '%s' "$cleaned" ;;
    esac
}

run_throttled() {
    if [ -n "$CPU_CORES" ] && command -v taskset >/dev/null 2>&1; then
        taskset -c "$CPU_CORES" nice -n "$NICE_LEVEL" "$@"
    elif command -v nice >/dev/null 2>&1; then
        nice -n "$NICE_LEVEL" "$@"
    else
        "$@"
    fi
}

log_vaapi_driver_info() {
    if [ "$NVENC_AVAILABLE" = "true" ]; then
        log_msg "INFO" "NVIDIA NVENC h264_nvenc detected and ready (preset=${NVENC_PRESET})"
    fi

    if [ "$VAAPI_AVAILABLE" != "true" ]; then
        return 0
    fi

    detect_vaapi_vendor
    if [ -n "$VAAPI_DRIVER_LINE" ]; then
        log_msg "INFO" "VAAPI [${VAAPI_VENDOR}] ${VAAPI_DRIVER_LINE} (LIBVA_DRIVER_NAME=${LIBVA_DRIVER_NAME:-auto})"
    fi
}

run_ffmpeg_with_stall_watchdog() {
    local driver_override="$1"
    local stall_secs="$2"
    shift 2

    if ! [ "$stall_secs" -ge 5 ] 2>/dev/null; then
        stall_secs=30
    fi

    local prog_file err_file
    prog_file="$(mktemp /tmp/svopt-ffmpeg-prog.XXXXXX)"
    err_file="$(mktemp /tmp/svopt-ffmpeg-err.XXXXXX)"
    register_tmp "$prog_file"
    register_tmp "$err_file"

    local -a cmd=()
    if [ -n "$CPU_CORES" ] && command -v taskset >/dev/null 2>&1; then
        cmd+=("taskset" "-c" "$CPU_CORES")
    fi
    if command -v nice >/dev/null 2>&1; then
        cmd+=("nice" "-n" "$NICE_LEVEL")
    fi
    cmd+=("ffmpeg" "-progress" "$prog_file" "-nostats" "$@")

    if [ -n "$driver_override" ]; then
        LIBVA_DRIVER_NAME="$driver_override" "${cmd[@]}" 2>"$err_file" &
    else
        "${cmd[@]}" 2>"$err_file" &
    fi
    local ff_pid=$!

    local last_sig=""
    local cur_sig=""
    local stalled_for=0

    while kill -0 "$ff_pid" 2>/dev/null; do
        sleep 1
        if ! kill -0 "$ff_pid" 2>/dev/null; then
            break
        fi
        cur_sig="$(grep -E '^(frame|out_time_us|total_size)=' "$prog_file" 2>/dev/null | tail -n 3 | tr '\n' '|' || true)"
        if [ -n "$cur_sig" ] && [ "$cur_sig" != "$last_sig" ]; then
            last_sig="$cur_sig"
            stalled_for=0
        else
            stalled_for=$(( stalled_for + 1 ))
            if [ "$stalled_for" -ge "$stall_secs" ]; then
                log_msg "INFO" "Hardware encoder unresponsive for ${stall_secs}s (pid=${ff_pid}) — aborting and moving to next strategy"
                kill -TERM "$ff_pid" 2>/dev/null || true
                sleep 2
                if kill -0 "$ff_pid" 2>/dev/null; then
                    kill -KILL "$ff_pid" 2>/dev/null || true
                fi
                wait "$ff_pid" 2>/dev/null || true
                rm -f "$prog_file" "$err_file"
                return 124
            fi
        fi
    done

    local rc=0
    wait "$ff_pid" || rc=$?
    if [ "$rc" -ne 0 ] && [ -s "$err_file" ]; then
        local err_summary
        err_summary="$(tr '\n' ' ' < "$err_file" | sed 's/[[:space:]]\{1,\}/ /g' | cut -c1-240)"
        log_msg "DEBUG" "Hardware encode attempt exited rc=${rc} (harmless if moving to fallback strategy): ${err_summary}"
    fi
    rm -f "$prog_file" "$err_file"
    return "$rc"
}

append_with_lock() {
    local target_file="$1"
    local line="$2"
    local target_dir
    target_dir="$(dirname "$target_file")"
    mkdir -p "$target_dir"

    if command -v flock >/dev/null 2>&1; then
        local lock_file="${target_file}.lock"
        (
            flock -x 200
            printf '%s\n' "$line" >> "$target_file"
        ) 200>"$lock_file"
    else
        printf '%s\n' "$line" >> "$target_file"
    fi
}

record_processed_sig() {
    local rel_path="$1"
    local file_size="$2"
    local file_mtime="${3:-0}"
    local sig="${rel_path}|${file_size}|${file_mtime}"
    touch "$PROCESSED_LOG" 2>/dev/null || true
    if [ -f "$PROCESSED_LOG" ] && grep -Fxq -- "$sig" "$PROCESSED_LOG" 2>/dev/null; then
        return 0
    fi
    append_with_lock "$PROCESSED_LOG" "$sig"
}

is_processed_sig() {
    local rel_path="$1"
    local file_size="$2"
    local file_mtime="${3:-0}"
    local sig="${rel_path}|${file_size}|${file_mtime}"
    [ -f "$PROCESSED_LOG" ] && grep -Fxq -- "$sig" "$PROCESSED_LOG" 2>/dev/null
}

get_rel_path() {
    local abs_path="$1"
    local prefix="${UPLOADS_DIR}/"
    case "$abs_path" in
        "${prefix}"*)
            printf '%s' "${abs_path#"$prefix"}"
            ;;
        *)
            basename "$abs_path"
            ;;
    esac
}

load_config() {
    if [ ! -f "$CONFIG_FILE" ]; then
        if [ "$CONFIG_LAST_SIG" = "missing" ]; then
            return 0
        fi
        CFG_ENABLED="true"
        CFG_MAX_WIDTH="$DEFAULT_MAX_WIDTH"
        CFG_MAX_HEIGHT="$DEFAULT_MAX_HEIGHT"
        CFG_MAX_BITRATE="$DEFAULT_MAX_BITRATE"
        CFG_TRANSCODE_MAX_BITRATE="$DEFAULT_TRANSCODE_MAX_BITRATE"
        CFG_CRF="$DEFAULT_CRF"
        CFG_VAAPI_QP="$DEFAULT_VAAPI_QP"
        CFG_PREFER_VAAPI="$ENABLE_VAAPI"
        CFG_AUDIO_BITRATE="$DEFAULT_AUDIO_BITRATE"
        CFG_MAX_FPS="$DEFAULT_MAX_FPS"
        CFG_ENCODE_PRESET="$DEFAULT_ENCODE_PRESET"
        CFG_REMOVE_AUDIO="$DEFAULT_REMOVE_AUDIO"
        CFG_ALLOWED_EXTENSIONS="$DEFAULT_ALLOWED_EXTENSIONS"
        CFG_GENERATE_POSTER="$DEFAULT_GENERATE_POSTER"
        CFG_POSTER_PERCENT="$DEFAULT_POSTER_POSITION_PERCENT"
        CFG_SCAN_EXISTING_ON_START="$DEFAULT_SCAN_EXISTING_ON_START"
        CONFIG_LAST_SIG="missing"
        return 0
    fi

    local cur_cfg_sig
    cur_cfg_sig="$(get_file_sig "$CONFIG_FILE" 2>/dev/null || true)"
    if [ -n "$cur_cfg_sig" ] && [ "$cur_cfg_sig" = "$CONFIG_LAST_SIG" ]; then
        return 0
    fi

    CFG_ENABLED="true"
    CFG_MAX_WIDTH="$DEFAULT_MAX_WIDTH"
    CFG_MAX_HEIGHT="$DEFAULT_MAX_HEIGHT"
    CFG_MAX_BITRATE="$DEFAULT_MAX_BITRATE"
    CFG_TRANSCODE_MAX_BITRATE="$DEFAULT_TRANSCODE_MAX_BITRATE"
    CFG_CRF="$DEFAULT_CRF"
    CFG_VAAPI_QP="$DEFAULT_VAAPI_QP"
    CFG_PREFER_VAAPI="$ENABLE_VAAPI"
    CFG_AUDIO_BITRATE="$DEFAULT_AUDIO_BITRATE"
    CFG_MAX_FPS="$DEFAULT_MAX_FPS"
    CFG_ENCODE_PRESET="$DEFAULT_ENCODE_PRESET"
    CFG_REMOVE_AUDIO="$DEFAULT_REMOVE_AUDIO"
    CFG_ALLOWED_EXTENSIONS="$DEFAULT_ALLOWED_EXTENSIONS"
    CFG_GENERATE_POSTER="$DEFAULT_GENERATE_POSTER"
    CFG_POSTER_PERCENT="$DEFAULT_POSTER_POSITION_PERCENT"
    CFG_SCAN_EXISTING_ON_START="$DEFAULT_SCAN_EXISTING_ON_START"

    local parsed
    if ! parsed="$(jq -r '
        if type != "object" then error("not object") else
        [
            (if has("enabled") then (.enabled | tostring) else "_UNSET_" end),
            (if (.max_width // null) != null then ((.max_width | tonumber? // 0) | tostring) else "_UNSET_" end),
            (if (.max_height // null) != null then ((.max_height | tonumber? // 0) | tostring) else "_UNSET_" end),
            (if (.max_bitrate // null) != null then ((.max_bitrate | tonumber? // 0) | tostring) else "_UNSET_" end),
            (if (.transcode_max_bitrate // null) != null then ((.transcode_max_bitrate | tonumber? // 0) | tostring) else "_UNSET_" end),
            (if (.crf // null) != null then ((.crf | tonumber? // "_UNSET_") | tostring) else "_UNSET_" end),
            (if (.vaapi_qp // null) != null then ((.vaapi_qp | tonumber? // "_UNSET_") | tostring) else "_UNSET_" end),
            (if has("prefer_vaapi") then (.prefer_vaapi | tostring) else "_UNSET_" end),
            (.audio_bitrate // "_UNSET_"),
            (if has("allowed_extensions") and (.allowed_extensions | type == "array") then (.allowed_extensions | map(tostring | ascii_downcase | gsub("[^a-z0-9]"; "")) | map(select(length > 0)) | unique | join(",")) else "_UNSET_" end),
            (if has("generate_poster") then (.generate_poster | tostring) else "_UNSET_" end),
            (if (.poster_position_percent // null) != null then ((.poster_position_percent | tonumber? // "_UNSET_") | tostring) else "_UNSET_" end),
            (if has("scan_existing_on_start") then (.scan_existing_on_start | tostring) else "_UNSET_" end),
            (if (.max_fps // null) != null then ((.max_fps | tonumber? // 0) | tostring) else "_UNSET_" end),
            (.encode_preset // "_UNSET_"),
            (if has("remove_audio") then (.remove_audio | tostring) else "_UNSET_" end)
        ] | .[]
        end
    ' "$CONFIG_FILE" 2>/dev/null)"; then
        log_msg "WARN" "Invalid JSON in $CONFIG_FILE, using built-in defaults."
        CONFIG_LAST_SIG="$cur_cfg_sig"
        return 0
    fi

    local v_en v_mw v_mh v_mb v_tmb v_crf v_vqp v_vaapi v_ab v_exts v_gp v_pp v_scan_start v_max_fps v_preset v_rm_audio
    {
        IFS= read -r v_en
        IFS= read -r v_mw
        IFS= read -r v_mh
        IFS= read -r v_mb
        IFS= read -r v_tmb
        IFS= read -r v_crf
        IFS= read -r v_vqp
        IFS= read -r v_vaapi
        IFS= read -r v_ab
        IFS= read -r v_exts
        IFS= read -r v_gp
        IFS= read -r v_pp
        IFS= read -r v_scan_start
        IFS= read -r v_max_fps
        IFS= read -r v_preset
        IFS= read -r v_rm_audio
    } <<EOF
$parsed
EOF

    [ "$v_en" != "_UNSET_" ] && [ -n "$v_en" ] && CFG_ENABLED="$v_en"
    [ "$v_mw" != "_UNSET_" ] && [ "$v_mw" -gt 0 ] 2>/dev/null && CFG_MAX_WIDTH="$v_mw"
    [ "$v_mh" != "_UNSET_" ] && [ "$v_mh" -gt 0 ] 2>/dev/null && CFG_MAX_HEIGHT="$v_mh"
    [ "$v_mb" != "_UNSET_" ] && [ "$v_mb" -gt 0 ] 2>/dev/null && CFG_MAX_BITRATE="$v_mb"

    if [ "$v_tmb" != "_UNSET_" ] && [ "$v_tmb" -gt 0 ] 2>/dev/null; then
        CFG_TRANSCODE_MAX_BITRATE="$v_tmb"
    else
        CFG_TRANSCODE_MAX_BITRATE="$CFG_MAX_BITRATE"
    fi

    [ "$v_crf" != "_UNSET_" ] && [ -n "$v_crf" ] && CFG_CRF="$v_crf"
    [ "$v_vqp" != "_UNSET_" ] && [ -n "$v_vqp" ] && CFG_VAAPI_QP="$v_vqp"
    [ "$v_vaapi" != "_UNSET_" ] && [ -n "$v_vaapi" ] && CFG_PREFER_VAAPI="$v_vaapi"
    [ "$v_ab" != "_UNSET_" ] && [ -n "$v_ab" ] && CFG_AUDIO_BITRATE="$v_ab"
    [ "$v_exts" != "_UNSET_" ] && [ -n "$v_exts" ] && CFG_ALLOWED_EXTENSIONS="$v_exts"
    [ "$v_gp" != "_UNSET_" ] && [ -n "$v_gp" ] && CFG_GENERATE_POSTER="$v_gp"
    [ "$v_pp" != "_UNSET_" ] && [ -n "$v_pp" ] && CFG_POSTER_PERCENT="$v_pp"
    [ "$v_scan_start" != "_UNSET_" ] && [ -n "$v_scan_start" ] && CFG_SCAN_EXISTING_ON_START="$v_scan_start"

    case "$v_max_fps" in
        24|30|60) CFG_MAX_FPS="$v_max_fps" ;;
        0) CFG_MAX_FPS=0 ;;
    esac

    local norm_preset
    norm_preset="$(to_lower "$v_preset")"
    case "$norm_preset" in
        fast|balanced|quality) CFG_ENCODE_PRESET="$norm_preset" ;;
    esac

    local norm_rm_audio
    norm_rm_audio="$(to_lower "$v_rm_audio")"
    case "$norm_rm_audio" in
        true|1|yes) CFG_REMOVE_AUDIO="true" ;;
        false|0|no) CFG_REMOVE_AUDIO="false" ;;
    esac

    CONFIG_LAST_SIG="$cur_cfg_sig"
}

is_ignored_file() {
    local filepath="$1"
    local base
    base="$(basename "$filepath")"

    case "$filepath" in
        "${STATE_DIR}"|"${STATE_DIR}"/*|*/.svopt|*/.svopt/*|*/.svopt-remote-tmp|*/.svopt-remote-tmp/*|*/sidecar-video-optimizer|*/sidecar-video-optimizer/*) return 0 ;;
    esac

    case "$base" in
        .*) return 0 ;;
        *.svopt.tmp|*.wpvo.tmp|*.part|*.tmp) return 0 ;;
        *-poster.jpg|*-poster.jpeg) return 0 ;;
    esac

    return 1
}

is_supported_video() {
    local filepath="$1"
    if is_ignored_file "$filepath"; then
        return 1
    fi

    local base ext exts
    base="$(basename "$filepath")"
    case "$base" in
        *.*) ext="$(to_lower "${base##*.}")" ;;
        *) return 1 ;;
    esac

    exts="${CFG_ALLOWED_EXTENSIONS:-$(to_lower "${ALLOWED_EXTENSIONS// /}")}"
    case ",${exts}," in
        *",${ext},"*) return 0 ;;
        *) return 1 ;;
    esac
}

wait_for_settle() {
    local filepath="$1"
    if [ "$SETTLE_SECONDS" -gt 0 ] 2>/dev/null; then
        sleep "$SETTLE_SECONDS"
    fi
    if [ ! -f "$filepath" ]; then
        return 1
    fi
    local size1 size2
    size1="$(get_file_size "$filepath" 2>/dev/null || echo 0)"
    if [ "$size1" -le 0 ] 2>/dev/null; then
        return 1
    fi
    if [ "$SETTLE_SECONDS" -gt 0 ] 2>/dev/null; then
        sleep 1
        [ -f "$filepath" ] || return 1
        size2="$(get_file_size "$filepath" 2>/dev/null || echo 0)"
        if [ "$size1" != "$size2" ]; then
            log_msg "DEBUG" "File still changing size ($size1 -> $size2), waiting once more: $filepath"
            sleep "$SETTLE_SECONDS"
            [ -f "$filepath" ] || return 1
        fi
    fi
    return 0
}

DECODABLE_AUDIO_CODECS=""
DECODABLE_VIDEO_CODECS=""

load_ffmpeg_decoders() {
    if [ -n "$DECODABLE_AUDIO_CODECS" ] && [ -n "$DECODABLE_VIDEO_CODECS" ]; then
        return 0
    fi
    local codecs_out
    codecs_out="$(ffmpeg -hide_banner -codecs 2>/dev/null || true)"
    DECODABLE_AUDIO_CODECS="$(printf '%s\n' "$codecs_out" | awk '$1 ~ /^D.A/ { print tolower($2) }')"
    DECODABLE_VIDEO_CODECS="$(printf '%s\n' "$codecs_out" | awk '$1 ~ /^D.V/ { print tolower($2) }')"
}

ffmpeg_can_decode_audio() {
    local codec
    codec="$(to_lower "$1")"
    [ -n "$codec" ] && [ "$codec" != "none" ] && [ "$codec" != "unknown" ] || return 1
    load_ffmpeg_decoders
    if [ -z "$DECODABLE_AUDIO_CODECS" ]; then
        return 0
    fi
    printf '%s\n' "$DECODABLE_AUDIO_CODECS" | grep -Fx -- "$codec" >/dev/null 2>&1
}

ffmpeg_can_decode_video() {
    local codec
    codec="$(to_lower "$1")"
    [ -n "$codec" ] && [ "$codec" != "none" ] && [ "$codec" != "unknown" ] || return 1
    load_ffmpeg_decoders
    if [ -z "$DECODABLE_VIDEO_CODECS" ]; then
        return 0
    fi
    printf '%s\n' "$DECODABLE_VIDEO_CODECS" | grep -Fx -- "$codec" >/dev/null 2>&1
}

has_wp_optimized_tag() {
    local json_data="$1"
    local comment
    comment="$(printf '%s' "$json_data" | jq -r '(.format.tags.comment // .format.tags.COMMENT // "")' 2>/dev/null || true)"
    comment="$(to_lower "$comment")"
    case "$comment" in
        *wp-optimized*) return 0 ;;
        *) return 1 ;;
    esac
}

parse_bitrate_bps() {
    local raw="$1"
    local num
    num="$(printf '%s' "$raw" | tr -cd '0-9')"
    if [ -z "$num" ] || [ "$num" -le 0 ] 2>/dev/null; then
        printf '0'
        return 0
    fi
    case "$raw" in
        *k|*K) printf '%s' "$(( num * 1000 ))" ;;
        *m|*M) printf '%s' "$(( num * 1000000 ))" ;;
        *) printf '%s' "$num" ;;
    esac
}

bitrate_within_cap() {
    local cap="$1"
    local v_br="$2"
    local fmt_br="$3"
    local has_audio="${4:-true}"
    local a_br="${5:-0}"

    if [ "${v_br:-0}" -gt 0 ] 2>/dev/null; then
        [ "$v_br" -le "$cap" ] 2>/dev/null
        return $?
    fi

    if [ "${fmt_br:-0}" -gt 0 ] 2>/dev/null; then
        local audio_allowance=0
        if [ "$has_audio" = "true" ]; then
            if [ "${a_br:-0}" -gt 0 ] 2>/dev/null; then
                audio_allowance="$a_br"
            else
                audio_allowance="$(parse_bitrate_bps "$CFG_AUDIO_BITRATE")"
                [ "$audio_allowance" -gt 0 ] 2>/dev/null || audio_allowance=128000
            fi
        fi
        local fmt_limit=$(( cap + audio_allowance + 32000 ))
        [ "$fmt_br" -le "$fmt_limit" ] 2>/dev/null
        return $?
    fi

    return 1
}

parse_frame_rate() {
    local raw="$1"
    awk -v r="$raw" 'BEGIN {
        n = split(r, parts, "/")
        if (n == 2) {
            num = parts[1] + 0
            den = parts[2] + 0
            if (num > 0 && den > 0) {
                printf "%.3f", num / den
                exit
            }
            printf "0"
            exit
        }
        val = r + 0
        if (val > 0) {
            printf "%.3f", val
        } else {
            printf "0"
        }
    }'
}

extract_stream_fps() {
    local stream_json="$1"
    local avg_raw r_raw fps_val
    avg_raw="$(printf '%s' "$stream_json" | jq -r '.avg_frame_rate // "0/0"' 2>/dev/null || echo "0/0")"
    fps_val="$(parse_frame_rate "$avg_raw")"
    if [ "$fps_val" = "0" ]; then
        r_raw="$(printf '%s' "$stream_json" | jq -r '.r_frame_rate // "0/0"' 2>/dev/null || echo "0/0")"
        fps_val="$(parse_frame_rate "$r_raw")"
    fi
    printf '%s' "$fps_val"
}

fps_within_cap() {
    local v_fps="${1:-0}"
    if ! [ "${CFG_MAX_FPS:-0}" -gt 0 ] 2>/dev/null; then
        return 0
    fi
    awk -v fps="$v_fps" -v cap="$CFG_MAX_FPS" 'BEGIN {
        f = fps + 0
        c = cap + 0
        if (f <= 0 || f <= (c + 0.5)) {
            exit 0
        }
        exit 1
    }'
}

wp_optimized_within_limits() {
    local w="$1"
    local h="$2"
    local v_br="$3"
    local fmt_br="$4"
    local has_audio="${5:-true}"
    local a_br="${6:-0}"
    local v_fps="${7:-0}"
    local any_audio="${8:-$has_audio}"

    if [ "${w:-0}" -le 0 ] 2>/dev/null || [ "${h:-0}" -le 0 ] 2>/dev/null; then
        return 1
    fi

    if [ "$CFG_REMOVE_AUDIO" = "true" ] && [ "$any_audio" = "true" ]; then
        return 1
    fi

    fps_within_cap "$v_fps" || return 1

    local long_edge short_edge max_w max_h
    if [ "$CFG_MAX_WIDTH" -ge "$CFG_MAX_HEIGHT" ] 2>/dev/null; then
        long_edge="$CFG_MAX_WIDTH"
        short_edge="$CFG_MAX_HEIGHT"
    else
        long_edge="$CFG_MAX_HEIGHT"
        short_edge="$CFG_MAX_WIDTH"
    fi

    if [ "$h" -gt "$w" ] 2>/dev/null; then
        max_w="$short_edge"
        max_h="$long_edge"
    else
        max_w="$long_edge"
        max_h="$short_edge"
    fi

    if [ "$w" -gt "$max_w" ] 2>/dev/null || [ "$h" -gt "$max_h" ] 2>/dev/null; then
        return 1
    fi

    if [ "${v_br:-0}" -gt 0 ] 2>/dev/null || [ "${fmt_br:-0}" -gt 0 ] 2>/dev/null; then
        bitrate_within_cap "$CFG_MAX_BITRATE" "$v_br" "$fmt_br" "$has_audio" "$a_br" || return 1
    fi

    return 0
}

normalize_rotation() {
    local raw
    raw="$(sanitize_number "$1")"
    # Round to int and normalize into [0, 360)
    local deg
    deg="$(awk -v r="$raw" 'BEGIN { d = int(r + (r >= 0 ? 0.5 : -0.5)); d = ((d % 360) + 360) % 360; print d }')"
    case "$deg" in
        90|180|270) printf '%s' "$deg" ;;
        *) printf '0' ;;
    esac
}

ffmpeg_supports_display_rotation() {
    ffmpeg -hide_banner -h full 2>&1 | grep -F -- '-display_rotation' >/dev/null
}

compute_target_dims() {
    local eff_w="$1"
    local eff_h="$2"
    local max_w="$3"
    local max_h="$4"
    awk -v ew="$eff_w" -v eh="$eff_h" -v mw="$max_w" -v mh="$max_h" 'BEGIN {
        if (ew <= 0 || eh <= 0) {
            printf "%d %d", mw, mh
            exit
        }
        if (ew <= mw && eh <= mh) {
            w = int(ew / 2) * 2
            h = int(eh / 2) * 2
        } else {
            sw = mw / ew
            sh = mh / eh
            s = (sw < sh) ? sw : sh
            w = int((ew * s) / 2) * 2
            h = int((eh * s) / 2) * 2
        }
        if (w < 2) w = 2
        if (h < 2) h = 2
        printf "%d %d", w, h
    }'
}

extract_poster() {
    local video_file="$1"
    local duration="$2"
    local poster_path="$3"

    if [ "$CFG_GENERATE_POSTER" != "true" ]; then
        return 1
    fi

    local dir base_poster tmp_poster seek_sec clean_dur clean_pct
    dir="$(dirname -- "$poster_path")"
    base_poster="$(basename -- "$poster_path")"
    tmp_poster="${dir}/.${base_poster}.svopt.tmp"
    register_tmp "$tmp_poster"

    clean_dur="$(sanitize_number "$duration")"
    clean_pct="$(sanitize_number "$CFG_POSTER_PERCENT")"
    seek_sec="$(awk -v dur="$clean_dur" -v pct="$clean_pct" 'BEGIN {
        if (dur <= 0) { print "0"; exit }
        s = dur * (pct / 100.0);
        if (s < 0) s = 0;
        if (s >= dur) s = dur * 0.1;
        printf "%.3f", s;
    }')"

    log_msg "DEBUG" "Extracting poster at ${seek_sec}s -> $poster_path"
    if ! run_throttled ffmpeg -nostdin -y -v error -protocol_whitelist file,pipe -ss "$seek_sec" -i "$video_file" \
        -an -sn -dn -vf "thumbnail=30" -frames:v 1 -q:v 3 -f image2 -vcodec mjpeg "$tmp_poster"; then
        rm -f -- "$tmp_poster"
    fi

    # Fallback for ultra-short clips
    if [ ! -s "$tmp_poster" ]; then
        if ! run_throttled ffmpeg -nostdin -y -v error -protocol_whitelist file,pipe -ss 0 -i "$video_file" \
            -an -sn -dn -frames:v 1 -q:v 3 -f image2 -vcodec mjpeg "$tmp_poster"; then
            rm -f -- "$tmp_poster"
            return 1
        fi
    fi

    if [ -s "$tmp_poster" ]; then
        mv -f -- "$tmp_poster" "$poster_path"
        return 0
    fi

    rm -f -- "$tmp_poster"
    return 1
}

enqueue_job() {
    local rel_path="$1"
    local poster_rel_path="$2"
    local status="$3"
    local codec="$4"
    local size="$5"
    local mtime="$6"
    local width="$7"
    local height="$8"
    local duration="$9"
    local original_size="${10:-$size}"
    local source_rel_path="${11:-$rel_path}"
    local source_codec="${12:-$codec}"
    local now_ts
    now_ts="$(date -u '+%Y-%m-%dT%H:%M:%SZ')"

    local payload
    payload="$(jq -cn \
        --arg rel_path "$rel_path" \
        --arg source_rel_path "$source_rel_path" \
        --arg poster_rel_path "$poster_rel_path" \
        --arg status "$status" \
        --arg codec "$codec" \
        --arg source_codec "$source_codec" \
        --argjson size "${size:-0}" \
        --argjson original_size "${original_size:-0}" \
        --argjson mtime "${mtime:-0}" \
        --argjson width "${width:-0}" \
        --argjson height "${height:-0}" \
        --argjson duration "${duration:-0}" \
        --arg timestamp "$now_ts" \
        '{
            rel_path: $rel_path,
            source_rel_path: $source_rel_path,
            poster_rel_path: $poster_rel_path,
            status: $status,
            codec: $codec,
            source_codec: $source_codec,
            size: $size,
            original_size: $original_size,
            mtime: $mtime,
            width: $width,
            height: $height,
            duration: $duration,
            timestamp: $timestamp,
            attempts: 0
        }')"

    append_with_lock "$QUEUE_FILE" "$payload"
    log_msg "INFO" "Result ready: $rel_path (status=$status, codec=${source_codec}->${codec}, ${width}x${height}, size=${size})"
}

process_video() {
    local filepath="$1"
    local force_sync="${2:-false}"

    [ -f "$filepath" ] || return 0
    if is_ignored_file "$filepath"; then
        return 0
    fi

    load_config
    if ! is_supported_video "$filepath"; then
        return 0
    fi

    local rel_path current_size current_mtime
    rel_path="$(get_rel_path "$filepath")"
    current_size="$(get_file_size "$filepath" 2>/dev/null || echo 0)"
    current_mtime="$(get_file_mtime "$filepath" 2>/dev/null || echo 0)"
    if [ "$force_sync" != "true" ] && [ "$current_size" -gt 0 ] 2>/dev/null && is_processed_sig "$rel_path" "$current_size" "$current_mtime"; then
        log_msg "DEBUG" "Already recorded in processed log, skipping: $rel_path ($current_size bytes)"
        return 0
    fi

    if ! wait_for_settle "$filepath"; then
        if [ -f "$filepath" ]; then
            log_msg "DEBUG" "Skipping empty file: $filepath"
        fi
        return 0
    fi

    if [ "$CFG_ENABLED" != "true" ]; then
        log_msg "INFO" "Optimization disabled via config; skipping $filepath"
        return 0
    fi

    current_size="$(get_file_size "$filepath")"
    current_mtime="$(get_file_mtime "$filepath" 2>/dev/null || echo 0)"

    if [ "$force_sync" != "true" ] && is_processed_sig "$rel_path" "$current_size" "$current_mtime"; then
        log_msg "DEBUG" "Already recorded in processed log, skipping: $rel_path ($current_size bytes)"
        return 0
    fi

    local probe_json
    probe_json="$(ffprobe -v quiet -protocol_whitelist file,pipe -print_format json -show_format -show_streams -- "$filepath" 2>/dev/null || true)"
    if [ -z "$probe_json" ]; then
        log_msg "WARN" "ffprobe failed for $filepath"
        return 1
    fi

    # Extract first decodable non-attached-pic video stream
    local v_stream="" v_index="0" v_cand v_cand_codec
    while IFS= read -r v_cand; do
        [ -n "$v_cand" ] || continue
        v_cand_codec="$(to_lower "$(printf '%s' "$v_cand" | jq -r '.codec_name // ""')")"
        if ffmpeg_can_decode_video "$v_cand_codec"; then
            v_stream="$v_cand"
            v_index="$(printf '%s' "$v_cand" | jq -r '.index // 0')"
            break
        fi
    done < <(printf '%s' "$probe_json" | jq -c '(.streams // [])[] | select(.codec_type=="video" and ((.disposition.attached_pic // 0) == 0))')
    if [ -z "$v_stream" ]; then
        log_msg "WARN" "No decodable video stream found in $filepath"
        return 0
    fi

    local v_codec v_pix_fmt v_width v_height v_color_range v_bit_rate fmt_bit_rate bit_rate duration format_name major_brand v_fps
    v_codec="$(to_lower "$(printf '%s' "$v_stream" | jq -r '.codec_name // ""')")"
    v_pix_fmt="$(to_lower "$(printf '%s' "$v_stream" | jq -r '.pix_fmt // ""')")"
    v_width="$(printf '%s' "$v_stream" | jq -r '.width // 0')"
    v_height="$(printf '%s' "$v_stream" | jq -r '.height // 0')"
    v_color_range="$(to_lower "$(printf '%s' "$v_stream" | jq -r '.color_range // ""')")"
    v_fps="$(extract_stream_fps "$v_stream")"
    v_bit_rate="$(printf '%s' "$v_stream" | jq -r '((.bit_rate // "0") | tonumber? // 0) | floor')"
    fmt_bit_rate="$(printf '%s' "$probe_json" | jq -r '((.format.bit_rate // "0") | tonumber? // 0) | floor')"
    bit_rate="$v_bit_rate"
    if [ "$bit_rate" -le 0 ] 2>/dev/null; then
        bit_rate="$fmt_bit_rate"
    fi
    duration="$(printf '%s' "$probe_json" | jq -r '(.format.duration // "0") | tonumber? // 0')"
    if [ "$duration" = "0" ]; then
        duration="$(printf '%s' "$v_stream" | jq -r '(.duration // "0") | tonumber? // 0')"
    fi
    format_name="$(to_lower "$(printf '%s' "$probe_json" | jq -r '.format.format_name // ""')")"
    major_brand="$(to_lower "$(trim_ws "$(printf '%s' "$probe_json" | jq -r '(.format.tags.major_brand // .format.tags.MAJOR_BRAND // "")')")")"

    local raw_rotation rotation
    raw_rotation="$(printf '%s' "$v_stream" | jq -r '(.tags.rotate // ([.side_data_list[]? | select(.rotation != null) | .rotation][0]) // 0)')"
    rotation="$(normalize_rotation "$raw_rotation")"

    # Select first decodable audio stream (skips unsupported tracks such as iPhone Spatial Audio apac)
    local a_stream="" a_index="" has_audio="false" a_codec="" a_channels="0" a_sample_rate="0" a_bit_rate="0"
    local skipped_audio_count=0 skipped_audio_list="" a_cand a_cand_idx a_cand_codec a_cand_tag a_cand_label
    while IFS= read -r a_cand; do
        [ -n "$a_cand" ] || continue
        a_cand_idx="$(printf '%s' "$a_cand" | jq -r '.index // ""')"
        a_cand_codec="$(to_lower "$(printf '%s' "$a_cand" | jq -r '.codec_name // ""')")"
        a_cand_tag="$(printf '%s' "$a_cand" | jq -r '.codec_tag_string // ""')"
        if [ -z "$a_stream" ] && [ -n "$a_cand_idx" ] && ffmpeg_can_decode_audio "$a_cand_codec"; then
            a_stream="$a_cand"
            a_index="$a_cand_idx"
        elif ! ffmpeg_can_decode_audio "$a_cand_codec"; then
            skipped_audio_count=$((skipped_audio_count + 1))
            a_cand_label="#0:${a_cand_idx}[${a_cand_codec:-none}/${a_cand_tag:-unknown}]"
            if [ -n "$skipped_audio_list" ]; then
                skipped_audio_list="${skipped_audio_list}, ${a_cand_label}"
            else
                skipped_audio_list="$a_cand_label"
            fi
        fi
    done < <(printf '%s' "$probe_json" | jq -c '(.streams // [])[] | select(.codec_type=="audio")')

    if [ -n "$a_stream" ]; then
        has_audio="true"
        a_codec="$(to_lower "$(printf '%s' "$a_stream" | jq -r '.codec_name // ""')")"
        a_channels="$(printf '%s' "$a_stream" | jq -r '(.channels // 0) | tonumber? // 0')"
        a_sample_rate="$(printf '%s' "$a_stream" | jq -r '(.sample_rate // "0") | tonumber? // 0')"
        a_bit_rate="$(printf '%s' "$a_stream" | jq -r '((.bit_rate // "0") | tonumber? // 0) | floor')"
        if [ "$skipped_audio_count" -gt 0 ]; then
            log_msg "INFO" "Skipped unsupported audio stream(s) (${skipped_audio_list}) in $rel_path; using decodable audio stream #0:${a_index} (codec=${a_codec})"
        fi
    elif [ "$skipped_audio_count" -gt 0 ]; then
        log_msg "WARN" "No decodable audio stream found in $rel_path (skipped unsupported audio stream(s): ${skipped_audio_list}); transcoding video without audio"
    fi

    local any_audio="false"
    if [ "$has_audio" = "true" ] || [ "$skipped_audio_count" -gt 0 ]; then
        any_audio="true"
    fi

    local dir base ext base_no_ext
    dir="$(dirname -- "$filepath")"
    base="$(basename -- "$filepath")"
    ext="$(to_lower "${base##*.}")"
    base_no_ext="${base%.*}"

    # RPReplay* iOS/iPadOS screen recording quirk
    local use_noautorotate="false"
    case "$base" in
        RPReplay*)
            if { [ "$rotation" = "90" ] || [ "$rotation" = "270" ]; } && [ "$v_width" -gt "$v_height" ] 2>/dev/null; then
                use_noautorotate="true"
            fi
            ;;
    esac

    # Orientation & target max dimensions
    local long_edge short_edge eff_w eff_h target_max_w target_max_h
    if [ "$CFG_MAX_WIDTH" -ge "$CFG_MAX_HEIGHT" ] 2>/dev/null; then
        long_edge="$CFG_MAX_WIDTH"
        short_edge="$CFG_MAX_HEIGHT"
    else
        long_edge="$CFG_MAX_HEIGHT"
        short_edge="$CFG_MAX_WIDTH"
    fi

    if [ "$use_noautorotate" = "false" ] && { [ "$rotation" = "90" ] || [ "$rotation" = "270" ]; }; then
        eff_w="$v_height"
        eff_h="$v_width"
    else
        eff_w="$v_width"
        eff_h="$v_height"
    fi

    if [ "$eff_h" -gt "$eff_w" ] 2>/dev/null; then
        target_max_w="$short_edge"
        target_max_h="$long_edge"
    else
        target_max_w="$long_edge"
        target_max_h="$short_edge"
    fi

    if [ "$ext" = "mp4" ] && has_wp_optimized_tag "$probe_json"; then
        if wp_optimized_within_limits "$v_width" "$v_height" "$v_bit_rate" "$fmt_bit_rate" "$has_audio" "$a_bit_rate" "$v_fps" "$any_audio"; then
            log_msg "INFO" "Already tagged wp-optimized and within fast-path limits (${v_width}x${v_height}, fps=${v_fps}, bitrate=${bit_rate} <= max=${CFG_MAX_BITRATE}); skipping re-encode: $rel_path"
            record_processed_sig "$rel_path" "$current_size" "$current_mtime"

            local opt_poster opt_poster_rel="" opt_mtime
            opt_poster="${dir}/${base_no_ext}-poster.jpg"
            if [ "$CFG_GENERATE_POSTER" = "true" ]; then
                if [ -f "$opt_poster" ] && [ -s "$opt_poster" ]; then
                    opt_poster_rel="$(get_rel_path "$opt_poster")"
                elif extract_poster "$filepath" "$duration" "$opt_poster"; then
                    opt_poster_rel="$(get_rel_path "$opt_poster")"
                fi
            fi

            opt_mtime="$(get_file_mtime "$filepath")"
            enqueue_job "$rel_path" "$opt_poster_rel" "fast_path" "h264" "$current_size" "$opt_mtime" "$v_width" "$v_height" "$duration" "$current_size" "$rel_path" "h264"
            LAST_COMPLETED_FILE="$rel_path"
            LAST_COMPLETED_STATUS="fast_path"
            LAST_COMPLETED_AT="$(date +%s)"
            LAST_ERROR=""
            if [ "$IS_SCANNING" = "true" ]; then
                write_status "scanning" "" ""
            else
                write_status "idle" "" ""
            fi
            return 0
        fi
        log_msg "INFO" "Previously wp-optimized file exceeds current settings (${v_width}x${v_height} vs ${target_max_w}x${target_max_h}, fps=${v_fps} vs max_fps=${CFG_MAX_FPS}, bitrate=${bit_rate} vs max=${CFG_MAX_BITRATE}, remove_audio=${CFG_REMOVE_AUDIO}); re-optimizing: $rel_path"
    fi

    local out_w out_h
    read -r out_w out_h < <(compute_target_dims "$eff_w" "$eff_h" "$target_max_w" "$target_max_h")

    # Determine target file path
    local poster_path poster_rel_path=""
    poster_path="${dir}/${base_no_ext}-poster.jpg"

    local target_file target_base target_rel_path
    if [ "$ext" = "mp4" ]; then
        target_file="$filepath"
        target_base="$(basename -- "$target_file")"
        target_rel_path="$(get_rel_path "$target_file")"
    else
        target_file="${dir}/${base_no_ext}.mp4"
        target_base="$(basename -- "$target_file")"
        target_rel_path="$(get_rel_path "$target_file")"
        if [ -f "$target_file" ]; then
            local target_probe
            target_probe="$(ffprobe -v quiet -protocol_whitelist file,pipe -print_format json -show_format -show_streams -- "$target_file" 2>/dev/null || true)"
            if [ -n "$target_probe" ] && has_wp_optimized_tag "$target_probe"; then
                local tgt_v tgt_a tgt_w tgt_h tgt_v_br tgt_fmt_br tgt_has_audio tgt_a_br tgt_dur tgt_size tgt_mtime tgt_fps tgt_any_audio tgt_audio_count
                tgt_v="$(printf '%s' "$target_probe" | jq -c '[.streams[] | select(.codec_type=="video" and ((.disposition.attached_pic // 0) == 0))][0] // empty')"
                tgt_a="$(printf '%s' "$target_probe" | jq -c '[.streams[] | select(.codec_type=="audio")][0] // empty')"
                tgt_w="$(printf '%s' "$tgt_v" | jq -r '.width // 0' 2>/dev/null || echo 0)"
                tgt_h="$(printf '%s' "$tgt_v" | jq -r '.height // 0' 2>/dev/null || echo 0)"
                tgt_v_br="$(printf '%s' "$tgt_v" | jq -r '((.bit_rate // "0") | tonumber? // 0) | floor' 2>/dev/null || echo 0)"
                tgt_fmt_br="$(printf '%s' "$target_probe" | jq -r '((.format.bit_rate // "0") | tonumber? // 0) | floor' 2>/dev/null || echo 0)"
                tgt_fps="$(extract_stream_fps "$tgt_v")"
                tgt_has_audio="false"
                tgt_a_br="0"
                if [ -n "$tgt_a" ]; then
                    tgt_has_audio="true"
                    tgt_a_br="$(printf '%s' "$tgt_a" | jq -r '((.bit_rate // "0") | tonumber? // 0) | floor' 2>/dev/null || echo 0)"
                fi
                tgt_audio_count="$(printf '%s' "$target_probe" | jq -r '[(.streams // [])[] | select(.codec_type=="audio")] | length' 2>/dev/null || echo 0)"
                tgt_any_audio="false"
                if [ "${tgt_audio_count:-0}" -gt 0 ] 2>/dev/null; then
                    tgt_any_audio="true"
                fi
                if wp_optimized_within_limits "$tgt_w" "$tgt_h" "$tgt_v_br" "$tgt_fmt_br" "$tgt_has_audio" "$tgt_a_br" "$tgt_fps" "$tgt_any_audio"; then
                    log_msg "INFO" "Target MP4 already exists and is optimized within current limits, syncing source $rel_path -> $target_rel_path"
                    tgt_dur="$(printf '%s' "$target_probe" | jq -r '(.format.duration // "0") | tonumber? // 0' 2>/dev/null || echo 0)"
                    tgt_size="$(get_file_size "$target_file")"
                    tgt_mtime="$(get_file_mtime "$target_file")"

                    if [ "$CFG_GENERATE_POSTER" = "true" ]; then
                        if [ -f "$poster_path" ] && [ -s "$poster_path" ]; then
                            poster_rel_path="$(get_rel_path "$poster_path")"
                        elif extract_poster "$target_file" "$tgt_dur" "$poster_path"; then
                            poster_rel_path="$(get_rel_path "$poster_path")"
                        fi
                    fi

                    record_processed_sig "$target_rel_path" "$tgt_size" "$tgt_mtime"
                    record_processed_sig "$rel_path" "$current_size" "$current_mtime"
                    enqueue_job "$target_rel_path" "$poster_rel_path" "transcoded" "h264" "$tgt_size" "$tgt_mtime" "$tgt_w" "$tgt_h" "$tgt_dur" "$current_size" "$rel_path" "$v_codec"
                    LAST_COMPLETED_FILE="$target_rel_path"
                    LAST_COMPLETED_STATUS="transcoded"
                    LAST_COMPLETED_AT="$(date +%s)"
                    LAST_ERROR=""
                    if [ "$IS_SCANNING" = "true" ]; then
                        write_status "scanning" "" ""
                    else
                        write_status "idle" "" ""
                    fi
                    return 0
                fi
            fi
        fi
    fi

    # Compatibility & fast-path eligibility check
    local video_stream_compatible="true"
    local apply_fps_cap="false"
    if [ "$use_noautorotate" = "true" ]; then video_stream_compatible="false"; fi
    if [ "$v_codec" != "h264" ] || [ "$v_pix_fmt" != "yuv420p" ]; then video_stream_compatible="false"; fi
    if [ "$v_color_range" = "pc" ] || [ "$v_color_range" = "jpeg" ]; then video_stream_compatible="false"; fi
    if [ "$rotation" != "0" ]; then video_stream_compatible="false"; fi
    if [ "$v_width" -gt "$target_max_w" ] 2>/dev/null || [ "$v_height" -gt "$target_max_h" ] 2>/dev/null; then video_stream_compatible="false"; fi
    if [ $((v_width % 2)) -ne 0 ] || [ $((v_height % 2)) -ne 0 ]; then video_stream_compatible="false"; fi
    if ! fps_within_cap "$v_fps"; then
        video_stream_compatible="false"
        apply_fps_cap="true"
    fi

    local format_compatible="$video_stream_compatible"
    local remux_reasons=""
    if [ "$ext" != "mp4" ]; then
        format_compatible="false"
        remux_reasons="${remux_reasons:+${remux_reasons},}ext:${ext}"
    fi
    if [ "$major_brand" = "qt" ]; then
        format_compatible="false"
        remux_reasons="${remux_reasons:+${remux_reasons},}brand:qt"
    fi
    case "$format_name" in
        *mp4*) ;;
        *)
            format_compatible="false"
            remux_reasons="${remux_reasons:+${remux_reasons},}container:${format_name}"
            ;;
    esac
    if [ "$CFG_REMOVE_AUDIO" = "true" ]; then
        if [ "$any_audio" = "true" ]; then
            format_compatible="false"
            remux_reasons="${remux_reasons:+${remux_reasons},}remove_audio"
        fi
    else
        if [ "$skipped_audio_count" -gt 0 ]; then
            format_compatible="false"
            remux_reasons="${remux_reasons:+${remux_reasons},}unsupported_audio:${skipped_audio_list}"
        fi
        if [ "$has_audio" = "true" ]; then
            local audio_compatible="true"
            if [ "$a_codec" != "aac" ]; then
                audio_compatible="false"
            elif ! { [ "$a_channels" -eq 1 ] 2>/dev/null || [ "$a_channels" -eq 2 ] 2>/dev/null; }; then
                audio_compatible="false"
            elif ! { [ "$a_sample_rate" -eq 44100 ] 2>/dev/null || [ "$a_sample_rate" -eq 48000 ] 2>/dev/null; }; then
                audio_compatible="false"
            fi
            if [ "$audio_compatible" != "true" ]; then
                format_compatible="false"
                remux_reasons="${remux_reasons:+${remux_reasons},}audio:${a_codec}/${a_channels}ch/${a_sample_rate}Hz"
            fi
        fi
    fi

    local fast_path_ok="$format_compatible"
    if ! bitrate_within_cap "$CFG_MAX_BITRATE" "$v_bit_rate" "$fmt_bit_rate" "$has_audio" "$a_bit_rate"; then
        fast_path_ok="false"
    fi

    if [ "$fast_path_ok" = "true" ]; then
        log_msg "INFO" "Fast-path approved (already compliant, ${v_width}x${v_height}, bitrate=${bit_rate} <= max=${CFG_MAX_BITRATE}): $target_rel_path"
        local cur_mtime
        cur_mtime="$(get_file_mtime "$target_file")"
        record_processed_sig "$target_rel_path" "$current_size" "$cur_mtime"
        if [ "$CFG_GENERATE_POSTER" = "true" ]; then
            if [ -f "$poster_path" ] && [ -s "$poster_path" ]; then
                poster_rel_path="$(get_rel_path "$poster_path")"
            elif extract_poster "$target_file" "$duration" "$poster_path"; then
                poster_rel_path="$(get_rel_path "$poster_path")"
            fi
        fi
        enqueue_job "$target_rel_path" "$poster_rel_path" "fast_path" "h264" "$current_size" "$cur_mtime" "$v_width" "$v_height" "$duration" "$current_size" "$target_rel_path" "$v_codec"
        LAST_COMPLETED_FILE="$target_rel_path"
        LAST_COMPLETED_STATUS="fast_path"
        LAST_COMPLETED_AT="$(date +%s)"
        LAST_ERROR=""
        if [ "$IS_SCANNING" = "true" ]; then
            write_status "scanning" "" ""
        else
            write_status "idle" "" ""
        fi
        return 0
    fi

    # Transcode using atomic hidden temporary file
    local tmp_out="${dir}/.${target_base}.svopt.tmp"
    register_tmp "$tmp_out"
    rm -f -- "$tmp_out"

    local -a common_out_args=(
        "-map" "0:${v_index}"
        "-dn" "-sn"
        "-map_metadata" "-1"
        "-metadata" "comment=wp-optimized"
        "-movflags" "+faststart"
        "-colorspace" "bt709"
        "-color_primaries" "bt709"
        "-color_trc" "bt709"
        "-color_range" "tv"
        "-f" "mp4"
    )

    local -a input_args=("-protocol_whitelist" "file,pipe")
    if [ "$use_noautorotate" = "true" ]; then
        log_msg "INFO" "Detected RPReplay landscape quirk ($base: ${v_width}x${v_height}, rotation=$rotation), applying -noautorotate"
        input_args+=("-noautorotate")
        if ffmpeg_supports_display_rotation; then
            input_args+=("-display_rotation:v:0" "0")
        else
            common_out_args+=("-metadata:s:v:0" "rotate=0")
        fi
    fi
    input_args+=("-i" "$filepath")

    local -a audio_args=()
    if [ "$CFG_REMOVE_AUDIO" = "true" ]; then
        audio_args+=("-an")
    elif [ "$has_audio" = "true" ]; then
        audio_args+=("-map" "0:${a_index}" "-c:a" "aac" "-ac" "2" "-ar" "48000" "-b:a" "$CFG_AUDIO_BITRATE")
    else
        audio_args+=("-an")
    fi

    local encoded_codec=""
    local transcode_ok="false"

    # Tier -1: Direct lossless H.264 remux when video stream is already web-compliant and within Fast-Path Max Bitrate
    # (e.g. strips unsupported audio tracks like iPhone apac, fixes .mov/qt container, or normalizes non-AAC audio without re-encoding video)
    if [ "$video_stream_compatible" = "true" ] && [ "$format_compatible" != "true" ] && bitrate_within_cap "$CFG_MAX_BITRATE" "$v_bit_rate" "$fmt_bit_rate" "$has_audio" "$a_bit_rate"; then
        local remux_reason_note=""
        if [ -n "$remux_reasons" ]; then
            remux_reason_note=", reason=${remux_reasons}"
        fi
        log_msg "INFO" "Remuxing compatible H.264 stream losslessly (h264_copy, ${v_width}x${v_height}, bitrate=${bit_rate} <= max=${CFG_MAX_BITRATE}${remux_reason_note}): $rel_path -> $target_rel_path"
        write_status "processing" "$rel_path" "h264_copy"
        if run_throttled ffmpeg -nostdin -y -v error -protocol_whitelist file,pipe \
            -i "$filepath" \
            -map "0:${v_index}" -c:v copy \
            "${audio_args[@]}" \
            -dn -sn -map_metadata -1 -metadata comment=wp-optimized -movflags +faststart \
            -f mp4 "$tmp_out" && [ -s "$tmp_out" ]; then
            transcode_ok="true"
            encoded_codec="h264_copy"
        else
            rm -f -- "$tmp_out"
            log_msg "INFO" "Lossless H.264 remux unavailable for ${rel_path} — falling back to video transcode"
        fi
    fi

    local max_rate buf_size vaapi_avg_rate
    max_rate="${CFG_TRANSCODE_MAX_BITRATE:-6000000}"
    if ! [ "$max_rate" -ge 500000 ] 2>/dev/null; then
        max_rate=6000000
    fi
    buf_size=$(( max_rate * 2 ))
    vaapi_avg_rate=$(( max_rate * 75 / 100 ))
    local out_pixels res_avg_rate
    out_pixels=$(( out_w * out_h ))
    if [ "$out_pixels" -gt 0 ] 2>/dev/null && [ "$out_pixels" -lt 2073600 ]; then
        res_avg_rate="$(awk -v avg="$vaapi_avg_rate" -v px="$out_pixels" 'BEGIN { printf "%.0f", avg * sqrt(px / 2073600.0) }')"
        if [ "$res_avg_rate" -gt 0 ] 2>/dev/null && [ "$res_avg_rate" -lt "$vaapi_avg_rate" ] 2>/dev/null; then
            vaapi_avg_rate="$res_avg_rate"
        fi
    fi
    if [ "$bit_rate" -gt 0 ] 2>/dev/null && [ "$bit_rate" -lt "$vaapi_avg_rate" ] 2>/dev/null; then
        vaapi_avg_rate="$bit_rate"
    fi
    if [ "$vaapi_avg_rate" -lt 500000 ] 2>/dev/null; then
        vaapi_avg_rate=500000
    fi

    if [ "$transcode_ok" != "true" ]; then
        detect_vaapi_available
        detect_nvenc_available
        compute_hw_accel_label
    fi

    local cpu_preset="medium"
    local nvenc_preset="$NVENC_PRESET"
    case "$CFG_ENCODE_PRESET" in
        fast)
            cpu_preset="faster"
            nvenc_preset="p3"
            ;;
        quality)
            cpu_preset="slow"
            nvenc_preset="p6"
            ;;
        *)
            cpu_preset="medium"
            nvenc_preset="$NVENC_PRESET"
            ;;
    esac

    local fps_vf_prefix=""
    local fps_log_note=""
    if [ "$apply_fps_cap" = "true" ]; then
        fps_vf_prefix="fps=${CFG_MAX_FPS},"
        fps_log_note=", fps_cap=${CFG_MAX_FPS}"
    fi

    # Tier 0: NVIDIA NVENC hardware acceleration (CUDA/NVENC when GPU & driver are exposed)
    if [ "$transcode_ok" != "true" ] && [ "$NVENC_AVAILABLE" = "true" ] && [ "$CFG_PREFER_VAAPI" = "true" ]; then
        local nvenc_vf="${fps_vf_prefix}scale=${out_w}:${out_h}:flags=lanczos,format=yuv420p"
        log_msg "INFO" "Transcoding with h264_nvenc (preset=${nvenc_preset}): $rel_path -> $target_rel_path (${out_w}x${out_h}, target ${vaapi_avg_rate}, cap ${max_rate} bps${fps_log_note})"
        write_status "processing" "$rel_path" "h264_nvenc"

        if run_ffmpeg_with_stall_watchdog "" "$VAAPI_STALL_SECONDS" -nostdin -y -v error \
            "${input_args[@]}" \
            -vf "$nvenc_vf" \
            -c:v h264_nvenc -preset "$nvenc_preset" -rc vbr -cq "$CFG_VAAPI_QP" -b:v "$vaapi_avg_rate" -maxrate "$max_rate" -bufsize "$buf_size" -pix_fmt yuv420p -profile:v high -level:v 4.1 \
            "${audio_args[@]}" \
            "${common_out_args[@]}" \
            "$tmp_out" && [ -s "$tmp_out" ]; then
            transcode_ok="true"
            encoded_codec="h264_nvenc"
        else
            rm -f "$tmp_out"
            log_msg "INFO" "NVENC unavailable for ${rel_path} — moving to next strategy: VAAPI / CPU libx264"
        fi
    fi

    # Tier 1: Intel / AMD VAAPI hardware acceleration (full GPU decode+scale+encode with sw-decode fallback)
    if [ "$transcode_ok" != "true" ] && [ "$VAAPI_AVAILABLE" = "true" ] && [ "$CFG_PREFER_VAAPI" = "true" ]; then
        local -a vaapi_drivers=()
        if [ -n "${LIBVA_DRIVER_NAME:-}" ]; then
            vaapi_drivers=("")
        elif [ "$VAAPI_VENDOR" = "amd" ]; then
            vaapi_drivers=("")
        elif [ "$VAAPI_DRIVER_MODE" = "i965" ]; then
            vaapi_drivers=("i965")
        else
            vaapi_drivers=("" "i965")
        fi

        local -a dec_modes=("hw" "sw")
        case "$v_codec" in
            prores|dnxhd|cinepak|msmpeg4v3|wmv1|wmv2|wmv3|flv1|theora)
                dec_modes=("sw")
                log_msg "INFO" "Codec ${v_codec} uses software decode — running software decode + GPU VAAPI scale/encode for ${rel_path}"
                ;;
        esac

        local drv driver_label driver_worked dec_mode
        for drv in "${vaapi_drivers[@]}"; do
            driver_label="${drv:-${LIBVA_DRIVER_NAME:-auto}}"
            driver_worked="false"
            for dec_mode in "${dec_modes[@]}"; do
                local -a vaapi_in_args=()
                local -a vaapi_out_args=("${common_out_args[@]}")
                local vaapi_vf=""
                if [ "$dec_mode" = "hw" ]; then
                    if [ "$use_noautorotate" = "true" ] || [ "$rotation" = "0" ]; then
                        vaapi_in_args=("-hwaccel" "vaapi" "-hwaccel_device" "$VAAPI_DEVICE" "-hwaccel_output_format" "vaapi" "${input_args[@]}")
                        vaapi_vf="scale_vaapi=w=${out_w}:h=${out_h}:format=nv12:out_color_matrix=bt709:out_range=tv"
                        if [ "$apply_fps_cap" = "true" ]; then
                            vaapi_out_args=("-r" "$CFG_MAX_FPS" "${common_out_args[@]}")
                        fi
                    else
                        vaapi_in_args=("-hwaccel" "vaapi" "-hwaccel_device" "$VAAPI_DEVICE" "${input_args[@]}")
                        vaapi_vf="${fps_vf_prefix}format=nv12,hwupload,scale_vaapi=w=${out_w}:h=${out_h}:format=nv12:out_color_matrix=bt709:out_range=tv"
                    fi
                else
                    vaapi_in_args=("-vaapi_device" "$VAAPI_DEVICE" "${input_args[@]}")
                    vaapi_vf="${fps_vf_prefix}format=nv12,hwupload,scale_vaapi=w=${out_w}:h=${out_h}:format=nv12:out_color_matrix=bt709:out_range=tv"
                fi

                log_msg "INFO" "Transcoding with h264_vaapi ($VAAPI_DEVICE, driver=${driver_label}, decode=${dec_mode}): $rel_path -> $target_rel_path (${out_w}x${out_h}, target ${vaapi_avg_rate}, cap ${max_rate} bps${fps_log_note})"
                write_status "processing" "$rel_path" "h264_vaapi"

                # Tier 1: VBR (target bitrate + maxrate ceiling)
                if [ -z "$VAAPI_RC_MODE" ] || [ "$VAAPI_RC_MODE" = "VBR" ]; then
                    if run_ffmpeg_with_stall_watchdog "$drv" "$VAAPI_STALL_SECONDS" -nostdin -y -v error \
                        "${vaapi_in_args[@]}" \
                        -vf "$vaapi_vf" \
                        -c:v h264_vaapi -rc_mode VBR -b:v "$vaapi_avg_rate" -maxrate "$max_rate" -bufsize "$buf_size" -profile:v high -level:v 4.1 \
                        "${audio_args[@]}" \
                        "${vaapi_out_args[@]}" \
                        "$tmp_out" && [ -s "$tmp_out" ]; then
                        transcode_ok="true"
                        encoded_codec="h264_vaapi"
                        VAAPI_DRIVER_MODE="${drv:-default}"
                        VAAPI_RC_MODE="VBR"
                        driver_worked="true"
                        break 2
                    else
                        rm -f "$tmp_out"
                        if [ "$dec_mode" = "hw" ] && [ "$VAAPI_RC_MODE" = "VBR" ]; then
                            log_msg "INFO" "Hardware decode not supported for ${v_codec} on ${rel_path} (normal for formats like AV1/ProRes) — moving to next strategy: software decode + GPU VAAPI encode"
                            continue
                        fi
                        log_msg "INFO" "VAAPI VBR unavailable on driver=${driver_label} (${dec_mode}) for ${rel_path} — moving to next strategy: guarded CQP (qp=${CFG_VAAPI_QP})"
                    fi
                fi

                # Tier 2: Guarded CQP (verify bitrate ceiling; retry once at higher QP or fall back to CPU)
                if [ "$transcode_ok" != "true" ]; then
                    if run_ffmpeg_with_stall_watchdog "$drv" "$VAAPI_STALL_SECONDS" -nostdin -y -v error \
                        "${vaapi_in_args[@]}" \
                        -vf "$vaapi_vf" \
                        -c:v h264_vaapi -rc_mode CQP -qp "$CFG_VAAPI_QP" -profile:v high -level:v 4.1 \
                        "${audio_args[@]}" \
                        "${vaapi_out_args[@]}" \
                        "$tmp_out" && [ -s "$tmp_out" ]; then
                        driver_worked="true"
                        VAAPI_DRIVER_MODE="${drv:-default}"
                        VAAPI_RC_MODE="CQP"
                        local cqp_br cqp_limit retry_qp
                        cqp_br="$(ffprobe -v quiet -protocol_whitelist file,pipe -print_format json -show_streams -- "$tmp_out" 2>/dev/null | jq -r '[.streams[] | select(.codec_type=="video")][0].bit_rate // 0' 2>/dev/null || echo 0)"
                        cqp_limit=$(( max_rate * 115 / 100 ))
                        if [ "$cqp_br" -gt 0 ] 2>/dev/null && [ "$cqp_br" -gt "$cqp_limit" ] 2>/dev/null; then
                            retry_qp=$(( CFG_VAAPI_QP + 4 ))
                            if [ "$retry_qp" -gt 35 ] 2>/dev/null; then
                                retry_qp=35
                            fi
                            if [ "$retry_qp" -gt "$CFG_VAAPI_QP" ] 2>/dev/null; then
                                log_msg "INFO" "VAAPI CQP output (${cqp_br} bps) exceeded cap (${max_rate} bps) — moving to next strategy: CQP at qp=${retry_qp}"
                                rm -f -- "$tmp_out"
                                if run_ffmpeg_with_stall_watchdog "$drv" "$VAAPI_STALL_SECONDS" -nostdin -y -v error \
                                    "${vaapi_in_args[@]}" \
                                    -vf "$vaapi_vf" \
                                    -c:v h264_vaapi -rc_mode CQP -qp "$retry_qp" -profile:v high -level:v 4.1 \
                                    "${audio_args[@]}" \
                                    "${vaapi_out_args[@]}" \
                                    "$tmp_out" && [ -s "$tmp_out" ]; then
                                    cqp_br="$(ffprobe -v quiet -protocol_whitelist file,pipe -print_format json -show_streams -- "$tmp_out" 2>/dev/null | jq -r '[.streams[] | select(.codec_type=="video")][0].bit_rate // 0' 2>/dev/null || echo 0)"
                                    if [ "$cqp_br" -le "$cqp_limit" ] 2>/dev/null || [ "$cqp_br" -eq 0 ] 2>/dev/null; then
                                        transcode_ok="true"
                                        encoded_codec="h264_vaapi"
                                        break 2
                                    else
                                        log_msg "INFO" "VAAPI CQP output (${cqp_br} bps) still above cap (${max_rate} bps) — moving to next strategy: libx264 CPU encoder"
                                        rm -f "$tmp_out"
                                        break 2
                                    fi
                                else
                                    log_msg "INFO" "VAAPI CQP retry did not complete for $rel_path — moving to next strategy: libx264 CPU encoder"
                                    rm -f "$tmp_out"
                                    break 2
                                fi
                            else
                                log_msg "INFO" "VAAPI CQP output (${cqp_br} bps) exceeded cap (${max_rate} bps) — moving to next strategy: libx264 CPU encoder"
                                rm -f "$tmp_out"
                                break 2
                            fi
                        else
                            transcode_ok="true"
                            encoded_codec="h264_vaapi"
                            break 2
                        fi
                    else
                        rm -f "$tmp_out"
                        if [ "$dec_mode" = "hw" ]; then
                            log_msg "INFO" "Hardware decode not supported for ${v_codec} on ${rel_path} (normal for formats like AV1/ProRes) — moving to next strategy: software decode + GPU VAAPI encode"
                        fi
                    fi
                fi
            done

            if [ "$driver_worked" = "true" ]; then
                break
            fi

            VAAPI_RC_MODE=""
            if [ -z "$drv" ] && [ -z "${LIBVA_DRIVER_NAME:-}" ] && [ "$VAAPI_VENDOR" != "amd" ]; then
                log_msg "INFO" "VAAPI driver=${driver_label} unavailable for ${rel_path} — moving to next strategy: LIBVA_DRIVER_NAME=i965"
            else
                log_msg "INFO" "VAAPI unavailable for ${rel_path} (driver=${driver_label}) — moving to next strategy: libx264 CPU encoder"
            fi
        done
    fi

    # Fallback: libx264 CPU encoding (constrained CRF capped by max_rate)
    if [ "$transcode_ok" != "true" ]; then
        local cpu_vf="${fps_vf_prefix}scale=${out_w}:${out_h}:out_color_matrix=bt709:out_range=tv,format=yuv420p,setparams=colorspace=bt709:color_primaries=bt709:color_trc=bt709:range=tv"
        log_msg "INFO" "Transcoding with libx264 (CPU, preset=${cpu_preset}): $rel_path -> $target_rel_path (${out_w}x${out_h}, cap ${max_rate} bps${fps_log_note})"
        write_status "processing" "$rel_path" "libx264"
        if run_throttled ffmpeg -nostdin -y -v error \
            "${input_args[@]}" \
            -vf "$cpu_vf" \
            -c:v libx264 -preset "$cpu_preset" -crf "$CFG_CRF" -maxrate "$max_rate" -bufsize "$buf_size" -profile:v high -level:v 4.1 -pix_fmt yuv420p \
            "${audio_args[@]}" \
            "${common_out_args[@]}" \
            "$tmp_out"; then
            if [ -s "$tmp_out" ]; then
                transcode_ok="true"
                encoded_codec="libx264"
            fi
        fi
    fi

    if [ "$transcode_ok" != "true" ] || [ ! -s "$tmp_out" ]; then
        log_msg "ERROR" "All transcode attempts failed for $filepath"
        rm -f "$tmp_out"
        LAST_ERROR="Transcode failed for $rel_path"
        if [ "$IS_SCANNING" = "true" ]; then
            write_status "scanning" "" ""
        else
            write_status "idle" "" ""
        fi
        return 1
    fi

    # Size guard: never replace an already-compatible H.264 video with a larger re-encoded file
    local new_size new_mtime
    new_size="$(get_file_size "$tmp_out")"

    if [ "$format_compatible" = "true" ] && [ "$new_size" -ge "$current_size" ] 2>/dev/null; then
        log_msg "INFO" "Keeping already-compatible original ($target_rel_path: transcoded ${new_size} bytes >= original ${current_size} bytes)"
        rm -f "$tmp_out"
        if [ "$CFG_GENERATE_POSTER" = "true" ]; then
            if [ -f "$poster_path" ] && [ -s "$poster_path" ]; then
                poster_rel_path="$(get_rel_path "$poster_path")"
            elif extract_poster "$target_file" "$duration" "$poster_path"; then
                poster_rel_path="$(get_rel_path "$poster_path")"
            fi
        fi
        local cur_mtime
        cur_mtime="$(get_file_mtime "$target_file")"
        record_processed_sig "$target_rel_path" "$current_size" "$cur_mtime"
        enqueue_job "$target_rel_path" "$poster_rel_path" "fast_path" "h264" "$current_size" "$cur_mtime" "$v_width" "$v_height" "$duration" "$current_size" "$target_rel_path" "$v_codec"
        LAST_COMPLETED_FILE="$target_rel_path"
        LAST_COMPLETED_STATUS="fast_path"
        LAST_COMPLETED_AT="$(date +%s)"
        LAST_ERROR=""
        if [ "$IS_SCANNING" = "true" ]; then
            write_status "scanning" "" ""
        else
            write_status "idle" "" ""
        fi
        cleanup_tmp
        return 0
    fi

    if [ "$encoded_codec" != "h264_copy" ] && [ "$video_stream_compatible" = "true" ] && [ "$format_compatible" != "true" ] && [ "$new_size" -ge "$current_size" ] 2>/dev/null; then
        local tmp_remux="${tmp_out}.remux"
        register_tmp "$tmp_remux"
        rm -f -- "$tmp_remux"
        if run_throttled ffmpeg -nostdin -y -v error -protocol_whitelist file,pipe \
            -i "$filepath" \
            -map "0:${v_index}" -c:v copy \
            "${audio_args[@]}" \
            -dn -sn -map_metadata -1 -metadata comment=wp-optimized -movflags +faststart \
            -f mp4 "$tmp_remux" && [ -s "$tmp_remux" ]; then
            local remux_size
            remux_size="$(get_file_size "$tmp_remux")"
            if [ "$remux_size" -lt "$new_size" ] 2>/dev/null; then
                mv -f -- "$tmp_remux" "$tmp_out"
                new_size="$remux_size"
                encoded_codec="h264_copy"
                log_msg "INFO" "Using lossless H.264 remux ($target_rel_path: ${remux_size} bytes vs larger re-encode)"
            else
                rm -f -- "$tmp_remux"
            fi
        else
            rm -f -- "$tmp_remux"
        fi
    fi

    # Re-probe and extract poster from staged output before the atomic swap so the queue job is ready immediately
    local final_probe final_w final_h final_dur
    final_probe="$(ffprobe -v quiet -protocol_whitelist file,pipe -print_format json -show_format -show_streams -- "$tmp_out" 2>/dev/null || true)"
    final_w="$(printf '%s' "$final_probe" | jq -r '[.streams[] | select(.codec_type=="video")][0].width // 0' 2>/dev/null || echo "$eff_w")"
    final_h="$(printf '%s' "$final_probe" | jq -r '[.streams[] | select(.codec_type=="video")][0].height // 0' 2>/dev/null || echo "$eff_h")"
    final_dur="$(printf '%s' "$final_probe" | jq -r '(.format.duration // "0") | tonumber? // 0' 2>/dev/null || echo "$duration")"

    if [ "$CFG_GENERATE_POSTER" = "true" ]; then
        if extract_poster "$tmp_out" "$final_dur" "$poster_path"; then
            poster_rel_path="$(get_rel_path "$poster_path")"
        fi
    fi

    # Update timestamp before atomic move and record ONLY the final optimized size
    touch -- "$tmp_out"
    new_size="$(get_file_size "$tmp_out")"
    new_mtime="$(get_file_mtime "$tmp_out")"
    record_processed_sig "$target_rel_path" "$new_size" "$new_mtime"
    if [ "$target_rel_path" != "$rel_path" ]; then
        record_processed_sig "$rel_path" "$current_size" "$current_mtime"
    fi

    mv -f -- "$tmp_out" "$target_file"

    enqueue_job "$target_rel_path" "$poster_rel_path" "transcoded" "$encoded_codec" "$new_size" "$new_mtime" "$final_w" "$final_h" "$final_dur" "$current_size" "$rel_path" "$v_codec"
    LAST_COMPLETED_FILE="$target_rel_path"
    LAST_COMPLETED_STATUS="transcoded"
    LAST_COMPLETED_AT="$(date +%s)"
    LAST_ERROR=""
    if [ "$IS_SCANNING" = "true" ]; then
        write_status "scanning" "" ""
    else
        write_status "idle" "" ""
    fi
    cleanup_tmp
    return 0
}

migrate_legacy_state_files() {
    mkdir -p -- "$STATE_DIR" 2>/dev/null || true

    local legacy_processed="${UPLOADS_DIR}/.sidecar-video-optimizer-processed.log"
    if [ -f "$legacy_processed" ]; then
        if [ ! -f "$PROCESSED_LOG" ]; then
            if mv -f -- "$legacy_processed" "$PROCESSED_LOG"; then
                log_msg "INFO" "Migrated legacy processed log to $PROCESSED_LOG"
            fi
        else
            rm -f -- "$legacy_processed"
        fi
    fi

    local legacy_queue="${UPLOADS_DIR}/.sidecar-video-optimizer.queue"
    if [ -f "$legacy_queue" ]; then
        if [ ! -f "$QUEUE_FILE" ]; then
            if mv -f -- "$legacy_queue" "$QUEUE_FILE"; then
                log_msg "INFO" "Migrated legacy sync queue to $QUEUE_FILE"
            fi
        else
            if [ -s "$legacy_queue" ]; then
                cat -- "$legacy_queue" >> "$QUEUE_FILE"
            fi
            rm -f -- "$legacy_queue"
        fi
    fi

    local legacy_processing="${UPLOADS_DIR}/.sidecar-video-optimizer.queue.processing"
    local target_processing="${STATE_DIR}/queue.processing"
    if [ -f "$legacy_processing" ]; then
        if [ ! -f "$target_processing" ]; then
            mv -f -- "$legacy_processing" "$target_processing" || true
        else
            rm -f -- "$legacy_processing"
        fi
    fi

    local legacy_file
    for legacy_file in \
        "${UPLOADS_DIR}/.sidecar-video-optimizer-config.json" \
        "${UPLOADS_DIR}/.sidecar-video-optimizer-status.json" \
        "${UPLOADS_DIR}/.sidecar-video-optimizer.scan" \
        "${UPLOADS_DIR}/.sidecar-video-optimizer-config.json.tmp" \
        "${UPLOADS_DIR}/.sidecar-video-optimizer.queue.tmp" \
        "${UPLOADS_DIR}/.sidecar-video-optimizer.scan.tmp"; do
        [ -e "$legacy_file" ] && rm -f -- "$legacy_file"
    done
}

scan_existing_videos() {
    log_msg "INFO" "Scanning existing files in $UPLOADS_DIR..."
    load_config
    local file
    while IFS= read -r -d '' file; do
        is_supported_video "$file" || continue
        process_video "$file" || log_msg "WARN" "Failed processing existing file: $file"
    done < <(find "$UPLOADS_DIR" -path "${UPLOADS_DIR}/.svopt" -prune -o -type f -print0 2>/dev/null)
}

handle_scan_trigger() {
    local -a requested_paths=()
    local scan_mode="full"
    local line clean_line
    if [ -f "$SCAN_TRIGGER_FILE" ]; then
        while IFS= read -r line || [ -n "$line" ]; do
            clean_line="$(trim_ws "$line")"
            if [ "$clean_line" = "# svopt-mode: targeted" ]; then
                scan_mode="targeted"
                continue
            fi
            clean_line="${clean_line#./}"
            clean_line="${clean_line#/}"
            case "$clean_line" in
                ""|"#"*|*".."*) continue ;;
            esac
            requested_paths+=("$clean_line")
        done < "$SCAN_TRIGGER_FILE"
    fi

    rm -f "$SCAN_TRIGGER_FILE"
    if [ "$scan_mode" = "targeted" ]; then
        log_msg "INFO" "Targeted recovery scan requested via $SCAN_TRIGGER_FILE (${#requested_paths[@]} paths)"
    else
        log_msg "INFO" "Manual scan requested via $SCAN_TRIGGER_FILE (${#requested_paths[@]} targeted paths)"
    fi
    IS_SCANNING="true"
    write_status "scanning" "" ""

    local req_rel req_abs
    if [ "${#requested_paths[@]}" -gt 0 ]; then
        for req_rel in "${requested_paths[@]}"; do
            req_abs="${UPLOADS_DIR}/${req_rel}"
            if [ -f "$req_abs" ]; then
                process_video "$req_abs" "true" || log_msg "WARN" "Failed processing targeted file: $req_abs"
            fi
        done
    fi

    if [ "$scan_mode" != "targeted" ]; then
        scan_existing_videos
    fi
    IS_SCANNING="false"
    load_config
    if [ "$CFG_ENABLED" != "true" ]; then
        write_status "paused" "" ""
    else
        write_status "idle" "" ""
    fi
}

main() {
    if [ "${1:-}" = "--process-once" ]; then
        local force_flag="false"
        local target_arg="${2:-}"
        if [ "${2:-}" = "--force-sync" ]; then
            force_flag="true"
            target_arg="${3:-}"
        fi
        if [ -z "$target_arg" ]; then
            log_msg "ERROR" "Usage: $0 --process-once [--force-sync] <filepath>"
            exit 1
        fi
        mkdir -p -- "$STATE_DIR" 2>/dev/null || true
        process_video "$target_arg" "$force_flag"
        exit $?
    fi

    if [ "${1:-}" = "--process-scan-trigger" ]; then
        WATCHER_STARTED_AT="$(date +%s)"
        migrate_legacy_state_files
        detect_vaapi_available
        load_config
        if [ -f "$SCAN_TRIGGER_FILE" ]; then
            handle_scan_trigger
        fi
        exit 0
    fi

    if [ ! -d "$UPLOADS_DIR" ]; then
        log_msg "ERROR" "Uploads directory does not exist: $UPLOADS_DIR"
        exit 1
    fi

    if ! command -v inotifywait >/dev/null 2>&1; then
        log_msg "ERROR" "inotifywait is not installed."
        exit 1
    fi

    WATCHER_STARTED_AT="$(date +%s)"
    migrate_legacy_state_files
    detect_vaapi_available
    detect_nvenc_available
    compute_hw_accel_label
    load_config
    cleanup_orphaned_tmp_files

    log_msg "INFO" "Starting sidecar-video-optimizer watcher on $UPLOADS_DIR (HW=${HW_ACCEL_LABEL} VAAPI=$ENABLE_VAAPI device=$VAAPI_DEVICE NVENC=$ENABLE_NVENC nice=$NICE_LEVEL cores=${CPU_CORES:-all})"
    log_vaapi_driver_info

    if [ "$CFG_ENABLED" != "true" ]; then
        write_status "paused" "" ""
    else
        write_status "idle" "" ""
    fi
    start_heartbeat

    if [ "$CFG_SCAN_EXISTING_ON_START" = "true" ] && [ "$CFG_ENABLED" = "true" ]; then
        IS_SCANNING="true"
        write_status "scanning" "" ""
        scan_existing_videos
        IS_SCANNING="false"
        load_config
        if [ "$CFG_ENABLED" != "true" ]; then
            write_status "paused" "" ""
        else
            write_status "idle" "" ""
        fi
    fi

    if [ -f "$SCAN_TRIGGER_FILE" ]; then
        handle_scan_trigger
    fi

    # Watch recursively for completed writes and moves into /uploads
    local event_file read_rc
    exec 3< <(inotifywait -m -r -q -e close_write -e moved_to --format '%w%f' "$UPLOADS_DIR")
    while true; do
        event_file=""
        read_rc=0
        IFS= read -r -t "$HEARTBEAT_INTERVAL" event_file <&3 || read_rc=$?
        if [ "$read_rc" -eq 0 ]; then
            [ -n "$event_file" ] || continue
            if [ "$event_file" = "$SCAN_TRIGGER_FILE" ]; then
                handle_scan_trigger
            elif [ "$event_file" = "$CONFIG_FILE" ]; then
                load_config
                if [ "$CFG_ENABLED" != "true" ]; then
                    write_status "paused" "" ""
                else
                    write_status "idle" "" ""
                fi
            else
                case "$event_file" in
                    "${STATE_DIR}"/*|*/.svopt/*) continue ;;
                esac
                process_video "$event_file" || log_msg "WARN" "Error processing $event_file"
            fi
        elif [ "$read_rc" -gt 128 ]; then
            if [ -f "$SCAN_TRIGGER_FILE" ]; then
                handle_scan_trigger
            else
                load_config
                if [ "$CFG_ENABLED" != "true" ]; then
                    write_status "paused" "" ""
                else
                    write_status "idle" "" ""
                fi
            fi
        else
            break
        fi
    done
    exec 3<&-
}

main "$@"
