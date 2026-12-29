#!/usr/bin/env python3
"""Unified pull-based Local/Remote worker for Sidecar Video Optimizer (stdlib only)."""

import base64
import hashlib
import hmac
import http.server
import json
import math
import os
import re
import secrets
import shutil
import signal
import socket
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request


REST_NAMESPACE = "/sidecar-video-optimizer/v1"
DEFAULT_WORK_DIR = "/tmp/svopt-work"
DEFAULT_UPLOADS_DIR = "/uploads"
DEFAULT_WATCH_SCRIPT = "/usr/local/bin/watch-videos.sh"
DEFAULT_POLL_INTERVAL = 15
DEFAULT_POLL_IDLE_INTERVAL = 45
LOCAL_POLL_INTERVAL = 3
LOCAL_POLL_IDLE_INTERVAL = 5
DEFAULT_JOB_HEARTBEAT_SEC = 30
DEFAULT_CHUNK_BYTES = 5 * 1024 * 1024
DEFAULT_MAX_DOWNLOAD_BYTES = 10 * 1024 * 1024 * 1024  # 10 GB hard safety ceiling
USER_AGENT = "SidecarVideoOptimizerWorker/4.0"
MIN_PLUGIN_VERSION = "4.0.0"
VERSION_WARN_REPEAT_SEC = 300

STOP_EVENT = threading.Event()
ACTIVE_CHILD = None
ACTIVE_CHILD_LOCK = threading.Lock()


class _NoRedirectHandler(urllib.request.HTTPRedirectHandler):
    """Refuse HTTP redirects so HMAC signatures and tokens never leak across origins or schemes."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if fp is not None:
            try:
                fp.close()
            except Exception:
                pass
        raise urllib.error.HTTPError(
            req.full_url,
            code,
            f"Refusing HTTP {code} redirect to '{newurl}' for security reasons.",
            headers,
            None,
        )


_HTTP_OPENER = urllib.request.build_opener(_NoRedirectHandler())


def safe_join_under(base_dir, rel_path):
    """Safely join rel_path under base_dir, rejecting traversal segments, backslashes, and symlink escapes."""
    if not isinstance(rel_path, str) or "\x00" in rel_path or "\\" in rel_path:
        raise ValueError(f"Unsafe relative path: {rel_path!r}")
    clean = rel_path.lstrip("/")
    if not clean or ":" in clean.split("/", 1)[0]:
        raise ValueError(f"Unsafe relative path: {rel_path!r}")
    parts = clean.split("/")
    if any(part in ("", ".", "..") for part in parts):
        raise ValueError(f"Path traversal segment rejected: {rel_path!r}")
    base_real = os.path.realpath(base_dir)
    target_real = os.path.realpath(os.path.join(base_real, *parts))
    if not target_real.startswith(base_real + os.sep):
        raise ValueError(f"Path escapes working directory: {rel_path!r}")
    return target_real


def get_worker_version():
    """Return the baked container version (e.g. '3.1.0', 'beta', or 'dev')."""
    raw = os.environ.get("SVOPT_WORKER_VERSION", "dev").strip()
    return raw or "dev"


def parse_semver_tuple(raw):
    """Parse leading X.Y.Z semver tuple from a version string, or return None."""
    if not raw:
        return None
    clean = str(raw).strip().lstrip("vV")
    match = re.match(r"^(\d+)\.(\d+)\.(\d+)", clean)
    if not match:
        return None
    return (int(match.group(1)), int(match.group(2)), int(match.group(3)))


def format_version_label(raw):
    """Format a version string cleanly ('3.1.0' -> 'v3.1.0', 'beta' -> 'beta')."""
    clean = str(raw or "").strip()
    if not clean:
        return "unknown"
    return f"v{clean}" if clean[0].isdigit() else clean


def evaluate_version_compatibility(
    worker_version,
    min_plugin_version,
    plugin_version="",
    min_worker_version="",
    server_mismatch="",
):
    """Check bidirectional plugin/worker version compatibility and return (mismatch_code, message)."""
    worker_ver = str(worker_version or "").strip() or "dev"
    min_plg = str(min_plugin_version or "").strip()
    plugin_ver = str(plugin_version or "").strip()
    min_wrk = str(min_worker_version or "").strip()
    srv_mm = str(server_mismatch or "").strip().lower()

    is_dev_worker = worker_ver.lower() in ("dev", "beta")
    worker_tuple = parse_semver_tuple(worker_ver)
    min_worker_tuple = parse_semver_tuple(min_wrk)

    if srv_mm == "worker_too_old" or (
        not is_dev_worker
        and worker_tuple is not None
        and min_worker_tuple is not None
        and worker_tuple < min_worker_tuple
    ):
        req_label = format_version_label(min_wrk) if min_wrk else "newer"
        plg_label = format_version_label(plugin_ver) if plugin_ver else "current"
        return (
            "worker_too_old",
            f"Sidecar container {format_version_label(worker_ver)} is too old for WordPress plugin {plg_label} "
            f"(requires sidecar >= {req_label}). Update your Docker container image; skipping job claim.",
        )

    min_plugin_tuple = parse_semver_tuple(min_plg)
    effective_plugin_tuple = parse_semver_tuple(plugin_ver) if plugin_ver else (3, 0, 0)
    if srv_mm == "plugin_too_old" or (
        min_plugin_tuple is not None
        and effective_plugin_tuple is not None
        and effective_plugin_tuple < min_plugin_tuple
    ):
        plg_label = format_version_label(plugin_ver) if plugin_ver else "(pre-3.1)"
        return (
            "plugin_too_old",
            f"WordPress plugin {plg_label} is too old for sidecar container {format_version_label(worker_ver)} "
            f"(requires plugin >= {format_version_label(min_plg)}). Update the Sidecar Video Optimizer plugin in WordPress; skipping job claim.",
        )

    return ("", "")


def get_max_download_bytes():
    """Return configurable maximum download cap per video job."""
    raw_mb = os.environ.get("MAX_DOWNLOAD_MB", "").strip()
    if raw_mb:
        try:
            mb = int(raw_mb)
            if mb > 0:
                return mb * 1024 * 1024
        except ValueError:
            pass
    return DEFAULT_MAX_DOWNLOAD_BYTES


def is_uploads_mounted(uploads_dir):
    """Return True when a shared uploads directory is present/mounted inside the container."""
    return bool(uploads_dir) and os.path.isdir(uploads_dir)


def cleanup_orphaned_local_tmp_files(uploads_dir):
    """Remove orphaned *.svopt.tmp / *.wpvo.tmp transcode temp files left behind by a prior crash."""
    if not os.path.isdir(uploads_dir):
        return 0
    removed = 0
    skip_dirs = {".svopt", ".svopt-remote-tmp", "sidecar-video-optimizer"}
    suffixes = (".svopt.tmp", ".svopt.tmp.remux", ".svopt.tmp.jpg", ".wpvo.tmp")
    for root, dirs, files in os.walk(uploads_dir):
        dirs[:] = [d for d in dirs if d not in skip_dirs]
        for fname in files:
            if fname.endswith(suffixes):
                try:
                    os.remove(os.path.join(root, fname))
                    removed += 1
                except OSError:
                    pass
    if removed > 0:
        log_msg("INFO", f"Cleaned up {removed} orphaned temporary transcode file(s) in {uploads_dir}")
    return removed


def log_msg(level, message):
    """Emit a UTC timestamped log line."""
    if level == "DEBUG" and os.environ.get("LOG_LEVEL", "info").lower() != "debug":
        return
    ts = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())
    print(f"[{ts}] [{level}] [sidecar] {message}", flush=True)


def parse_bool(value, default=False):
    if value is None:
        return default
    norm = str(value).strip().lower()
    if norm in ("1", "true", "yes", "on"):
        return True
    if norm in ("0", "false", "no", "off", ""):
        return False
    return default


def read_secret_value(env_key, file_env_key):
    """Read a secret directly from env or from a mounted *_FILE path."""
    file_path = os.environ.get(file_env_key, "").strip()
    if file_path:
        try:
            with open(file_path, "r", encoding="utf-8") as fh:
                secret = fh.read().strip()
                if secret:
                    return secret
        except OSError as exc:
            log_msg("WARN", f"Could not read secret file {file_env_key}={file_path}: {exc}")
    return os.environ.get(env_key, "").strip()


def normalize_site_url(raw_url, allow_insecure_http=False, env_hint="WP_SITE_1_INSECURE_HTTP"):
    """Normalize and validate WordPress site base URL."""
    url = (raw_url or "").strip().rstrip("/")
    if not url:
        raise ValueError("Empty WordPress URL")
    parsed = urllib.parse.urlparse(url)
    scheme = parsed.scheme.lower()
    if scheme not in ("https", "http") or not parsed.netloc:
        raise ValueError(f"Invalid WordPress URL: {url}")
    if scheme == "http" and not allow_insecure_http:
        raise ValueError(
            f"Refusing plain HTTP URL '{url}'. Use https://, or set {env_hint}=\"true\" "
            f"if this connection runs over an internal Docker network or private VPN."
        )
    return url


def sanitize_site_label(raw_domain):
    """Sanitize WordPress's reported site domain for safe single-line logging."""
    text = str(raw_domain or "").strip()
    if not text:
        return ""
    text = re.sub(r"^https?://", "", text, flags=re.IGNORECASE)
    text = re.sub(r"[^A-Za-z0-9._:/-]+", "", text).strip("/")
    return text[:80]


