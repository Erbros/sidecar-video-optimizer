#!/usr/bin/env python3
"""End-to-end tests for unified Local and Remote Worker Modes (HMAC auth, replay protection, multi-site, chunking, local I/O, fast-path)."""

import base64
import hashlib
import hmac
import http.server
import importlib.util
import json
import os
import re
import socketserver
import subprocess
import tempfile
import threading
import time
import unittest


REPO_ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
REMOTE_WORKER_PATH = os.path.join(REPO_ROOT, "docker", "remote-worker.py")
WATCH_SCRIPT_PATH = os.path.join(REPO_ROOT, "docker", "watch-videos.sh")


def load_worker_module():
    spec = importlib.util.spec_from_file_location("remote_worker", REMOTE_WORKER_PATH)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


WORKER = load_worker_module()


class MockWordPressState:
    def __init__(
        self,
        secret,
        job_spec,
        max_chunk_bytes=65536,
        mode="remote",
        uploads_dir=None,
        plugin_version="4.0.0",
        min_worker_version="4.0.0",
        version_mismatch="",
        site_id=None,
        site_domain="",
        override_head_sha256=None,
    ):
        self.secret = secret
        self.job_spec = job_spec
        self.max_chunk_bytes = max_chunk_bytes
        self.mode = mode
        self.claimed_mode = mode
        self.uploads_dir = uploads_dir
        self.plugin_version = plugin_version
        self.min_worker_version = min_worker_version
        self.version_mismatch = version_mismatch
        self.site_id = site_id if site_id is not None else hashlib.sha256(f"site-{secret}".encode("utf-8")).hexdigest()[:16]
        self.site_domain = site_domain
        self.override_head_sha256 = override_head_sha256
        self.claimed = False
        self.seen_nonces = set()
        self.heartbeats = []
        self.job_heartbeats = []
        self.chunks = {}
        self.completed = None
        self.failed = None
        self.assembled_path = None
        self.download_requests = 0
        self.download_bytes_sent = 0
        self.lock = threading.Lock()


