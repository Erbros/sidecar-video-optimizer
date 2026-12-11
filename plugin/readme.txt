=== Sidecar Video Optimizer ===
Contributors: Erbros
Tags: video, ffmpeg, docker, optimization, mp4
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Transcode uploaded videos to web-optimized H.264 MP4 and generate poster images using a self-hosted Docker sidecar.

== Description ==

Sidecar Video Optimizer keeps FFmpeg out of your WordPress container by pairing this plugin with an open-source, self-hosted Docker video sidecar.

* **Universal Safari/iOS/Android/Desktop Playback:** H.264 (`yuv420p`, BT.709 TV range `16-235`, `+faststart`), 48 kHz stereo AAC audio, baked rotation, and `RPReplay*` iOS screen recording handling.
* **Intel VAAPI + CPU Fallback:** Uses full-GPU `h264_vaapi` hardware acceleration with a stall watchdog on `amd64` hosts and falls back automatically to `i965` or `libx264` CPU encoding (`linux/amd64` and `linux/arm64`).
* **Smart Bitrate Ceilings & Size Guard:** Separate Fast-Path and Transcode Max Bitrate caps (default `6.0` Mbps), post-transcode size guard so already-compatible MP4s never grow, and lossless H.264 stream copy remuxing when re-encoding would bloat.
* **Configurable Video Formats:** Supports 17 FFmpeg video formats (13 enabled by default, matching WordPress core formats + modern containers) with safe unique `.mp4` renaming on upload.
* **Live Gutenberg & Media Library Integration:** Shows live optimization progress inside the block editor and reloads blocks once ready, adds a read-only Media Library optimization status/savings column, and provides a live sidecar dashboard under Settings.
* **Automatic Poster & Featured Images:** Generates `-poster.jpg` frames at a configurable position (default 25%), inherits parent video dates, updates rendered `<video>` tags without breaking saved blocks, and optionally hides posters from Media Library clutter.
* **Cache-Busting & Reboot Recovery:** Appends `?v=<filesize>-<mtime>` cleanly on rendered video tags after optimization, refreshes WordPress metadata, and automatically re-queues missed `pending` uploads when the sidecar restarts.

= Companion Docker Sidecar =

This plugin works alongside the self-hosted, open-source companion Docker container hosted at [https://github.com/Erbros/sidecar-video-optimizer](https://github.com/Erbros/sidecar-video-optimizer) and published multi-arch (`linux/amd64`, `linux/arm64`) at `ghcr.io/erbros/sidecar-video-optimizer:latest`. All video transcoding and poster extraction happen locally on your own infrastructure—no media, metadata, or telemetry is ever sent to any third-party cloud service.

== Installation ==

1. Deploy the companion Docker sidecar container (`ghcr.io/erbros/sidecar-video-optimizer:latest`) sharing the WordPress `/wp-content/uploads` volume mounted at `/uploads`.
2. Upload the `sidecar-video-optimizer` folder to `/wp-content/plugins/` and activate the plugin.
3. Configure encoding, allowed formats, and poster options under **Settings -> Sidecar Video Optimizer**.

== Frequently Asked Questions ==

= Does this plugin send videos to an external cloud service? =
No. All transcoding is performed locally by your self-hosted Docker sidecar container using a shared uploads volume.

= What happens if the Docker sidecar is stopped or restarted? =
WordPress uploads continue to work normally without interruption. Newly uploaded videos remain marked as `pending`, and once the sidecar comes back online, the plugin automatically sends a targeted recovery scan for those pending uploads (you can also enable full startup scans of older pre-existing videos in settings).

== Changelog ==

= 1.0.0 =
* Initial Phase 1 (Local Mode) release with multi-arch (`amd64`/`arm64`) Docker sidecar, full-GPU Intel VAAPI + `libx264` fallback, live Gutenberg editor sync, Media Library status column, configurable video formats, and automatic reboot recovery.
