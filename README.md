# Sidecar Video Optimizer

Automatically convert uploaded WordPress videos into smaller, universally playable MP4 files and generate poster images — powered by your own Docker container instead of paid cloud APIs.

> **Read before installing:**
> - **Read the setup guide carefully — companion Docker container required:** Installing the **[WordPress plugin](https://wordpress.org/plugins/sidecar-video-optimizer/)** alone does not transcode videos. You must pair it with the companion Docker container (`ghcr.io/erbros/sidecar-video-optimizer:latest`, `linux/amd64` + `linux/arm64`), which can serve one or many WordPress sites in any mix of **Local** (direct file access on the same server) and **Remote** (over HTTPS) connections.
> - **No backups of original videos:** To save disk space, optimized `.mp4` files **permanently replace** your uploaded source videos on disk. Keep your own backups of irreplaceable master recordings (especially before lowering bitrate/quality settings or enabling destructive options such as *Remove All Audio Tracks*).
> - **Self-hosted progressive MP4 delivery:** Videos are served directly from your WordPress host rather than third-party clouds — ideal for privacy/GDPR-conscious sites and moderate traffic, not a substitute for a dedicated video CDN on high-concurrency viral traffic.

- **WordPress.org Plugin Page:** <https://wordpress.org/plugins/sidecar-video-optimizer/>
- **Source & Issues:** <https://github.com/Erbros/sidecar-video-optimizer>
- **Docker Image:** `ghcr.io/erbros/sidecar-video-optimizer:latest` (`linux/amd64` + `linux/arm64`)
- **License:** GPL-3.0-or-later

## What It Does

1. **Upload videos normally in WordPress** — works from the Media Library and directly inside the Gutenberg Video block (supports `.mp4`, `.mov`, `.m4v`, `.webm`, `.mkv`, `.avi`, and more).
2. **Automatic optimization in the background** — the Docker container converts large, incompatible, or poorly compressed videos (such as iPhone HEVC/HDR `.mov` files or high-bitrate screen recordings) into web-friendly H.264 MP4s (`yuv420p`, BT.709 color, `+faststart`, stereo 48 kHz AAC audio), automatically tone-mapping 10-bit HDR / Dolby Vision clips to natural BT.709 SDR color and capping resolution, bitrate, frame rate, and preset (plus optional silent mode).
3. **Never wastes space or bandwidth** — already-optimal videos are approved without re-encoding (`fast_path`), compact VP9/AV1/HEVC uploads cap transcode bitrates proportionally so they do not balloon in size, an automatic size guard ensures a re-encoded H.264 video never replaces a smaller original, and optional **upload deduplication** (off by default) reuses existing optimized MP4s and posters with reference-counted delete safety when identical videos are uploaded again.
4. **Automatic poster & featured images** — extracts a `-poster.jpg` thumbnail frame, inherits the original video's date and author, and optionally sets it as the post's Featured Image when unset.
5. **Live WordPress sync** — updates attachment metadata, refreshes video blocks automatically while you edit, shows optimization status and storage savings in the Media Library, and prevents stale browser caches with `?v=<size>-<mtime>`.

## Connection Setup (Local & Remote in One Unified Config)

All WordPress connections are configured uniformly as numbered entries (`WP_SITE_1_*`, `WP_SITE_2_*`, …) in a single [docker-compose.example.yml](docker-compose.example.yml) — there is no special "primary" site and no separate Local/Remote mode toggle in WordPress Settings.

- **Remote connection (default — works from any server or web host, no open ports needed):** Only set `WP_SITE_<N>_URL` and `WP_SITE_<N>_SECRET`, and leave `volumes:` and `WP_SITE_<N>_UPLOADS_DIR` commented out. The container polls WordPress outward over HTTPS with replay-safe HMAC-SHA256 authentication, uses a pure-PHP MP4 pre-check to skip redundant transfers, and uploads finished videos in small chunks.
- **Local connection (same server — faster, direct file access):** Uncomment `volumes:` and `WP_SITE_<N>_UPLOADS_DIR` (e.g., `/uploads/site1`) and point the volume to that site's `wp-content/uploads` folder. Multiple Local WordPress sites on the same Docker host can share one sidecar container by mounting each site to its own separate container path (`/uploads/site1`, `/uploads/site2`, …).
- **Built-in multi-site safety checks:** The sidecar automatically rejects duplicate URLs, overlapping/nested `UPLOADS_DIR` paths, duplicate host mounts (matching device/inode), duplicate connections hitting the same WordPress installation (`site_id`), and cross-wired Local upload folders (verifying file size and leading 4 KB SHA-256 before touching any local file).
- **Readable logs:** Container logs automatically label each site using WordPress's own configured Site Address domain (e.g. `[ostbyen.skoleavis.org]`) rather than internal Docker hostnames like `wordpress`.

**Quick start:**
1. **Install the plugin:** In WordPress Admin, install and activate **[Sidecar Video Optimizer](https://wordpress.org/plugins/sidecar-video-optimizer/)** (**Plugins → Add New**, search for *Sidecar Video Optimizer*), then open **Settings → Sidecar Video Optimizer**.
2. **Create a folder and save `docker-compose.yml`:** On your Docker server, create a folder (e.g. `mkdir sidecar-video-optimizer && cd sidecar-video-optimizer`). Click **Copy Compose Snippet** in WordPress Settings (`WP_SITE_1_URL` is already filled in) and save it as `docker-compose.yml` (or copy [docker-compose.example.yml](docker-compose.example.yml)).
3. **Create `.env` in the same folder:** Copy the one-time **Shared Secret** from WordPress Settings and save it in a file named `.env` next to `docker-compose.yml`:
   ```env
   WP_SITE_1_SECRET=paste_your_secret_here
   ```
4. **Choose Remote or Local mode (in `docker-compose.yml`):**
   - **a) Remote (default — works from any server or shared web host):** No edits needed. Leave `volumes:` and `WP_SITE_1_UPLOADS_DIR` commented out.
   - **b) Local (faster direct file access on the same server as WordPress):** Uncomment `volumes:` and `WP_SITE_1_UPLOADS_DIR: /uploads/site1`, and replace `/path/to/wp-content/uploads` with your site's real uploads path.
