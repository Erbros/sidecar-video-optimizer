=== Sidecar Video Optimizer ===
Contributors: Erbros
Tags: video, ffmpeg, docker, optimization, mp4
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 4.2.1
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Automatically optimize uploaded WordPress videos to H.264 MP4 and generate poster images using your own local or remote Docker container.

== Description ==

**Sidecar Video Optimizer** automatically converts heavy or incompatible uploaded videos (like large iPhone `.mov` clips or screen recordings) into smaller, web-ready H.264 MP4 files and creates poster images—without slowing down your web server or paying for third-party video APIs.

= Please Read Before Installing =

Please read the setup documentation carefully before activating this plugin:

* **Companion Docker Container Required:** WordPress and PHP cannot transcode video on their own. **This plugin will not optimize videos until you pair it with our free, open-source Docker container (`ghcr.io/erbros/sidecar-video-optimizer:latest`).**
* **No Backups of Original Video Files:** To save disk space, optimized `.mp4` files **permanently replace** the uploaded source files in `wp-content/uploads/`. Keep your own backups of important master recordings—especially before lowering quality limits or enabling destructive options such as *Remove All Audio Tracks*.

You can run the sidecar container in either of two modes:

1. **Local (Same Server):** Run the sidecar container alongside WordPress sharing the `wp-content/uploads` folder. Videos are processed directly on disk with zero HTTP file transfer and zero state files in uploads.
2. **Remote (Separate Server / Shared Hosting):** Run the sidecar container on a separate VPS, home server, or NAS while WordPress lives anywhere else. The container connects outward to your WordPress site over HTTPS—no open ports needed on your Docker host.

If the container is offline, WordPress uploads still work normally and videos wait safely in the queue until the container reconnects.

= Key Features =

* **Plays Everywhere:** Converts videos to universally supported H.264 MP4 (`yuv420p`, BT.709 color, `+faststart`) with 48 kHz stereo AAC audio, tone-maps 10-bit iPhone HDR / Dolby Vision clips to natural BT.709 SDR color, and fixes mobile rotation quirks.
* **Smaller Files, Never Bigger:** Caps resolution (default 1080p) and bitrate (default 6 Mbps), caps transcode bitrates proportionally for already-compact VP9/AV1/HEVC uploads so they do not balloon in size, skips already-optimal videos (`fast_path`), and never replaces an original file with a larger transcode.
* **Works Across Networks (Remote Mode):** Connects securely over HTTPS using HMAC-SHA256 authentication, uploads finished videos back in small chunks, and supports multiple WordPress sites from one sidecar container.
* **Fast Remote Pre-Check:** Checks MP4 headers in WordPress before transferring files, skipping full downloads/uploads for already-optimized videos.
* **Hardware Acceleration + CPU Fallback:** Supports Intel Quick Sync (VAAPI), AMD Radeon (VAAPI), and NVIDIA NVENC on `amd64` with automatic `libx264` CPU fallback (`amd64` and `arm64`).
* **Automatic Posters & Featured Images:** Extracts a `-poster.jpg` thumbnail at a configurable timestamp and can automatically set it as the post's Featured Image.
* **Live WordPress Integration:** Updates the Gutenberg Video block live as optimization finishes, displays savings and status in the Media Library, and keeps browser caches fresh.
* **100% Self-Hosted & Private:** Your videos never leave your own infrastructure.

