# Sidecar Video Optimizer

Automatically convert uploaded WordPress videos into smaller, universally playable MP4 files and generate poster images — powered by your own Docker container instead of paid cloud APIs.

> **Two parts work together:** You install the **WordPress plugin** (`plugin/`) and run the companion **Docker container** (`ghcr.io/erbros/sidecar-video-optimizer:latest`, available for both `linux/amd64` and `linux/arm64`). The container can run on the same server as WordPress or on a completely different server, NAS, or home computer.

- **Source & Issues:** <https://github.com/Erbros/sidecar-video-optimizer>
- **Docker Image:** `ghcr.io/erbros/sidecar-video-optimizer:latest` (`linux/amd64` + `linux/arm64`)
- **License:** GPL-3.0-or-later

## What It Does

1. **Upload videos normally in WordPress** — works from the Media Library and directly inside the Gutenberg Video block (supports `.mp4`, `.mov`, `.m4v`, `.webm`, `.mkv`, `.avi`, and more).
2. **Automatic optimization in the background** — the Docker container converts large, incompatible, or poorly compressed videos (such as iPhone HEVC `.mov` files or high-bitrate screen recordings) into web-friendly H.264 MP4s (`yuv420p`, BT.709 color, `+faststart`, stereo 48 kHz AAC audio) capped to your chosen resolution and bitrate.
3. **Never wastes space or bandwidth** — already-optimal videos are approved without re-encoding (`fast_path`), and an automatic size guard ensures a re-encoded video never replaces a smaller original.
4. **Automatic poster & featured images** — extracts a `-poster.jpg` thumbnail frame and optionally sets it as the post's Featured Image when unset.
5. **Live WordPress sync** — updates attachment metadata, refreshes video blocks automatically while you edit, shows optimization status and storage savings in the Media Library, and prevents stale browser caches with `?v=<size>-<mtime>`.

## Two Ways to Run It

### Option 1: Local Sidecar (Same Server — Recommended when possible)

WordPress and the Docker container run on the same host and share the `wp-content/uploads` folder.

- **Best when:** You self-host WordPress with Docker on the same machine.
- **Benefit:** **Zero network transfer** and fastest turnaround — files stay on local disk.

**Quick start:**
1. Copy [docker-compose.example.yml](docker-compose.example.yml) to `docker-compose.yml` and adjust `PUID`/`PGID` (default `33:33` for `www-data`). Remove the `devices` block if your host has no Intel GPU.
2. Start the stack with `docker compose up -d`.
3. Install and activate the plugin in WordPress, then review **Settings → Sidecar Video Optimizer** (defaults to **Local Sidecar**).

---

### Option 2: Remote Worker (`MODE=remote` — Separate Servers / Shared Hosting)

WordPress runs anywhere (shared hosting, managed VPS, cloud server) and your Docker worker runs somewhere else (a home server, NAS, or separate GPU box).

- **Best when:** Your web host doesn't let you run Docker or lacks CPU/GPU power for video encoding.
- **No open ports required on the worker:** The container polls WordPress outward over HTTPS using replay-safe HMAC-SHA256 authentication.
- **Smart bandwidth savings:** Before downloading an MP4 to the remote worker, WordPress inspects the MP4 headers in pure PHP. If the video was already optimized—or is already a compliant 8-bit H.264 MP4 at or below 80% of your max bitrate—the full video download and chunked re-upload are skipped (only a small HTTP byte-range read is used if a poster image is needed).
- **One worker, multiple sites:** Connect additional WordPress sites with `WP_SITE_1_URL` / `WP_SITE_1_SECRET`, `WP_SITE_2_URL` / `WP_SITE_2_SECRET`, etc. (or `*_SECRET_FILE` for Docker Secrets).

**Quick start:**
1. Install and activate the plugin in WordPress, open **Settings → Sidecar Video Optimizer**, and set **Deployment Mode** to **Remote Worker**.
2. Copy the **WordPress URL (`WP_URL`)**, **Shared Secret (`WP_SECRET`)**, and ready-made Compose snippet shown on the settings page (see also [docker-compose.remote.example.yml](docker-compose.remote.example.yml)).
3. Start the worker container (`MODE=remote`) on your Docker host. It will appear as **Online** on your WordPress settings page within ~45 seconds.

## Hardware Acceleration (Optional)

- **Intel Quick Sync & AMD Radeon (VAAPI):** Pass `/dev/dri:/dev/dri` in `docker-compose.yml` (`ENABLE_VAAPI=true`). No `privileged: true` is required — the entrypoint automatically adds the container user to the render device group before dropping root privileges. On Intel and AMD GPUs, Mesa/iHD/VAAPI is detected automatically; if a codec isn't supported for hardware decode (such as AV1 or ProRes), it seamlessly falls back to software decode + VAAPI encode or `libx264` CPU encoding.
- **NVIDIA GPUs (NVENC):** Install the NVIDIA Container Toolkit on the host and expose your GPU (`gpus: all` or `NVIDIA_VISIBLE_DEVICES=all` with `ENABLE_NVENC=auto` or `"true"`). The worker automatically uses `h264_nvenc` with preset `p4` and falls back to VAAPI or `libx264` CPU on failure.
- **ARM64 / CPU-only hosts:** Omit GPU devices (`ENABLE_VAAPI=false`, `ENABLE_NVENC=auto`). The container uses `libx264` CPU encoding automatically.

## Environment Variables

Most video quality, dimension, format, and poster options are managed directly in WordPress (**Settings → Sidecar Video Optimizer**). The variables below configure the container itself (and serve as defaults when no WordPress config file is present):

