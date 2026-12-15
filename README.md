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

### Option 1: Local Sidecar (`MODE=local` — Same Server, Recommended when possible)

WordPress and the Docker container run on the same host and share the `wp-content/uploads` folder.

- **Best when:** You self-host WordPress with Docker on the same machine.
- **How it works:** Uses the exact same authenticated WordPress REST API & job queue as Remote Mode, except the container reads and writes video/poster files directly in `/uploads` with **zero HTTP video transfer** and **zero internal state files** written to `wp-content/uploads/`.
- **Benefit:** Fastest turnaround and zero hosting bandwidth consumption.

**Quick start:**
1. Install and activate the plugin in WordPress, open **Settings → Sidecar Video Optimizer** (defaults to **Local Sidecar**), and copy the **WordPress URL (`WP_URL`)** and one-time **Shared Secret (`WP_SECRET`)**.
2. Copy [docker-compose.example.yml](docker-compose.example.yml) to `docker-compose.yml`, put `WP_SECRET` in `.env`, and adjust `PUID`/`PGID` (default `33:33` for `www-data`). Remove the `devices` block if your host has no Intel/AMD GPU.
3. If using an internal Docker HTTP URL such as `http://wordpress`, enable **Allow HTTP for Worker Connections** in WordPress plugin settings and set `ALLOW_INSECURE_HTTP: "true"` in Docker.
4. Start the stack with `docker compose up -d`. The status banner in WordPress will switch to **Online** within a few seconds.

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

All video resolution, bitrate, quality (CRF/QP), audio bitrate, allowed format, and poster generation options are configured exclusively in WordPress (**Settings → Sidecar Video Optimizer**) and fetched automatically by the container over the authenticated REST API in both modes.

The container only accepts the minimal infrastructure, hardware, and WordPress connection variables below:

| Variable | Default | Description |
| --- | --- | --- |
| `MODE` | `local` | `local` (REST queue + direct `/uploads` disk I/O) or `remote` (REST queue + HTTPS file transfer). |
| `WP_URL` / `WP_SECRET` | `""` | WordPress site URL and shared 256-bit HMAC secret (required in both modes; also supports `WP_SECRET_FILE`). |
| `WP_SITE_N_URL` / `WP_SITE_N_SECRET` | `""` | Additional WordPress sites sharing a Remote Mode worker (`WP_SITE_1_URL`, etc.; also supports `*_SECRET_FILE`). |
| `ALLOW_INSECURE_HTTP` | `false` | Allow plain `http://` for internal Docker networks (e.g. `http://wordpress`), private LAN, or VPN tunnels without TLS. |
| `WORKER_ID` | `""` | Optional worker label shown in logs and WordPress status. |
| `PUID` / `PGID` | `33` / `33` | UID/GID matching WordPress uploads ownership (`www-data` is `33:33`). |
| `ENABLE_VAAPI` | `true` | Allow Intel / AMD VAAPI hardware acceleration when `/dev/dri` is mounted. |
| `VAAPI_DEVICE` | `/dev/dri/renderD128` | Render node path for VAAPI encoding. |
| `ENABLE_NVENC` | `auto` | `auto` (use when NVIDIA GPU is exposed), `true`, or `false` for `h264_nvenc`. |
| `CPU_CORES` | `""` | Optional `taskset -c` core pinning (e.g. `0,1`). |
| `NICE_LEVEL` | `19` | Process `nice` priority for background encoding. |
| `LOG_LEVEL` | `info` | Logging verbosity (`info` or `debug`). |

## Troubleshooting

- **WP-CLI Commands:**
  - `wp svopt status` (`--format=table|json|yaml`) — Inspect worker state, GPU acceleration label, queue counts, and storage savings.
  - `wp svopt scan` (`--requeue-failed`) — Queue all unprocessed Media Library videos in the WordPress job queue.
  - `wp svopt sync` — Run queue housekeeping (prune expired nonces, old completed jobs, and stale remote upload staging directories).
  - `wp svopt retry-failed` — Reset failed jobs back to pending so the Docker worker retries them.
- **Re-uploading a deleted video:** Every new upload creates a fresh database job automatically in both Local and Remote modes. Already-optimized (`wp-optimized`) MP4s within your current resolution and bitrate limits are fast-pathed automatically without re-encoding.
- **Protecting Remote Mode temporary staging on Nginx:** Local Mode writes zero internal files inside `wp-content/uploads/`. In Remote Mode, temporary upload chunks are staged briefly under `wp-content/uploads/sidecar-video-optimizer/staging/` using unguessable 128-bit directory names, opaque `.tmp` filenames, and Apache `.htaccess`/`index.php` deny rules. If you run Remote Mode behind Nginx, add this extra defense-in-depth block inside your `server {}` configuration:
  ```nginx
  location ^~ /wp-content/uploads/sidecar-video-optimizer/ {
      deny all;
      return 403;
  }
  ```
- **Container offline during an upload:** WordPress uploads never fail if the container is down. Jobs stay safely queued in WordPress's database table (`wp_svopt_jobs`) in both Local and Remote modes and are claimed automatically as soon as the container reconnects.