def make_handler(state):
    class Handler(http.server.BaseHTTPRequestHandler):
        def log_message(self, fmt, *args):
            return

        def _send_json(self, status_code, payload):
            raw = json.dumps(payload).encode("utf-8")
            self.send_response(status_code)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(raw)))
            self.end_headers()
            self.wfile.write(raw)

        def _verify_hmac(self, method, route, body_bytes):
            ts_raw = self.headers.get("X-SVOPT-Timestamp", "")
            nonce = self.headers.get("X-SVOPT-Nonce", "")
            content_sha = (self.headers.get("X-SVOPT-Content-SHA256", "") or "").lower()
            sig = (self.headers.get("X-SVOPT-Signature", "") or "").lower()

            if not ts_raw.isdigit() or abs(int(time.time()) - int(ts_raw)) > 300:
                return 401, "invalid_timestamp"
            if len(nonce) < 16 or len(nonce) > 128:
                return 401, "invalid_nonce"
            if hashlib.sha256(body_bytes).hexdigest() != content_sha:
                return 401, "body_hash_mismatch"

            canonical = "\n".join([method.upper(), route, ts_raw, nonce, content_sha])
            expected = hmac.new(
                state.secret.encode("utf-8"),
                canonical.encode("utf-8"),
                hashlib.sha256,
            ).hexdigest()
            if not hmac.compare_digest(expected, sig):
                return 401, "invalid_signature"

            with state.lock:
                if nonce in state.seen_nonces:
                    return 401, "replayed_nonce"
                state.seen_nonces.add(nonce)

            return 200, "ok"

        def _extract_route(self):
            prefix = "/wp-json"
            path = self.path.split("?", 1)[0]
            if path.startswith(prefix):
                return path[len(prefix):]
            return path

        def do_GET(self):
            route = self._extract_route()
            code, msg = self._verify_hmac("GET", route, b"")
            if code != 200:
                self._send_json(code, {"code": msg})
                return

            job_id = state.job_spec["id"]
            if route == f"/sidecar-video-optimizer/v1/worker/jobs/{job_id}/download":
                if state.mode != "remote":
                    self._send_json(403, {"code": "svopt_local_mode_no_transfer"})
                    return
                src_file = state.job_spec["source_file"]
                with open(src_file, "rb") as fh:
                    raw = fh.read()
                total = len(raw)
                start = 0
                end = max(0, total - 1)
                is_range = False
                range_hdr = self.headers.get("Range")
                if total > 0 and range_hdr:
                    m = re.match(r"^bytes=(\d*)-(\d*)$", range_hdr.strip(), re.I)
                    if m:
                        g1, g2 = m.group(1), m.group(2)
                        if g1 != "" and g2 != "":
                            start, end = int(g1), int(g2)
                        elif g1 != "":
                            start, end = int(g1), total - 1
                        elif g2 != "":
                            start, end = max(0, total - int(g2)), total - 1
                        if start < total and end >= total:
                            end = total - 1
                        if start >= total or start > end:
                            self._send_json(416, {"code": "range_not_satisfiable"})
                            return
                        is_range = True
                slice_bytes = raw[start : end + 1] if total > 0 else b""
                with state.lock:
                    state.download_requests += 1
                    state.download_bytes_sent += len(slice_bytes)
                self.send_response(206 if is_range else 200)
                self.send_header("Content-Type", "application/octet-stream")
                self.send_header("Accept-Ranges", "bytes")
                self.send_header("Content-Length", str(len(slice_bytes)))
                if is_range:
                    self.send_header("Content-Range", f"bytes {start}-{end}/{total}")
                self.end_headers()
                try:
                    self.wfile.write(slice_bytes)
                except (BrokenPipeError, ConnectionResetError, OSError):
                    pass
                return

            self._send_json(404, {"code": "not_found"})

        def do_POST(self):
            length = int(self.headers.get("Content-Length", "0") or 0)
            body = self.rfile.read(length) if length > 0 else b""
            route = self._extract_route()

            code, msg = self._verify_hmac("POST", route, body)
            if code != 200:
                self._send_json(code, {"code": msg})
                return

            job_id = state.job_spec["id"]
            ns = "/sidecar-video-optimizer/v1"

            if route == f"{ns}/worker/heartbeat":
                data = json.loads(body.decode("utf-8")) if body else {}
                req_mode = str(data.get("mode") or state.mode).strip().lower()
                if req_mode in ("local", "remote"):
                    state.mode = req_mode
                with state.lock:
                    state.heartbeats.append(data)
                    pending = 0 if state.claimed or state.completed else 1
                self._send_json(
                    200,
                    {
                        "ok": True,
                        "mode": state.mode,
                        "site_id": state.site_id,
                        "site_domain": state.site_domain,
                        "enabled": True,
                        "pending_jobs": pending,
                        "max_chunk_bytes": state.max_chunk_bytes,
                        "plugin_version": state.plugin_version,
                        "min_worker_version": state.min_worker_version,
                        "version_compatible": not bool(state.version_mismatch),
                        "version_mismatch": state.version_mismatch,
                        "settings": state.job_spec["settings"],
                    },
                )
                return

            if route == f"{ns}/worker/claim":
                req_data = json.loads(body.decode("utf-8")) if body else {}
                req_mode = str(req_data.get("mode") or state.mode).strip().lower()
                if req_mode in ("local", "remote"):
                    state.mode = req_mode
                    state.claimed_mode = req_mode
                with state.lock:
                    if state.claimed or state.completed:
                        job_out = None
                    else:
                        state.claimed = True
                        head_sha = ""
                        if state.claimed_mode == "local":
                            if state.override_head_sha256 is not None:
                                head_sha = state.override_head_sha256
                            else:
                                head_sha = WORKER.compute_head_sha256(state.job_spec["source_file"], 4096)
                        job_out = {
                            "id": job_id,
                            "attachment_id": state.job_spec["attachment_id"],
                            "rel_path": state.job_spec["rel_path"],
                            "filename": os.path.basename(state.job_spec["rel_path"]),
                            "filesize": os.path.getsize(state.job_spec["source_file"]),
                            "source_head_sha256": head_sha,
                            "already_optimized": bool(state.job_spec.get("already_optimized", False)),
                            "skip_reason": str(state.job_spec.get("skip_reason", "")),
                            "width": int(state.job_spec.get("width", 0)),
                            "height": int(state.job_spec.get("height", 0)),
                            "duration": float(state.job_spec.get("duration", 0.0)),
                            "download_route": f"{ns}/worker/jobs/{job_id}/download",
                            "max_chunk_bytes": state.max_chunk_bytes,
                            "settings": state.job_spec["settings"],
                        }
                self._send_json(
                    200,
                    {
                        "job": job_out,
                        "mode": state.claimed_mode,
                        "enabled": True,
                        "max_chunk_bytes": state.max_chunk_bytes,
                        "settings": state.job_spec["settings"],
                    },
                )
                return

            if route == f"{ns}/worker/jobs/{job_id}/heartbeat":
                data = json.loads(body.decode("utf-8")) if body else {}
                with state.lock:
                    state.job_heartbeats.append(data)
                self._send_json(200, {"ok": True, "lease_extended": True})
                return

            if route == f"{ns}/worker/jobs/{job_id}/chunk":
                if state.mode != "remote":
                    self._send_json(403, {"code": "svopt_local_mode_no_transfer"})
                    return
                idx = int(self.headers.get("X-SVOPT-Chunk-Index", "-1"))
                total = int(self.headers.get("X-SVOPT-Chunk-Total", "0"))
                chunk_sha = (self.headers.get("X-SVOPT-Chunk-SHA256", "") or "").lower()
                if chunk_sha and hashlib.sha256(body).hexdigest() != chunk_sha:
                    self._send_json(400, {"code": "chunk_sha_mismatch"})
                    return
                with state.lock:
                    state.chunks[idx] = body
                self._send_json(200, {"ok": True, "chunk_index": idx, "chunk_total": total, "bytes": len(body)})
                return

            if route == f"{ns}/worker/jobs/{job_id}/complete":
                data = json.loads(body.decode("utf-8"))
                if state.mode == "local":
                    if not data.get("local_files"):
                        self._send_json(400, {"code": "svopt_local_files_required"})
                        return
                    if int(data.get("chunk_total", 0)) != 0:
                        self._send_json(400, {"code": "svopt_unexpected_chunks"})
                        return
                    target_rel = str(data.get("target_rel_path") or state.job_spec["rel_path"]).lstrip("/")
                    target_abs = os.path.join(state.uploads_dir, target_rel)
                    if not os.path.isfile(target_abs):
                        self._send_json(404, {"code": "svopt_target_missing"})
                        return
                    if data.get("status") == "transcoded":
                        with open(target_abs, "rb") as tfh:
                            actual_sha = hashlib.sha256(tfh.read()).hexdigest()
                        if actual_sha != data.get("video_sha256"):
                            self._send_json(400, {"code": "video_sha_mismatch"})
                            return
                        state.assembled_path = target_abs
                    poster_rel = str(data.get("poster_rel_path") or "").lstrip("/")
                    if poster_rel:
                        poster_abs = os.path.join(state.uploads_dir, poster_rel)
                        if not os.path.isfile(poster_abs):
                            self._send_json(404, {"code": "svopt_poster_missing"})
                            return
                        with open(poster_abs, "rb") as pfh:
                            if not pfh.read(3).startswith(b"\xff\xd8\xff"):
                                self._send_json(400, {"code": "invalid_jpeg"})
                                return
                else:
                    if data.get("local_files"):
                        self._send_json(400, {"code": "svopt_mode_mismatch"})
                        return
                    if data.get("status") == "transcoded":
                        chunk_total = int(data["chunk_total"])
                        assembled = bytearray()
                        for i in range(chunk_total):
                            if i not in state.chunks:
                                self._send_json(400, {"code": "missing_chunk", "index": i})
                                return
                            assembled.extend(state.chunks[i])
                        if hashlib.sha256(bytes(assembled)).hexdigest() != data.get("video_sha256"):
                            self._send_json(400, {"code": "video_sha_mismatch"})
                            return
                        out_path = os.path.join(state.job_spec["output_dir"], "assembled.mp4")
                        with open(out_path, "wb") as out:
                            out.write(assembled)
                        state.assembled_path = out_path

                    poster_b64 = data.get("poster_base64") or ""
                    if poster_b64:
                        poster_bytes = base64.b64decode(poster_b64)
                        if data.get("poster_sha256") and hashlib.sha256(poster_bytes).hexdigest() != data["poster_sha256"]:
                            self._send_json(400, {"code": "poster_sha_mismatch"})
                            return
                        if not poster_bytes.startswith(b"\xff\xd8\xff"):
                            self._send_json(400, {"code": "invalid_jpeg"})
                            return

                with state.lock:
                    state.completed = data
                self._send_json(200, {"ok": True, "synced": True})
                return

            if route == f"{ns}/worker/jobs/{job_id}/fail":
                data = json.loads(body.decode("utf-8")) if body else {}
                with state.lock:
                    state.failed = data
                self._send_json(200, {"ok": True})
                return

            self._send_json(404, {"code": "not_found"})

    return Handler


class ThreadingHTTPServer(socketserver.ThreadingMixIn, http.server.HTTPServer):
    daemon_threads = True