5. **Connect additional WordPress sites (optional):** To serve more sites from this same container, add `WP_SITE_2_URL` and `WP_SITE_2_SECRET` (`WP_SITE_3_*`, and so on) in `docker-compose.yml` and `.env`, choosing **4a (Remote)** or **4b (Local)** for each site (give every Local site its own volume path such as `/uploads/site2`).
6. **Using plain `http://` URLs (optional):** If a site URL uses `http://` instead of `https://` (such as internal Docker `http://wordpress` or a private LAN/VPN address), uncomment `WP_SITE_1_INSECURE_HTTP: "true"` for that site (`WP_SITE_2_INSECURE_HTTP`, and so on). Other sites still require `https://`.
7. **Start the container:** Run `docker compose up -d` in that folder. Each site's dashboard banner will switch to **Sidecar Online** and automatically display **Local** or **Remote**.

## Hardware Acceleration (Optional)

- **Intel Quick Sync & AMD Radeon (VAAPI):** Pass `/dev/dri:/dev/dri` in `docker-compose.yml` (`ENABLE_VAAPI=true` and `VAAPI_DEVICE=/dev/dri/renderD128` are already the built-in defaults). No `privileged: true` is required — the entrypoint automatically adds the container user to the render device group before dropping root privileges. On Intel and AMD GPUs, Mesa/iHD/VAAPI is detected automatically; if a codec isn't supported for hardware decode (such as AV1 or ProRes), it seamlessly falls back to software decode + VAAPI encode or `libx264` CPU encoding.
- **NVIDIA GPUs (NVENC):** Install the NVIDIA Container Toolkit on the host and expose your GPU (`gpus: all` or `NVIDIA_VISIBLE_DEVICES=all`; `ENABLE_NVENC=auto` is already the default). The sidecar automatically uses `h264_nvenc` with preset `p4` and falls back to VAAPI or `libx264` CPU on failure.
- **ARM64 / CPU-only hosts:** Comment out or remove the `devices:` block — no environment variable changes needed. The container detects that no GPU is attached and uses `libx264` CPU encoding automatically.

## Environment Variables

