#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WATCH_SCRIPT="$REPO_ROOT/docker/watch-videos.sh"

TEST_DIR="$(mktemp -d)"
trap 'rm -rf "$TEST_DIR"' EXIT
mkdir -p "$TEST_DIR/2026/12"

export UPLOADS_DIR="$TEST_DIR"
export STATE_DIR="$TEST_DIR/.svopt"
mkdir -p "$STATE_DIR"
export CONFIG_FILE="$STATE_DIR/config.json"
export QUEUE_FILE="$STATE_DIR/queue"
export PROCESSED_LOG="$STATE_DIR/processed.log"
export STATUS_FILE="$STATE_DIR/status.json"
export SCAN_TRIGGER_FILE="$STATE_DIR/scan"
export ENABLE_VAAPI=false
export SETTLE_SECONDS=0
export LOG_LEVEL=debug

cat > "$CONFIG_FILE" <<'EOF'
{
  "enabled": true,
  "max_width": 1920,
  "max_height": 1080,
  "max_bitrate": 6000000,
  "transcode_max_bitrate": 6000000,
  "crf": 23,
  "vaapi_qp": 24,
  "prefer_vaapi": false,
  "audio_bitrate": "128k",
  "generate_poster": true,
  "poster_position_percent": 25
}
EOF

HAS_DISPLAY_ROT="false"
if ffmpeg -hide_banner -h full 2>&1 | grep -F -- '-display_rotation' >/dev/null; then
  HAS_DISPLAY_ROT="true"
fi

make_rotated_copy() {
  local src="$1" dst="$2" fmt="$3"
  if [ "$HAS_DISPLAY_ROT" = "true" ]; then
    ffmpeg -nostdin -y -v error -display_rotation:v:0 90 -noautorotate -i "$src" -c copy -f "$fmt" "$dst"
  else
    ffmpeg -nostdin -y -v error -i "$src" -c copy -metadata:s:v:0 rotate=90 -f "$fmt" "$dst"
  fi
}

file_size_bytes() {
  wc -c < "$1" | tr -d ' '
}

file_mtime_epoch() {
  if stat -c '%Y' "$1" >/dev/null 2>&1; then
    stat -c '%Y' "$1"
  else
    stat -f '%m' "$1"
  fi
}

# Case A: Full-range MOV (major_brand=qt) with mono 44.1kHz audio + 90deg rotation -> portrait
RAW_A="$TEST_DIR/raw_a.mov"
CASE_A="$TEST_DIR/2026/12/case_a.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=2200x1200:rate=30:duration=2" \
  -f lavfi -i "sine=frequency=440:sample_rate=44100:duration=2" \
  -c:v libx264 -pix_fmt yuvj420p -color_range pc \
  -c:a aac -ac 1 -ar 44100 -b:a 96k \
  -f mov "$RAW_A"
make_rotated_copy "$RAW_A" "$CASE_A" mov
rm -f "$RAW_A"

"$WATCH_SCRIPT" --process-once "$CASE_A"

PROBE_A="$(ffprobe -v quiet -print_format json -show_format -show_streams "$CASE_A")"
A_W="$(printf '%s' "$PROBE_A" | jq -r '[.streams[] | select(.codec_type=="video")][0].width')"
A_H="$(printf '%s' "$PROBE_A" | jq -r '[.streams[] | select(.codec_type=="video")][0].height')"
test "$(printf '%s' "$PROBE_A" | jq -r '[.streams[] | select(.codec_type=="video")][0].codec_name')" = "h264"
test "$(printf '%s' "$PROBE_A" | jq -r '[.streams[] | select(.codec_type=="video")][0].pix_fmt')" = "yuv420p"
test "$(printf '%s' "$PROBE_A" | jq -r '[.streams[] | select(.codec_type=="video")][0].color_range')" = "tv"
test "$(printf '%s' "$PROBE_A" | jq -r '[.streams[] | select(.codec_type=="video")][0].color_space')" = "bt709"
test "$(printf '%s' "$PROBE_A" | jq -r '[.streams[] | select(.codec_type=="audio")][0].codec_name')" = "aac"
test "$(printf '%s' "$PROBE_A" | jq -r '[.streams[] | select(.codec_type=="audio")][0].channels')" = "2"
test "$(printf '%s' "$PROBE_A" | jq -r '[.streams[] | select(.codec_type=="audio")][0].sample_rate')" = "48000"
test "$A_W" -le 1080
test "$A_H" -le 1920
test "$A_H" -gt "$A_W"
test "$(printf '%s' "$PROBE_A" | jq -r '.format.tags.comment // ""')" = "wp-optimized"
test -s "$TEST_DIR/2026/12/case_a-poster.jpg"
SIZE_A="$(file_size_bytes "$CASE_A")"
MTIME_A="$(file_mtime_epoch "$CASE_A")"
grep -Fxq -- "2026/12/case_a.mp4|${SIZE_A}|${MTIME_A}" "$PROCESSED_LOG"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .source_codec)" = "h264"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r '.original_size // 0')" -gt 0
jq -e '.state == "idle" and .last_completed_file == "2026/12/case_a.mp4" and .last_completed_status == "transcoded"' "$STATUS_FILE" >/dev/null

# Case B: Deduplication (re-running on already optimized file skips & does not append queue)
BEFORE_Q="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
"$WATCH_SCRIPT" --process-once "$CASE_A"
AFTER_Q="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
test "$BEFORE_Q" = "$AFTER_Q"

# Case C: RPReplay* quirk (keep landscape width > height despite rotation tag)
RAW_C="$TEST_DIR/raw_c.mp4"
CASE_C="$TEST_DIR/2026/12/RPReplay_Final123.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=1280x720:rate=30:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -f mp4 "$RAW_C"
make_rotated_copy "$RAW_C" "$CASE_C" mp4
rm -f "$RAW_C"
"$WATCH_SCRIPT" --process-once "$CASE_C"
PROBE_C="$(ffprobe -v quiet -print_format json -show_streams "$CASE_C")"
test "$(printf '%s' "$PROBE_C" | jq -r '[.streams[] | select(.codec_type=="video")][0].width')" = "1280"
test "$(printf '%s' "$PROBE_C" | jq -r '[.streams[] | select(.codec_type=="video")][0].height')" = "720"

# Case D: Fast-path compliant silent MP4
CASE_D="$TEST_DIR/2026/12/compliant_silent.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=1280x720:rate=30:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -maxrate 1200k -bufsize 1600k \
  -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
  -an -f mp4 "$CASE_D"
