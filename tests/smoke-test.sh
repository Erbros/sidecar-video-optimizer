#!/usr/bin/env bash
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
WATCH_SCRIPT="$REPO_ROOT/docker/watch-videos.sh"

TEST_DIR="$(mktemp -d)"
trap 'rm -rf "$TEST_DIR"' EXIT
mkdir -p "$TEST_DIR/2026/12"

export UPLOADS_DIR="$TEST_DIR"
export CONFIG_FILE="$TEST_DIR/.sidecar-video-optimizer-config.json"
export QUEUE_FILE="$TEST_DIR/.sidecar-video-optimizer.queue"
export PROCESSED_LOG="$TEST_DIR/.sidecar-video-optimizer-processed.log"
export STATUS_FILE="$TEST_DIR/.sidecar-video-optimizer-status.json"
export SCAN_TRIGGER_FILE="$TEST_DIR/.sidecar-video-optimizer.scan"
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
grep -Fxq -- "2026/12/case_a.mp4|${SIZE_A}" "$PROCESSED_LOG"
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
grep -Fxq -- "2026/12/The Best Bodø⧸Glimt Goals (2023-25) [b-rT4kF-Vk0].mp4|${SIZE_E}" "$PROCESSED_LOG"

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
grep -Fxq -- "2026/12/case_a.mp4|${SIZE_A}" "$PROCESSED_LOG"

"$WATCH_SCRIPT" --process-once "$CASE_A"
AFTER_QF2="$(wc -l < "$QUEUE_FILE" | tr -d ' ')"
test "$AFTER_QF" = "$AFTER_QF2"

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
grep -Fxq -- "2026/12/already_compact.mp4|${SIZE_J1_ORIG}" "$PROCESSED_LOG"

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
    -f lavfi -i "sine=frequency=440:sample_rate=44100:duration=2" \
    -c:v libx264 -pix_fmt yuv420p -c:a aac -ac 1 -ar 44100 -b:a 96k \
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

echo "CI_SMOKE_TEST_PASSED"