All video resolution, bitrate, quality (CRF/QP), frame rate, encoding preset, audio bitrate / silent mode, allowed format, and poster generation options are configured per site in WordPress (**Settings → Sidecar Video Optimizer**) and fetched automatically by the container over the authenticated REST API.

The container only accepts the minimal infrastructure, hardware, and site connection variables below:

| Variable | Default | Description |
| --- | --- | --- |
| `WP_SITE_N_URL` | `""` | WordPress site URL for connection `N` (`1`, `2`, `3`, …; required). |
| `WP_SITE_N_SECRET` | `""` | Shared 256-bit HMAC secret for connection `N` (required; also supports `WP_SITE_N_SECRET_FILE`). |
| `WP_SITE_N_UPLOADS_DIR` | `""` | Optional container path where site `N`'s `wp-content/uploads` folder is mounted (e.g. `/uploads/site1`). Set together with `volumes:` for faster **Local** direct file access on the same server; leave unset for **Remote** mode. |
| `WP_SITE_N_INSECURE_HTTP` | `false` | Allow plain `http://` for connection `N` only (e.g. internal Docker `http://wordpress`, private LAN, or VPN). Other sites still require `https://`. |
| `WORKER_ID` | `""` | Optional sidecar label shown in logs and WordPress status. |
| `PUID` / `PGID` | `33` / `33` | UID/GID matching Local WordPress uploads ownership (`www-data` is `33:33`). |
| `ENABLE_VAAPI` | `true` | Allow Intel / AMD VAAPI hardware acceleration when `/dev/dri` is mounted. |
| `VAAPI_DEVICE` | `/dev/dri/renderD128` | Render node path for VAAPI encoding (first GPU on Linux; use `/dev/dri/renderD129` on multi-GPU hosts). |
| `ENABLE_NVENC` | `auto` | `auto` (use when NVIDIA GPU is exposed), `true`, or `false` for `h264_nvenc`. |
| `CPU_CORES` | `""` | Optional `taskset -c` core pinning (e.g. `0,1` or `0-3`). |
| `NICE_LEVEL` | `19` | Process `nice` priority for background encoding (`0`–`19`). |
| `LOG_LEVEL` | `info` | Logging verbosity (`info` or `debug`). |

> **Upgrading from v3.x:** `WP_URL` and `WP_SECRET` were removed in v4.0.0. Rename them to `WP_SITE_1_URL` and `WP_SITE_1_SECRET`, and for Local connections add `WP_SITE_1_UPLOADS_DIR: /uploads/site1` (matching your mounted volume). Update both the WordPress plugin and the Docker image to `4.0.0`.

## Troubleshooting

- **WP-CLI Commands:**
  - `wp svopt status` (`--format=table|json|yaml`) — Inspect sidecar status, detected Local/Remote connection mode, version, GPU acceleration label, queue counts, and storage savings.
  - `wp svopt scan` (`--requeue-failed`) — Queue all unprocessed Media Library videos for the sidecar.
  - `wp svopt sync` — Run queue housekeeping (prune expired nonces, old completed jobs, and stale remote upload staging directories).
  - `wp svopt retry-failed` — Reset failed jobs back to pending so the sidecar retries them.
- **Re-uploading a deleted video:** Every new upload creates a fresh database job automatically in both Local and Remote modes. Already-optimized (`wp-optimized`) MP4s within your current resolution and bitrate limits are fast-pathed automatically without re-encoding.
- **Protecting Remote Mode temporary staging on Nginx:** Local connections write zero internal files inside `wp-content/uploads/`. For Remote connections, temporary upload chunks are staged briefly under `wp-content/uploads/sidecar-video-optimizer/staging/` using unguessable 128-bit directory names, opaque `.tmp` filenames, and Apache `.htaccess`/`index.php` deny rules. If you run Remote connections behind Nginx, add this extra defense-in-depth block inside your `server {}` configuration:
  ```nginx
  location ^~ /wp-content/uploads/sidecar-video-optimizer/ {
      deny all;
      return 403;
  }
  ```
- **Container offline during an upload:** WordPress uploads never fail if the container is down. Uploaded non-MP4 files keep their native extension and preview immediately in the Gutenberg Video block while waiting in WordPress's database job queue (`wp_svopt_jobs`), and are claimed automatically as soon as the container reconnects.