"$WATCH_SCRIPT" --process-once "$CASE_D"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "fast_path"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r '.original_size // 0')" -gt 0
test -s "$TEST_DIR/2026/12/compliant_silent-poster.jpg"

# Case E: Unicode + brackets filename (fixed-string .sidecar-video-optimizer-processed.log & deduplication)
CASE_E="$TEST_DIR/2026/12/The Best Bodø⧸Glimt Goals (2023-25) [b-rT4kF-Vk0].mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=1280x720:rate=30:duration=2" \
  -c:v libx264 -pix_fmt yuvj420p -color_range pc \
  -an -f mp4 "$CASE_E"
"$WATCH_SCRIPT" --process-once "$CASE_E"
PROBE_E="$(ffprobe -v quiet -print_format json -show_format -show_streams "$CASE_E")"
test "$(printf '%s' "$PROBE_E" | jq -r '[.streams[] | select(.codec_type=="video")][0].codec_name')" = "h264"
test "$(printf '%s' "$PROBE_E" | jq -r '[.streams[] | select(.codec_type=="video")][0].pix_fmt')" = "yuv420p"
test "$(printf '%s' "$PROBE_E" | jq -r '[.streams[] | select(.codec_type=="video")][0].color_range')" = "tv"
test "$(printf '%s' "$PROBE_E" | jq -r '[.streams[] | select(.codec_type=="video")][0].color_space')" = "bt709"
test -s "$TEST_DIR/2026/12/The Best Bodø⧸Glimt Goals (2023-25) [b-rT4kF-Vk0]-poster.jpg"
SIZE_E="$(file_size_bytes "$CASE_E")"
MTIME_E="$(file_mtime_epoch "$CASE_E")"
grep -Fxq -- "2026/12/The Best Bodø⧸Glimt Goals (2023-25) [b-rT4kF-Vk0].mp4|${SIZE_E}|${MTIME_E}" "$PROCESSED_LOG"

BEFORE_QE="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
"$WATCH_SCRIPT" --process-once "$CASE_E"
AFTER_QE="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
test "$BEFORE_QE" = "$AFTER_QE"

# Case F: Already wp-optimized video missing from processed log -> fast_path sync without re-encode
rm -f "$PROCESSED_LOG"
BEFORE_QF="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
"$WATCH_SCRIPT" --process-once "$CASE_A"
AFTER_QF="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
test "$AFTER_QF" -eq "$((BEFORE_QF + 1))"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "fast_path"
test "$(file_size_bytes "$CASE_A")" = "$SIZE_A"
MTIME_A="$(file_mtime_epoch "$CASE_A")"
grep -Fxq -- "2026/12/case_a.mp4|${SIZE_A}|${MTIME_A}" "$PROCESSED_LOG"

"$WATCH_SCRIPT" --process-once "$CASE_A"
AFTER_QF2="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
test "$AFTER_QF" = "$AFTER_QF2"

# Simulate delete + re-upload of same path & byte size with a newer mtime -> must re-process
OLD_MTIME_D="$(file_mtime_epoch "$CASE_D")"
NEW_MTIME_D="$((OLD_MTIME_D + 5))"
touch -d "@${NEW_MTIME_D}" "$CASE_D" 2>/dev/null || touch -t "$(date -r "$NEW_MTIME_D" '+%Y%m%d%H%M.%S')" "$CASE_D"
BEFORE_MTIME_TEST="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
"$WATCH_SCRIPT" --process-once "$CASE_D"
AFTER_MTIME_TEST="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
test "$AFTER_MTIME_TEST" -eq "$((BEFORE_MTIME_TEST + 1))"
SIZE_D="$(file_size_bytes "$CASE_D")"
CUR_MTIME_D="$(file_mtime_epoch "$CASE_D")"
grep -Fxq -- "2026/12/compliant_silent.mp4|${SIZE_D}|${CUR_MTIME_D}" "$PROCESSED_LOG"

# Case G: Pre-existing .mov attachment -> transcodes to .mp4 with source_rel_path, and --force-sync re-syncs without re-encoding
CASE_G_MOV="$TEST_DIR/2026/12/legacy_clip.mov"
CASE_G_MP4="$TEST_DIR/2026/12/legacy_clip.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=1280x720:rate=30:duration=2" \
  -f lavfi -i "sine=frequency=440:sample_rate=44100:duration=2" \
  -c:v libx264 -pix_fmt yuvj420p -color_range pc \
  -c:a aac -ac 1 -ar 44100 -b:a 96k \
  -f mov "$CASE_G_MOV"

"$WATCH_SCRIPT" --process-once "$CASE_G_MOV"
test -s "$CASE_G_MP4"
test -s "$TEST_DIR/2026/12/legacy_clip-poster.jpg"
PROBE_G="$(ffprobe -v quiet -print_format json -show_format -show_streams "$CASE_G_MP4")"
test "$(printf '%s' "$PROBE_G" | jq -r '[.streams[] | select(.codec_type=="video")][0].codec_name')" = "h264"
test "$(printf '%s' "$PROBE_G" | jq -r '[.streams[] | select(.codec_type=="video")][0].pix_fmt')" = "yuv420p"
test "$(printf '%s' "$PROBE_G" | jq -r '[.streams[] | select(.codec_type=="video")][0].color_range')" = "tv"
test "$(printf '%s' "$PROBE_G" | jq -r '[.streams[] | select(.codec_type=="video")][0].color_space')" = "bt709"
test "$(printf '%s' "$PROBE_G" | jq -r '[.streams[] | select(.codec_type=="audio")][0].codec_name')" = "aac"
test "$(printf '%s' "$PROBE_G" | jq -r '[.streams[] | select(.codec_type=="audio")][0].channels')" = "2"
test "$(printf '%s' "$PROBE_G" | jq -r '[.streams[] | select(.codec_type=="audio")][0].sample_rate')" = "48000"
test "$(printf '%s' "$PROBE_G" | jq -r '.format.tags.comment // ""')" = "wp-optimized"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .rel_path)" = "2026/12/legacy_clip.mp4"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .source_rel_path)" = "2026/12/legacy_clip.mov"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .source_codec)" = "h264"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r '.original_size // 0')" -gt 0