The companion Docker container source code and setup templates are available at [https://github.com/Erbros/sidecar-video-optimizer](https://github.com/Erbros/sidecar-video-optimizer).

== Installation ==

= Step 1: Install the WordPress Plugin =
1. In WordPress Admin, go to **Plugins → Add New**, search for **Sidecar Video Optimizer**, and click **Install Now** and **Activate** (or upload the `sidecar-video-optimizer` folder to `/wp-content/plugins/`).
2. Open **Settings → Sidecar Video Optimizer** to review your video settings and find your **Shared Secret** and **Docker Compose Snippet**.

= Step 2: Run the Required Companion Docker Container =
On the machine where you run Docker (either the same server as WordPress or any separate server, VPS, or NAS):

1. **Create a folder** for the sidecar container (for example: `mkdir sidecar-video-optimizer && cd sidecar-video-optimizer`).
2. **Save `docker-compose.yml`:** In WordPress Admin (**Settings → Sidecar Video Optimizer**), click **Copy Compose Snippet** (`WP_SITE_1_URL` is already filled in for your site) and save it as a file named `docker-compose.yml` in that folder (see also `docker-compose.example.yml` on GitHub).
3. **Save `.env` with your secret:** Copy the one-time **Shared Secret** from the same settings page, create a file named `.env` in the **same folder** as `docker-compose.yml`, and paste:
   `WP_SITE_1_SECRET=paste_your_secret_here`
4. **Choose Remote or Local mode (in `docker-compose.yml`):**
   * **a) Remote (default — works from any server or shared web host):** No edits needed. Leave `volumes:` and `WP_SITE_1_UPLOADS_DIR` commented out.
   * **b) Local (faster direct file access when Docker runs on the same server as WordPress):** Uncomment `volumes:` and `WP_SITE_1_UPLOADS_DIR: /uploads/site1`, and replace `/path/to/wp-content/uploads` with the real path to your site's `wp-content/uploads` folder.
5. **Connect additional WordPress sites (optional):** To serve more sites from this same container, add `WP_SITE_2_URL` and `WP_SITE_2_SECRET` (`WP_SITE_3_*`, and so on) in `docker-compose.yml` and `.env`, choosing **4a (Remote)** or **4b (Local)** for each site (give every Local site its own volume path such as `/uploads/site2`).
6. **Using plain `http://` URLs (optional):** If a site URL uses `http://` instead of `https://` (such as internal Docker `http://wordpress` or a private LAN/VPN address), uncomment `WP_SITE_1_INSECURE_HTTP: "true"` for that site (`WP_SITE_2_INSECURE_HTTP`, and so on). Other sites still require `https://`.
7. **Start the container:** Run `docker compose up -d` in that folder. WordPress automatically detects whether the sidecar is connected as Local or Remote and switches the status banner to **Sidecar Online**.

== Frequently Asked Questions ==

= Do I need to run a Docker container for this plugin to work? =
**Yes.** The WordPress plugin manages uploads, settings, posters, and metadata, while all actual video conversion and frame extraction happen inside the companion Docker container (`ghcr.io/erbros/sidecar-video-optimizer:latest`).

= Can I use this if my WordPress site is on shared hosting? =
**Yes.** Run the sidecar container on any Linux machine, VPS, NAS, or home server with Docker using `WP_SITE_1_URL` and `WP_SITE_1_SECRET` (without `WP_SITE_1_UPLOADS_DIR`). The container automatically runs in Remote mode and pulls jobs outward over HTTPS, so you do not need Docker on your web host or open inbound ports on your Docker host.

= Does this plugin send videos to an external cloud service? =
No. All video processing happens exclusively on hardware you control—either on the same host (Local mode) or on your own separate Docker server (Remote mode).

= What happens if the Docker container is stopped or offline? =
Video uploads continue normally without errors. Newly uploaded videos are queued safely in WordPress's database job queue (in both Local and Remote modes) and will automatically be processed once the container comes back online.

== Changelog ==

= 4.2.1 =
* Fixed a false 5-minute `Timed out — check sidecar` status in the Gutenberg Video block when videos wait in the queue or run longer HDR/CPU encodes: the editor now checks active job leases and sidecar heartbeat status instead of a fixed 300-second timer, keeps polling gently so finished videos still update automatically, and surfaces failed job errors in the block sidebar.