def refresh_site_labels(sites):
    """Update each site's display label from WordPress's reported site_domain (fallback: site-N)."""
    counts = {}
    for site in sites:
        dom = sanitize_site_label(site.get("raw_domain", ""))
        if dom:
            counts[dom] = counts.get(dom, 0) + 1
    for pos, site in enumerate(sites, start=1):
        idx = site.get("index", pos)
        fallback = site.get("key") or f"site-{idx}"
        dom = sanitize_site_label(site.get("raw_domain", ""))
        if not dom:
            if not site.get("name"):
                site["name"] = fallback
        elif counts.get(dom, 0) > 1:
            site["name"] = f"{dom}#{idx}"
        else:
            site["name"] = dom


def validate_local_uploads_dirs(sites):
    """Ensure no two Local connections share, overlap, symlink, or bind-mount the same uploads directory."""
    local_entries = []
    for pos, site in enumerate(sites, start=1):
        uploads_dir = str(site.get("uploads_dir") or "").strip()
        site_mode = site.get("configured_mode")
        if site_mode is None:
            site_mode = "local" if uploads_dir else "remote"
        if site_mode != "local" or not uploads_dir:
            continue
        norm_path = os.path.normpath(uploads_dir)
        if not norm_path.startswith("/") or norm_path == "/":
            raise ValueError(
                f"Invalid local uploads directory '{uploads_dir}' for {site.get('key', f'site-{pos}')}: must be a non-root absolute path."
            )
        exists = os.path.exists(norm_path)
        real_path = os.path.realpath(norm_path) if exists else ""
        stat_id = None
        if exists:
            try:
                st = os.stat(norm_path)
                if st.st_ino > 0:
                    stat_id = (st.st_dev, st.st_ino)
            except OSError:
                stat_id = None
        local_entries.append((site, norm_path, real_path, stat_id))

    for i in range(len(local_entries)):
        site_a, norm_a, real_a, stat_a = local_entries[i]
        label_a = f"WP_SITE_{site_a.get('index', i + 1)}_UPLOADS_DIR"
        for j in range(i + 1, len(local_entries)):
            site_b, norm_b, real_b, stat_b = local_entries[j]
            label_b = f"WP_SITE_{site_b.get('index', j + 1)}_UPLOADS_DIR"

            if norm_a == norm_b or os.path.commonpath([norm_a, norm_b]) in (norm_a, norm_b):
                raise ValueError(
                    f"{label_a} ({norm_a}) and {label_b} ({norm_b}) point to the same or overlapping directory. "
                    f"Each Local WordPress site must mount its own distinct wp-content/uploads folder."
                )

            if real_a and real_b:
                if real_a == real_b or os.path.commonpath([real_a, real_b]) in (real_a, real_b):
                    raise ValueError(
                        f"{label_a} ({norm_a} -> {real_a}) and {label_b} ({norm_b} -> {real_b}) resolve to the same or overlapping directory. "
                        f"Each Local WordPress site must mount its own distinct wp-content/uploads folder."
                    )

            if stat_a is not None and stat_b is not None and stat_a == stat_b:
                raise ValueError(
                    f"{label_a} ({norm_a}) and {label_b} ({norm_b}) point to the exact same directory on disk (same device/inode). "
                    f"Each Local WordPress site must mount its own distinct wp-content/uploads folder."
                )


def load_sites_from_env():
    """Load numbered WP_SITE_<N>_* configs (Local when WP_SITE_<N>_UPLOADS_DIR is set, Remote otherwise)."""
    legacy_present = [
        k for k in ("WP_URL", "WP_SECRET", "WP_SECRET_FILE") if os.environ.get(k, "").strip()
    ]
    if legacy_present:
        raise ValueError(
            "WP_URL / WP_SECRET were removed in v4.0.0. Configure numbered sites instead: "
            "WP_SITE_1_URL + WP_SITE_1_SECRET (and optional WP_SITE_1_UPLOADS_DIR=/uploads/site1 for Local connections)."
        )

    if os.environ.get("ALLOW_INSECURE_HTTP", "").strip():
        raise ValueError(
            "ALLOW_INSECURE_HTTP was removed. Configure per-site plain HTTP instead: "
            "WP_SITE_1_INSECURE_HTTP=\"true\" (only on connections that use http://)."
        )

    site_pattern = re.compile(r"^WP_SITE_(\d+)_(URL|SECRET|SECRET_FILE|UPLOADS_DIR|INSECURE_HTTP)$")
    indices = set()
    for key, val in os.environ.items():
        match = site_pattern.match(key)
        if not match:
            continue
        if not str(val or "").strip():
            continue
        idx = int(match.group(1))
        if idx <= 0:
            raise ValueError(f"Invalid site index in {key}: site numbering must start at 1 (WP_SITE_1_*).")
        indices.add(idx)

    sites = []
    seen_urls = {}

    for idx in sorted(indices):
        url_key = f"WP_SITE_{idx}_URL"
        sec_key = f"WP_SITE_{idx}_SECRET"
        sec_file_key = f"WP_SITE_{idx}_SECRET_FILE"
        uploads_key = f"WP_SITE_{idx}_UPLOADS_DIR"
        insecure_key = f"WP_SITE_{idx}_INSECURE_HTTP"

        site_url = os.environ.get(url_key, "").strip()
        if not site_url:
            raise ValueError(f"{url_key} is required when other WP_SITE_{idx}_* variables are set.")

        site_secret = read_secret_value(sec_key, sec_file_key)
        if not site_secret:
            raise ValueError(f"{sec_key} (or {sec_file_key}) is required for {url_key}.")

        site_insecure_http = parse_bool(os.environ.get(insecure_key), False)
        norm_url = normalize_site_url(
            site_url,
            allow_insecure_http=site_insecure_http,
            env_hint=insecure_key,
        )
        if norm_url in seen_urls:
            raise ValueError(
                f"Duplicate WordPress URL configured in {url_key} and {seen_urls[norm_url]}: {norm_url}"
            )
        seen_urls[norm_url] = url_key

        raw_uploads = os.environ.get(uploads_key, "").strip()
        if raw_uploads:
            norm_uploads = os.path.normpath(raw_uploads)
            if not norm_uploads.startswith("/") or norm_uploads == "/":
                raise ValueError(
                    f"{uploads_key}='{raw_uploads}' must be a non-root absolute path inside the container (e.g. /uploads/site{idx})."
                )
            configured_mode = "local"
            uploads_dir = norm_uploads
        else:
            configured_mode = "remote"
            uploads_dir = ""

        sites.append(
            {
                "index": idx,
                "key": f"site-{idx}",
                "name": f"site-{idx}",
                "raw_domain": "",
                "site_id": "",
                "url": norm_url,
                "secret": site_secret,
                "configured_mode": configured_mode,
                "uploads_dir": uploads_dir,
                "insecure_http": site_insecure_http,
            }
        )

    if not sites:
        raise ValueError(
            "No WordPress sites configured. Set WP_SITE_1_URL + WP_SITE_1_SECRET "
            "(and optional WP_SITE_1_UPLOADS_DIR=/uploads/site1 for Local connections)."
        )

    validate_local_uploads_dirs(sites)
    return sites