class RemoteWorkerIntegrationTest(unittest.TestCase):
    def setUp(self):
        self.tmpdir = tempfile.mkdtemp(prefix="svopt-remote-test-")
        self.orig_env = os.environ.copy()

    def tearDown(self):
        os.environ.clear()
        os.environ.update(self.orig_env)
        subprocess.run(["rm", "-rf", self.tmpdir], check=False)

    def test_site_env_loading_v4_validation_and_directory_collision_guards(self):
        secret_file = os.path.join(self.tmpdir, "site2.secret")
        with open(secret_file, "w", encoding="utf-8") as fh:
            fh.write("file-secret-value\n")

        dir1 = os.path.join(self.tmpdir, "uploads-site1")
        dir3 = os.path.join(self.tmpdir, "uploads-site3")
        dir1_sub = os.path.join(dir1, "nested")
        dir1_link = os.path.join(self.tmpdir, "uploads-site1-link")
        os.makedirs(dir1_sub, exist_ok=True)
        os.makedirs(dir3, exist_ok=True)
        os.symlink(dir1, dir1_link)

        def clear_wp_env():
            for k in list(os.environ.keys()):
                if k.startswith("WP_") or k == "ALLOW_INSECURE_HTTP":
                    del os.environ[k]

        # 1. Clean break: legacy WP_URL / WP_SECRET must raise a clear v4.0.0 migration error
        clear_wp_env()
        os.environ["WP_URL"] = "https://legacy.example"
        os.environ["WP_SECRET"] = "legacy-secret"
        with self.assertRaises(ValueError) as ctx_legacy:
            WORKER.load_sites_from_env()
        self.assertIn("v4.0.0", str(ctx_legacy.exception))

        # 2. Valid mixed Local + Remote sites with numbered WP_SITE_N_* env vars
        clear_wp_env()
        os.environ["WP_SITE_1_URL"] = "https://site1.example/blog/"
        os.environ["WP_SITE_1_SECRET"] = "site1-secret"
        os.environ["WP_SITE_1_UPLOADS_DIR"] = dir1
        os.environ["WP_SITE_2_URL"] = "https://site2.example/"
        os.environ["WP_SITE_2_SECRET_FILE"] = secret_file
        os.environ["WP_SITE_3_URL"] = "https://site3.example"
        os.environ["WP_SITE_3_SECRET"] = "site3-secret"
        os.environ["WP_SITE_3_UPLOADS_DIR"] = dir3

        sites = WORKER.load_sites_from_env()
        self.assertEqual(len(sites), 3)
        self.assertEqual(sites[0]["url"], "https://site1.example/blog")
        self.assertEqual(sites[0]["configured_mode"], "local")
        self.assertEqual(sites[0]["uploads_dir"], os.path.normpath(dir1))
        self.assertEqual(sites[1]["secret"], "file-secret-value")
        self.assertEqual(sites[1]["configured_mode"], "remote")
        self.assertEqual(sites[1]["uploads_dir"], "")
        self.assertEqual(sites[2]["configured_mode"], "local")
        self.assertEqual(sites[2]["uploads_dir"], os.path.normpath(dir3))

        # 3. Clean removal of global ALLOW_INSECURE_HTTP + per-site WP_SITE_N_INSECURE_HTTP isolation
        os.environ["ALLOW_INSECURE_HTTP"] = "true"
        with self.assertRaises(ValueError) as ctx_global_http:
            WORKER.load_sites_from_env()
        self.assertIn("WP_SITE_1_INSECURE_HTTP", str(ctx_global_http.exception))
        del os.environ["ALLOW_INSECURE_HTTP"]

        os.environ["WP_SITE_1_URL"] = "http://insecure1.example"
        with self.assertRaises(ValueError) as ctx_site1_http:
            WORKER.load_sites_from_env()
        self.assertIn("WP_SITE_1_INSECURE_HTTP", str(ctx_site1_http.exception))

        os.environ["WP_SITE_1_INSECURE_HTTP"] = "true"
        os.environ["WP_SITE_2_URL"] = "http://insecure2.example"
        with self.assertRaises(ValueError) as ctx_site2_http:
            WORKER.load_sites_from_env()
        self.assertIn("WP_SITE_2_INSECURE_HTTP", str(ctx_site2_http.exception))

        os.environ["WP_SITE_2_URL"] = "https://site2.example"
        sites_http = WORKER.load_sites_from_env()
        self.assertEqual(sites_http[0]["url"], "http://insecure1.example")
        self.assertTrue(sites_http[0]["insecure_http"])
        self.assertFalse(sites_http[1]["insecure_http"])
        del os.environ["WP_SITE_1_INSECURE_HTTP"]

        # 4. Duplicate URL rejection
        os.environ["WP_SITE_1_URL"] = "https://site1.example"
        os.environ["WP_SITE_2_URL"] = "https://site1.example/"
        with self.assertRaises(ValueError) as ctx_dup_url:
            WORKER.load_sites_from_env()
        self.assertIn("Duplicate WordPress URL", str(ctx_dup_url.exception))

        # 5. Identical UPLOADS_DIR rejection
        os.environ["WP_SITE_2_URL"] = "https://site2.example"
        os.environ["WP_SITE_3_UPLOADS_DIR"] = dir1
        with self.assertRaises(ValueError) as ctx_dup_dir:
            WORKER.load_sites_from_env()
        self.assertIn("same or overlapping", str(ctx_dup_dir.exception))

        # 6. Nested / overlapping UPLOADS_DIR rejection
        os.environ["WP_SITE_3_UPLOADS_DIR"] = dir1_sub
        with self.assertRaises(ValueError) as ctx_nested:
            WORKER.load_sites_from_env()
        self.assertIn("same or overlapping", str(ctx_nested.exception))

        # 7. Symlinked UPLOADS_DIR resolving to same target rejection
        os.environ["WP_SITE_3_UPLOADS_DIR"] = dir1_link
        with self.assertRaises(ValueError) as ctx_sym:
            WORKER.load_sites_from_env()
        self.assertIn("resolve to the same", str(ctx_sym.exception))

        # 8. Bind-mounted duplicate host directory (distinct container paths, identical st_dev/st_ino)
        os.environ["WP_SITE_3_UPLOADS_DIR"] = dir3
        orig_stat = WORKER.os.stat
        fake_st = orig_stat(dir1)
        try:
            WORKER.os.stat = lambda p, *a, **kw: fake_st if os.path.normpath(p) in (os.path.normpath(dir1), os.path.normpath(dir3)) else orig_stat(p, *a, **kw)
            with self.assertRaises(ValueError) as ctx_ino:
                WORKER.load_sites_from_env()
            self.assertIn("device/inode", str(ctx_ino.exception))
        finally:
            WORKER.os.stat = orig_stat

        # 9. Orphaned WP_SITE_N_UPLOADS_DIR without WP_SITE_N_URL must fail loudly
        clear_wp_env()
        os.environ["WP_SITE_1_URL"] = "https://site1.example"
        os.environ["WP_SITE_1_SECRET"] = "site1-secret"
        os.environ["WP_SITE_2_UPLOADS_DIR"] = dir3
        with self.assertRaises(ValueError):
            WORKER.load_sites_from_env()

    def test_end_to_end_multisite_transcode_chunked_and_fastpath_and_hmac_replay(self):
        # 1. Create an unoptimized test clip (mono 44.1kHz audio + higher bitrate so output > 64KB)
        raw_clip = os.path.join(self.tmpdir, "raw_unoptimized.mp4")
        subprocess.run(
            [
                "ffmpeg",
                "-nostdin",
                "-y",
                "-v",
                "error",
                "-f",
                "lavfi",
                "-i",
                "testsrc2=size=640x360:rate=30:duration=2",
                "-f",
                "lavfi",
                "-i",
                "sine=frequency=440:sample_rate=44100:duration=2",
                "-c:v",
                "libx264",
                "-pix_fmt",
                "yuvj420p",
                "-color_range",
                "pc",
                "-b:v",
                "1200k",
                "-c:a",
                "aac",
                "-ac",
                "1",
                "-ar",
                "44100",
                "-b:a",
                "96k",
                "-f",
                "mp4",
                raw_clip,
            ],
            check=True,
        )

        # 2. Create an already-compliant clip for fast-path testing on Site 2
        compliant_clip = os.path.join(self.tmpdir, "already_compliant.mp4")
        subprocess.run(
            [
                "ffmpeg",
                "-nostdin",
                "-y",
                "-v",
                "error",
                "-f",
                "lavfi",
                "-i",
                "testsrc2=size=640x360:rate=30:duration=2",
                "-f",
                "lavfi",
                "-i",
                "sine=frequency=440:sample_rate=48000:duration=2",
                "-c:v",
                "libx264",
                "-pix_fmt",
                "yuv420p",
                "-b:v",
                "800k",
                "-colorspace",
                "bt709",
                "-color_primaries",
                "bt709",
                "-color_trc",
                "bt709",
                "-color_range",
                "tv",
                "-c:a",
                "aac",
                "-ac",
                "2",
                "-ar",
                "48000",
                "-b:a",
                "128k",
                "-f",
                "mp4",
                compliant_clip,
            ],
            check=True,
        )

        common_settings = {
            "enabled": True,
            "max_width": 1920,
            "max_height": 1080,
            "max_bitrate": 6000000,
            "transcode_max_bitrate": 6000000,
            "crf": 23,
            "vaapi_qp": 24,
            "prefer_vaapi": False,
            "audio_bitrate": "128k",
            "allowed_extensions": ["mp4", "mov"],
            "generate_poster": True,
            "poster_position_percent": 25,
        }

        out1_dir = os.path.join(self.tmpdir, "out1")
        out2_dir = os.path.join(self.tmpdir, "out2")
        os.makedirs(out1_dir, exist_ok=True)
        os.makedirs(out2_dir, exist_ok=True)

        state1 = MockWordPressState(
            secret="a" * 64,
            max_chunk_bytes=65536,  # 64 KB chunks -> forces multiple chunks!
            site_domain="alpha.example.org",
            job_spec={
                "id": 101,
                "attachment_id": 501,
                "rel_path": "2026/12/raw_unoptimized.mp4",
                "source_file": raw_clip,
                "output_dir": out1_dir,
                "settings": common_settings,
            },
        )
        state2 = MockWordPressState(
            secret="b" * 64,
            max_chunk_bytes=65536,
            site_domain="beta.example.org/news",
            job_spec={
                "id": 202,
                "attachment_id": 502,
                "rel_path": "2026/12/already_compliant.mp4",
                "source_file": compliant_clip,
                "output_dir": out2_dir,
                "settings": common_settings,
            },
        )

        srv1 = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state1))
        srv2 = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state2))
        t1 = threading.Thread(target=srv1.serve_forever, daemon=True)
        t2 = threading.Thread(target=srv2.serve_forever, daemon=True)
        t1.start()
        t2.start()

        try:
            url1 = f"http://127.0.0.1:{srv1.server_port}"
            url2 = f"http://127.0.0.1:{srv2.server_port}"

            # Test replay protection and invalid signature directly on srv1
            bad_headers = WORKER.sign_headers(
                "POST",
                "/sidecar-video-optimizer/v1/worker/heartbeat",
                b"{}",
                "wrong-secret",
                "test-worker",
                {"Content-Type": "application/json"},
            )
            req_bad = __import__("urllib.request").request.Request(
                f"{url1}/wp-json/sidecar-video-optimizer/v1/worker/heartbeat",
                data=b"{}",
                headers=bad_headers,
                method="POST",
            )
            with self.assertRaises(__import__("urllib.error").error.HTTPError) as ctx_bad:
                __import__("urllib.request").request.urlopen(req_bad, timeout=5)
            self.assertEqual(ctx_bad.exception.code, 401)
            ctx_bad.exception.close()

            good_headers = WORKER.sign_headers(
                "POST",
                "/sidecar-video-optimizer/v1/worker/heartbeat",
                b"{}",
                state1.secret,
                "test-worker",
                {"Content-Type": "application/json"},
            )
            req_ok = __import__("urllib.request").request.Request(
                f"{url1}/wp-json/sidecar-video-optimizer/v1/worker/heartbeat",
                data=b"{}",
                headers=good_headers,
                method="POST",
            )
            with __import__("urllib.request").request.urlopen(req_ok, timeout=5) as resp:
                self.assertEqual(resp.status, 200)

            req_replay = __import__("urllib.request").request.Request(
                f"{url1}/wp-json/sidecar-video-optimizer/v1/worker/heartbeat",
                data=b"{}",
                headers=good_headers,
                method="POST",
            )
            with self.assertRaises(__import__("urllib.error").error.HTTPError) as ctx_rep:
                __import__("urllib.request").request.urlopen(req_replay, timeout=5)
            self.assertEqual(ctx_rep.exception.code, 401)
            ctx_rep.exception.close()

            # Verify job lease heartbeat reporter deterministically
            hb_stop = threading.Event()
            hb_status_file = os.path.join(self.tmpdir, "status.json")
            with open(hb_status_file, "w", encoding="utf-8") as sf:
                json.dump({"current_file": "2026/12/raw_unoptimized.mp4", "current_codec": "libx264"}, sf)
            old_hb = os.environ.get("JOB_HEARTBEAT_SECONDS")
            os.environ["JOB_HEARTBEAT_SECONDS"] = "1"
            try:
                site1_cfg = {"name": "primary", "url": url1, "secret": state1.secret}
                hb_t = threading.Thread(
                    target=WORKER.run_job_heartbeat,
                    args=(site1_cfg, 101, hb_status_file, "ci-worker", hb_stop),
                    daemon=True,
                )
                hb_t.start()
                time.sleep(1.25)
                hb_stop.set()
                hb_t.join(timeout=2)
            finally:
                if old_hb is None:
                    os.environ.pop("JOB_HEARTBEAT_SECONDS", None)
                else:
                    os.environ["JOB_HEARTBEAT_SECONDS"] = old_hb
            self.assertGreater(len(state1.job_heartbeats), 0)
            self.assertEqual(state1.job_heartbeats[0]["current_codec"], "libx264")

            # Configure multi-site v4 env (WP_SITE_1 + WP_SITE_2 via *_SECRET_FILE)
            secret2_file = os.path.join(self.tmpdir, "site2.key")
            with open(secret2_file, "w", encoding="utf-8") as fh:
                fh.write(state2.secret)

            for k in list(os.environ.keys()):
                if k.startswith("WP_") or k == "ALLOW_INSECURE_HTTP":
                    del os.environ[k]
            os.environ["ENABLE_VAAPI"] = "false"
            os.environ["JOB_HEARTBEAT_SECONDS"] = "1"
            os.environ["WP_SITE_1_URL"] = url1
            os.environ["WP_SITE_1_SECRET"] = state1.secret
            os.environ["WP_SITE_1_INSECURE_HTTP"] = "true"
            os.environ["WP_SITE_2_URL"] = url2
            os.environ["WP_SITE_2_SECRET_FILE"] = secret2_file
            os.environ["WP_SITE_2_INSECURE_HTTP"] = "true"

            sites = WORKER.load_sites_from_env()
            work_dir = os.path.join(self.tmpdir, "work")
            os.makedirs(work_dir, exist_ok=True)

            ran = WORKER.run_poll_cycle(sites, "ci-worker", int(time.time()), work_dir, WATCH_SCRIPT_PATH)
            self.assertTrue(ran)
            self.assertEqual(sites[0]["name"], "alpha.example.org")
            self.assertEqual(sites[1]["name"], "beta.example.org/news")

            # Verify Site 1 transcoded and uploaded in >= 2 chunks
            self.assertIsNone(state1.failed)
            self.assertIsNotNone(state1.completed)
            self.assertEqual(state1.completed["status"], "transcoded")
            self.assertEqual(state1.completed["source_codec"], "h264")
            self.assertGreaterEqual(len(state1.chunks), 2)
            self.assertTrue(os.path.isfile(state1.assembled_path))

            probe_json = subprocess.check_output(
                [
                    "ffprobe",
                    "-v",
                    "quiet",
                    "-print_format",
                    "json",
                    "-show_format",
                    "-show_streams",
                    state1.assembled_path,
                ],
                text=True,
            )
            probe = json.loads(probe_json)
            v_stream = next(s for s in probe["streams"] if s["codec_type"] == "video")
            a_stream = next(s for s in probe["streams"] if s["codec_type"] == "audio")
            self.assertEqual(v_stream["codec_name"], "h264")
            self.assertEqual(v_stream["pix_fmt"], "yuv420p")
            self.assertEqual(v_stream["color_range"], "tv")
            self.assertEqual(v_stream["color_space"], "bt709")
            self.assertEqual(a_stream["codec_name"], "aac")
            self.assertEqual(a_stream["channels"], 2)
            self.assertEqual(a_stream["sample_rate"], "48000")
            self.assertEqual(probe["format"]["tags"].get("comment"), "wp-optimized")
            self.assertTrue(bool(state1.completed.get("poster_base64")))

            # Verify Site 2 fast-pathed with 0 uploaded video chunks and valid poster
            self.assertIsNone(state2.failed)
            self.assertIsNotNone(state2.completed)
            self.assertEqual(state2.completed["status"], "fast_path")
            self.assertEqual(len(state2.chunks), 0)
            self.assertEqual(state2.completed["chunk_total"], 0)
            self.assertTrue(bool(state2.completed.get("poster_base64")))

            # Verify scratch directories were cleaned up
            self.assertEqual(os.listdir(work_dir), [])
        finally:
            srv1.shutdown()
            srv1.server_close()
            srv2.shutdown()
            srv2.server_close()

    def test_already_optimized_precheck_range_poster_and_no_poster_shortcut(self):
        opt_clip = os.path.join(self.tmpdir, "pre_optimized.mp4")
        subprocess.run(
            [
                "ffmpeg",
                "-nostdin",
                "-y",
                "-v",
                "error",
                "-f",
                "lavfi",
                "-i",
                "nullsrc=size=1280x720:rate=30:duration=8",
                "-vf",
                "noise=alls=35:allf=t",
                "-c:v",
                "libx264",
                "-preset",
                "ultrafast",
                "-pix_fmt",
                "yuv420p",
                "-b:v",
                "3000k",
                "-maxrate",
                "3500k",
                "-bufsize",
                "3500k",
                "-g",
                "30",
                "-map_metadata",
                "-1",
                "-metadata",
                "comment=wp-optimized",
                "-movflags",
                "+faststart",
                "-an",
                "-f",
                "mp4",
                opt_clip,
            ],
            check=True,
        )
        opt_size = os.path.getsize(opt_clip)
        self.assertGreater(opt_size, 2 * 1024 * 1024)

        # Case 1: already_optimized=True + generate_poster=True -> HTTP Range poster extraction, 0 video chunks, strictly < full file
        settings_poster = {
            "enabled": True,
            "generate_poster": True,
            "poster_position_percent": 50,
        }
        state_poster = MockWordPressState(
            secret="c" * 64,
            job_spec={
                "id": 301,
                "attachment_id": 601,
                "rel_path": "2026/12/pre_optimized.mp4",
                "source_file": opt_clip,
                "output_dir": self.tmpdir,
                "already_optimized": True,
                "skip_reason": "wp_optimized_tag",
                "width": 1280,
                "height": 720,
                "duration": 8.0,
                "settings": settings_poster,
            },
        )

        # Case 2: already_optimized=True + generate_poster=False -> 0 downloads, 0 uploads
        settings_noposter = {
            "enabled": True,
            "generate_poster": False,
        }
        state_noposter = MockWordPressState(
            secret="d" * 64,
            job_spec={
                "id": 302,
                "attachment_id": 602,
                "rel_path": "2026/12/pre_optimized_noposter.mp4",
                "source_file": opt_clip,
                "output_dir": self.tmpdir,
                "already_optimized": True,
                "skip_reason": "remote_bitrate_fast_path",
                "width": 640,
                "height": 360,
                "duration": 2.0,
                "settings": settings_noposter,
            },
        )

        srv_p = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state_poster))
        srv_np = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state_noposter))
        tp = threading.Thread(target=srv_p.serve_forever, daemon=True)
        tnp = threading.Thread(target=srv_np.serve_forever, daemon=True)
        tp.start()
        tnp.start()

        try:
            os.environ["ENABLE_VAAPI"] = "false"

            sites = [
                {"name": "poster-site", "url": f"http://127.0.0.1:{srv_p.server_port}", "secret": state_poster.secret},
                {"name": "noposter-site", "url": f"http://127.0.0.1:{srv_np.server_port}", "secret": state_noposter.secret},
            ]
            work_dir = os.path.join(self.tmpdir, "work-precheck")
            os.makedirs(work_dir, exist_ok=True)

            ran = WORKER.run_poll_cycle(sites, "ci-worker", int(time.time()), work_dir, WATCH_SCRIPT_PATH)
            self.assertTrue(ran)

            # Verify Case 1 (Range poster): valid poster, fast_path, 0 upload chunks
            self.assertIsNone(state_poster.failed)
            self.assertIsNotNone(state_poster.completed)
            self.assertEqual(state_poster.completed["status"], "fast_path")
            self.assertEqual(state_poster.completed["chunk_total"], 0)
            self.assertEqual(len(state_poster.chunks), 0)
            self.assertTrue(bool(state_poster.completed.get("poster_base64")))
            self.assertGreater(state_poster.download_requests, 0)
            self.assertLess(state_poster.download_bytes_sent, opt_size)

            # Verify Case 2 (no poster): 0 download requests, 0 upload chunks, fast_path
            self.assertIsNone(state_noposter.failed)
            self.assertIsNotNone(state_noposter.completed)
            self.assertEqual(state_noposter.completed["status"], "fast_path")
            self.assertEqual(state_noposter.completed["chunk_total"], 0)
            self.assertEqual(len(state_noposter.chunks), 0)
            self.assertEqual(state_noposter.completed.get("poster_base64"), "")
            self.assertEqual(state_noposter.download_requests, 0)
            self.assertEqual(state_noposter.download_bytes_sent, 0)

            self.assertEqual(os.listdir(work_dir), [])
        finally:
            srv_p.shutdown()
            srv_p.server_close()
            srv_np.shutdown()
            srv_np.server_close()

    def test_security_path_traversal_redirects_and_secret_env_stripping(self):
        # 1. Path traversal / backslash / NUL byte rejection
        ok_path = WORKER.safe_join_under(self.tmpdir, "2026/12/clip.mp4")
        self.assertTrue(ok_path.startswith(os.path.realpath(self.tmpdir) + os.sep))

        for bad_rel in (
            "../escape.mp4",
            "2026/../../etc/passwd",
            "..\\windows\\path.mp4",
            "2026/12/bad\x00.mp4",
            "",
        ):
            with self.assertRaises(ValueError):
                WORKER.safe_join_under(self.tmpdir, bad_rel)

        # 2. Child environment strips all WP_*_SECRET* keys while keeping normal runtime vars
        old_env = os.environ.copy()
        try:
            os.environ["WP_SECRET"] = "topsecret0"
            os.environ["WP_SECRET_FILE"] = "/run/secrets/s0"
            os.environ["WP_SITE_1_SECRET"] = "topsecret1"
            os.environ["WP_SITE_2_SECRET_FILE"] = "/run/secrets/s2"
            os.environ["ENABLE_VAAPI"] = "true"
            sanitized = WORKER.build_sanitized_child_env({"CUSTOM_VAR": "ok"})
            for secret_key in ("WP_SECRET", "WP_SECRET_FILE", "WP_SITE_1_SECRET", "WP_SITE_2_SECRET_FILE"):
                self.assertNotIn(secret_key, sanitized)
            self.assertEqual(sanitized.get("ENABLE_VAAPI"), "true")
            self.assertEqual(sanitized.get("CUSTOM_VAR"), "ok")
        finally:
            os.environ.clear()
            os.environ.update(old_env)

        # 3. Worker refuses HTTP 302 redirects (never forwards signed headers elsewhere)
        class RedirectHandler(http.server.BaseHTTPRequestHandler):
            def log_message(self, fmt, *args):
                return

            def do_POST(self):
                self.send_response(302)
                self.send_header("Location", "http://127.0.0.1:9/evil")
                self.end_headers()

        srv_redir = ThreadingHTTPServer(("127.0.0.1", 0), RedirectHandler)
        t_redir = threading.Thread(target=srv_redir.serve_forever, daemon=True)
        t_redir.start()
        try:
            site = {"name": "redir", "url": f"http://127.0.0.1:{srv_redir.server_port}", "secret": "e" * 64}
            with self.assertRaises(RuntimeError) as ctx:
                WORKER.request_json(site, "POST", "/sidecar-video-optimizer/v1/worker/heartbeat", {"state": "idle"})
            self.assertIn("302", str(ctx.exception))
        finally:
            srv_redir.shutdown()
            srv_redir.server_close()

    def test_multi_local_and_mixed_remote_direct_io_duplicate_site_id_and_crosswired_mount_guards(self):
        uploads_dir_1 = os.path.join(self.tmpdir, "local-uploads-site1")
        uploads_dir_2 = os.path.join(self.tmpdir, "local-uploads-site2")
        uploads_dir_wrong = os.path.join(self.tmpdir, "local-uploads-wrong")
        sub_dir_1 = os.path.join(uploads_dir_1, "2026", "12")
        sub_dir_2 = os.path.join(uploads_dir_2, "2026", "12")
        sub_dir_wrong = os.path.join(uploads_dir_wrong, "2026", "12")
        os.makedirs(sub_dir_1, exist_ok=True)
        os.makedirs(sub_dir_2, exist_ok=True)
        os.makedirs(sub_dir_wrong, exist_ok=True)

        # 1. Create an unoptimized local video in Site 1 + an orphaned temp file to verify cleanup
        local_raw = os.path.join(sub_dir_1, "local_raw.mp4")
        subprocess.run(
            [
                "ffmpeg",
                "-nostdin",
                "-y",
                "-v",
                "error",
                "-f",
                "lavfi",
                "-i",
                "testsrc2=size=640x360:rate=30:duration=2",
                "-f",
                "lavfi",
                "-i",
                "sine=frequency=440:sample_rate=48000:duration=2",
                "-c:v",
                "libx264",
                "-pix_fmt",
                "yuv420p",
                "-b:v",
                "1200k",
                "-c:a",
                "ac3",
                "-ac",
                "2",
                "-ar",
                "48000",
                "-b:a",
                "128k",
                "-f",
                "mp4",
                local_raw,
            ],
            check=True,
        )

        orphan_tmp = os.path.join(sub_dir_1, ".aborted.mp4.svopt.tmp")
        with open(orphan_tmp, "wb") as fh:
            fh.write(b"partial")
        removed = WORKER.cleanup_orphaned_local_tmp_files(uploads_dir_1)
        self.assertEqual(removed, 1)
        self.assertFalse(os.path.exists(orphan_tmp))
        self.assertTrue(os.path.isfile(local_raw))

        # 2. Create an already wp-optimized video in Site 2 (second independent Local site!)
        local_opt = os.path.join(sub_dir_2, "local_preopt.mp4")
        subprocess.run(
            [
                "ffmpeg",
                "-nostdin",
                "-y",
                "-v",
                "error",
                "-f",
                "lavfi",
                "-i",
                "testsrc2=size=640x360:rate=30:duration=2",
                "-c:v",
                "libx264",
                "-pix_fmt",
                "yuv420p",
                "-b:v",
                "800k",
                "-map_metadata",
                "-1",
                "-metadata",
                "comment=wp-optimized",
                "-movflags",
                "+faststart",
                "-an",
                "-f",
                "mp4",
                local_opt,
            ],
            check=True,
        )

        # 3. Create an untouched source clip + a different disk file of the exact same byte size to verify 4 KB head SHA-256 guard
        crosswired_src = os.path.join(self.tmpdir, "crosswired_src.mp4")
        with open(local_raw, "rb") as rf, open(crosswired_src, "wb") as wf:
            wf.write(rf.read())
        wrong_disk_file = os.path.join(sub_dir_wrong, "local_raw.mp4")
        raw_len = os.path.getsize(crosswired_src)
        with open(wrong_disk_file, "wb") as fh:
            fh.write(b"X" * raw_len)
        wrong_disk_sha_before = WORKER.sha256_file(wrong_disk_file)

        local_settings = {
            "enabled": True,
            "max_width": 1920,
            "max_height": 1080,
            "max_bitrate": 6000000,
            "transcode_max_bitrate": 6000000,
            "crf": 23,
            "vaapi_qp": 24,
            "prefer_vaapi": False,
            "audio_bitrate": "128k",
            "allowed_extensions": ["mp4", "mov"],
            "generate_poster": True,
            "poster_position_percent": 25,
        }

        state_local_1 = MockWordPressState(
            secret="f" * 64,
            mode="local",
            uploads_dir=uploads_dir_1,
            site_id="siteid_alpha_111",
            site_domain="skole1.example.no",
            job_spec={
                "id": 401,
                "attachment_id": 701,
                "rel_path": "2026/12/local_raw.mp4",
                "source_file": local_raw,
                "output_dir": self.tmpdir,
                "settings": local_settings,
            },
        )
        state_local_2 = MockWordPressState(
            secret="1" * 64,
            mode="local",
            uploads_dir=uploads_dir_2,
            site_id="siteid_beta_2222",
            site_domain="skole2.example.no",
            job_spec={
                "id": 402,
                "attachment_id": 702,
                "rel_path": "2026/12/local_preopt.mp4",
                "source_file": local_opt,
                "output_dir": self.tmpdir,
                "already_optimized": True,
                "skip_reason": "wp_optimized_tag",
                "width": 640,
                "height": 360,
                "duration": 2.0,
                "settings": local_settings,
            },
        )
        # Same site_id as state_local_1 (simulating two different URLs pointing to the exact same WordPress DB!)
        state_dup_wp = MockWordPressState(
            secret="2" * 64,
            mode="remote",
            site_id="siteid_alpha_111",
            site_domain="skole1.example.no",
            job_spec={
                "id": 403,
                "attachment_id": 703,
                "rel_path": "2026/12/local_raw.mp4",
                "source_file": local_raw,
                "output_dir": self.tmpdir,
                "settings": local_settings,
            },
        )
        # Cross-wired mount: WP reports crosswired_src's head SHA-256, but container mounted uploads_dir_wrong (same size, different bytes)
        state_crosswired = MockWordPressState(
            secret="3" * 64,
            mode="local",
            uploads_dir=uploads_dir_wrong,
            site_id="siteid_cross_444",
            site_domain="crosswired.example.no",
            job_spec={
                "id": 404,
                "attachment_id": 704,
                "rel_path": "2026/12/local_raw.mp4",
                "source_file": crosswired_src,
                "output_dir": self.tmpdir,
                "settings": local_settings,
            },
        )
        # Configured local dir that is NOT mounted in container -> reports uploads_mounted=False and skips claim
        state_unmounted = MockWordPressState(
            secret="4" * 64,
            mode="local",
            uploads_dir=None,
            site_id="siteid_unmnt_555",
            site_domain="unmounted.example.no",
            job_spec={
                "id": 405,
                "attachment_id": 705,
                "rel_path": "2026/12/local_raw.mp4",
                "source_file": local_raw,
                "output_dir": self.tmpdir,
                "settings": local_settings,
            },
        )

        srv_1 = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state_local_1))
        srv_2 = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state_local_2))
        srv_d = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state_dup_wp))
        srv_c = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state_crosswired))
        srv_u = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state_unmounted))
        for srv in (srv_1, srv_2, srv_d, srv_c, srv_u):
            threading.Thread(target=srv.serve_forever, daemon=True).start()

        try:
            for k in list(os.environ.keys()):
                if k.startswith("WP_") or k == "ALLOW_INSECURE_HTTP":
                    del os.environ[k]
            missing_uploads = os.path.join(self.tmpdir, "does-not-exist-uploads")
            os.environ["ENABLE_VAAPI"] = "false"
            os.environ["WP_SITE_1_URL"] = f"http://127.0.0.1:{srv_1.server_port}"
            os.environ["WP_SITE_1_SECRET"] = state_local_1.secret
            os.environ["WP_SITE_1_UPLOADS_DIR"] = uploads_dir_1
            os.environ["WP_SITE_1_INSECURE_HTTP"] = "true"
            os.environ["WP_SITE_2_URL"] = f"http://127.0.0.1:{srv_2.server_port}"
            os.environ["WP_SITE_2_SECRET"] = state_local_2.secret
            os.environ["WP_SITE_2_UPLOADS_DIR"] = uploads_dir_2
            os.environ["WP_SITE_2_INSECURE_HTTP"] = "true"
            os.environ["WP_SITE_3_URL"] = f"http://127.0.0.1:{srv_d.server_port}"
            os.environ["WP_SITE_3_SECRET"] = state_dup_wp.secret
            os.environ["WP_SITE_3_INSECURE_HTTP"] = "true"
            os.environ["WP_SITE_4_URL"] = f"http://127.0.0.1:{srv_c.server_port}"
            os.environ["WP_SITE_4_SECRET"] = state_crosswired.secret
            os.environ["WP_SITE_4_UPLOADS_DIR"] = uploads_dir_wrong
            os.environ["WP_SITE_4_INSECURE_HTTP"] = "true"
            os.environ["WP_SITE_5_URL"] = f"http://127.0.0.1:{srv_u.server_port}"
            os.environ["WP_SITE_5_SECRET"] = state_unmounted.secret
            os.environ["WP_SITE_5_UPLOADS_DIR"] = missing_uploads
            os.environ["WP_SITE_5_INSECURE_HTTP"] = "true"

            sites = WORKER.load_sites_from_env()
            work_dir = os.path.join(self.tmpdir, "work-local")
            os.makedirs(work_dir, exist_ok=True)

            cycle_state = {"all_sites": sites}
            ran = WORKER.run_poll_cycle(
                sites,
                "local-ci-worker",
                int(time.time()),
                work_dir,
                WATCH_SCRIPT_PATH,
                cycle_state=cycle_state,
            )
            self.assertTrue(ran)
            self.assertTrue(cycle_state.get("has_local"))

            # Dynamic domain labels pulled from WordPress home_url() (with disambiguation for duplicate domain)
            self.assertEqual(sites[1]["name"], "skole2.example.no")
            self.assertEqual(sites[3]["name"], "crosswired.example.no")
            self.assertEqual(sites[4]["name"], "unmounted.example.no")
            self.assertTrue(sites[0]["name"].startswith("skole1.example.no"))

            # Verify Case 1 (Site 1 Local): transcoded in-place with 0 HTTP transfers
            self.assertIsNone(state_local_1.failed)
            self.assertIsNotNone(state_local_1.completed)
            self.assertEqual(state_local_1.completed["status"], "transcoded")
            self.assertTrue(state_local_1.completed["local_files"])
            self.assertEqual(state_local_1.completed["chunk_total"], 0)
            self.assertEqual(state_local_1.completed["poster_base64"], "")
            self.assertEqual(state_local_1.completed["poster_rel_path"], "2026/12/local_raw-poster.jpg")
            self.assertEqual(state_local_1.download_requests, 0)
            self.assertEqual(len(state_local_1.chunks), 0)
            self.assertTrue(state_local_1.heartbeats[0].get("uploads_mounted"))
            self.assertEqual(state_local_1.heartbeats[0].get("uploads_dir"), os.path.normpath(uploads_dir_1))
            self.assertTrue(os.path.isfile(os.path.join(sub_dir_1, "local_raw-poster.jpg")))

            probe_json = subprocess.check_output(
                ["ffprobe", "-v", "quiet", "-print_format", "json", "-show_format", "-show_streams", local_raw],
                text=True,
            )
            probe = json.loads(probe_json)
            a_stream = next(s for s in probe["streams"] if s["codec_type"] == "audio")
            self.assertEqual(a_stream["channels"], 2)
            self.assertEqual(a_stream["sample_rate"], "48000")
            self.assertEqual(probe["format"]["tags"].get("comment"), "wp-optimized")

            # Verify Case 2 (Site 2 SECOND Local site in same container): fast-path poster extracted in uploads_dir_2
            self.assertIsNone(state_local_2.failed)
            self.assertIsNotNone(state_local_2.completed)
            self.assertEqual(state_local_2.completed["status"], "fast_path")
            self.assertTrue(state_local_2.completed["local_files"])
            self.assertEqual(state_local_2.completed["poster_rel_path"], "2026/12/local_preopt-poster.jpg")
            self.assertEqual(state_local_2.completed["poster_base64"], "")
            self.assertEqual(state_local_2.download_requests, 0)
            self.assertEqual(len(state_local_2.chunks), 0)
            self.assertTrue(state_local_2.heartbeats[0].get("uploads_mounted"))
            self.assertEqual(state_local_2.heartbeats[0].get("uploads_dir"), os.path.normpath(uploads_dir_2))
            self.assertTrue(os.path.isfile(os.path.join(sub_dir_2, "local_preopt-poster.jpg")))

            # Verify Case 3 (Site 3 duplicate WP site_id): skipped claiming
            self.assertFalse(state_dup_wp.claimed)
            self.assertIsNone(state_dup_wp.completed)
            self.assertIn("site-3", cycle_state.get("duplicate_sites", {}))

            # Verify Case 4 (Site 4 cross-wired UPLOADS_DIR): failed cleanly BEFORE touching wrong_disk_file
            self.assertIsNone(state_crosswired.completed)
            self.assertIsNotNone(state_crosswired.failed)
            self.assertIn("content mismatch", state_crosswired.failed.get("error", ""))
            self.assertEqual(WORKER.sha256_file(wrong_disk_file), wrong_disk_sha_before)

            # Verify Case 5 (Site 5 unmounted local UPLOADS_DIR): reported uploads_mounted=False and skipped claim
            self.assertEqual(len(state_unmounted.heartbeats), 1)
            self.assertEqual(state_unmounted.heartbeats[0].get("mode"), "local")
            self.assertIs(state_unmounted.heartbeats[0].get("uploads_mounted"), False)
            self.assertFalse(state_unmounted.claimed)

            # Verify ZERO .svopt or hidden state files were created in either local uploads directory
            for udir in (uploads_dir_1, uploads_dir_2):
                for root, dirs, files in os.walk(udir):
                    for name in dirs + files:
                        self.assertFalse(name.startswith("."), f"Unexpected hidden file/dir in uploads: {os.path.join(root, name)}")
                        self.assertNotIn("svopt", name.lower(), f"Unexpected svopt artifact in uploads: {os.path.join(root, name)}")

            # Verify ephemeral work_dir scratch directories were cleaned up
            self.assertEqual(os.listdir(work_dir), [])
        finally:
            for srv in (srv_1, srv_2, srv_d, srv_c, srv_u):
                srv.shutdown()
                srv.server_close()

    def test_bidirectional_version_compatibility_warnings_and_claim_blocking(self):
        # 1. Pure helper checks for all combinations
        self.assertEqual(
            WORKER.evaluate_version_compatibility("3.1.0", "3.0.0", "3.1.0", "3.0.0")[0],
            "",
        )
        self.assertEqual(
            WORKER.evaluate_version_compatibility("dev", "3.0.0", "3.1.0", "4.0.0")[0],
            "",
        )
        self.assertEqual(
            WORKER.evaluate_version_compatibility("beta", "3.0.0", "3.1.0", "4.0.0")[0],
            "",
        )
        code_old_w, msg_old_w = WORKER.evaluate_version_compatibility("3.0.4", "3.0.0", "4.0.0", "4.0.0")
        self.assertEqual(code_old_w, "worker_too_old")
        self.assertIn("v3.0.4", msg_old_w)
        self.assertIn("v4.0.0", msg_old_w)

        code_old_p, msg_old_p = WORKER.evaluate_version_compatibility("4.0.0", "4.0.0", "3.1.0", "3.0.0")
        self.assertEqual(code_old_p, "plugin_too_old")
        self.assertIn("v3.1.0", msg_old_p)
        self.assertIn("v4.0.0", msg_old_p)

        # Pre-3.1 plugin omitting plugin_version fails when worker requires > 3.0.0
        code_legacy_p, msg_legacy_p = WORKER.evaluate_version_compatibility("4.0.0", "3.1.0", "", "")
        self.assertEqual(code_legacy_p, "plugin_too_old")
        self.assertIn("pre-3.1", msg_legacy_p)

        # 2. Live poll cycle: worker_too_old and plugin_too_old both record heartbeat and block claim
        dummy_clip = os.path.join(self.tmpdir, "dummy.mp4")
        with open(dummy_clip, "wb") as fh:
            fh.write(b"\x00\x00\x00\x18ftypisom")

        job_spec = {
            "id": 901,
            "attachment_id": 901,
            "rel_path": "2026/12/dummy.mp4",
            "source_file": dummy_clip,
            "output_dir": self.tmpdir,
            "settings": {"enabled": True},
        }
        state_worker_old = MockWordPressState(
            secret="a" * 64,
            mode="remote",
            job_spec=job_spec,
            plugin_version="4.0.0",
            min_worker_version="4.0.0",
            version_mismatch="worker_too_old",
        )
        state_plugin_old = MockWordPressState(
            secret="b" * 64,
            mode="remote",
            job_spec=job_spec,
            plugin_version="2.2.0",
            min_worker_version="3.0.0",
            version_mismatch="",
        )

        srv_wo = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state_worker_old))
        srv_po = ThreadingHTTPServer(("127.0.0.1", 0), make_handler(state_plugin_old))
        t_wo = threading.Thread(target=srv_wo.serve_forever, daemon=True)
        t_po = threading.Thread(target=srv_po.serve_forever, daemon=True)
        t_wo.start()
        t_po.start()
        try:
            os.environ["SVOPT_WORKER_VERSION"] = "3.1.0"
            work_dir = os.path.join(self.tmpdir, "work-ver")
            os.makedirs(work_dir, exist_ok=True)

            sites = [
                {"key": "site-worker-old", "name": "site-worker-old", "url": f"http://127.0.0.1:{srv_wo.server_port}", "secret": state_worker_old.secret, "configured_mode": "remote"},
                {"key": "site-plugin-old", "name": "site-plugin-old", "url": f"http://127.0.0.1:{srv_po.server_port}", "secret": state_plugin_old.secret, "configured_mode": "remote"},
            ]
            cycle_state = {}
            ran = WORKER.run_poll_cycle(
                sites,
                "ver-test-worker",
                int(time.time()),
                work_dir,
                WATCH_SCRIPT_PATH,
                cycle_state=cycle_state,
            )
            self.assertFalse(ran)
            self.assertFalse(state_worker_old.claimed)
            self.assertFalse(state_plugin_old.claimed)
            self.assertEqual(state_worker_old.heartbeats[0].get("worker_version"), "3.1.0")
            self.assertEqual(state_worker_old.heartbeats[0].get("min_plugin_version"), WORKER.MIN_PLUGIN_VERSION)
            self.assertEqual(cycle_state.get("version_mismatches", {}).get("site-worker-old"), "worker_too_old")
            self.assertEqual(cycle_state.get("version_mismatches", {}).get("site-plugin-old"), "plugin_too_old")
        finally:
            srv_wo.shutdown()
            srv_wo.server_close()
            srv_po.shutdown()
            srv_po.server_close()


if __name__ == "__main__":
    unittest.main(verbosity=2)
