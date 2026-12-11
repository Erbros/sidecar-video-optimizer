# Sidecar Video Optimizer

Self-hosted WordPress plugin paired with a lightweight multi-arch Docker sidecar (`ghcr.io/erbros/sidecar-video-optimizer:latest`) that automatically transcodes uploaded videos into universally compatible, web-optimized H.264 MP4 files, generates poster/featured images, and keeps WordPress metadata, Gutenberg blocks, and browser caches cleanly synchronized.

- **Source & Issue Tracker:** <https://github.com/Erbros/sidecar-video-optimizer>
- **Container Image:** `ghcr.io/erbros/sidecar-video-optimizer:latest` (`linux/amd64` + `linux/arm64`)

## Architecture (Phase 1: Local Mode)

1. **Upload & Safe Renaming (WordPress Plugin):**
   - Configurable support for 17 FFmpeg video formats (13 enabled by default, covering WordPress core video formats plus `.mov`, `.m4v`, `.webm`, `.mkv`, `.avi`, `.3gp`, etc.).
   - Hooks both `wp_handle_upload` and `wp_handle_sideload` (Gutenberg/REST API safe) to rename non-MP4 uploads to a unique `.mp4` filename using `wp_unique_filename()`.
2. **Watch & Transcode (Docker Sidecar):**
   - Watches `/uploads` with `inotifywait` for `close_write` and `moved_to`, plus startup cleanup of orphaned `*.svopt.tmp` files.
   - Reads `/uploads/.sidecar-video-optimizer-config.json` (cached by file signature) before processing each video.
   - Uses full-GPU Intel VAAPI (`h264_vaapi` with 30s stall watchdog and automatic `i965` fallback on `amd64`) and automatic `libx264` CPU fallback (`amd64` + `arm64`):
     - BT.709 TV color range (`16–235`) for Safari/iOS hardware decoder compatibility.
     - 48 kHz stereo AAC audio (`128k` default) with silent-video handling.
     - Orientation-aware scaling (`1920x1080` landscape / `1080x1920` portrait) + `RPReplay*` iOS screen recording fix (`-noautorotate`).
     - Fast-path approval for already-compliant H.264 MP4s below `MAX_BITRATE` (`6.0` Mbps default), plus `TRANSCODE_MAX_BITRATE` ceiling (`6.0` Mbps default).
     - Post-transcode size guard (never replaces an already-compatible MP4 with a larger encode) and lossless H.264 stream copy remux (`h264_copy`) when re-encoding non-MP4 containers would bloat.
     - Extracts a `-poster.jpg` frame (default 25% of duration).
   - Appends completed job metadata to `/uploads/.sidecar-video-optimizer.queue` and maintains heartbeat status in `/uploads/.sidecar-video-optimizer-status.json`.
3. **Metadata, Editor Sync & Recovery (WordPress Plugin):**
   - Live Settings dashboard polling `/wp-json/sidecar-video-optimizer/v1/dashboard`, read-only Media Library status/savings/codec column, and live Gutenberg Video block sync (`/status/<id>`) that reloads `<video>` sources cleanly once transcoding completes.
   - Runs `wp_read_video_metadata()` to refresh container metadata, appends `?v=<filesize>-<mtime>` to rendered `<video>` / `<source>` tags without breaking saved block markup, registers `-poster.jpg` inheriting parent dates, sets post Featured Images when unset, and cleans up posters when videos are deleted.
   - Automatically recovers newly uploaded `pending` videos missed during container restarts via targeted `# svopt-mode: targeted` scan triggers, with an opt-in setting for full startup scans (`SCAN_EXISTING_ON_START=false` by default).

## Quick Start

1. Copy [docker-compose.example.yml](docker-compose.example.yml) to `docker-compose.yml` and adjust UID/GID (`PUID`/`PGID`), VAAPI device mapping (`/dev/dri` on `amd64` hosts, omit on `arm64` or CPU-only hosts), and CPU limits.
2. Start the stack:
   ```bash
   docker compose up -d
   ```
3. Activate **Sidecar Video Optimizer** in WordPress Admin and review **Settings -> Sidecar Video Optimizer**.

## Environment Variables (`sidecar-video-optimizer`)

| Variable | Default | Description |
| --- | --- | --- |
| `PUID` / `PGID` | `33` / `33` | UID/GID matching WordPress uploads ownership (`www-data` is `33:33`). |
| `UPLOADS_DIR` | `/uploads` | Shared WordPress uploads mount path inside the sidecar. |
| `ENABLE_VAAPI` | `true` | Enable Intel VAAPI hardware acceleration on `amd64` when `/dev/dri/renderD128` is accessible. |
| `VAAPI_DEVICE` | `/dev/dri/renderD128` | Render node path for VAAPI encoding. |
| `VAAPI_STALL_SECONDS` | `30` | Watchdog timeout (seconds) before aborting a stalled VAAPI attempt and falling back. |
| `CPU_CORES` | `""` | Optional `taskset -c` core list (e.g. `0,1`). |
| `NICE_LEVEL` | `19` | Process `nice` priority for background transcoding. |
| `MAX_WIDTH` / `MAX_HEIGHT` | `1920` / `1080` | Max landscape dimensions (automatically swapped for portrait). |
| `MAX_BITRATE` | `6000000` | Fast-path bitrate ceiling in bps (6.0 Mbps). |
| `TRANSCODE_MAX_BITRATE` | `6000000` | Maximum video bitrate ceiling in bps during transcoding (6.0 Mbps). |
| `CRF` / `VAAPI_QP` | `23` / `24` | Quality targets for `libx264` and `h264_vaapi`. |
| `AUDIO_BITRATE` | `128k` | AAC audio bitrate (`96k`, `128k`, or `192k`). |
| `ALLOWED_EXTENSIONS` | `mp4,mov,m4v,webm,mkv,avi,3gp,3g2,wmv,ogv,mpg,mpeg,flv` | Comma-separated fallback video extensions (overridden by WP plugin config JSON). |
| `GENERATE_POSTER` | `true` | Generate `<name>-poster.jpg` frames. |
| `POSTER_POSITION_PERCENT` | `25` | Frame seek position percentage (`0–95`). |
| `SCAN_EXISTING_ON_START` | `false` | Scan all existing files in `/uploads` at container startup (overridden by WP plugin config JSON). |
| `SETTLE_SECONDS` | `2` | Delay to ensure file writes finish before probing. |
| `HEARTBEAT_INTERVAL` | `15` | Heartbeat touch interval in seconds for `.sidecar-video-optimizer-status.json`. |
| `LOG_LEVEL` | `info` | Logging verbosity (`info` or `debug`). |

## Intel VAAPI Non-Root Setup

The container does **not** require `privileged: true`. On `amd64` Linux hosts with Intel Quick Sync, pass `devices: ["/dev/dri:/dev/dri"]`. On startup, `entrypoint.sh` detects the render device group ID and adds the `www-data`/non-root user to that group before dropping root privileges via `gosu`. On `arm64` or CPU-only hosts, remove the `devices` entry or set `ENABLE_VAAPI=false`; `libx264` CPU encoding works automatically.

## Troubleshooting

- **Manual single-file test inside the container:**
  ```bash
  docker compose exec sidecar-video-optimizer /usr/local/bin/watch-videos.sh --process-once /uploads/2026/12/sample.mp4
  ```
- **Re-processing a deleted/re-uploaded file:** `.sidecar-video-optimizer-processed.log` stores only `<rel_path>|<optimized_size>`, and optimized files carry `-metadata comment="wp-optimized"`. Re-uploading an unoptimized original with the same name will not match either check and will automatically re-optimize.