_HW_ACCEL_CACHE = None


def detect_vaapi_available():
    enable_vaapi = parse_bool(os.environ.get("ENABLE_VAAPI"), True)
    vaapi_device = os.environ.get("VAAPI_DEVICE", "/dev/dri/renderD128")
    if not enable_vaapi or not os.path.exists(vaapi_device):
        return False
    return os.access(vaapi_device, os.R_OK | os.W_OK)


def detect_hw_accel():
    """Detect available GPU acceleration (NVIDIA NVENC, Intel/AMD VAAPI, or CPU libx264)."""
    global _HW_ACCEL_CACHE
    if _HW_ACCEL_CACHE is not None:
        return dict(_HW_ACCEL_CACHE)

    vaapi_ok = detect_vaapi_available()
    vaapi_device = os.environ.get("VAAPI_DEVICE", "/dev/dri/renderD128")
    vaapi_vendor = "unknown"

    if vaapi_ok:
        vaapi_vendor = "generic"
        if shutil.which("vainfo"):
            try:
                res = subprocess.run(
                    ["vainfo", "--display", "drm", "--device", vaapi_device],
                    stdout=subprocess.PIPE,
                    stderr=subprocess.STDOUT,
                    text=True,
                    timeout=5,
                    check=False,
                )
                lower = (res.stdout or "").lower()
                if any(tok in lower for tok in ("intel", "ihd", "i965")):
                    vaapi_vendor = "intel"
                elif any(tok in lower for tok in ("amd", "radeon", "radeonsi", "mesa gallium")):
                    vaapi_vendor = "amd"
            except Exception:
                pass

    nvenc_ok = False
    enable_nvenc = os.environ.get("ENABLE_NVENC", "auto").strip().lower()
    if enable_nvenc not in ("false", "0", "no"):
        nv_hint = (
            enable_nvenc in ("true", "1", "yes")
            or os.path.exists("/dev/nvidia0")
            or os.path.exists("/dev/nvidiactl")
            or (os.environ.get("NVIDIA_VISIBLE_DEVICES", "").strip().lower() not in ("", "none", "void"))
        )
        if nv_hint and shutil.which("ffmpeg"):
            try:
                enc = subprocess.run(
                    ["ffmpeg", "-hide_banner", "-encoders"],
                    stdout=subprocess.PIPE,
                    stderr=subprocess.DEVNULL,
                    text=True,
                    timeout=5,
                    check=False,
                )
                if "h264_nvenc" in (enc.stdout or ""):
                    probe = subprocess.run(
                        [
                            "ffmpeg",
                            "-nostdin",
                            "-v",
                            "error",
                            "-f",
                            "lavfi",
                            "-i",
                            "color=c=black:s=256x256:d=0.1:r=10",
                            "-frames:v",
                            "1",
                            "-pix_fmt",
                            "yuv420p",
                            "-c:v",
                            "h264_nvenc",
                            "-f",
                            "null",
                            "-",
                        ],
                        stdout=subprocess.DEVNULL,
                        stderr=subprocess.DEVNULL,
                        timeout=10,
                        check=False,
                    )
                    nvenc_ok = probe.returncode == 0
            except Exception:
                pass

    if nvenc_ok:
        label = "NVIDIA NVENC"
    elif vaapi_ok:
        if vaapi_vendor == "intel":
            label = "Intel VAAPI"
        elif vaapi_vendor == "amd":
            label = "AMD VAAPI"
        else:
            label = "VAAPI"
    else:
        label = "CPU libx264"

    _HW_ACCEL_CACHE = {
        "nvenc_available": nvenc_ok,
        "vaapi_available": vaapi_ok,
        "vaapi_vendor": vaapi_vendor,
        "hw_accel_label": label,
    }
    return dict(_HW_ACCEL_CACHE)


def resolve_worker_id():
    configured = os.environ.get("WORKER_ID", "").strip()
    if configured:
        return configured[:128]
    host = socket.gethostname() or "docker-worker"
    return f"svopt-{host}"[:128]


def sign_headers(method, rest_route, body_bytes, secret, worker_id, extra_headers=None):
    """Build replay-safe HMAC-SHA256 headers matching SVOPT_Remote_API::verify_worker_request()."""
    timestamp = str(int(time.time()))
    nonce = secrets.token_hex(16)
    content_sha256 = hashlib.sha256(body_bytes).hexdigest()
    canonical = "\n".join(
        [
            method.upper(),
            rest_route,
            timestamp,
            nonce,
            content_sha256,
        ]
    )
    signature = hmac.new(
        secret.encode("utf-8"),
        canonical.encode("utf-8"),
        hashlib.sha256,
    ).hexdigest()

    headers = {
        "User-Agent": USER_AGENT,
        "X-SVOPT-Timestamp": timestamp,
        "X-SVOPT-Nonce": nonce,
        "X-SVOPT-Content-SHA256": content_sha256,
        "X-SVOPT-Signature": signature,
        "X-SVOPT-Worker-ID": worker_id,
    }
    if extra_headers:
        headers.update(extra_headers)
    return headers


def build_endpoint_url(site_url, rest_route):
    return f"{site_url.rstrip('/')}/wp-json{rest_route}"


def request_json(site, method, rest_route, payload=None, worker_id="remote-worker", timeout=30):
    """Send an HMAC-signed JSON request to WordPress REST API and decode the JSON response."""
    body_bytes = b""
    extra_headers = {"Accept": "application/json"}
    if payload is not None:
        body_bytes = json.dumps(payload, separators=(",", ":")).encode("utf-8")
        extra_headers["Content-Type"] = "application/json"

    headers = sign_headers(method, rest_route, body_bytes, site["secret"], worker_id, extra_headers)
    url = build_endpoint_url(site["url"], rest_route)
    req = urllib.request.Request(
        url,
        data=body_bytes if method.upper() in ("POST", "PUT", "PATCH") else None,
        headers=headers,
        method=method.upper(),
    )

    try:
        with _HTTP_OPENER.open(req, timeout=timeout) as resp:
            raw = resp.read().decode("utf-8")
            return json.loads(raw) if raw else {}
    except urllib.error.HTTPError as exc:
        try:
            err_body = exc.read().decode("utf-8", errors="replace")[:400] if exc.fp is not None else str(exc.reason)
        except Exception:
            err_body = str(exc.reason)
        raise RuntimeError(f"HTTP {exc.code} on {rest_route}: {err_body}") from exc
    except urllib.error.URLError as exc:
        raise RuntimeError(f"Network error on {rest_route}: {exc.reason}") from exc