= 4.2.0 =
* Added automatic **HDR / Dolby Vision to BT.709 SDR tone-mapping** in the sidecar container so 10-bit iPhone HLG, HDR10 (PQ), and Dolby Vision videos render with natural contrast and color across all browsers instead of looking washed out or overexposed.
* Added **source-relative bitrate capping for compact non-H.264 uploads** (VP9 `.webm`, AV1, HEVC) so low-bitrate modern clips stay compact when converted to H.264 instead of expanding toward the configured max bitrate ceiling.
* Rebuilt the sidecar container's video inspection and transcoding engine in unit-tested Python (`transcoder.py`), retiring the legacy 2,000-line Bash script and `jq` runtime dependency for faster probing and job execution (fully compatible with existing v4.0+ WordPress plugins and Compose setups).
* Clarified upfront setup and no-backup warnings at the top of the documentation.

= 4.1.0 =
* Added optional **Deduplicate Identical Video Uploads** setting (off by default): identical uploads reuse the existing optimized MP4 and poster instead of being processed again, including uploads that arrive while the first copy is still being optimized. Deleting one shared Media Library item is safe while the plugin is active; if the plugin is later deactivated or uninstalled, deleting one shared item deletes the file for the others.
* Videos keep their original extension (e.g. `.mov`) until optimization completes, so files stay playable if the plugin is removed or the sidecar is slow; post URLs are migrated to the `.mp4` automatically afterwards.
* Replaced the Docker-wide `ALLOW_INSECURE_HTTP` variable with per-site `WP_SITE_N_INSECURE_HTTP: "true"` (only needed for connections using `http://`). If you used `ALLOW_INSECURE_HTTP`, rename it when updating the Docker image.
* Moved **Recent Video Activity** above **Sidecar Connection** in Settings.

= 4.0.1 =
* Clarified step-by-step `docker-compose.yml` and `.env` setup instructions in the plugin settings card, `readme.txt`, and GitHub documentation, and linked the official WordPress.org plugin page from GitHub.

= 4.0.0 =
* **Breaking change (clean v4 configuration):** Removed the "primary" site concept (`WP_URL`/`WP_SECRET`) and the Local/Remote mode selector in WordPress Settings. Every site is now configured uniformly in Docker as `WP_SITE_1_URL` + `WP_SITE_1_SECRET` (`WP_SITE_2_*`, `WP_SITE_3_*`, …) — working out of the box in Remote mode, with Local direct file access enabled per site by uncommenting `volumes:` and `WP_SITE_N_UPLOADS_DIR`.
* Added full **Multi-Site Local Mode** support so a single sidecar container can process multiple Local WordPress sites directly on disk alongside any number of Remote sites, with independent per-site polling intervals and multi-directory permission checks in `entrypoint.sh`.
* Added multi-layer connection and directory safety guards: rejects legacy `WP_URL`/`WP_SECRET` with a clear migration error, blocks duplicate URLs, overlapping/nested `UPLOADS_DIR` paths, duplicate host mounts sharing the same device/inode, duplicate connections pointing to the same WordPress installation (`site_id`), and cross-wired upload mounts (verifying file size and leading 4 KB SHA-256 before modifying local files).
* Added automatic site domain log labels fetched from each WordPress installation's own Site Address (`home_url()`) instead of internal Docker hostnames.
* Added collapsible **Advanced Encoding Settings** in WordPress Settings: **Max Frame Rate (FPS)**, **Encoding Speed Preset** (`fast` / `balanced` / `quality`), and **Remove Audio (Silent Mode)**.
* Unified `docker-compose.example.yml` to show both Local and Remote connections in one documented example file and removed `docker-compose.remote.example.yml`.

= 3.1.5 =
* Preserved original file extensions and MIME types (such as `.mov` and `.webm`) on upload whenever video optimization is disabled or the sidecar container is offline, with `.mp4` stem-collision protection and seamless URL/MIME migration across Gutenberg Video blocks and Classic `<video>`/`<source>` HTML once the sidecar reconnects.
* Skipped the Gutenberg Video block optimizing spinner when the sidecar container is offline so uploaded videos preview immediately in the editor while showing **Queued — waiting for sidecar** in the Block Inspector.
* Inherited the parent video's author (`post_author`) on generated poster attachments.