SIZE_G_MP4="$(file_size_bytes "$CASE_G_MP4")"
BEFORE_QG="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
"$WATCH_SCRIPT" --process-once --force-sync "$CASE_G_MOV"
AFTER_QG="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
test "$AFTER_QG" -eq "$((BEFORE_QG + 1))"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .rel_path)" = "2026/12/legacy_clip.mp4"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .source_rel_path)" = "2026/12/legacy_clip.mov"
test "$(file_size_bytes "$CASE_G_MP4")" = "$SIZE_G_MP4"

echo "Case H: Configurable allowed_extensions (.ts ignored until enabled in config)..."
CASE_H_TS="$TEST_DIR/2026/12/broadcast_clip.ts"
CASE_H_MP4="$TEST_DIR/2026/12/broadcast_clip.mp4"
ffmpeg -y -v error \
    -f lavfi -i testsrc=size=1280x720:rate=30:duration=2 \
    -f lavfi -i sine=frequency=440:duration=2 \
    -c:v libx264 -pix_fmt yuv420p -c:a aac -f mpegts "$CASE_H_TS"

BEFORE_QH="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
"$WATCH_SCRIPT" --process-once "$CASE_H_TS"
AFTER_QH_DISABLED="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
test "$AFTER_QH_DISABLED" -eq "$BEFORE_QH"
test ! -e "$CASE_H_MP4"

jq '. + {"allowed_extensions": ["mp4", "mov", "ts"]}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
"$WATCH_SCRIPT" --process-once "$CASE_H_TS"
test -s "$CASE_H_MP4"
test -s "$TEST_DIR/2026/12/broadcast_clip-poster.jpg"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .rel_path)" = "2026/12/broadcast_clip.mp4"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .source_rel_path)" = "2026/12/broadcast_clip.ts"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"

echo "Case I: Enforced transcode_max_bitrate cap during transcoding..."
CASE_I="$TEST_DIR/2026/12/high_motion.mp4"
ffmpeg -nostdin -y -v error \
    -f lavfi -i "nullsrc=size=1920x1080:rate=30:duration=4" \
    -vf "noise=alls=40:allf=t" \
    -c:v libx264 -preset ultrafast -pix_fmt yuv420p -b:v 10000k -maxrate 12000k -bufsize 12000k \
    -an -f mp4 "$CASE_I"
jq '. + {"max_bitrate": 6000000, "transcode_max_bitrate": 1500000, "crf": 18}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
"$WATCH_SCRIPT" --process-once "$CASE_I"
PROBE_I="$(ffprobe -v quiet -print_format json -show_streams "$CASE_I")"
BITRATE_I="$(printf '%s' "$PROBE_I" | jq -r '[.streams[] | select(.codec_type=="video")][0].bit_rate // 0')"
test "$BITRATE_I" -gt 0
test "$BITRATE_I" -lt 2500000

echo "Case J1: Size guard keeps compatible MP4 when re-encode would bloat..."
CASE_J1="$TEST_DIR/2026/12/already_compact.mp4"
ffmpeg -nostdin -y -v error \
    -f lavfi -i "testsrc2=size=1280x720:rate=30:duration=2" \
    -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=2" \
    -c:v libx264 -pix_fmt yuv420p -b:v 1000k -maxrate 1200k -bufsize 2400k \
    -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
    -c:a aac -ac 2 -ar 48000 -b:a 128k \
    -f mp4 "$CASE_J1"
SIZE_J1_ORIG="$(file_size_bytes "$CASE_J1")"
jq '. + {"max_bitrate": 500000, "transcode_max_bitrate": 6000000, "crf": 14}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
"$WATCH_SCRIPT" --process-once "$CASE_J1"
test "$(file_size_bytes "$CASE_J1")" = "$SIZE_J1_ORIG"
test -s "$TEST_DIR/2026/12/already_compact-poster.jpg"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "fast_path"
MTIME_J1="$(file_mtime_epoch "$CASE_J1")"
grep -Fxq -- "2026/12/already_compact.mp4|${SIZE_J1_ORIG}|${MTIME_J1}" "$PROCESSED_LOG"

echo "Case J2: Size guard uses lossless H.264 copy remux for .mov with compatible video stream when re-encode bloats..."
CASE_J2_MOV="$TEST_DIR/2026/12/copy_fallback.mov"
CASE_J2_MP4="$TEST_DIR/2026/12/copy_fallback.mp4"
ffmpeg -nostdin -y -v error \
    -f lavfi -i "testsrc2=size=1280x720:rate=30:duration=2" \
    -f lavfi -i "sine=frequency=440:sample_rate=44100:duration=2" \
    -c:v libx264 -pix_fmt yuv420p -b:v 800k -maxrate 1000k -bufsize 2000k \
    -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
    -c:a aac -ac 1 -ar 44100 -b:a 96k \
    -f mov "$CASE_J2_MOV"
"$WATCH_SCRIPT" --process-once "$CASE_J2_MOV"
test -s "$CASE_J2_MP4"
PROBE_J2="$(ffprobe -v quiet -print_format json -show_format -show_streams "$CASE_J2_MP4")"
test "$(printf '%s' "$PROBE_J2" | jq -r '[.streams[] | select(.codec_type=="audio")][0].codec_name')" = "aac"
test "$(printf '%s' "$PROBE_J2" | jq -r '[.streams[] | select(.codec_type=="audio")][0].channels')" = "2"
test "$(printf '%s' "$PROBE_J2" | jq -r '[.streams[] | select(.codec_type=="audio")][0].sample_rate')" = "48000"
test "$(printf '%s' "$PROBE_J2" | jq -r '.format.tags.comment // ""')" = "wp-optimized"
test "$(printf '%s' "$PROBE_J2" | jq -r '.format.tags.major_brand // ""')" != "qt"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .codec)" = "h264_copy"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .source_codec)" = "h264"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .source_rel_path)" = "2026/12/copy_fallback.mov"

echo "Case K: Targeted recovery scan vs full manual scan and scan_existing_on_start config..."
jq '. + {"max_bitrate": 6000000, "crf": 23, "scan_existing_on_start": false}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"

CASE_K_MISSED="$TEST_DIR/2026/12/missed_during_reboot.mp4"
CASE_K_OLDER="$TEST_DIR/2026/12/older_untracked.mp4"
ffmpeg -nostdin -y -v error \
    -f lavfi -i "testsrc2=size=640x360:rate=30:duration=2" \
    -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=2" \
    -c:v libx264 -pix_fmt yuv420p -c:a ac3 -ac 2 -ar 48000 -b:a 128k \
    -f mp4 "$CASE_K_MISSED"