def download_file(site, rest_route, dest_path, worker_id, timeout=300, max_bytes=None):
    """Stream raw video file from authenticated download endpoint to local scratch file with byte cap."""
    headers = sign_headers("GET", rest_route, b"", site["secret"], worker_id)
    url = build_endpoint_url(site["url"], rest_route)
    req = urllib.request.Request(url, headers=headers, method="GET")

    limit_bytes = max_bytes if (max_bytes is not None and max_bytes > 0) else get_max_download_bytes()
    os.makedirs(os.path.dirname(dest_path), exist_ok=True)
    tmp_dest = f"{dest_path}.dl.tmp"

    try:
        total_read = 0
        with _HTTP_OPENER.open(req, timeout=timeout) as resp, open(tmp_dest, "wb") as out:
            while True:
                if STOP_EVENT.is_set():
                    raise InterruptedError("Worker shutting down during download.")
                chunk = resp.read(65536)
                if not chunk:
                    break
                total_read += len(chunk)
                if total_read > limit_bytes:
                    raise RuntimeError(
                        f"Downloaded bytes ({total_read}) exceeded safety limit ({limit_bytes} bytes)."
                    )
                out.write(chunk)
        os.replace(tmp_dest, dest_path)
    except Exception:
        if os.path.exists(tmp_dest):
            try:
                os.remove(tmp_dest)
            except OSError:
                pass
        raise


def upload_chunk_with_retry(site, job_id, chunk_index, chunk_total, chunk_bytes, worker_id, timeout=120):
    """Upload one binary chunk with SHA-256 verification and automatic retries."""
    rest_route = f"{REST_NAMESPACE}/worker/jobs/{job_id}/chunk"
    chunk_sha = hashlib.sha256(chunk_bytes).hexdigest()

    last_err = None
    for attempt in range(1, 4):
        headers = sign_headers(
            "POST",
            rest_route,
            chunk_bytes,
            site["secret"],
            worker_id,
            {
                "Content-Type": "application/octet-stream",
                "X-SVOPT-Chunk-Index": str(chunk_index),
                "X-SVOPT-Chunk-Total": str(chunk_total),
                "X-SVOPT-Chunk-SHA256": chunk_sha,
            },
        )
        req = urllib.request.Request(
            build_endpoint_url(site["url"], rest_route),
            data=chunk_bytes,
            headers=headers,
            method="POST",
        )
        try:
            with _HTTP_OPENER.open(req, timeout=timeout) as resp:
                raw = resp.read().decode("utf-8")
                return json.loads(raw) if raw else {"ok": True}
        except (urllib.error.HTTPError, urllib.error.URLError, TimeoutError, OSError) as exc:
            last_err = exc
            if isinstance(exc, urllib.error.HTTPError) and 400 <= exc.code < 500 and exc.code not in (408, 429):
                try:
                    err_body = exc.read().decode("utf-8", errors="replace")[:300] if exc.fp is not None else str(exc.reason)
                except Exception:
                    err_body = str(exc.reason)
                raise RuntimeError(f"Chunk {chunk_index + 1}/{chunk_total} rejected (HTTP {exc.code}): {err_body}") from exc
            if attempt < 3 and not STOP_EVENT.is_set():
                time.sleep(2 * attempt)

    raise RuntimeError(f"Chunk {chunk_index + 1}/{chunk_total} failed after 3 attempts: {last_err}")


def sha256_file(path):
    digest = hashlib.sha256()
    with open(path, "rb") as fh:
        while True:
            buf = fh.read(65536)
            if not buf:
                break
            digest.update(buf)
    return digest.hexdigest()


def compute_head_sha256(path, max_bytes=4096):
    """Compute SHA-256 of the first max_bytes of a file to verify local file identity."""
    with open(path, "rb") as fh:
        data = fh.read(max_bytes)
    return hashlib.sha256(data).hexdigest()


def run_job_heartbeat(site, job_id, status_file, worker_id, stop_flag):
    """Periodically renew the job lease and report current transcoding codec to WP dashboard."""
    rest_route = f"{REST_NAMESPACE}/worker/jobs/{job_id}/heartbeat"
    interval = max(1, int(os.environ.get("JOB_HEARTBEAT_SECONDS", DEFAULT_JOB_HEARTBEAT_SEC)))
    while not stop_flag.wait(interval):
        if STOP_EVENT.is_set():
            break
        current_codec = ""
        current_file = ""
        try:
            if os.path.exists(status_file):
                with open(status_file, "r", encoding="utf-8") as fh:
                    status_data = json.load(fh)
                    current_codec = str(status_data.get("current_codec", ""))
                    current_file = str(status_data.get("current_file", ""))
        except (OSError, ValueError):
            pass

        hw = detect_hw_accel()
        try:
            request_json(
                site,
                "POST",
                rest_route,
                payload={
                    "worker_id": worker_id,
                    "vaapi_available": hw["vaapi_available"],
                    "vaapi_vendor": hw["vaapi_vendor"],
                    "nvenc_available": hw["nvenc_available"],
                    "hw_accel_label": hw["hw_accel_label"],
                    "current_file": current_file,
                    "current_codec": current_codec,
                },
                worker_id=worker_id,
                timeout=15,
            )
        except Exception as exc:
            log_msg("WARN", f"Job #{job_id} lease heartbeat warning: {exc}")


def build_sanitized_child_env(overrides=None):
    """Return a copy of os.environ with WordPress shared secrets stripped so FFmpeg cannot read them."""
    secret_pattern = re.compile(r"^WP_(?:SITE_\d+_)?SECRET(?:_FILE)?$", re.IGNORECASE)
    clean_env = {k: v for k, v in os.environ.items() if not secret_pattern.match(k)}
    if overrides:
        clean_env.update(overrides)
    return clean_env


def transcode_with_watch_script(uploads_root, input_path, site_settings, watch_script, state_dir=None):
    """Run watch-videos.sh --process-once against uploads_root using an isolated state_dir."""
    uploads_root = os.path.realpath(uploads_root)
    if state_dir:
        state_dir = os.path.realpath(state_dir)
    else:
        state_dir = os.path.join(uploads_root, ".svopt")
    os.makedirs(state_dir, exist_ok=True)
    config_file = os.path.join(state_dir, "config.json")
    queue_file = os.path.join(state_dir, "queue")
    processed_log = os.path.join(state_dir, "processed.log")
    status_file = os.path.join(state_dir, "status.json")

    with open(config_file, "w", encoding="utf-8") as fh:
        json.dump(site_settings or {}, fh)

    env = build_sanitized_child_env(
        {
            "UPLOADS_DIR": uploads_root,
            "STATE_DIR": state_dir,
            "CONFIG_FILE": config_file,
            "QUEUE_FILE": queue_file,
            "PROCESSED_LOG": processed_log,
            "STATUS_FILE": status_file,
            "SETTLE_SECONDS": "0",
        }
    )

    global ACTIVE_CHILD
    proc = subprocess.Popen([watch_script, "--process-once", "--force-sync", input_path], env=env)
    with ACTIVE_CHILD_LOCK:
        ACTIVE_CHILD = proc
    try:
        rc = proc.wait()
    finally:
        with ACTIVE_CHILD_LOCK:
            ACTIVE_CHILD = None

    if rc != 0:
        raise RuntimeError(f"Transcoder exited with status {rc}")

    if not os.path.exists(queue_file):
        raise RuntimeError("Transcoder completed without producing a queue metadata entry")

    job_result = None
    with open(queue_file, "r", encoding="utf-8") as fh:
        for line in fh:
            line = line.strip()
            if line:
                job_result = json.loads(line)

    if not isinstance(job_result, dict) or not job_result.get("rel_path"):
        raise RuntimeError("Invalid transcoder queue metadata payload")

    return job_result


def compute_poster_timestamp(duration, poster_percent):
    """Compute poster extraction timestamp in seconds matching watch-videos.sh."""
    try:
        dur = float(duration or 0)
    except (TypeError, ValueError):
        dur = 0.0
    try:
        pct = max(0, min(100, int(poster_percent if poster_percent is not None else 25)))
    except (TypeError, ValueError):
        pct = 25

    if dur <= 0:
        return "0.500"
    if dur <= 1.0:
        return "0.000"

    seek = dur * (pct / 100.0)
    if seek < 0.5:
        seek = 0.5
    if seek > (dur - 0.5):
        seek = max(0.0, dur - 0.5)
    return f"{seek:.3f}"