= 3.1.4 =
* Allowed web-compliant H.264 MP4s with 44.1 kHz or 48 kHz mono/stereo AAC audio to fast-path directly in the Docker sidecar (matching the WordPress pre-check) instead of unnecessarily resampling audio to 48 kHz stereo.
* Logged the exact remux reason (e.g. `reason=audio:opus/2ch/48000Hz`, `reason=ext:mov,brand:qt`, or `reason=unsupported_audio:...`) whenever lossless `h264_copy` runs, and silenced the `RPReplay` `-noautorotate` notice when a file is fast-pathed.

= 3.1.3 =
* Deduplicated queued jobs by relative file path and synchronized all non-trash Media Library attachments sharing the same physical video file so duplicate entries never trigger redundant sidecar jobs, stay stuck in Pending, overwrite each other's Optimized status, or double-count Total Storage Saved.
* Updated container log prefixes and status lines to use Sidecar terminology and removed leftover v1/v2 sync-queue phrasing.

= 3.1.2 =
* Standardized user-facing terminology across WordPress Settings, status banners, compatibility notices, container warnings, and documentation on **Sidecar** / **Sidecar container** with **Local** and **Remote** modes (no changes to existing REST endpoints or container environment variables).

= 3.1.1 =
* Removed the redundant **Allow HTTP for Worker Connections** setting from WordPress Settings so plain-HTTP opt-in lives solely in the Docker container (`ALLOW_INSECURE_HTTP: "true"`, off by default) and is clearly shown in the generated Docker Compose snippet.
* Simplified dashboard status, deployment mode, and connection copy to remove unnecessary internal REST/queue jargon.

= 3.1.0 =
* Added bidirectional plugin/worker version compatibility checks (`SVOPT_MIN_WORKER_VERSION` in WordPress and `MIN_PLUGIN_VERSION` in the Docker worker) exchanged on every heartbeat, with live version mismatch banners on Settings and Plugins screens, rate-limited warnings in Docker logs, HTTP 426 claim protection when mismatched, and connected worker version display in the dashboard and `wp svopt status`.

= 3.0.4 =
* Added a direct lossless H.264 remux path (`h264_copy`) when a video's H.264 stream is already web-compliant and within `Fast-Path Max Bitrate`, avoiding unnecessary GPU/CPU video re-encoding when only stripping unsupported tracks (`apac`), fixing containers (`.mov`/`.ts`), or normalizing audio to 48 kHz stereo AAC.

= 3.0.3 =
* Fixed transcoding failures on newer iPhone videos carrying Apple Spatial Audio (`apac`) or other undecodable tracks by filtering streams via FFmpeg's available decoders, mapping decodable video/audio streams by explicit stream index, falling back to `-an` if no decodable audio track exists, and isolating poster extraction with `-an -sn -dn`.

= 3.0.2 =
* Fixed Force Re-check and bitrate limit evaluation: removed hidden `+8% + 256 kbps` bitrate slack so `Fast-Path Max Bitrate` checks exact video stream bitrate (only accounting for audio bitrate + container overhead when falling back to container bitrate).
* Unified fast-path eligibility so both newly uploaded H.264 MP4s and previously `wp-optimized` MP4s check against `Fast-Path Max Bitrate` consistently, while `Transcode Max Bitrate` strictly controls the encoder ceiling when transcoding.
* Restricted PHP MP4 pre-check short-circuiting to Remote Mode so Local Mode always inspects videos directly on disk with `ffprobe` and logs exact resolution and bitrate decisions.
* Clarified the Settings UI descriptions for **Fast-Path Max Bitrate** and **Transcode Max Bitrate**.

= 3.0.1 =
* Removed the redundant `MODE` environment variable from the Docker container; the worker now automatically follows the Operating Mode configured in WordPress Settings, detects whether `/uploads` is mounted, surfaces a dashboard notice if Local Mode is selected without `/uploads` mounted, and keeps secondary multi-site entries isolated to Remote Mode.