cp "$CASE_K_MISSED" "$CASE_K_OLDER"

cat > "$SCAN_TRIGGER_FILE" <<'EOF'
# svopt-mode: targeted
# auto-requeue test
2026/12/missed_during_reboot.mp4
EOF
"$WATCH_SCRIPT" --process-scan-trigger
test ! -e "$SCAN_TRIGGER_FILE"

PROBE_K_MISSED="$(ffprobe -v quiet -print_format json -show_format "$CASE_K_MISSED")"
test "$(printf '%s' "$PROBE_K_MISSED" | jq -r '.format.tags.comment // ""')" = "wp-optimized"
test -s "$TEST_DIR/2026/12/missed_during_reboot-poster.jpg"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .rel_path)" = "2026/12/missed_during_reboot.mp4"

PROBE_K_OLDER_BEFORE="$(ffprobe -v quiet -print_format json -show_format "$CASE_K_OLDER")"
test "$(printf '%s' "$PROBE_K_OLDER_BEFORE" | jq -r '.format.tags.comment // ""')" != "wp-optimized"
test ! -e "$TEST_DIR/2026/12/older_untracked-poster.jpg"

cat > "$SCAN_TRIGGER_FILE" <<'EOF'
# scan requested
EOF
"$WATCH_SCRIPT" --process-scan-trigger
test ! -e "$SCAN_TRIGGER_FILE"

PROBE_K_OLDER_AFTER="$(ffprobe -v quiet -print_format json -show_format "$CASE_K_OLDER")"
test "$(printf '%s' "$PROBE_K_OLDER_AFTER" | jq -r '.format.tags.comment // ""')" = "wp-optimized"
test -s "$TEST_DIR/2026/12/older_untracked-poster.jpg"

CFG_SCAN_FALSE="$(bash -c 'eval "$(sed "\$d" "$1")"; load_config; printf "%s" "$CFG_SCAN_EXISTING_ON_START"' _ "$WATCH_SCRIPT")"
test "$CFG_SCAN_FALSE" = "false"

jq '. + {"scan_existing_on_start": true}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
CFG_SCAN_TRUE="$(bash -c 'eval "$(sed "\$d" "$1")"; load_config; printf "%s" "$CFG_SCAN_EXISTING_ON_START"' _ "$WATCH_SCRIPT")"
test "$CFG_SCAN_TRUE" = "true"

ORPHAN_1="$TEST_DIR/2026/12/.aborted.mp4.svopt.tmp"
ORPHAN_2="$TEST_DIR/2026/12/.aborted.mp4.svopt.tmp.remux"
ORPHAN_3="$TEST_DIR/2026/12/.legacy.mp4.wpvo.tmp"
printf 'partial' > "$ORPHAN_1"
printf 'partial' > "$ORPHAN_2"
printf 'partial' > "$ORPHAN_3"
test -s "$CASE_K_MISSED"
bash -c 'eval "$(sed "\$d" "$1")"; cleanup_orphaned_tmp_files' _ "$WATCH_SCRIPT"
test ! -e "$ORPHAN_1"
test ! -e "$ORPHAN_2"
test ! -e "$ORPHAN_3"
test -s "$CASE_K_MISSED"

echo "Case L: Mock NVIDIA NVENC and AMD VAAPI hardware detection, command invocation, and fallback..."
REAL_FFMPEG="$(command -v ffmpeg)"
MOCK_BIN="$TEST_DIR/mock-bin"
mkdir -p "$MOCK_BIN"
MOCK_LOG="$TEST_DIR/mock-ffmpeg.log"

cat > "$MOCK_BIN/vainfo" <<'EOF'
#!/usr/bin/env bash
echo "libva info: VA-API version 1.18.0"
echo "vainfo: Driver version: Mesa Gallium driver 23.2.1 for AMD Radeon Graphics (radeonsi, gfx1030, LLVM 15.0.7)"
EOF
chmod +x "$MOCK_BIN/vainfo"

cat > "$MOCK_BIN/ffmpeg" <<EOF
#!/usr/bin/env bash
args="\$*"
if [[ "\$args" == *"-encoders"* ]]; then
  "$REAL_FFMPEG" -hide_banner -encoders
  echo " V..... h264_nvenc           NVIDIA NVENC H.264 encoder (codec h264)"
  exit 0
fi
if [[ "\$args" == *"-c:v h264_nvenc"* ]] && [[ "\$args" == *"-f null"* ]]; then
  if [ "\${MOCK_NVENC_PROBE_OK:-true}" = "true" ]; then
    exit 0
  fi
  exit 1
fi
if [[ "\$args" == *"-c:v h264_nvenc"* ]]; then
  printf 'NVENC:%s\n' "\$args" >> "$MOCK_LOG"
  if [ "\${MOCK_NVENC_ENCODE_OK:-true}" != "true" ]; then
    exit 1
  fi
  rewritten=()
  for tok in "\$@"; do
    if [ "\$tok" = "h264_nvenc" ]; then
      rewritten+=("libx264")
    elif [[ "\$tok" =~ ^p[1-7]$ ]]; then
      rewritten+=("ultrafast")
    elif [ "\$tok" = "vbr" ]; then
      rewritten+=("-crf")
      continue
    elif [ "\$tok" = "-rc" ]; then
      continue
    elif [ "\$tok" = "-cq" ]; then
      continue
    else
      rewritten+=("\$tok")
    fi
  done
  exec "$REAL_FFMPEG" "\${rewritten[@]}"
fi
if [[ "\$args" == *"h264_vaapi"* ]]; then
  printf 'VAAPI[drv=%s]:%s\n' "\${LIBVA_DRIVER_NAME:-}" "\$args" >> "$MOCK_LOG"
  exit 1
fi
if [[ "\$args" == *"libx264"* ]]; then
  printf 'CPU:%s\n' "\$args" >> "$MOCK_LOG"
fi
exec "$REAL_FFMPEG" "\$@"
EOF
chmod +x "$MOCK_BIN/ffmpeg"

MOCK_DRI="$TEST_DIR/mock-renderD128"
: > "$MOCK_DRI"

CASE_L_BASE="$TEST_DIR/2026/12/gpu_source.mp4"
"$REAL_FFMPEG" -nostdin -y -v error \
    -f lavfi -i "testsrc2=size=1280x720:rate=30:duration=2" \
    -f lavfi -i "sine=frequency=440:sample_rate=44100:duration=2" \
    -c:v libx264 -preset ultrafast -crf 8 -pix_fmt yuv420p -c:a aac -ac 1 -ar 44100 -b:a 96k \
    -f mp4 "$CASE_L_BASE"