def parse_byte_range(range_hdr, filesize):
    """Parse an HTTP Range header against filesize; returns (start, end, is_range) or None if unsatisfiable."""
    if not range_hdr:
        return 0, filesize - 1, False
    match = re.match(r"^bytes=(\d*)-(\d*)$", range_hdr.strip(), re.I)
    if not match:
        return None
    g1, g2 = match.group(1), match.group(2)
    if g1 == "" and g2 == "":
        return None
    if g1 != "" and g2 != "":
        start, end = int(g1), int(g2)
    elif g1 != "":
        start, end = int(g1), filesize - 1
    else:
        suffix = int(g2)
        if suffix <= 0:
            return None
        start, end = max(0, filesize - suffix), filesize - 1
    if start < filesize and end >= filesize:
        end = filesize - 1
    if start < 0 or start >= filesize or start > end:
        return None
    return start, end, True


def extract_poster_via_range_proxy(site, job, worker_id, poster_abs, poster_percent, timeout=45):
    """Extract a poster frame using bounded 128 KB HMAC-signed HTTP Range windows and an in-memory block cache."""
    filesize = int(job.get("filesize") or 0)
    job_id = int(job.get("id") or 0)
    if filesize <= 0 or job_id <= 0:
        return False, 0
    download_route = f"{REST_NAMESPACE}/worker/jobs/{job_id}/download"

    window_bytes = 131072  # 128 KB bounded upstream fetches so open-ended reads never over-stream.
    max_range_bytes = max(2 * 1024 * 1024, filesize)
    max_cached_windows = 32

    token = secrets.token_hex(16)
    expected_path = f"/{token}/video.mp4"
    upstream_url = build_endpoint_url(site["url"], download_route)
    stats = {"bytes": 0, "aborted": False}
    cache = {}
    cache_order = []
    state_lock = threading.Lock()

    def fetch_window(win_start):
        win_end = min(filesize - 1, win_start + window_bytes - 1)
        key = (win_start, win_end)
        with state_lock:
            if key in cache:
                return cache[key], 206 if win_start > 0 or win_end < filesize - 1 else 200
            if stats["aborted"] or stats["bytes"] >= max_range_bytes:
                stats["aborted"] = True
                return None, 503

        extra = {"Range": f"bytes={win_start}-{win_end}"}
        headers = sign_headers("GET", download_route, b"", site["secret"], worker_id, extra)
        req = urllib.request.Request(upstream_url, headers=headers, method="GET")
        with _HTTP_OPENER.open(req, timeout=30) as resp:
            expected_partial = (win_end - win_start + 1) < filesize
            if expected_partial and resp.status == 200:
                with state_lock:
                    stats["aborted"] = True
                return None, 502
            data = resp.read()
            status_code = resp.status

        with state_lock:
            stats["bytes"] += len(data)
            if key not in cache:
                if len(cache_order) >= max_cached_windows:
                    old_key = cache_order.pop(0)
                    cache.pop(old_key, None)
                cache[key] = data
                cache_order.append(key)
        return data, status_code

    class RangeProxyHandler(http.server.BaseHTTPRequestHandler):
        def log_message(self, format, *args):  # noqa: A002
            return

        def do_HEAD(self):
            if self.path != expected_path:
                self.send_response(404)
                self.end_headers()
                return
            self.send_response(200)
            self.send_header("Content-Type", "video/mp4")
            self.send_header("Accept-Ranges", "bytes")
            self.send_header("Content-Length", str(filesize))
            self.send_header("Connection", "close")
            self.end_headers()

        def do_GET(self):
            if self.path != expected_path:
                self.send_response(404)
                self.end_headers()
                return

            try:
                self.connection.setsockopt(socket.SOL_SOCKET, socket.SO_SNDBUF, 32768)
            except OSError:
                pass

            parsed = parse_byte_range(self.headers.get("Range"), filesize)
            if parsed is None:
                self.send_response(416)
                self.send_header("Content-Range", f"bytes */{filesize}")
                self.send_header("Connection", "close")
                self.end_headers()
                return

            req_start, req_end, is_range = parsed
            req_len = req_end - req_start + 1

            self.send_response(206 if is_range else 200)
            self.send_header("Content-Type", "video/mp4")
            self.send_header("Accept-Ranges", "bytes")
            self.send_header("Content-Length", str(req_len))
            if is_range:
                self.send_header("Content-Range", f"bytes {req_start}-{req_end}/{filesize}")
            self.send_header("Connection", "close")
            self.end_headers()

            cursor = req_start
            while cursor <= req_end and not STOP_EVENT.is_set():
                win_start = (cursor // window_bytes) * window_bytes
                try:
                    win_data, status_code = fetch_window(win_start)
                except urllib.error.HTTPError as exc:
                    exc.close()
                    break
                except Exception:
                    break

                if win_data is None or status_code >= 400:
                    break

                offset_in_win = cursor - win_start
                avail_end = min(req_end, win_start + len(win_data) - 1)
                if offset_in_win >= len(win_data) or avail_end < cursor:
                    break

                piece = win_data[offset_in_win : avail_end - win_start + 1]
                pos = 0
                write_failed = False
                while pos < len(piece):
                    chunk = piece[pos : pos + 16384]
                    try:
                        self.wfile.write(chunk)
                        self.wfile.flush()
                    except (BrokenPipeError, ConnectionResetError, OSError):
                        write_failed = True
                        break
                    pos += len(chunk)
                if write_failed:
                    break
                cursor = avail_end + 1

    server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), RangeProxyHandler)
    port = server.server_address[1]
    server_thread = threading.Thread(target=server.serve_forever, daemon=True)
    server_thread.start()

    proxy_url = f"http://127.0.0.1:{port}{expected_path}"
    seek_sec = compute_poster_timestamp(job.get("duration") or 0, poster_percent)
    os.makedirs(os.path.dirname(poster_abs), exist_ok=True)

    try:
        for ss in (seek_sec, "0"):
            if os.path.exists(poster_abs):
                try:
                    os.remove(poster_abs)
                except OSError:
                    pass
            cmd = [
                "ffmpeg",
                "-nostdin",
                "-y",
                "-v",
                "error",
                "-protocol_whitelist",
                "file,http,tcp",
                "-probesize",
                "262144",
                "-analyzeduration",
                "500000",
                "-ss",
                ss,
                "-i",
                proxy_url,
                "-an",
                "-sn",
                "-dn",
                "-frames:v",
                "1",
                "-q:v",
                "3",
                poster_abs,
            ]
            res = subprocess.run(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, timeout=timeout, check=False)
            if res.returncode == 0 and os.path.exists(poster_abs) and os.path.getsize(poster_abs) > 0:
                return True, stats["bytes"]
        return False, stats["bytes"]
    except Exception:
        return False, stats["bytes"]
    finally:
        server.shutdown()
        server.server_close()
        server_thread.join(timeout=2)


def extract_poster_local(input_abs, poster_abs, duration, poster_percent, timeout=45):
    """Extract a JPG poster frame directly from a local video file and place it atomically."""
    seek_sec = compute_poster_timestamp(duration, poster_percent)
    os.makedirs(os.path.dirname(poster_abs), exist_ok=True)
    tmp_poster = f"{poster_abs}.svopt.tmp.jpg"
    env = build_sanitized_child_env()

    try:
        for ss in (seek_sec, "0"):
            if os.path.exists(tmp_poster):
                try:
                    os.remove(tmp_poster)
                except OSError:
                    pass
            cmd = [
                "ffmpeg",
                "-nostdin",
                "-y",
                "-v",
                "error",
                "-protocol_whitelist",
                "file,pipe",
                "-ss",
                ss,
                "-i",
                input_abs,
                "-an",
                "-sn",
                "-dn",
                "-frames:v",
                "1",
                "-q:v",
                "3",
                tmp_poster,
            ]
            res = subprocess.run(cmd, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, timeout=timeout, env=env, check=False)
            if res.returncode == 0 and os.path.exists(tmp_poster) and os.path.getsize(tmp_poster) > 0:
                os.replace(tmp_poster, poster_abs)
                return True
        return False
    except Exception:
        return False
    finally:
        if os.path.exists(tmp_poster):
            try:
                os.remove(tmp_poster)
            except OSError:
                pass