= 3.0.0 =
* Unified Local Sidecar (`MODE=local`) and Remote Worker (`MODE=remote`) on the same authenticated REST API, database job queue, and Docker worker while keeping direct `/uploads` disk I/O (zero HTTP video transfer) in Local Mode.
* Eliminated the `.svopt/` state directory completely: Local Mode writes zero internal files to `wp-content/uploads/`, and Remote Mode stages temporary upload chunks strictly under `uploads/sidecar-video-optimizer/staging/` with unguessable per-job directories (`job-<32_hex>`), opaque `.tmp` filenames, and `.htaccess`/`index.php` deny guards.
* Hardened authentication and reliability: removed the `wp_salt('auth')` fallback when generating worker secrets, made replay-nonce reservation atomic via a dedicated database primary key table (`wp_svopt_nonces`), verified custom table creation before saving the schema version, switched WP-Cron housekeeping to `hourly`, and added live worker mode-mismatch detection.
* Resolved PHP 8.5 dynamic-property deprecations on `$wpdb`.

= 2.2.0 =
* Added per-video **Optimize** (with first-click inline confirmation), **Retry**, and clickable **Optimized / Already Optimal -> Force Re-check** controls in both Settings activity and the Media Library column (administrators only).
* Added **Clear Optimization History** in Settings to reset tracking status and savings counters without deleting any video files, poster images, or posts.
* Updated both the Docker worker and WordPress pre-check so previously `wp-optimized` MP4s are re-transcoded when resolution or bitrate limits are lowered while still fast-pathing videos within current limits.
* Added a Settings toggle to show or hide the **Video Optimization** column in the Media Library (enabled by default).
* Added `filemtime`-based cache-busting to plugin admin and editor JS/CSS assets, and improved remote worker logging when skipping poster extraction for videos that already have a poster.

= 2.1.1 =
* Preserved existing custom Featured Images / poster thumbnails assigned to video attachments instead of overwriting them (skips poster extraction in Remote Mode and removes unused auto-extracted `-poster.jpg` files in Local Mode).

= 2.1.0 =
* Simplified Docker container configuration by removing all plugin-managed video, encoding, poster, and startup scan settings as well as internal tuning knobs from container ENV variables; WordPress Settings is now the sole source of truth for transcoding behavior.

= 2.0.0 =
* Added **Remote Worker Mode (`MODE=remote`)** so the Docker container and WordPress can run on separate servers or networks over HTTPS with HMAC-SHA256 + nonce replay protection, renewable database job leases, and chunked uploads.
* Added multi-site worker support (`WP_SITE_N_URL` / `WP_SITE_N_SECRET` and `*_SECRET_FILE`).
* Added pure-PHP MP4 pre-check in WordPress to skip redundant transfers for already-optimized or already-compliant low-bitrate MP4s (with bounded HTTP byte-range poster extraction).
* Added NVIDIA NVENC (`h264_nvenc`) and AMD Radeon VAAPI hardware acceleration, plus gentle resolution-aware GPU VBR target bitrate scaling for low-resolution clips.
* Added WP-CLI commands (`wp svopt status`, `wp svopt scan`, `wp svopt sync`, `wp svopt retry-failed`).
* Added Core Web Vitals frontend video optimization (`preload="none"` and `playsinline` for videos with posters, enabled by default).
* Added paginated **Show All Activity** view, failed job surfacing in the dashboard and Media Library, one-click **Retry Failed Jobs**, and automatic stale temp/job housekeeping.
* Hardened security across plugin and container: moved internal state and staging files into protected `wp-content/uploads/.svopt/` (with `.htaccess`/`index.php` and automatic one-time migration from v1.x dotfiles), one-time secret display after generation, FFmpeg protocol whitelist, container magic-byte upload validation, path containment guards, and Multisite network uninstall support.
* Added `mtime` tracking to local `processed.log` entries so re-uploaded files with identical names/sizes are re-checked automatically, and kept generated posters visible in the Media Library by default.

= 1.0.0 =
* Initial release with Local Sidecar Mode, multi-arch (`amd64`/`arm64`) Docker container, Intel VAAPI + `libx264` encoding, live Gutenberg block sync, Media Library status column, configurable video formats, and automatic reboot recovery.