jq '. + {"max_bitrate": 500000, "prefer_vaapi": true}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"

# L1: NVENC available -> uses h264_nvenc and reports HW label "NVIDIA NVENC"
CASE_L1="$TEST_DIR/2026/12/nvenc_case.mp4"
cp "$CASE_L_BASE" "$CASE_L1"
: > "$MOCK_LOG"
PATH="$MOCK_BIN:$PATH" ENABLE_NVENC=true ENABLE_VAAPI=false MOCK_NVENC_PROBE_OK=true MOCK_NVENC_ENCODE_OK=true \
    "$WATCH_SCRIPT" --process-once "$CASE_L1"
grep -q '^NVENC:' "$MOCK_LOG"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .codec)" = "h264_nvenc"
test "$(jq -r .hw_accel_label "$STATUS_FILE")" = "NVIDIA NVENC"
test "$(jq -r .nvenc_available "$STATUS_FILE")" = "true"

# L2: NVENC encode fails -> automatically falls back to CPU libx264
CASE_L2="$TEST_DIR/2026/12/nvenc_fallback.mp4"
cp "$CASE_L_BASE" "$CASE_L2"
: > "$MOCK_LOG"
PATH="$MOCK_BIN:$PATH" ENABLE_NVENC=true ENABLE_VAAPI=false MOCK_NVENC_PROBE_OK=true MOCK_NVENC_ENCODE_OK=false \
    "$WATCH_SCRIPT" --process-once "$CASE_L2"
grep -q '^NVENC:' "$MOCK_LOG"
grep -q '^CPU:' "$MOCK_LOG"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .codec)" = "libx264"

# L3: AMD VAAPI detected via vainfo -> labels AMD VAAPI and skips Intel-only i965 fallback before CPU fallback
CASE_L3="$TEST_DIR/2026/12/amd_vaapi_case.mp4"
cp "$CASE_L_BASE" "$CASE_L3"
: > "$MOCK_LOG"
PATH="$MOCK_BIN:$PATH" ENABLE_NVENC=false ENABLE_VAAPI=true VAAPI_DEVICE="$MOCK_DRI" \
    "$WATCH_SCRIPT" --process-once "$CASE_L3"
grep -q '^VAAPI\[drv=\]:' "$MOCK_LOG"
if grep -q '^VAAPI\[drv=i965\]:' "$MOCK_LOG"; then
    echo "ERROR: Intel-only i965 driver should not be retried on AMD VAAPI"
    exit 1
fi
grep -q '^CPU:' "$MOCK_LOG"
test "$(jq -r .vaapi_vendor "$STATUS_FILE")" = "amd"
test "$(jq -r .hw_accel_label "$STATUS_FILE")" = "AMD VAAPI"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .codec)" = "libx264"

# L4: Low-res (320x240) high-bitrate MJPEG scales GPU VBR average target gently instead of 4.5 Mbps
jq '. + {"transcode_max_bitrate": 6000000}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
CASE_L4="$TEST_DIR/2026/12/lowres_mjpeg.mp4"
"$REAL_FFMPEG" -nostdin -y -v error \
    -f lavfi -i "testsrc2=size=320x240:rate=30:duration=2" \
    -c:v mjpeg -q:v 2 -f mp4 "$CASE_L4"
: > "$MOCK_LOG"
PATH="$MOCK_BIN:$PATH" ENABLE_NVENC=true ENABLE_VAAPI=false MOCK_NVENC_PROBE_OK=true MOCK_NVENC_ENCODE_OK=true \
    "$WATCH_SCRIPT" --process-once "$CASE_L4"
L4_BV="$(sed -n 's/.*-b:v \([0-9]*\).*/\1/p' "$MOCK_LOG" | head -n 1)"
test -n "$L4_BV"
test "$L4_BV" -ge 500000
test "$L4_BV" -le 1200000

echo "Case M: Protocol whitelist blocks external/local file references disguised as .mp4..."
CASE_M_FAKE="$TEST_DIR/2026/12/evil_playlist.mp4"
BEFORE_QM="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
cat > "$CASE_M_FAKE" <<'EOF'
#EXTM3U
#EXT-X-VERSION:3
#EXT-X-TARGETDURATION:10
#EXTINF:10.0,
http://127.0.0.1:9/ssrf-test.ts
#EXTINF:10.0,
file:///etc/passwd
#EXT-X-ENDLIST
EOF
if ffmpeg -nostdin -v error -protocol_whitelist file,pipe -i "$CASE_M_FAKE" -f null - 2>/dev/null; then
    echo "ERROR: Direct ffmpeg -protocol_whitelist file,pipe should reject disallowed playlist protocols"
    exit 1
fi
"$WATCH_SCRIPT" --process-once "$CASE_M_FAKE" || true
AFTER_QM="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
test "$BEFORE_QM" = "$AFTER_QM"

echo "Case N: Legacy dotfile migration and .svopt pruning during scan..."
CASE_N_DIR="$(mktemp -d)"
mkdir -p "$CASE_N_DIR/2026/12" "$CASE_N_DIR/.svopt/remote-tmp"
cat > "$CASE_N_DIR/.svopt/config.json" <<'EOF'
{"enabled":true,"allowed_extensions":["mp4"]}
EOF
printf '%s\n' "2026/12/legacy.mp4|1234|1700000000" > "$CASE_N_DIR/.sidecar-video-optimizer-processed.log"
printf '%s\n' '{"rel_path":"2026/12/legacy.mp4","status":"transcoded"}' > "$CASE_N_DIR/.sidecar-video-optimizer.queue"
printf '%s\n' "{}" > "$CASE_N_DIR/.sidecar-video-optimizer-status.json"
: > "$CASE_N_DIR/.svopt/scan"
# Fake .mp4 inside .svopt/remote-tmp must be ignored/pruned, not queued/processed
cp "$CASE_L_BASE" "$CASE_N_DIR/.svopt/remote-tmp/staged.mp4"
UPLOADS_DIR="$CASE_N_DIR" \
STATE_DIR="$CASE_N_DIR/.svopt" \
CONFIG_FILE="$CASE_N_DIR/.svopt/config.json" \
QUEUE_FILE="$CASE_N_DIR/.svopt/queue" \
PROCESSED_LOG="$CASE_N_DIR/.svopt/processed.log" \
STATUS_FILE="$CASE_N_DIR/.svopt/status.json" \
SCAN_TRIGGER_FILE="$CASE_N_DIR/.svopt/scan" \
    "$WATCH_SCRIPT" --process-scan-trigger