def process_single_job(site, job, worker_id, work_dir, watch_script, worker_mode="remote", uploads_dir=""):
    """Process one claimed job in either Local Mode (direct mounted uploads I/O) or Remote Mode (HTTP transfer)."""
    job_id = int(job["id"])
    is_local = worker_mode == "local"
    site_tag = hashlib.sha256(site["url"].encode("utf-8")).hexdigest()[:8]
    scratch_dir = os.path.realpath(os.path.join(work_dir, f"job-{site_tag}-{job_id}"))
    state_dir = os.path.join(scratch_dir, "state")
    status_file = os.path.join(state_dir, "status.json")

    shutil.rmtree(scratch_dir, ignore_errors=True)
    os.makedirs(state_dir, exist_ok=True)

    hb_stop = threading.Event()
    hb_thread = None

    try:
        rel_path = str(job["rel_path"]).lstrip("/")
        if is_local and not is_uploads_mounted(uploads_dir):
            raise RuntimeError(f"Local uploads directory is not mounted: {uploads_dir}")
        uploads_root = os.path.realpath(uploads_dir) if is_local else scratch_dir
        local_input = safe_join_under(uploads_root, rel_path)
        download_route = f"{REST_NAMESPACE}/worker/jobs/{job_id}/download"
        site_settings = job.get("settings") or {}
        already_optimized = bool(job.get("already_optimized"))
        generate_poster = bool(site_settings.get("generate_poster", True))

        if is_local:
            if not os.path.isfile(local_input):
                idx_hint = site.get("index", "N")
                raise RuntimeError(
                    f"Local video file '{rel_path}' not found in {uploads_dir} — verify that WP_SITE_{idx_hint}_UPLOADS_DIR mounts this WordPress site's wp-content/uploads folder."
                )
            expected_size = int(job.get("filesize") or 0)
            actual_size = os.path.getsize(local_input)
            if expected_size > 0 and actual_size != expected_size:
                raise RuntimeError(
                    f"Local file size mismatch for '{rel_path}' in {uploads_dir} (expected {expected_size} bytes, found {actual_size}) — mounted directory does not match this WordPress site's uploads folder."
                )
            expected_head_sha = str(job.get("source_head_sha256") or "").strip().lower()
            if re.match(r"^[a-f0-9]{64}$", expected_head_sha):
                actual_head_sha = compute_head_sha256(local_input, 4096)
                if not hmac.compare_digest(expected_head_sha, actual_head_sha):
                    raise RuntimeError(
                        f"Local file content mismatch for '{rel_path}' in {uploads_dir} — mounted directory does not match this WordPress site's uploads folder."
                    )

        if already_optimized:
            skip_reason = str(job.get("skip_reason") or "wp_optimized_tag")
            reason_label = (
                "pre-approved as compliant H.264 MP4 (<=80% max bitrate)"
                if skip_reason == "remote_bitrate_fast_path"
                else "already tagged wp-optimized"
            )
            poster_b64 = ""
            poster_sha = ""
            poster_rel = ""
            fast_shortcut_ok = False

            if not generate_poster:
                poster_skip_note = "poster already exists" if bool(job.get("has_existing_poster")) else "posters disabled"
                skip_action = "skipping transcode" if is_local else "skipping download & upload"
                log_msg(
                    "INFO",
                    f"[{site['name']}] Job #{job_id} {reason_label} ({poster_skip_note}); {skip_action} for {rel_path}",
                )
                fast_shortcut_ok = True
            elif is_local:
                base_no_ext = os.path.splitext(rel_path)[0]
                poster_rel = f"{base_no_ext}-poster.jpg"
                poster_abs = safe_join_under(uploads_root, poster_rel)
                poster_pct = site_settings.get("poster_position_percent", 25)
                if extract_poster_local(local_input, poster_abs, job.get("duration") or 0, poster_pct):
                    log_msg(
                        "INFO",
                        f"[{site['name']}] Job #{job_id} {reason_label}; extracted poster locally at {poster_rel}",
                    )
                    fast_shortcut_ok = True
                else:
                    poster_rel = ""
                    log_msg(
                        "INFO",
                        f"[{site['name']}] Local poster extraction failed for job #{job_id}; falling back to full local check",
                    )
            else:
                base_no_ext = os.path.splitext(rel_path)[0]
                poster_abs = safe_join_under(scratch_dir, f"{base_no_ext}-poster.jpg")
                poster_pct = site_settings.get("poster_position_percent", 25)
                ok_range, fetched_bytes = extract_poster_via_range_proxy(site, job, worker_id, poster_abs, poster_pct)
                if ok_range and os.path.exists(poster_abs) and os.path.getsize(poster_abs) > 0:
                    with open(poster_abs, "rb") as pf:
                        poster_raw = pf.read()
                    poster_sha = hashlib.sha256(poster_raw).hexdigest()
                    poster_b64 = base64.b64encode(poster_raw).decode("ascii")
                    log_msg(
                        "INFO",
                        f"[{site['name']}] Job #{job_id} {reason_label}; extracted poster via HTTP Range ({fetched_bytes} / {job.get('filesize', 0)} bytes fetched), skipping full download & video upload",
                    )
                    fast_shortcut_ok = True
                else:
                    log_msg(
                        "INFO",
                        f"[{site['name']}] Range poster fetch unavailable for job #{job_id}; falling back to full download",
                    )

            if fast_shortcut_ok:
                complete_payload = {
                    "worker_id": worker_id,
                    "local_files": is_local,
                    "status": "fast_path",
                    "codec": "h264",
                    "source_codec": "h264",
                    "width": int(job.get("width") or 0),
                    "height": int(job.get("height") or 0),
                    "duration": float(job.get("duration") or 0),
                    "original_size": int(job.get("filesize") or 0),
                    "target_rel_path": rel_path,
                    "poster_rel_path": poster_rel if is_local else "",
                    "chunk_total": 0,
                    "video_sha256": "",
                    "poster_base64": "" if is_local else poster_b64,
                    "poster_sha256": "" if is_local else poster_sha,
                }
                request_json(
                    site,
                    "POST",
                    f"{REST_NAMESPACE}/worker/jobs/{job_id}/complete",
                    payload=complete_payload,
                    worker_id=worker_id,
                    timeout=120,
                )
                log_msg("INFO", f"[{site['name']}] Completed job #{job_id}: {rel_path} (status=fast_path)")
                return

        if is_local:
            log_msg("INFO", f"[{site['name']}] Processing local job #{job_id}: {rel_path} ({job.get('filesize', 0)} bytes)")
        else:
            log_msg("INFO", f"[{site['name']}] Downloading job #{job_id}: {rel_path} ({job.get('filesize', 0)} bytes)")
            download_file(site, download_route, local_input, worker_id)

        hb_thread = threading.Thread(
            target=run_job_heartbeat,
            args=(site, job_id, status_file, worker_id, hb_stop),
            daemon=True,
        )
        hb_thread.start()

        result = transcode_with_watch_script(uploads_root, local_input, site_settings, watch_script, state_dir=state_dir)

        out_rel_path = str(result["rel_path"]).lstrip("/")
        out_abs_path = safe_join_under(uploads_root, out_rel_path)
        status = str(result.get("status", "transcoded"))

        chunk_total = 0
        video_sha256 = ""

        if status == "transcoded":
            if not os.path.exists(out_abs_path):
                raise RuntimeError(f"Expected transcoded file missing: {out_rel_path}")
            total_size = os.path.getsize(out_abs_path)
            video_sha256 = sha256_file(out_abs_path)

            if is_local:
                log_msg(
                    "INFO",
                    f"[{site['name']}] Transcoded local job #{job_id}: {out_rel_path} ({total_size} bytes, {result.get('source_codec', '')}->{result.get('codec', '')})",
                )
            else:
                server_cap = int(job.get("max_chunk_bytes") or DEFAULT_CHUNK_BYTES)
                chunk_size = max(65536, min(server_cap, DEFAULT_CHUNK_BYTES))
                chunk_total = max(1, int(math.ceil(total_size / float(chunk_size))))

                log_msg(
                    "INFO",
                    f"[{site['name']}] Uploading job #{job_id}: {out_rel_path} ({total_size} bytes in {chunk_total} chunk(s), {result.get('source_codec', '')}->{result.get('codec', '')})",
                )
                with open(out_abs_path, "rb") as fh:
                    for idx in range(chunk_total):
                        if STOP_EVENT.is_set():
                            raise InterruptedError("Worker shutting down during upload.")
                        chunk_data = fh.read(chunk_size)
                        upload_chunk_with_retry(site, job_id, idx, chunk_total, chunk_data, worker_id)
        else:
            skip_note = "no re-encode needed" if is_local else "skipping video upload"
            log_msg(
                "INFO",
                f"[{site['name']}] Job #{job_id} already optimal (fast_path); {skip_note} for {rel_path}",
            )

        poster_b64 = ""
        poster_sha = ""
        poster_rel = str(result.get("poster_rel_path") or "").lstrip("/")
        if poster_rel:
            poster_abs = safe_join_under(uploads_root, poster_rel)
            if os.path.exists(poster_abs) and os.path.getsize(poster_abs) > 0:
                if not is_local:
                    with open(poster_abs, "rb") as pf:
                        poster_raw = pf.read()
                    poster_sha = hashlib.sha256(poster_raw).hexdigest()
                    poster_b64 = base64.b64encode(poster_raw).decode("ascii")
            else:
                poster_rel = ""

        hb_stop.set()
        if hb_thread is not None:
            hb_thread.join(timeout=2)

        complete_payload = {
            "worker_id": worker_id,
            "local_files": is_local,
            "status": status,
            "codec": result.get("codec", "h264"),
            "source_codec": result.get("source_codec", ""),
            "width": int(result.get("width") or 0),
            "height": int(result.get("height") or 0),
            "duration": float(result.get("duration") or 0),
            "original_size": int(result.get("original_size") or 0),
            "target_rel_path": out_rel_path,
            "poster_rel_path": poster_rel if is_local else "",
            "chunk_total": chunk_total,
            "video_sha256": video_sha256,
            "poster_base64": "" if is_local else poster_b64,
            "poster_sha256": "" if is_local else poster_sha,
        }
        request_json(
            site,
            "POST",
            f"{REST_NAMESPACE}/worker/jobs/{job_id}/complete",
            payload=complete_payload,
            worker_id=worker_id,
            timeout=120,
        )
        log_msg("INFO", f"[{site['name']}] Completed job #{job_id}: {out_rel_path} (status={status})")
    except Exception as exc:
        hb_stop.set()
        if hb_thread is not None:
            hb_thread.join(timeout=2)
        log_msg("ERROR", f"[{site['name']}] Job #{job_id} failed: {exc}")
        try:
            request_json(
                site,
                "POST",
                f"{REST_NAMESPACE}/worker/jobs/{job_id}/fail",
                payload={"worker_id": worker_id, "error": str(exc)[:400]},
                worker_id=worker_id,
                timeout=20,
            )
        except Exception as fail_exc:
            log_msg("WARN", f"[{site['name']}] Could not report failure for job #{job_id}: {fail_exc}")
    finally:
        hb_stop.set()
        shutil.rmtree(scratch_dir, ignore_errors=True)