== Upgrade Notice ==

= 4.2.1 =
Fixes a false 5-minute "Timed out — check sidecar" status in the Gutenberg Video block during queued uploads or longer HDR/CPU encodes, and surfaces job failure messages in the block sidebar.

= 4.2.0 =
Adds automatic iPhone HDR / Dolby Vision to SDR tone-mapping, prevents compact VP9/AV1/HEVC clips from ballooning in size when converted to H.264, and replaces the sidecar's Bash transcoding wrapper with a faster Python engine (update the Docker image to 4.2.0 / latest).

= 4.1.0 =
Adds optional upload deduplication and keeps original video extensions until optimization finishes. Docker users: ALLOW_INSECURE_HTTP is replaced by per-site WP_SITE_N_INSECURE_HTTP when updating the image.

= 4.0.1 =
Clarifies step-by-step Docker Compose and .env setup instructions. (Upgrading from v3.x: update both the plugin and Docker image, replace WP_URL/WP_SECRET with WP_SITE_1_URL/WP_SITE_1_SECRET, and uncomment volumes + WP_SITE_1_UPLOADS_DIR for Local connections.)

= 4.0.0 =
Breaking upgrade from v3.x: update both the WordPress plugin and Docker image to 4.0.0, replace WP_URL/WP_SECRET with WP_SITE_1_URL/WP_SITE_1_SECRET, and add WP_SITE_1_UPLOADS_DIR for Local connections (mode is now auto-detected from Docker).

= 3.1.5 =
Preserves native video extensions and previews uploads immediately in the block editor when the sidecar is offline, seamlessly migrating URLs once online, and inherits the original video author on generated posters.

= 3.1.4 =
Allows 44.1 kHz and mono AAC audio in compliant H.264 MP4s to fast-path without unnecessary audio re-encoding, and logs the exact remux reason whenever lossless h264_copy runs.

= 3.1.3 =
Handles duplicate Media Library attachments sharing the same video file cleanly without running duplicate jobs, leaving siblings stuck in pending, or double-counting storage savings.

= 3.1.2 =
Standardizes terminology across WordPress Settings, notices, logs, and documentation on "Sidecar" / "Sidecar container" with "Local" and "Remote" modes.

= 3.1.1 =
Simplifies worker HTTP configuration (now controlled solely via Docker's ALLOW_INSECURE_HTTP env) and streamlines dashboard status and settings copy.

= 3.1.0 =
Adds two-way plugin and Docker worker version compatibility checks with clear warnings in both WordPress Admin and container logs whenever either side is too old.

= 3.0.4 =
Directly remuxes already-compliant H.264 streams within Fast-Path Max Bitrate without re-encoding video, and fixes iPhone Spatial Audio (apac) transcoding failures.

= 3.0.2 =
Enforces exact Fast-Path Max Bitrate checks consistently for both new uploads and Force Re-check, runs direct ffprobe inspection in Local Mode, and clarifies bitrate setting descriptions.

= 3.0.1 =
The Docker container no longer requires a MODE environment variable and now follows the Operating Mode configured in WordPress Settings automatically.

= 3.0.0 =
Local Sidecar now uses the same authenticated REST queue as Remote Mode (no .svopt files in uploads). Update both the plugin and container together and add WP_URL and WP_SECRET from Settings to your local Docker Compose config.

= 2.2.0 =
Adds per-video Optimize, Retry, and Force Re-check controls in Settings and the Media Library (admins only), a Clear Optimization History action, and automatic re-evaluation when resolution or bitrate limits are lowered.

= 2.1.0 =
Transcoding, format, poster, and startup scan settings are now configured exclusively in WordPress Settings and no longer via Docker ENV variables (only host, hardware, logging, and remote connection ENV variables remain).

= 2.0.0 =
Local Sidecar users upgrading from 1.0.0 should update both the plugin and Docker container together. Internal state files automatically migrate to uploads/.svopt/ (Nginx users should deny access to that folder).