test -f "$CASE_N_DIR/.svopt/processed.log"
grep -q '2026/12/legacy.mp4' "$CASE_N_DIR/.svopt/processed.log"
test ! -e "$CASE_N_DIR/.sidecar-video-optimizer-processed.log"
test -f "$CASE_N_DIR/.svopt/queue"
grep -q '2026/12/legacy.mp4' "$CASE_N_DIR/.svopt/queue"
test ! -e "$CASE_N_DIR/.sidecar-video-optimizer.queue"
test ! -e "$CASE_N_DIR/.sidecar-video-optimizer-status.json"
# Confirm staged.mp4 in .svopt/remote-tmp was never added to queue or processed.log
test "$(wc -l < "$CASE_N_DIR/.svopt/queue" | tr -d ' ')" -eq 1
rm -rf "$CASE_N_DIR"

echo "Case O: Re-checking wp-optimized MP4 honors exact resolution and bitrate limits..."
CASE_O="$TEST_DIR/2026/12/recheck_720p.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=1280x720:rate=30:duration=2" \
  -c:v libx264 -pix_fmt yuvj420p -color_range pc -b:v 2200k \
  -an -f mp4 "$CASE_O"

jq '. + {"max_width": 1920, "max_height": 1080, "max_bitrate": 6000000, "transcode_max_bitrate": 6000000, "prefer_vaapi": false, "crf": 18}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
"$WATCH_SCRIPT" --process-once "$CASE_O"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"

SIZE_O_720="$(file_size_bytes "$CASE_O")"
VBR_O_720="$(ffprobe -v quiet -print_format json -show_streams "$CASE_O" | jq -r '[.streams[] | select(.codec_type=="video")][0].bit_rate | tonumber | floor')"
test "$VBR_O_720" -gt 1000000

"$WATCH_SCRIPT" --process-once --force-sync "$CASE_O"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "fast_path"
test "$(file_size_bytes "$CASE_O")" = "$SIZE_O_720"

# If transcode_max_bitrate is lower than the clip's bitrate, but max_bitrate (Fast-Path) is still above it,
# force re-check must still fast-path (same rule for existing and newly uploaded videos)
jq '. + {"max_bitrate": 6000000, "transcode_max_bitrate": 2000000, "crf": 26}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
"$WATCH_SCRIPT" --process-once --force-sync "$CASE_O"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "fast_path"
test "$(file_size_bytes "$CASE_O")" = "$SIZE_O_720"

# Lower max_bitrate (Fast-Path) slightly below the clip's exact video bitrate (5% below, inside the old +8% slack):
# force re-check must now re-transcode using transcode_max_bitrate
TIGHT_FP_O=$(( VBR_O_720 * 95 / 100 ))
jq --argjson fp "$TIGHT_FP_O" '. + {"max_bitrate": $fp, "transcode_max_bitrate": 2000000, "crf": 26}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
"$WATCH_SCRIPT" --process-once --force-sync "$CASE_O"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
test "$(file_size_bytes "$CASE_O")" -lt "$SIZE_O_720"

# Lower max_width/max_height to 640x360 and force re-check: must re-transcode instead of blindly fast-pathing
jq '. + {"max_width": 640, "max_height": 360, "max_bitrate": 6000000, "transcode_max_bitrate": 6000000, "crf": 23}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
"$WATCH_SCRIPT" --process-once --force-sync "$CASE_O"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
PROBE_O="$(ffprobe -v quiet -print_format json -show_streams "$CASE_O")"
test "$(printf '%s' "$PROBE_O" | jq -r '[.streams[] | select(.codec_type=="video")][0].width')" = "640"
test "$(printf '%s' "$PROBE_O" | jq -r '[.streams[] | select(.codec_type=="video")][0].height')" = "360"

echo "Case P: Unsupported/undecodable audio streams (e.g. iPhone Spatial Audio apac) are skipped cleanly..."
jq '. + {"max_width": 1920, "max_height": 1080, "max_bitrate": 6000000, "transcode_max_bitrate": 6000000, "prefer_vaapi": false, "crf": 23}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"

# P1: Stream #0:1 is undecodable apac, Stream #0:2 is valid AAC -> must skip #0:1 and preserve #0:2 AAC
CASE_P1="$TEST_DIR/2026/12/iphone_apac_plus_aac.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=24:duration=2" \
  -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=2" \
  -f lavfi -i "sine=frequency=880:sample_rate=48000:duration=2" \
  -map 0:v:0 -map 1:a:0 -map 2:a:0 \
  -c:v libx264 -pix_fmt yuvj420p -color_range pc -c:a aac -ac 2 -ar 48000 \
  -f mp4 "$CASE_P1"
python3 -c '
import sys
p = sys.argv[1]
data = bytearray(open(p, "rb").read())
idx = data.find(b"mp4a")
assert idx > 0
data[idx:idx+4] = b"apac"
esds = data.find(b"esds", idx, idx + 200)
assert esds > 0
data[esds:esds+4] = b"apca"
open(p, "wb").write(data)
' "$CASE_P1"

"$WATCH_SCRIPT" --process-once "$CASE_P1"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
PROBE_P1="$(ffprobe -v quiet -print_format json -show_streams "$CASE_P1")"
test "$(printf '%s' "$PROBE_P1" | jq -r '[.streams[] | select(.codec_type=="video")][0].codec_name')" = "h264"
test "$(printf '%s' "$PROBE_P1" | jq -r '[.streams[] | select(.codec_type=="audio")] | length')" = "1"
test "$(printf '%s' "$PROBE_P1" | jq -r '[.streams[] | select(.codec_type=="audio")][0].codec_name')" = "aac"

# P2: Only an undecodable apac audio track exists -> must transcode video without audio (-an) instead of failing
CASE_P2="$TEST_DIR/2026/12/iphone_apac_only.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=24:duration=2" \
  -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=2" \
  -map 0:v:0 -map 1:a:0 \
  -c:v libx264 -pix_fmt yuvj420p -color_range pc -c:a aac -ac 2 -ar 48000 \
  -f mp4 "$CASE_P2"