| Variable | Default | Description |
| --- | --- | --- |
| `MODE` | `local` | `local` (shared `/uploads` volume) or `remote` (pull-based HTTPS worker). |
| `PUID` / `PGID` | `33` / `33` | UID/GID matching WordPress uploads ownership (`www-data` is `33:33`). |
| `UPLOADS_DIR` | `/uploads` | Shared WordPress uploads mount path inside the container (`MODE=local`). |
| `WORK_DIR` | `/tmp/svopt-work` | Temporary per-job scratch directory (`MODE=remote`). |
| `WP_URL` / `WP_SECRET` | `""` | WordPress site URL and shared secret (`MODE=remote`; also supports `WP_SECRET_FILE`). |
| `WP_SITE_N_URL` / `WP_SITE_N_SECRET` | `""` | Additional WordPress sites (`WP_SITE_1_URL`, etc.; also supports `*_SECRET_FILE`). |
| `POLL_INTERVAL` / `POLL_IDLE_INTERVAL` | `15` / `45` | Active vs. idle queue polling intervals in seconds (`MODE=remote`). |
| `CHUNK_SIZE_MB` | `5` | Max upload chunk size in MB (`MODE=remote`, auto-capped below PHP limits). |
| `ALLOW_INSECURE_HTTP` | `false` | Allow plain `http://` in `MODE=remote` (for local development or private LAN/VPN testing only). |
| `WORKER_ID` | `""` | Optional worker label shown in logs and WordPress status. |
| `ENABLE_VAAPI` | `true` | Enable Intel / AMD VAAPI hardware acceleration when `/dev/dri` is mounted. |
| `VAAPI_DEVICE` | `/dev/dri/renderD128` | Render node path for VAAPI encoding. |
| `ENABLE_NVENC` | `auto` | `auto` (use when NVIDIA GPU is exposed), `true`, or `false` for `h264_nvenc`. |
| `NVENC_PRESET` | `p4` | FFmpeg `h264_nvenc` preset (`p1`–`p7`). |
| `VAAPI_STALL_SECONDS` | `30` | Timeout before aborting a stalled GPU encode job and falling back. |
| `CPU_CORES` | `""` | Optional `taskset -c` core pinning (e.g. `0,1`). |
| `NICE_LEVEL` | `19` | Process `nice` priority for background encoding. |
| `MAX_WIDTH` / `MAX_HEIGHT` | `1920` / `1080` | Default max landscape resolution (swapped automatically for portrait videos). |
| `MAX_BITRATE` | `6000000` | Fast-path bitrate ceiling in bps (6.0 Mbps). |
| `TRANSCODE_MAX_BITRATE` | `6000000` | Max target video bitrate ceiling in bps during transcoding (6.0 Mbps). |
| `CRF` / `VAAPI_QP` | `23` / `24` | Quality targets for `libx264` CPU and GPU (`h264_vaapi` / `h264_nvenc`) encoding. |
| `AUDIO_BITRATE` | `128k` | AAC audio bitrate (`96k`, `128k`, or `192k`). |
| `ALLOWED_EXTENSIONS` | `mp4,mov,m4v,webm,mkv,avi,3gp,3g2,wmv,ogv,mpg,mpeg,flv` | Fallback comma-separated extensions (overridden by WordPress settings). |
| `GENERATE_POSTER` | `true` | Extract `<name>-poster.jpg` thumbnail frames. |
| `POSTER_POSITION_PERCENT` | `25` | Frame seek position percentage (`0–95`). |
| `SCAN_EXISTING_ON_START` | `false` | Scan existing files in `/uploads` on container startup (overridden by WordPress settings). |
| `SETTLE_SECONDS` | `2` | Wait time after file writes finish before probing (`MODE=local`). |
| `HEARTBEAT_INTERVAL` | `15` | Status file update interval in seconds (`MODE=local`). |
| `LOG_LEVEL` | `info` | Logging verbosity (`info` or `debug`). |

## Troubleshooting

- **WP-CLI Commands:**
  - `wp svopt status` (`--format=table|json|yaml`) — Inspect worker state, GPU acceleration label, queue counts, and storage savings.
  - `wp svopt scan` (`--requeue-failed`) — Queue unprocessed videos in Remote Mode or write the scan trigger file in Local Mode.
  - `wp svopt sync` — Flush completed jobs in Local Mode or run stale staging/job cleanup in Remote Mode.
  - `wp svopt retry-failed` — Reset failed jobs (or stuck local retry counters) back to pending.
- **Test a single file manually inside the container (`MODE=local`):**
  ```bash
  docker compose exec sidecar-video-optimizer /usr/local/bin/watch-videos.sh --process-once /uploads/2026/12/sample.mp4
  ```
- **Re-uploading a deleted video:** In `MODE=local`, `wp-content/uploads/.svopt/processed.log` tracks `<rel_path>|<size>|<mtime>`. If you delete and re-upload a file with the same name, the new modification time ensures it is checked automatically. In `MODE=remote`, each upload creates a fresh job automatically.
- **Protecting `/wp-content/uploads/.svopt/` on Nginx:** Apache sites are protected automatically via `.svopt/.htaccess`. If you run WordPress behind Nginx, add the following block inside your `server {}` configuration so internal config, queue, and status files are never served publicly:
  ```nginx
  location ^~ /wp-content/uploads/.svopt/ {
      deny all;
      return 403;
  }
  ```
- **Container offline during an upload:** WordPress uploads never fail if the container is down. In `MODE=local`, missed `pending` uploads are automatically queued for targeted scanning once the container comes back online; in `MODE=remote`, jobs stay in WordPress's queue until a worker connects.