def run_poll_cycle(sites, worker_id, started_at, work_dir, watch_script, cycle_state=None):
    """Heartbeat due sites, detect duplicate sites/mounts, and claim/process at most one job per site pass."""
    processed_any = False
    has_local_site = False
    hw = detect_hw_accel()
    vaapi_device = os.environ.get("VAAPI_DEVICE", "/dev/dri/renderD128")
    cpu_cores = os.environ.get("CPU_CORES", "") or "all"
    worker_version = get_worker_version()

    state = cycle_state if isinstance(cycle_state, dict) else {}
    all_sites = state.get("all_sites") or sites
    version_warnings = state.setdefault("version_warnings", {})
    dup_warnings = state.setdefault("dup_warnings", {})
    unmounted_warnings = state.setdefault("unmounted_warnings", {})
    site_ids = state.setdefault("site_ids", {})
    duplicate_sites = state.setdefault("duplicate_sites", {})
    version_mismatches = {}
    ran_sites = set()

    try:
        validate_local_uploads_dirs(all_sites)
    except ValueError as exc:
        log_msg("ERROR", str(exc))
        state["ran_sites"] = ran_sites
        return False

    for pos, site in enumerate(sites, start=1):
        if STOP_EVENT.is_set():
            break

        site_key = site.get("key") or site.get("name") or f"site-{site.get('index', pos)}"
        site.setdefault("key", site_key)
        site.setdefault("name", site_key)
        site_uploads_dir = str(site.get("uploads_dir") or "").strip()
        site_mode = site.get("configured_mode")
        if site_mode not in ("local", "remote"):
            site_mode = "local" if site_uploads_dir else "remote"

        site_uploads_mounted = is_uploads_mounted(site_uploads_dir) if site_mode == "local" else None

        try:
            hb = request_json(
                site,
                "POST",
                f"{REST_NAMESPACE}/worker/heartbeat",
                payload={
                    "worker_id": worker_id,
                    "worker_version": worker_version,
                    "min_plugin_version": MIN_PLUGIN_VERSION,
                    "mode": site_mode,
                    "uploads_mounted": site_uploads_mounted,
                    "uploads_dir": site_uploads_dir,
                    "state": "idle",
                    "vaapi_available": hw["vaapi_available"],
                    "vaapi_vendor": hw["vaapi_vendor"],
                    "nvenc_available": hw["nvenc_available"],
                    "hw_accel_label": hw["hw_accel_label"],
                    "vaapi_device": vaapi_device,
                    "cpu_cores": cpu_cores,
                    "started_at": started_at,
                },
                worker_id=worker_id,
                timeout=20,
            )
        except Exception as exc:
            log_msg("WARN", f"[{site['name']}] Heartbeat failed: {exc}")
            continue

        reported_domain = sanitize_site_label(hb.get("site_domain") or "")
        if reported_domain:
            site["raw_domain"] = reported_domain
            refresh_site_labels(all_sites)

        hb_site_id = str(hb.get("site_id") or "").strip()
        if hb_site_id:
            prev_id = site.get("site_id") or ""
            if prev_id and prev_id != hb_site_id and site_ids.get(prev_id, {}).get("key") == site_key:
                site_ids.pop(prev_id, None)
            site["site_id"] = hb_site_id

            existing_owner = site_ids.get(hb_site_id)
            if existing_owner and existing_owner.get("key") != site_key:
                duplicate_sites[site_key] = hb_site_id
                now_ts = time.time()
                prev_warn = dup_warnings.get(site_key)
                if not prev_warn or prev_warn[0] != hb_site_id or (now_ts - prev_warn[1]) >= VERSION_WARN_REPEAT_SEC:
                    log_msg(
                        "ERROR",
                        f"[{site['name']}] Duplicate WordPress installation detected: {site_key} ({site['url']}) and "
                        f"{existing_owner['key']} ({existing_owner['url']}) share site_id={hb_site_id}. "
                        f"Remove the duplicate connection in Docker Compose; skipping job claim.",
                    )
                    dup_warnings[site_key] = (hb_site_id, now_ts)
                continue

            site_ids[hb_site_id] = {"key": site_key, "url": site["url"], "name": site["name"]}
            duplicate_sites.pop(site_key, None)
            dup_warnings.pop(site_key, None)

        mismatch_code, mismatch_msg = evaluate_version_compatibility(
            worker_version=worker_version,
            min_plugin_version=MIN_PLUGIN_VERSION,
            plugin_version=hb.get("plugin_version") or "",
            min_worker_version=hb.get("min_worker_version") or "",
            server_mismatch=hb.get("version_mismatch") or "",
        )
        if mismatch_code:
            version_mismatches[site_key] = mismatch_code
            now_ts = time.time()
            prev = version_warnings.get(site_key)
            if not prev or prev[0] != mismatch_code or (now_ts - prev[1]) >= VERSION_WARN_REPEAT_SEC:
                log_msg("WARN", f"[{site['name']}] {mismatch_msg}")
                version_warnings[site_key] = (mismatch_code, now_ts)
            continue
        if site_key in version_warnings:
            version_warnings.pop(site_key, None)
            log_msg(
                "INFO",
                f"[{site['name']}] Version compatibility restored (worker={format_version_label(worker_version)}, plugin={format_version_label(hb.get('plugin_version') or '')})",
            )

        if site_mode == "local":
            if not site_uploads_mounted:
                now_ts = time.time()
                prev_um = unmounted_warnings.get(site_key)
                if not prev_um or (now_ts - prev_um) >= VERSION_WARN_REPEAT_SEC:
                    idx_hint = site.get("index", pos)
                    log_msg(
                        "WARN",
                        f"[{site['name']}] Local uploads directory '{site_uploads_dir}' is configured via WP_SITE_{idx_hint}_UPLOADS_DIR, "
                        f"but is not mounted in this container. Mount wp-content/uploads:{site_uploads_dir} "
                        f"(or remove WP_SITE_{idx_hint}_UPLOADS_DIR to use Remote mode); skipping job claim.",
                    )
                    unmounted_warnings[site_key] = now_ts
                continue
            unmounted_warnings.pop(site_key, None)
            has_local_site = True

        if not hb.get("enabled", True):
            continue

        pending = int(hb.get("pending_jobs") or 0)
        if pending <= 0:
            continue

        try:
            claim = request_json(
                site,
                "POST",
                f"{REST_NAMESPACE}/worker/claim",
                payload={
                    "worker_id": worker_id,
                    "mode": site_mode,
                    "worker_version": worker_version,
                    "min_plugin_version": MIN_PLUGIN_VERSION,
                },
                worker_id=worker_id,
                timeout=20,
            )
        except Exception as exc:
            log_msg("WARN", f"[{site['name']}] Claim request failed: {exc}")
            continue

        job = claim.get("job")
        if isinstance(job, dict) and job.get("id"):
            processed_any = True
            ran_sites.add(site_key)
            process_single_job(
                site,
                job,
                worker_id,
                work_dir,
                watch_script,
                worker_mode=site_mode,
                uploads_dir=site_uploads_dir,
            )

    if isinstance(cycle_state, dict):
        cycle_state["has_local"] = has_local_site
        cycle_state["version_mismatches"] = version_mismatches
        cycle_state["ran_sites"] = ran_sites

    return processed_any