python3 -c '
import sys
p = sys.argv[1]
data = bytearray(open(p, "rb").read())
idx = data.find(b"mp4a")
assert idx > 0
data[idx:idx+4] = b"apac"
esds = data.find(b"esds", idx, idx + 200)
assert esds > 0
data[esds:esds+4] = b"apca"
open(p, "wb").write(data)
' "$CASE_P2"

"$WATCH_SCRIPT" --process-once "$CASE_P2"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
PROBE_P2="$(ffprobe -v quiet -print_format json -show_streams "$CASE_P2")"
test "$(printf '%s' "$PROBE_P2" | jq -r '[.streams[] | select(.codec_type=="video")][0].codec_name')" = "h264"
test "$(printf '%s' "$PROBE_P2" | jq -r '[.streams[] | select(.codec_type=="audio")] | length')" = "0"

# P3: Compliant H.264 MP4 within Fast-Path Max Bitrate carrying an extra apac track -> direct lossless h264_copy remux (no video re-encode)
CASE_P3="$TEST_DIR/2026/12/compliant_h264_with_apac.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=24:duration=2" \
  -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=2" \
  -f lavfi -i "sine=frequency=880:sample_rate=48000:duration=2" \
  -map 0:v:0 -map 1:a:0 -map 2:a:0 \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
  -c:a aac -ac 2 -ar 48000 -b:a 128k \
  -f mp4 "$CASE_P3"
python3 -c '
import sys
p = sys.argv[1]
data = bytearray(open(p, "rb").read())
idx = data.find(b"mp4a")
assert idx > 0
data[idx:idx+4] = b"apac"
esds = data.find(b"esds", idx, idx + 200)
assert esds > 0
data[esds:esds+4] = b"apca"
open(p, "wb").write(data)
' "$CASE_P3"

"$WATCH_SCRIPT" --process-once "$CASE_P3"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .codec)" = "h264_copy"
PROBE_P3="$(ffprobe -v quiet -print_format json -show_format -show_streams "$CASE_P3")"
test "$(printf '%s' "$PROBE_P3" | jq -r '[.streams[] | select(.codec_type=="video")][0].codec_name')" = "h264"
test "$(printf '%s' "$PROBE_P3" | jq -r '[.streams[] | select(.codec_type=="audio")] | length')" = "1"
test "$(printf '%s' "$PROBE_P3" | jq -r '[.streams[] | select(.codec_type=="audio")][0].codec_name')" = "aac"
test "$(printf '%s' "$PROBE_P3" | jq -r '.format.tags.comment // ""')" = "wp-optimized"

echo "Case Q: 44.1 kHz mono/stereo AAC fast-paths cleanly; non-AAC audio triggers h264_copy with logged reason..."
CASE_Q1="$TEST_DIR/2026/12/youtube_44k_aac.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=24:duration=2" \
  -f lavfi -i "sine=frequency=440:sample_rate=44100:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
  -c:a aac -ac 2 -ar 44100 -b:a 128k \
  -f mp4 "$CASE_Q1"
SIZE_Q1="$(file_size_bytes "$CASE_Q1")"
"$WATCH_SCRIPT" --process-once "$CASE_Q1"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "fast_path"
test "$(file_size_bytes "$CASE_Q1")" = "$SIZE_Q1"

CASE_Q1B="$TEST_DIR/2026/12/mono_44k_aac.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=24:duration=2" \
  -f lavfi -i "sine=frequency=440:sample_rate=44100:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
  -c:a aac -ac 1 -ar 44100 -b:a 96k \
  -f mp4 "$CASE_Q1B"
SIZE_Q1B="$(file_size_bytes "$CASE_Q1B")"
"$WATCH_SCRIPT" --process-once "$CASE_Q1B"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "fast_path"
test "$(file_size_bytes "$CASE_Q1B")" = "$SIZE_Q1B"

CASE_Q2="$TEST_DIR/2026/12/non_aac_remux.mp4"
ffmpeg -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=24:duration=2" \
  -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
  -c:a ac3 -ac 2 -ar 48000 -b:a 128k \
  -f mp4 "$CASE_Q2"
Q2_LOG="$("$WATCH_SCRIPT" --process-once "$CASE_Q2" 2>&1)"
grep -q 'reason=audio:ac3/2ch/48000Hz' <<< "$Q2_LOG"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .codec)" = "h264_copy"
PROBE_Q2="$(ffprobe -v quiet -print_format json -show_format -show_streams "$CASE_Q2")"
test "$(printf '%s' "$PROBE_Q2" | jq -r '[.streams[] | select(.codec_type=="audio")][0].codec_name')" = "aac"
test "$(printf '%s' "$PROBE_Q2" | jq -r '[.streams[] | select(.codec_type=="audio")][0].channels')" = "2"
test "$(printf '%s' "$PROBE_Q2" | jq -r '[.streams[] | select(.codec_type=="audio")][0].sample_rate')" = "48000"

echo "Case R: Advanced Encoding Settings (max_fps, remove_audio, encode_preset) across fast-path, remux, GPU, and CPU tiers..."

# R1: max_fps=30 caps a 60 fps clip to 30 fps, leaves a 24 fps compliant clip on fast-path without upsampling,
# and re-encodes a previously wp-optimized 60 fps clip on force re-check
jq '. + {"max_width": 1920, "max_height": 1080, "max_bitrate": 6000000, "transcode_max_bitrate": 6000000, "prefer_vaapi": false, "crf": 23, "max_fps": 30, "encode_preset": "balanced", "remove_audio": false}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"

CASE_R_60="$TEST_DIR/2026/12/adv_60fps.mp4"
"$REAL_FFMPEG" -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=60:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
  -an -f mp4 "$CASE_R_60"
"$WATCH_SCRIPT" --process-once "$CASE_R_60"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
PROBE_R_60="$(ffprobe -v quiet -print_format json -show_streams "$CASE_R_60")"
test "$(printf '%s' "$PROBE_R_60" | jq -r '[.streams[] | select(.codec_type=="video")][0].avg_frame_rate')" = "30/1"

CASE_R_24="$TEST_DIR/2026/12/adv_24fps.mp4"
"$REAL_FFMPEG" -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=24:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
  -an -f mp4 "$CASE_R_24"
SIZE_R_24="$(file_size_bytes "$CASE_R_24")"
"$WATCH_SCRIPT" --process-once "$CASE_R_24"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "fast_path"
test "$(file_size_bytes "$CASE_R_24")" = "$SIZE_R_24"

# Previously wp-optimized 60 fps file re-checked after enabling max_fps=30 must re-transcode down to 30/1
CASE_R_OPT60="$TEST_DIR/2026/12/adv_wpopt_60fps.mp4"
"$REAL_FFMPEG" -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=60:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
  -metadata comment=wp-optimized -an -f mp4 "$CASE_R_OPT60"
"$WATCH_SCRIPT" --process-once --force-sync "$CASE_R_OPT60"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
PROBE_R_OPT60="$(ffprobe -v quiet -print_format json -show_streams "$CASE_R_OPT60")"
test "$(printf '%s' "$PROBE_R_OPT60" | jq -r '[.streams[] | select(.codec_type=="video")][0].avg_frame_rate')" = "30/1"

# R2: remove_audio=true losslessly remuxes compliant H.264 MP4 with audio (h264_copy, reason=remove_audio),
# strips audio during full transcode, and fast-paths already-silent compliant MP4s
jq '. + {"max_fps": 0, "remove_audio": true}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"

CASE_R_STRIP_REMUX="$TEST_DIR/2026/12/adv_strip_remux.mp4"
"$REAL_FFMPEG" -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=24:duration=2" \
  -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
  -c:a aac -ac 2 -ar 48000 -b:a 128k \
  -f mp4 "$CASE_R_STRIP_REMUX"
R_STRIP_LOG="$("$WATCH_SCRIPT" --process-once "$CASE_R_STRIP_REMUX" 2>&1)"
grep -q 'reason=remove_audio' <<< "$R_STRIP_LOG"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .codec)" = "h264_copy"
PROBE_R_STRIP="$(ffprobe -v quiet -print_format json -show_streams "$CASE_R_STRIP_REMUX")"
test "$(printf '%s' "$PROBE_R_STRIP" | jq -r '[.streams[] | select(.codec_type=="audio")] | length')" = "0"

CASE_R_STRIP_TRANS="$TEST_DIR/2026/12/adv_strip_transcode.mp4"
"$REAL_FFMPEG" -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=24:duration=2" \
  -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=2" \
  -c:v libx264 -pix_fmt yuvj420p -color_range pc -c:a aac -ac 2 -ar 48000 -b:a 128k \
  -f mp4 "$CASE_R_STRIP_TRANS"
"$WATCH_SCRIPT" --process-once "$CASE_R_STRIP_TRANS"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "transcoded"
PROBE_R_STRIP_T="$(ffprobe -v quiet -print_format json -show_streams "$CASE_R_STRIP_TRANS")"
test "$(printf '%s' "$PROBE_R_STRIP_T" | jq -r '[.streams[] | select(.codec_type=="audio")] | length')" = "0"

CASE_R_SILENT="$TEST_DIR/2026/12/adv_already_silent.mp4"
"$REAL_FFMPEG" -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=24:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -colorspace bt709 -color_primaries bt709 -color_trc bt709 -color_range tv \
  -an -f mp4 "$CASE_R_SILENT"
SIZE_R_SILENT="$(file_size_bytes "$CASE_R_SILENT")"
"$WATCH_SCRIPT" --process-once "$CASE_R_SILENT"
test "$(tail -n 1 "$QUEUE_FILE" | jq -r .status)" = "fast_path"
test "$(file_size_bytes "$CASE_R_SILENT")" = "$SIZE_R_SILENT"

# R3: encode_preset maps fast -> NVENC p3 / libx264 faster, quality -> NVENC p6 / libx264 slow
jq '. + {"max_bitrate": 500000, "prefer_vaapi": true, "max_fps": 0, "remove_audio": false, "encode_preset": "fast"}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
CASE_R_FAST="$TEST_DIR/2026/12/adv_preset_fast.mp4"
cp "$CASE_L_BASE" "$CASE_R_FAST"
: > "$MOCK_LOG"
PATH="$MOCK_BIN:$PATH" ENABLE_NVENC=true ENABLE_VAAPI=false MOCK_NVENC_PROBE_OK=true MOCK_NVENC_ENCODE_OK=false \
    "$WATCH_SCRIPT" --process-once "$CASE_R_FAST"
grep -q '^NVENC:.*-preset p3 ' "$MOCK_LOG"
grep -q '^CPU:.*-preset faster ' "$MOCK_LOG"

jq '. + {"encode_preset": "quality"}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
CASE_R_QUAL="$TEST_DIR/2026/12/adv_preset_quality.mp4"
cp "$CASE_L_BASE" "$CASE_R_QUAL"
: > "$MOCK_LOG"
PATH="$MOCK_BIN:$PATH" ENABLE_NVENC=true ENABLE_VAAPI=false MOCK_NVENC_PROBE_OK=true MOCK_NVENC_ENCODE_OK=false \
    "$WATCH_SCRIPT" --process-once "$CASE_R_QUAL"
grep -q '^NVENC:.*-preset p6 ' "$MOCK_LOG"
grep -q '^CPU:.*-preset slow ' "$MOCK_LOG"

# R4: VAAPI mock command line preserves scale_vaapi on hw decode and passes -r 30 when max_fps=30
jq '. + {"max_fps": 30, "encode_preset": "balanced"}' "$CONFIG_FILE" > "${CONFIG_FILE}.tmp"
mv "${CONFIG_FILE}.tmp" "$CONFIG_FILE"
CASE_R_VAAPI60="$TEST_DIR/2026/12/adv_vaapi_60fps.mp4"
"$REAL_FFMPEG" -nostdin -y -v error \
  -f lavfi -i "testsrc2=size=640x360:rate=60:duration=2" \
  -c:v libx264 -pix_fmt yuv420p -b:v 800k -an -f mp4 "$CASE_R_VAAPI60"
: > "$MOCK_LOG"
PATH="$MOCK_BIN:$PATH" ENABLE_NVENC=false ENABLE_VAAPI=true VAAPI_DEVICE="$MOCK_DRI" \
    "$WATCH_SCRIPT" --process-once "$CASE_R_VAAPI60"
grep -q '^VAAPI\[drv=\]:.*-vf scale_vaapi=.* -r 30 ' "$MOCK_LOG"
grep -q '^CPU:.*-vf fps=30,scale=' "$MOCK_LOG"
PROBE_R_VAAPI60="$(ffprobe -v quiet -print_format json -show_streams "$CASE_R_VAAPI60")"
test "$(printf '%s' "$PROBE_R_VAAPI60" | jq -r '[.streams[] | select(.codec_type=="video")][0].avg_frame_rate')" = "30/1"

echo "CI_SMOKE_TEST_PASSED"