def handle_signal(signum, _frame):
    log_msg("INFO", f"Received signal {signum}, shutting down cleanly...")
    STOP_EVENT.set()
    with ACTIVE_CHILD_LOCK:
        if ACTIVE_CHILD is not None and ACTIVE_CHILD.poll() is None:
            ACTIVE_CHILD.terminate()


def main():
    signal.signal(signal.SIGTERM, handle_signal)
    signal.signal(signal.SIGINT, handle_signal)

    try:
        sites = load_sites_from_env()
    except ValueError as exc:
        log_msg("ERROR", str(exc))
        sys.exit(1)

    worker_id = resolve_worker_id()
    work_dir = DEFAULT_WORK_DIR
    watch_script = os.environ.get("WATCH_SCRIPT", DEFAULT_WATCH_SCRIPT)
    started_at = int(time.time())

    os.makedirs(work_dir, exist_ok=True)

    # Clean up orphaned work directories from any previous hard crash
    for entry in os.listdir(work_dir):
        if entry.startswith("job-"):
            shutil.rmtree(os.path.join(work_dir, entry), ignore_errors=True)

    for site in sites:
        if site["configured_mode"] == "local" and is_uploads_mounted(site["uploads_dir"]):
            cleanup_orphaned_local_tmp_files(site["uploads_dir"])

    hw = detect_hw_accel()
    worker_version = get_worker_version()
    site_summaries = []
    for s in sites:
        if s["configured_mode"] == "local":
            mounted = is_uploads_mounted(s["uploads_dir"])
            site_summaries.append(f"{s['key']}={s['url']} [local:{s['uploads_dir']} mounted={mounted}]")
        else:
            site_summaries.append(f"{s['key']}={s['url']} [remote]")
    log_msg(
        "INFO",
        f"Starting sidecar '{worker_id}' ({format_version_label(worker_version)}, min_plugin=v{MIN_PLUGIN_VERSION}) for {len(sites)} site(s) ({', '.join(site_summaries)}) HW={hw['hw_accel_label']} VAAPI={hw['vaapi_available']} NVENC={hw['nvenc_available']}",
    )

    last_active_at = {s["key"]: 0.0 for s in sites}
    next_poll_at = {s["key"]: 0.0 for s in sites}
    cycle_state = {"all_sites": sites}

    while not STOP_EVENT.is_set():
        now = time.time()
        due_sites = [s for s in sites if now >= next_poll_at[s["key"]]]
        if due_sites:
            run_poll_cycle(
                due_sites,
                worker_id,
                started_at,
                work_dir,
                watch_script,
                cycle_state=cycle_state,
            )
            if STOP_EVENT.is_set():
                break

            after = time.time()
            ran_sites = cycle_state.get("ran_sites", set())
            for s in due_sites:
                key = s["key"]
                if key in ran_sites:
                    last_active_at[key] = after
                    next_poll_at[key] = 0.0
                else:
                    is_local = s["configured_mode"] == "local"
                    poll_active = LOCAL_POLL_INTERVAL if is_local else DEFAULT_POLL_INTERVAL
                    poll_idle = LOCAL_POLL_IDLE_INTERVAL if is_local else DEFAULT_POLL_IDLE_INTERVAL
                    delay = poll_active if (last_active_at[key] > 0 and (after - last_active_at[key]) < 300) else poll_idle
                    next_poll_at[key] = after + delay

        soonest = min(next_poll_at.values()) if next_poll_at else (time.time() + DEFAULT_POLL_IDLE_INTERVAL)
        wait_sec = max(0.0, soonest - time.time())
        if wait_sec > 0:
            STOP_EVENT.wait(wait_sec)

    for site in sites:
        site_mode = site["configured_mode"]
        site_uploads_dir = site["uploads_dir"]
        site_uploads_mounted = is_uploads_mounted(site_uploads_dir) if site_mode == "local" else None
        try:
            request_json(
                site,
                "POST",
                f"{REST_NAMESPACE}/worker/heartbeat",
                payload={
                    "worker_id": worker_id,
                    "worker_version": worker_version,
                    "min_plugin_version": MIN_PLUGIN_VERSION,
                    "mode": site_mode,
                    "uploads_mounted": site_uploads_mounted,
                    "uploads_dir": site_uploads_dir,
                    "state": "stopped",
                },
                worker_id=worker_id,
                timeout=5,
            )
        except Exception:
            pass

    log_msg("INFO", "Worker stopped cleanly.")


if __name__ == "__main__":
    main()
