#!/usr/bin/env python3
"""FFprobe inspection, decision engine, hardware-accelerated transcoding, and poster extraction (stdlib only)."""

from __future__ import annotations

from dataclasses import dataclass
import json
import math
import os
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import threading
import time
from typing import Any, Callable, Dict, FrozenSet, List, Optional, Sequence, Tuple


DEFAULT_MAX_WIDTH = 1920
DEFAULT_MAX_HEIGHT = 1080
DEFAULT_MAX_BITRATE = 6_000_000
DEFAULT_TRANSCODE_MAX_BITRATE = 6_000_000
DEFAULT_CRF = 23
DEFAULT_VAAPI_QP = 24
DEFAULT_AUDIO_BITRATE = "128k"
DEFAULT_MAX_FPS = 0
DEFAULT_ENCODE_PRESET = "balanced"
DEFAULT_REMOVE_AUDIO = False
DEFAULT_ALLOWED_EXTENSIONS: Tuple[str, ...] = (
    "mp4",
    "mov",
    "m4v",
    "webm",
    "mkv",
    "avi",
    "3gp",
    "3g2",
    "wmv",
    "ogv",
    "mpg",
    "mpeg",
    "flv",
)
DEFAULT_GENERATE_POSTER = True
DEFAULT_POSTER_POSITION_PERCENT = 25

NVENC_DEFAULT_PRESET = "p4"
VAAPI_DEFAULT_STALL_SECONDS = 30
NON_H264_MAXRATE_MULTIPLIER = 1.4
NON_H264_MIN_MAXRATE_BPS = 800_000
ALLOWED_MAX_FPS = frozenset((0, 24, 30, 60))
ENCODE_PRESET_MAP: Dict[str, Tuple[str, str]] = {
    "fast": ("faster", "p3"),
    "balanced": ("medium", NVENC_DEFAULT_PRESET),
    "quality": ("slow", "p6"),
}
VAAPI_SW_DECODE_ONLY_CODECS = frozenset(
    ("prores", "dnxhd", "cinepak", "msmpeg4v3", "wmv1", "wmv2", "wmv3", "flv1", "theora")
)
HDR_TRANSFERS = frozenset(("arib-std-b67", "smpte2084"))
DOVI_CODEC_TAGS = frozenset(("dvh1", "dvhe", "dva1", "dav1"))
_HIGH_BIT_DEPTH_PIX_FMT_RE = re.compile(
    r"(?:^p[024](?:10|12|16)|^v210$|^y21[02]|^x2(?:rgb|bgr)10|^nv20(?:le|be)$|"
    r"(?:p|gray|xyz)(?:10|12|14|16|f32)(?:le|be)?$|"
    r"(?:rgb|bgr)48(?:le|be)$|(?:rgba|bgra|argb|abgr)64(?:le|be)$)"
)

_DECODER_CACHE: Dict[str, Tuple[FrozenSet[str], FrozenSet[str]]] = {}
_FILTER_CACHE: Dict[str, FrozenSet[str]] = {}
_DISPLAY_ROTATION_CACHE: Dict[str, bool] = {}
_HW_ACCEL_CACHE: Dict[Tuple[str, ...], Dict[str, Any]] = {}
_VAAPI_SESSION_STATE: Dict[Tuple[str, str, str], Dict[str, str]] = {}

_STOP_EVENT = threading.Event()
_ACTIVE_PROC_LOCK = threading.Lock()
_ACTIVE_PROC: Optional[subprocess.Popen] = None
_SECRET_ENV_PATTERN = re.compile(r"^WP_(?:SITE_\d+_)?SECRET(?:_FILE)?$", re.IGNORECASE)

_IGNORED_SEGMENTS = frozenset((".svopt", ".svopt-remote-tmp", "sidecar-video-optimizer"))
_IGNORED_SUFFIXES = (
    ".svopt.tmp",
    ".svopt.tmp.remux",
    ".wpvo.tmp",
    ".part",
    ".tmp",
    "-poster.jpg",
    "-poster.jpeg",
)


class ProbeError(RuntimeError):
    """Raised when ffprobe fails or returns unreadable output."""


class TranscodeError(RuntimeError):
    """Raised when video probing or all transcode fallback tiers fail."""


def log_msg(level: str, message: str) -> None:
    """Emit a UTC timestamped log line matching sidecar log formatting."""
    if level == "DEBUG" and os.environ.get("LOG_LEVEL", "info").strip().lower() != "debug":
        return
    ts = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())
    print(f"[{ts}] [{level}] {message}", flush=True)


def build_sanitized_child_env(overrides: Optional[Dict[str, str]] = None) -> Dict[str, str]:
    """Return a copy of os.environ with WordPress shared secrets stripped so FFmpeg cannot read them."""
    clean_env = {k: v for k, v in os.environ.items() if not _SECRET_ENV_PATTERN.match(k)}
    if overrides:
        clean_env.update(overrides)
    return clean_env


def build_throttled_cmd(cmd: Sequence[str]) -> List[str]:
    """Wrap command with taskset (when CPU_CORES is set) and nice (NICE_LEVEL, default 19)."""
    prefix: List[str] = []
    cpu_cores = os.environ.get("CPU_CORES", "").strip()
    if cpu_cores and shutil.which("taskset"):
        prefix.extend(["taskset", "-c", cpu_cores])
    nice_level = os.environ.get("NICE_LEVEL", "19").strip() or "19"
    if shutil.which("nice"):
        prefix.extend(["nice", "-n", nice_level])
    prefix.extend(cmd)
    return prefix


def terminate_active_process() -> None:
    """Signal shutdown and terminate any active FFmpeg child process immediately."""
    _STOP_EVENT.set()
    with _ACTIVE_PROC_LOCK:
        proc = _ACTIVE_PROC
    if proc is not None and proc.poll() is None:
        try:
            proc.terminate()
        except OSError:
            pass


def reset_stop_event() -> None:
    """Clear the stop event (primarily for tests)."""
    _STOP_EVENT.clear()


@dataclass(frozen=True)
class SkippedAudioStream:
    """An undecodable audio stream encountered during probing (e.g. Apple apac)."""

    index: str
    codec: str
    tag: str

    @property
    def label(self) -> str:
        codec_str = self.codec or "none"
        tag_str = self.tag or "unknown"
        return f"#0:{self.index}[{codec_str}/{tag_str}]"


@dataclass(frozen=True)
class VideoProbe:
    """Normalized metadata extracted from ffprobe for a single media file."""

    filepath: str
    has_video: bool
    v_index: int = 0
    v_codec: str = ""
    v_pix_fmt: str = ""
    v_width: int = 0
    v_height: int = 0
    v_color_range: str = ""
    v_color_space: str = ""
    v_color_primaries: str = ""
    v_color_transfer: str = ""
    v_codec_tag: str = ""
    is_high_bit_depth: bool = False
    has_dovi: bool = False
    is_hdr: bool = False
    hdr_format: str = ""
    v_fps: float = 0.0
    v_bit_rate: int = 0
    fmt_bit_rate: int = 0
    bit_rate: int = 0
    duration: float = 0.0
    format_name: str = ""
    major_brand: str = ""
    rotation: int = 0
    wp_optimized: bool = False
    has_audio: bool = False
    a_index: Optional[int] = None
    a_codec: str = ""
    a_channels: int = 0
    a_sample_rate: int = 0
    a_bit_rate: int = 0
    skipped_audio: Tuple[SkippedAudioStream, ...] = ()
    total_audio_streams: int = 0
    any_audio: bool = False

    @property
    def skipped_audio_count(self) -> int:
        return len(self.skipped_audio)

    @property
    def skipped_audio_list(self) -> str:
        return ", ".join(item.label for item in self.skipped_audio)

    def audio_skip_log_message(self, rel_path: str) -> Optional[Tuple[str, str]]:
        """Return (level, message) matching watch-videos.sh when undecodable audio was skipped."""
        if not self.skipped_audio:
            return None
        if self.has_audio and self.a_index is not None:
            return (
                "INFO",
                f"Skipped unsupported audio stream(s) ({self.skipped_audio_list}) in {rel_path}; "
                f"using decodable audio stream #0:{self.a_index} (codec={self.a_codec})",
            )
        return (
            "WARN",
            f"No decodable audio stream found in {rel_path} "
            f"(skipped unsupported audio stream(s): {self.skipped_audio_list}); "
            f"transcoding video without audio",
        )


@dataclass(frozen=True)
class TranscodeDecision:
    """Actionable optimization plan derived from a probed video and active settings."""

    action: str  # skip_no_video | fast_path | sync_existing_target | remux | transcode
    reason: str
    filepath: str
    rel_path: str
    target_file: str
    target_rel_path: str
    poster_path: str
    probe: VideoProbe
    existing_target_probe: Optional[VideoProbe] = None
    use_noautorotate: bool = False
    apply_fps_cap: bool = False
    needs_tonemap: bool = False
    eff_w: int = 0
    eff_h: int = 0
    target_max_w: int = 0
    target_max_h: int = 0
    out_w: int = 0
    out_h: int = 0
    video_stream_compatible: bool = False
    format_compatible: bool = False
    within_fast_path_bitrate: bool = False
    remux_reasons: Tuple[str, ...] = ()
    vaapi_avg_rate: int = 0
    max_rate: int = 0
    buf_size: int = 0
    cpu_preset: str = "medium"
    nvenc_preset: str = NVENC_DEFAULT_PRESET
    size_guard_keep_original_eligible: bool = False
    size_guard_remux_fallback_eligible: bool = False

    @property
    def remux_reasons_str(self) -> str:
        return ",".join(self.remux_reasons)


def _parse_bool(value: Any, default: bool) -> bool:
    if isinstance(value, bool):
        return value
    if isinstance(value, (int, float)) and not isinstance(value, bool):
        if value == 1:
            return True
        if value == 0:
            return False
        return default
    if isinstance(value, str):
        norm = value.strip().lower()
        if norm in ("true", "1", "yes"):
            return True
        if norm in ("false", "0", "no"):
            return False
    return default


def _parse_float(value: Any, default: float = 0.0) -> float:
    if value is None or isinstance(value, bool):
        return default
    try:
        num = float(str(value).strip())
        if math.isnan(num) or math.isinf(num):
            return default
        return num
    except (TypeError, ValueError):
        return default


def _parse_floor_int(value: Any, default: int = 0) -> int:
    num = _parse_float(value, float("nan"))
    if math.isnan(num):
        return default
    return math.floor(num)


def _sanitize_number_str(raw: Any) -> str:
    cleaned = re.sub(r"[^0-9.-]", "", str(raw if raw is not None else ""))
    if cleaned in ("", "-", ".", "-."):
        return "0"
    return cleaned


def _get_tag_ci(tags: Any, key: str) -> str:
    if not isinstance(tags, dict):
        return ""
    if key in tags and tags[key] is not None:
        return str(tags[key])
    key_lower = key.lower()
    for k, v in tags.items():
        if isinstance(k, str) and k.lower() == key_lower and v is not None:
            return str(v)
    return ""


def _parse_extensions_list(items: Sequence[Any]) -> Tuple[str, ...]:
    seen = set()
    cleaned: List[str] = []
    for item in items:
        ext = re.sub(r"[^a-z0-9]", "", str(item).lower())
        if ext and ext not in seen:
            seen.add(ext)
            cleaned.append(ext)
    return tuple(cleaned)


def normalize_config(
    raw_settings: Optional[Dict[str, Any]] = None,
    enable_vaapi: Optional[bool] = None,
    allowed_extensions_env: Optional[str] = None,
) -> Dict[str, Any]:
    """Normalize WordPress/config.json settings with exact watch-videos.sh fallbacks."""
    if enable_vaapi is None:
        env_vaapi = _parse_bool(os.environ.get("ENABLE_VAAPI", "true"), True)
    else:
        env_vaapi = enable_vaapi

    default_exts = DEFAULT_ALLOWED_EXTENSIONS
    ext_env = allowed_extensions_env if allowed_extensions_env is not None else os.environ.get("ALLOWED_EXTENSIONS", "")
    if ext_env:
        parsed_env_exts = _parse_extensions_list(ext_env.split(","))
        if parsed_env_exts:
            default_exts = parsed_env_exts

    cfg: Dict[str, Any] = {
        "enabled": True,
        "max_width": DEFAULT_MAX_WIDTH,
        "max_height": DEFAULT_MAX_HEIGHT,
        "max_bitrate": DEFAULT_MAX_BITRATE,
        "transcode_max_bitrate": DEFAULT_TRANSCODE_MAX_BITRATE,
        "crf": DEFAULT_CRF,
        "vaapi_qp": DEFAULT_VAAPI_QP,
        "prefer_vaapi": env_vaapi,
        "audio_bitrate": DEFAULT_AUDIO_BITRATE,
        "max_fps": DEFAULT_MAX_FPS,
        "encode_preset": DEFAULT_ENCODE_PRESET,
        "remove_audio": DEFAULT_REMOVE_AUDIO,
        "allowed_extensions": default_exts,
        "generate_poster": DEFAULT_GENERATE_POSTER,
        "poster_position_percent": DEFAULT_POSTER_POSITION_PERCENT,
    }

    if not isinstance(raw_settings, dict):
        return cfg

    if "enabled" in raw_settings and raw_settings["enabled"] is not None:
        cfg["enabled"] = _parse_bool(raw_settings["enabled"], cfg["enabled"])

    mw = _parse_floor_int(raw_settings.get("max_width"), 0)
    if mw > 0:
        cfg["max_width"] = mw

    mh = _parse_floor_int(raw_settings.get("max_height"), 0)
    if mh > 0:
        cfg["max_height"] = mh

    mb = _parse_floor_int(raw_settings.get("max_bitrate"), 0)
    if mb > 0:
        cfg["max_bitrate"] = mb

    tmb = _parse_floor_int(raw_settings.get("transcode_max_bitrate"), 0)
    if tmb > 0:
        cfg["transcode_max_bitrate"] = tmb
    else:
        cfg["transcode_max_bitrate"] = cfg["max_bitrate"]

    if raw_settings.get("crf") is not None:
        crf_val = _parse_float(raw_settings.get("crf"), float("nan"))
        if not math.isnan(crf_val):
            cfg["crf"] = int(crf_val)

    if raw_settings.get("vaapi_qp") is not None:
        qp_val = _parse_float(raw_settings.get("vaapi_qp"), float("nan"))
        if not math.isnan(qp_val):
            cfg["vaapi_qp"] = int(qp_val)

    if "prefer_vaapi" in raw_settings and raw_settings["prefer_vaapi"] is not None:
        cfg["prefer_vaapi"] = _parse_bool(raw_settings["prefer_vaapi"], cfg["prefer_vaapi"])

    ab = raw_settings.get("audio_bitrate")
    if isinstance(ab, str) and ab.strip():
        cfg["audio_bitrate"] = ab.strip()

    raw_exts = raw_settings.get("allowed_extensions")
    if isinstance(raw_exts, list):
        parsed_exts = _parse_extensions_list(raw_exts)
        if parsed_exts:
            cfg["allowed_extensions"] = parsed_exts

    if "generate_poster" in raw_settings and raw_settings["generate_poster"] is not None:
        cfg["generate_poster"] = _parse_bool(raw_settings["generate_poster"], cfg["generate_poster"])

    if raw_settings.get("poster_position_percent") is not None:
        pp_val = _parse_float(raw_settings.get("poster_position_percent"), float("nan"))
        if not math.isnan(pp_val):
            cfg["poster_position_percent"] = int(pp_val) if pp_val.is_integer() else pp_val

    raw_fps = raw_settings.get("max_fps")
    if raw_fps is not None:
        fps_num = _parse_float(raw_fps, float("nan"))
        if not math.isnan(fps_num):
            fps_int = int(fps_num)
            if fps_int in ALLOWED_MAX_FPS:
                cfg["max_fps"] = fps_int

    raw_preset = raw_settings.get("encode_preset")
    if isinstance(raw_preset, str):
        norm_preset = raw_preset.strip().lower()
        if norm_preset in ENCODE_PRESET_MAP:
            cfg["encode_preset"] = norm_preset

    if "remove_audio" in raw_settings and raw_settings["remove_audio"] is not None:
        cfg["remove_audio"] = _parse_bool(raw_settings["remove_audio"], cfg["remove_audio"])

    return cfg


def get_rel_path(abs_path: str, uploads_dir: Optional[str]) -> str:
    """Return uploads-relative POSIX path, or basename if outside uploads_dir."""
    if not uploads_dir:
        return os.path.basename(abs_path)
    norm_root = uploads_dir if uploads_dir == "/" else uploads_dir.rstrip("/")
    prefix = "/" if norm_root == "/" else f"{norm_root}/"
    if abs_path.startswith(prefix):
        return abs_path[len(prefix):]
    return os.path.basename(abs_path)


def is_ignored_file(filepath: str, state_dir: Optional[str] = None) -> bool:
    """Return True for internal sidecar files, hidden dotfiles, temp files, or posters."""
    if not filepath:
        return True

    norm_path = filepath.replace("\\", "/")
    if state_dir:
        norm_state = state_dir.replace("\\", "/").rstrip("/")
        if norm_state and (norm_path == norm_state or norm_path.startswith(f"{norm_state}/")):
            return True

    parts = [p for p in norm_path.split("/") if p]
    if any(seg in _IGNORED_SEGMENTS for seg in parts):
        return True

    base = os.path.basename(norm_path)
    if not base or base.startswith("."):
        return True

    base_lower = base.lower()
    if any(base_lower.endswith(suffix) for suffix in _IGNORED_SUFFIXES):
        return True

    return False


def is_supported_video(filepath: str, config: Dict[str, Any], state_dir: Optional[str] = None) -> bool:
    """Return True if filepath is not ignored and matches an allowed video extension."""
    if is_ignored_file(filepath, state_dir=state_dir):
        return False

    base = os.path.basename(filepath)
    if "." not in base:
        return False

    ext = base.rsplit(".", 1)[1].lower()
    allowed = config.get("allowed_extensions", DEFAULT_ALLOWED_EXTENSIONS)
    if isinstance(allowed, str):
        allowed_set = set(_parse_extensions_list(allowed.split(",")))
    else:
        allowed_set = {str(item).lower() for item in allowed}
    return ext in allowed_set


def parse_ffmpeg_decoders(codecs_output: str) -> Tuple[FrozenSet[str], FrozenSet[str]]:
    """Parse `ffmpeg -hide_banner -codecs` output into (video_decoders, audio_decoders)."""
    video_decoders = set()
    audio_decoders = set()
    for line in (codecs_output or "").splitlines():
        tokens = line.split()
        if len(tokens) < 2:
            continue
        flags = tokens[0]
        if len(flags) >= 3 and flags[0] == "D":
            if flags[2] == "V":
                video_decoders.add(tokens[1].lower())
            elif flags[2] == "A":
                audio_decoders.add(tokens[1].lower())
    return frozenset(video_decoders), frozenset(audio_decoders)


def clear_capability_caches() -> None:
    """Clear cached FFmpeg/GPU capability lookups and VAAPI session memory (primarily for tests)."""
    _DECODER_CACHE.clear()
    _FILTER_CACHE.clear()
    _DISPLAY_ROTATION_CACHE.clear()
    _HW_ACCEL_CACHE.clear()
    _VAAPI_SESSION_STATE.clear()


def _hw_cache_key() -> Tuple[str, ...]:
    return (
        os.environ.get("PATH", ""),
        os.environ.get("ENABLE_VAAPI", "true"),
        os.environ.get("VAAPI_DEVICE", "/dev/dri/renderD128"),
        os.environ.get("ENABLE_NVENC", "auto"),
        os.environ.get("NVIDIA_VISIBLE_DEVICES", ""),
        os.environ.get("MOCK_NVENC_PROBE_OK", ""),
    )


def detect_vaapi_available() -> bool:
    """Return True when VAAPI is enabled and the render device is readable & writable."""
    enable_vaapi = _parse_bool(os.environ.get("ENABLE_VAAPI", "true"), True)
    vaapi_device = os.environ.get("VAAPI_DEVICE", "/dev/dri/renderD128")
    if not enable_vaapi or not vaapi_device or not os.path.exists(vaapi_device):
        return False
    return os.access(vaapi_device, os.R_OK | os.W_OK)


def detect_hw_accel(force_refresh: bool = False) -> Dict[str, Any]:
    """Detect available GPU acceleration (NVIDIA NVENC, Intel/AMD VAAPI, or CPU libx264)."""
    cache_key = _hw_cache_key()
    if not force_refresh and cache_key in _HW_ACCEL_CACHE:
        return dict(_HW_ACCEL_CACHE[cache_key])

    env = build_sanitized_child_env()
    vaapi_ok = detect_vaapi_available()
    vaapi_device = os.environ.get("VAAPI_DEVICE", "/dev/dri/renderD128")
    vaapi_vendor = "unknown"
    vaapi_driver_line = ""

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
                    env=env,
                    check=False,
                )
                out_text = res.stdout or ""
                for line in out_text.splitlines():
                    if "driver version:" in line.lower():
                        vaapi_driver_line = line.strip()
                        break
                lower = (vaapi_driver_line or out_text).lower()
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
                    env=env,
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
                        env=env,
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

    result = {
        "nvenc_available": nvenc_ok,
        "vaapi_available": vaapi_ok,
        "vaapi_vendor": vaapi_vendor,
        "vaapi_driver_line": vaapi_driver_line,
        "hw_accel_label": label,
    }
    _HW_ACCEL_CACHE[cache_key] = result
    return dict(result)


def get_ffmpeg_decoders(
    ffmpeg_bin: str = "ffmpeg",
    force_refresh: bool = False,
) -> Tuple[FrozenSet[str], FrozenSet[str]]:
    """Query and cache decodable video & audio codec names supported by ffmpeg."""
    cache_key = f"{ffmpeg_bin}|{os.environ.get('PATH', '')}"
    if not force_refresh and cache_key in _DECODER_CACHE:
        return _DECODER_CACHE[cache_key]

    try:
        proc = subprocess.run(
            [ffmpeg_bin, "-hide_banner", "-codecs"],
            capture_output=True,
            text=True,
            env=build_sanitized_child_env(),
            check=False,
        )
        result = parse_ffmpeg_decoders(proc.stdout or "")
    except OSError:
        result = (frozenset(), frozenset())

    _DECODER_CACHE[cache_key] = result
    return result


def ffmpeg_can_decode_video(
    codec: str,
    decoders: Optional[Tuple[FrozenSet[str], FrozenSet[str]]] = None,
    ffmpeg_bin: str = "ffmpeg",
) -> bool:
    norm = (codec or "").strip().lower()
    if not norm or norm in ("none", "unknown"):
        return False
    video_decoders = decoders[0] if decoders is not None else get_ffmpeg_decoders(ffmpeg_bin)[0]
    if not video_decoders:
        return True
    return norm in video_decoders


def ffmpeg_can_decode_audio(
    codec: str,
    decoders: Optional[Tuple[FrozenSet[str], FrozenSet[str]]] = None,
    ffmpeg_bin: str = "ffmpeg",
) -> bool:
    norm = (codec or "").strip().lower()
    if not norm or norm in ("none", "unknown"):
        return False
    audio_decoders = decoders[1] if decoders is not None else get_ffmpeg_decoders(ffmpeg_bin)[1]
    if not audio_decoders:
        return True
    return norm in audio_decoders


def parse_ffmpeg_filters(filters_output: str) -> FrozenSet[str]:
    """Parse `ffmpeg -hide_banner -filters` output into a set of lowercase filter names."""
    filters = set()
    for line in (filters_output or "").splitlines():
        tokens = line.split()
        if len(tokens) >= 3 and "->" in tokens[2]:
            filters.add(tokens[1].lower())
    return frozenset(filters)


def get_ffmpeg_filters(
    ffmpeg_bin: str = "ffmpeg",
    force_refresh: bool = False,
) -> FrozenSet[str]:
    """Query and cache available filter names supported by ffmpeg."""
    cache_key = f"{ffmpeg_bin}|{os.environ.get('PATH', '')}"
    if not force_refresh and cache_key in _FILTER_CACHE:
        return _FILTER_CACHE[cache_key]

    try:
        proc = subprocess.run(
            [ffmpeg_bin, "-hide_banner", "-filters"],
            capture_output=True,
            text=True,
            env=build_sanitized_child_env(),
            check=False,
        )
        result = parse_ffmpeg_filters(proc.stdout or "")
    except OSError:
        result = frozenset()

    _FILTER_CACHE[cache_key] = result
    return result


def build_hdr_tonemap_vf(
    decision: TranscodeDecision,
    config: Dict[str, Any],
    available_filters: Optional[FrozenSet[str]] = None,
    ffmpeg_bin: str = "ffmpeg",
) -> str:
    """Build HDR-to-BT.709 SDR tone-mapping filter chain (zscale+tonemap primary, colorspace+tonemap fallback)."""
    probe = decision.probe
    out_w, out_h = decision.out_w, decision.out_h
    fps_vf_prefix = f"fps={config['max_fps']}," if decision.apply_fps_cap else ""

    valid_spaces = ("bt2020nc", "bt2020c", "bt709", "smpte170m", "bt470bg", "smpte240m", "gbr")
    valid_primaries = ("bt2020", "bt709", "smpte432", "smpte431", "smpte170m", "bt470bg", "bt470m", "smpte240m", "film")

    in_space = probe.v_color_space if probe.v_color_space in valid_spaces else "bt2020nc"
    in_prim = probe.v_color_primaries if probe.v_color_primaries in valid_primaries else "bt2020"
    in_trc = "arib-std-b67" if probe.v_color_transfer == "arib-std-b67" else "smpte2084"
    in_range = "pc" if probe.v_color_range in ("pc", "jpeg", "full") else "tv"

    filters = available_filters if available_filters is not None else get_ffmpeg_filters(ffmpeg_bin)
    if not filters or ("zscale" in filters and "tonemap" in filters):
        return (
            f"{fps_vf_prefix}"
            f"setparams=colorspace={in_space}:color_primaries={in_prim}:color_trc={in_trc}:range={in_range},"
            f"zscale=w={out_w}:h={out_h}:t=linear:npl=100,format=gbrpf32le,"
            f"zscale=p=bt709,tonemap=hable:desat=0,"
            f"zscale=t=bt709:m=bt709:r=tv,format=yuv420p,"
            f"setparams=colorspace=bt709:color_primaries=bt709:color_trc=bt709:range=tv"
        )

    if "colorspace" in filters and "tonemap" in filters:
        cs_spaces = ("bt2020nc", "bt709", "smpte170m", "bt470bg", "smpte240m", "gbr")
        cs_space = in_space if in_space in cs_spaces else "bt2020nc"
        return (
            f"{fps_vf_prefix}"
            f"scale={out_w}:{out_h},"
            f"colorspace=all=bt709:trc=linear:ispace={cs_space}:iprimaries={in_prim}:itrc=bt2020-10:irange={in_range},"
            f"format=gbrpf32le,tonemap=hable:desat=0,format=yuv444p12le,"
            f"colorspace=all=bt709:iall=bt709:itrc=linear:range=tv:format=yuv420p,"
            f"setparams=colorspace=bt709:color_primaries=bt709:color_trc=bt709:range=tv"
        )

    return (
        f"{fps_vf_prefix}scale={out_w}:{out_h}:out_color_matrix=bt709:out_range=tv,"
        f"format=yuv420p,setparams=colorspace=bt709:color_primaries=bt709:color_trc=bt709:range=tv"
    )


def ffmpeg_supports_display_rotation(ffmpeg_bin: str = "ffmpeg", force_refresh: bool = False) -> bool:
    """Return True if ffmpeg supports `-display_rotation` input option."""
    cache_key = f"{ffmpeg_bin}|{os.environ.get('PATH', '')}"
    if not force_refresh and cache_key in _DISPLAY_ROTATION_CACHE:
        return _DISPLAY_ROTATION_CACHE[cache_key]
    try:
        proc = subprocess.run(
            [ffmpeg_bin, "-hide_banner", "-h", "full"],
            capture_output=True,
            text=True,
            env=build_sanitized_child_env(),
            check=False,
        )
        combined = (proc.stdout or "") + "\n" + (proc.stderr or "")
        supported = "-display_rotation" in combined
    except OSError:
        supported = False
    _DISPLAY_ROTATION_CACHE[cache_key] = supported
    return supported


def parse_bitrate_bps(raw: Any) -> int:
    """Parse bitrate strings like '128k', '6M', or integer bps into bits per second."""
    if raw is None or isinstance(raw, bool):
        return 0
    text = str(raw).strip()
    digits = re.sub(r"[^0-9]", "", text)
    if not digits:
        return 0
    num = int(digits)
    if num <= 0:
        return 0
    if text.endswith(("k", "K")):
        return num * 1000
    if text.endswith(("m", "M")):
        return num * 1_000_000
    return num


def bitrate_within_cap(
    cap: int,
    v_bit_rate: int,
    fmt_bit_rate: int,
    has_audio: bool = True,
    a_bit_rate: int = 0,
    cfg_audio_bitrate: str = DEFAULT_AUDIO_BITRATE,
) -> bool:
    """Check whether video bitrate (or container bitrate minus audio/mux allowance) is <= cap."""
    if cap <= 0:
        return False
    if v_bit_rate and v_bit_rate > 0:
        return v_bit_rate <= cap
    if fmt_bit_rate and fmt_bit_rate > 0:
        audio_allowance = 0
        if has_audio:
            if a_bit_rate and a_bit_rate > 0:
                audio_allowance = a_bit_rate
            else:
                audio_allowance = parse_bitrate_bps(cfg_audio_bitrate) or 128_000
        fmt_limit = cap + audio_allowance + 32_000
        return fmt_bit_rate <= fmt_limit
    return False


def parse_frame_rate(raw: Any) -> float:
    """Parse FFprobe frame rate strings ('30000/1001', '30/1', '29.97') to 3-decimal float."""
    if raw is None or isinstance(raw, bool):
        return 0.0
    text = str(raw).strip()
    if not text:
        return 0.0
    if "/" in text:
        parts = text.split("/")
        if len(parts) == 2:
            num = _parse_float(parts[0], 0.0)
            den = _parse_float(parts[1], 0.0)
            if num > 0.0 and den > 0.0:
                return round(num / den, 3)
            return 0.0
        return 0.0
    val = _parse_float(text, 0.0)
    return round(val, 3) if val > 0.0 else 0.0


def extract_stream_fps(stream: Dict[str, Any]) -> float:
    """Extract stream FPS from avg_frame_rate with fallback to r_frame_rate."""
    if not isinstance(stream, dict):
        return 0.0
    fps_val = parse_frame_rate(stream.get("avg_frame_rate") or "0/0")
    if fps_val <= 0.0:
        fps_val = parse_frame_rate(stream.get("r_frame_rate") or "0/0")
    return fps_val


def fps_within_cap(v_fps: float, max_fps: int) -> bool:
    """Return True if max_fps is disabled or v_fps is within max_fps + 0.5 tolerance."""
    if not max_fps or max_fps <= 0:
        return True
    if not v_fps or v_fps <= 0.0:
        return True
    return v_fps <= (float(max_fps) + 0.5)


def normalize_rotation(raw: Any) -> int:
    """Normalize arbitrary rotation degrees into {0, 90, 180, 270} matching watch-videos.sh."""
    cleaned = _sanitize_number_str(raw)
    val = _parse_float(cleaned, 0.0)
    rounded = int(val + (0.5 if val >= 0.0 else -0.5))
    deg = rounded % 360
    return deg if deg in (90, 180, 270) else 0


def extract_raw_rotation(v_stream: Dict[str, Any]) -> Any:
    """Read raw rotation angle from stream tags.rotate or side_data_list[].rotation."""
    if not isinstance(v_stream, dict):
        return 0
    tag_rot = _get_tag_ci(v_stream.get("tags"), "rotate")
    if tag_rot != "":
        return tag_rot
    side_data = v_stream.get("side_data_list")
    if isinstance(side_data, list):
        for item in side_data:
            if isinstance(item, dict) and item.get("rotation") is not None:
                return item["rotation"]
    return 0


def is_high_bit_depth_pix_fmt(pix_fmt: str) -> bool:
    """Return True for 10/12/14/16-bit or float pixel formats (e.g. yuv420p10le, p010le, v210)."""
    norm = (pix_fmt or "").strip().lower()
    if not norm:
        return False
    return bool(_HIGH_BIT_DEPTH_PIX_FMT_RE.search(norm))


def has_dolby_vision_metadata(v_stream: Dict[str, Any]) -> bool:
    """Return True when a video stream carries Dolby Vision codec tags or DOVI side data."""
    if not isinstance(v_stream, dict):
        return False
    raw_tag = v_stream.get("codec_tag_string")
    if isinstance(raw_tag, str) and raw_tag.strip().lower() in DOVI_CODEC_TAGS:
        return True
    side_data = v_stream.get("side_data_list")
    if isinstance(side_data, list):
        for item in side_data:
            if not isinstance(item, dict):
                continue
            sd_type = item.get("side_data_type")
            if isinstance(sd_type, str):
                sd_lower = sd_type.lower()
                if "dovi" in sd_lower or "dolby vision" in sd_lower:
                    return True
    return False


def classify_hdr_stream(
    color_transfer: str,
    color_primaries: str = "",
    color_space: str = "",
    pix_fmt: str = "",
    has_dovi: bool = False,
) -> Tuple[bool, str]:
    """Classify a video stream as HDR (HLG/PQ/Dolby Vision) vs SDR.

    Keeps SDR streams (including 10-bit BT.709 SDR and untagged SDR) on the zero-overhead SDR path.
    """
    _ = (color_primaries, color_space, pix_fmt)
    trc = (color_transfer or "").strip().lower()
    if trc == "arib-std-b67":
        return True, ("dovi_hlg" if has_dovi else "hlg")
    if trc == "smpte2084":
        return True, ("dovi_pq" if has_dovi else "pq")
    if has_dovi:
        return True, "dovi"
    return False, ""


def has_wp_optimized_tag(probe_data: Dict[str, Any]) -> bool:
    """Return True when format.tags.comment contains 'wp-optimized' (case-insensitive)."""
    if not isinstance(probe_data, dict):
        return False
    fmt = probe_data.get("format")
    if not isinstance(fmt, dict):
        return False
    comment = _get_tag_ci(fmt.get("tags"), "comment")
    return "wp-optimized" in comment.lower()


def wp_optimized_within_limits(
    width: int,
    height: int,
    v_bit_rate: int,
    fmt_bit_rate: int,
    has_audio: bool,
    a_bit_rate: int,
    v_fps: float,
    any_audio: bool,
    config: Dict[str, Any],
) -> bool:
    """Check whether a previously wp-optimized MP4 still complies with active settings."""
    if width <= 0 or height <= 0:
        return False

    if config.get("remove_audio") and any_audio:
        return False

    if not fps_within_cap(v_fps, int(config.get("max_fps", 0))):
        return False

    cfg_w = int(config.get("max_width", DEFAULT_MAX_WIDTH))
    cfg_h = int(config.get("max_height", DEFAULT_MAX_HEIGHT))
    long_edge = max(cfg_w, cfg_h)
    short_edge = min(cfg_w, cfg_h)

    if height > width:
        max_w, max_h = short_edge, long_edge
    else:
        max_w, max_h = long_edge, short_edge

    if width > max_w or height > max_h:
        return False

    if (v_bit_rate and v_bit_rate > 0) or (fmt_bit_rate and fmt_bit_rate > 0):
        if not bitrate_within_cap(
            int(config.get("max_bitrate", DEFAULT_MAX_BITRATE)),
            v_bit_rate,
            fmt_bit_rate,
            has_audio=has_audio,
            a_bit_rate=a_bit_rate,
            cfg_audio_bitrate=str(config.get("audio_bitrate", DEFAULT_AUDIO_BITRATE)),
        ):
            return False

    return True


def is_rpreplay_quirk(filepath: str, width: int, height: int, rotation: int) -> bool:
    """Detect iOS/iPadOS RPReplay landscape recordings mis-tagged with 90/270 rotation."""
    base = os.path.basename(filepath)
    return base.startswith("RPReplay") and rotation in (90, 270) and width > height


def compute_target_dims(eff_w: int, eff_h: int, max_w: int, max_h: int) -> Tuple[int, int]:
    """Compute even target output dimensions fitting within (max_w, max_h)."""
    if eff_w <= 0 or eff_h <= 0:
        return max_w, max_h
    if eff_w <= max_w and eff_h <= max_h:
        w = (eff_w // 2) * 2
        h = (eff_h // 2) * 2
    else:
        scale = min(max_w / eff_w, max_h / eff_h)
        w = (int(eff_w * scale) // 2) * 2
        h = (int(eff_h * scale) // 2) * 2
    return max(2, w), max(2, h)


def estimate_source_video_bitrate(probe: VideoProbe) -> int:
    """Estimate source video-only bitrate, subtracting audio when container bitrate is the only value (e.g. WebM)."""
    if probe.v_bit_rate > 0:
        return probe.v_bit_rate
    if probe.fmt_bit_rate > 0:
        if probe.has_audio:
            audio_bps = (
                probe.a_bit_rate
                if 0 < probe.a_bit_rate < probe.fmt_bit_rate
                else min(128_000, probe.fmt_bit_rate // 4)
            )
            return max(1, probe.fmt_bit_rate - audio_bps)
        return probe.fmt_bit_rate
    return 0


def compute_rate_control_targets(
    transcode_max_bitrate: int,
    out_w: int,
    out_h: int,
    source_bit_rate: int,
    source_codec: str = "h264",
) -> Tuple[int, int, int]:
    """Compute (vaapi_avg_rate, max_rate, buf_size), capping compact non-H.264 sources relative to source bitrate."""
    user_max_rate = transcode_max_bitrate if transcode_max_bitrate >= 500_000 else DEFAULT_TRANSCODE_MAX_BITRATE
    vaapi_avg_rate = (user_max_rate * 75) // 100

    out_pixels = out_w * out_h
    if 0 < out_pixels < 2_073_600:
        res_avg_rate = round(vaapi_avg_rate * math.sqrt(out_pixels / 2_073_600.0))
        if 0 < res_avg_rate < vaapi_avg_rate:
            vaapi_avg_rate = res_avg_rate

    norm_codec = (source_codec or "").strip().lower()
    max_rate = user_max_rate
    if norm_codec and norm_codec != "h264" and source_bit_rate > 0:
        floor_rate = min(user_max_rate, NON_H264_MIN_MAXRATE_BPS)
        relative_cap = max(floor_rate, round(source_bit_rate * NON_H264_MAXRATE_MULTIPLIER))
        if relative_cap < max_rate:
            max_rate = relative_cap
        src_avg_cap = (max_rate * 75) // 100
        if src_avg_cap < vaapi_avg_rate:
            vaapi_avg_rate = src_avg_cap
    elif 0 < source_bit_rate < vaapi_avg_rate:
        vaapi_avg_rate = source_bit_rate

    buf_size = max_rate * 2
    if vaapi_avg_rate < 500_000:
        vaapi_avg_rate = 500_000
    if vaapi_avg_rate > max_rate:
        vaapi_avg_rate = max_rate

    return vaapi_avg_rate, max_rate, buf_size


def run_ffprobe(filepath: str, ffprobe_bin: str = "ffprobe") -> Dict[str, Any]:
    """Run ffprobe safely with `-protocol_whitelist file,pipe` and return parsed JSON."""
    cmd = [
        ffprobe_bin,
        "-v",
        "quiet",
        "-protocol_whitelist",
        "file,pipe",
        "-print_format",
        "json",
        "-show_format",
        "-show_streams",
        "--",
        filepath,
    ]
    try:
        proc = subprocess.run(cmd, capture_output=True, text=True, env=build_sanitized_child_env(), check=False)
    except OSError as exc:
        raise ProbeError(f"ffprobe invocation failed for {filepath}: {exc}") from exc

    raw = (proc.stdout or "").strip()
    if proc.returncode != 0 or not raw:
        raise ProbeError(f"ffprobe failed for {filepath} (rc={proc.returncode})")

    try:
        data = json.loads(raw)
    except json.JSONDecodeError as exc:
        raise ProbeError(f"ffprobe returned invalid JSON for {filepath}: {exc}") from exc

    if not isinstance(data, dict):
        raise ProbeError(f"ffprobe returned unexpected JSON type for {filepath}")
    return data


def parse_probe_data(
    probe_data: Dict[str, Any],
    filepath: str,
    decoders: Optional[Tuple[FrozenSet[str], FrozenSet[str]]] = None,
    ffmpeg_bin: str = "ffmpeg",
) -> VideoProbe:
    """Parse raw ffprobe JSON into a VideoProbe with decoder-filtered streams."""
    streams = probe_data.get("streams")
    if not isinstance(streams, list):
        streams = []
    fmt = probe_data.get("format")
    if not isinstance(fmt, dict):
        fmt = {}

    format_name = str(fmt.get("format_name") or "").lower()
    major_brand = _get_tag_ci(fmt.get("tags"), "major_brand").strip().lower()
    wp_optimized = has_wp_optimized_tag(probe_data)

    v_stream: Optional[Dict[str, Any]] = None
    v_index = 0
    for cand in streams:
        if not isinstance(cand, dict) or cand.get("codec_type") != "video":
            continue
        disp = cand.get("disposition")
        attached_pic = int(disp.get("attached_pic") or 0) if isinstance(disp, dict) else 0
        if attached_pic != 0:
            continue
        cand_codec = str(cand.get("codec_name") or "").lower()
        if ffmpeg_can_decode_video(cand_codec, decoders=decoders, ffmpeg_bin=ffmpeg_bin):
            v_stream = cand
            v_index = _parse_floor_int(cand.get("index"), 0)
            break

    if v_stream is None:
        return VideoProbe(
            filepath=filepath,
            has_video=False,
            format_name=format_name,
            major_brand=major_brand,
            wp_optimized=wp_optimized,
        )

    v_codec = str(v_stream.get("codec_name") or "").lower()
    v_pix_fmt = str(v_stream.get("pix_fmt") or "").lower()
    v_width = _parse_floor_int(v_stream.get("width"), 0)
    v_height = _parse_floor_int(v_stream.get("height"), 0)
    v_color_range = str(v_stream.get("color_range") or "").lower()
    v_color_space = str(v_stream.get("color_space") or "").lower()
    v_color_primaries = str(v_stream.get("color_primaries") or "").lower()
    v_color_transfer = str(v_stream.get("color_transfer") or "").lower()
    v_codec_tag = str(v_stream.get("codec_tag_string") or "").lower()
    is_high_bit_depth = is_high_bit_depth_pix_fmt(v_pix_fmt)
    has_dovi = has_dolby_vision_metadata(v_stream)
    is_hdr, hdr_format = classify_hdr_stream(
        v_color_transfer,
        v_color_primaries,
        v_color_space,
        v_pix_fmt,
        has_dovi=has_dovi,
    )
    v_fps = extract_stream_fps(v_stream)
    v_bit_rate = _parse_floor_int(v_stream.get("bit_rate"), 0)
    fmt_bit_rate = _parse_floor_int(fmt.get("bit_rate"), 0)
    bit_rate = v_bit_rate if v_bit_rate > 0 else fmt_bit_rate

    duration = _parse_float(fmt.get("duration"), 0.0)
    if duration <= 0.0:
        duration = _parse_float(v_stream.get("duration"), 0.0)

    rotation = normalize_rotation(extract_raw_rotation(v_stream))

    # Select first decodable audio stream and record undecodable tracks (e.g. Apple Spatial Audio apac)
    a_stream: Optional[Dict[str, Any]] = None
    a_index: Optional[int] = None
    skipped_audio: List[SkippedAudioStream] = []
    total_audio_streams = 0

    for cand in streams:
        if not isinstance(cand, dict) or cand.get("codec_type") != "audio":
            continue
        total_audio_streams += 1
        raw_idx = cand.get("index")
        idx_str = "" if raw_idx is None else str(raw_idx)
        cand_codec = str(cand.get("codec_name") or "").lower()
        cand_tag = str(cand.get("codec_tag_string") or "")
        can_decode = ffmpeg_can_decode_audio(cand_codec, decoders=decoders, ffmpeg_bin=ffmpeg_bin)
        if a_stream is None and idx_str != "" and can_decode:
            a_stream = cand
            a_index = _parse_floor_int(raw_idx, 0)
        elif not can_decode:
            skipped_audio.append(SkippedAudioStream(index=idx_str, codec=cand_codec, tag=cand_tag))

    has_audio = a_stream is not None
    a_codec = ""
    a_channels = 0
    a_sample_rate = 0
    a_bit_rate = 0
    if a_stream is not None:
        a_codec = str(a_stream.get("codec_name") or "").lower()
        a_channels = _parse_floor_int(a_stream.get("channels"), 0)
        a_sample_rate = _parse_floor_int(a_stream.get("sample_rate"), 0)
        a_bit_rate = _parse_floor_int(a_stream.get("bit_rate"), 0)

    any_audio = has_audio or bool(skipped_audio)

    return VideoProbe(
        filepath=filepath,
        has_video=True,
        v_index=v_index,
        v_codec=v_codec,
        v_pix_fmt=v_pix_fmt,
        v_width=v_width,
        v_height=v_height,
        v_color_range=v_color_range,
        v_color_space=v_color_space,
        v_color_primaries=v_color_primaries,
        v_color_transfer=v_color_transfer,
        v_codec_tag=v_codec_tag,
        is_high_bit_depth=is_high_bit_depth,
        has_dovi=has_dovi,
        is_hdr=is_hdr,
        hdr_format=hdr_format,
        v_fps=v_fps,
        v_bit_rate=v_bit_rate,
        fmt_bit_rate=fmt_bit_rate,
        bit_rate=bit_rate,
        duration=duration,
        format_name=format_name,
        major_brand=major_brand,
        rotation=rotation,
        wp_optimized=wp_optimized,
        has_audio=has_audio,
        a_index=a_index,
        a_codec=a_codec,
        a_channels=a_channels,
        a_sample_rate=a_sample_rate,
        a_bit_rate=a_bit_rate,
        skipped_audio=tuple(skipped_audio),
        total_audio_streams=total_audio_streams,
        any_audio=any_audio,
    )


def probe_video(
    filepath: str,
    ffprobe_bin: str = "ffprobe",
    ffmpeg_bin: str = "ffmpeg",
    decoders: Optional[Tuple[FrozenSet[str], FrozenSet[str]]] = None,
) -> VideoProbe:
    """Run ffprobe on filepath and return a normalized VideoProbe."""
    raw = run_ffprobe(filepath, ffprobe_bin=ffprobe_bin)
    return parse_probe_data(raw, filepath, decoders=decoders, ffmpeg_bin=ffmpeg_bin)


def evaluate_transcode_decision(
    probe: VideoProbe,
    config: Dict[str, Any],
    uploads_dir: Optional[str] = None,
    existing_target_probe: Optional[VideoProbe] = None,
) -> TranscodeDecision:
    """Determine fast_path / sync_existing_target / remux / transcode / skip_no_video."""
    filepath = probe.filepath
    directory = os.path.dirname(filepath)
    base = os.path.basename(filepath)
    if "." in base:
        base_no_ext, ext_raw = base.rsplit(".", 1)
        ext = ext_raw.lower()
    else:
        base_no_ext, ext = base, ""

    rel_path = get_rel_path(filepath, uploads_dir)
    poster_path = os.path.join(directory, f"{base_no_ext}-poster.jpg") if directory else f"{base_no_ext}-poster.jpg"
    if ext == "mp4":
        target_file = filepath
    else:
        target_file = os.path.join(directory, f"{base_no_ext}.mp4") if directory else f"{base_no_ext}.mp4"
    target_rel_path = get_rel_path(target_file, uploads_dir)

    if not probe.has_video:
        return TranscodeDecision(
            action="skip_no_video",
            reason="no_decodable_video",
            filepath=filepath,
            rel_path=rel_path,
            target_file=target_file,
            target_rel_path=target_rel_path,
            poster_path=poster_path,
            probe=probe,
        )

    use_noautorotate = is_rpreplay_quirk(filepath, probe.v_width, probe.v_height, probe.rotation)

    cfg_w = int(config.get("max_width", DEFAULT_MAX_WIDTH))
    cfg_h = int(config.get("max_height", DEFAULT_MAX_HEIGHT))
    long_edge = max(cfg_w, cfg_h)
    short_edge = min(cfg_w, cfg_h)

    if not use_noautorotate and probe.rotation in (90, 270):
        eff_w, eff_h = probe.v_height, probe.v_width
    else:
        eff_w, eff_h = probe.v_width, probe.v_height

    if eff_h > eff_w:
        target_max_w, target_max_h = short_edge, long_edge
    else:
        target_max_w, target_max_h = long_edge, short_edge

    out_w, out_h = compute_target_dims(eff_w, eff_h, target_max_w, target_max_h)

    vaapi_avg_rate, max_rate, buf_size = compute_rate_control_targets(
        int(config.get("transcode_max_bitrate", DEFAULT_TRANSCODE_MAX_BITRATE)),
        out_w,
        out_h,
        estimate_source_video_bitrate(probe),
        source_codec=probe.v_codec,
    )
    encode_preset = str(config.get("encode_preset", DEFAULT_ENCODE_PRESET)).lower()
    cpu_preset, nvenc_preset = ENCODE_PRESET_MAP.get(encode_preset, ENCODE_PRESET_MAP[DEFAULT_ENCODE_PRESET])

    # 1. Previously wp-optimized MP4 fast-path check
    reoptimizing_wp_optimized = False
    if ext == "mp4" and probe.wp_optimized:
        if not probe.is_hdr and wp_optimized_within_limits(
            probe.v_width,
            probe.v_height,
            probe.v_bit_rate,
            probe.fmt_bit_rate,
            probe.has_audio,
            probe.a_bit_rate,
            probe.v_fps,
            probe.any_audio,
            config,
        ):
            return TranscodeDecision(
                action="fast_path",
                reason="wp_optimized",
                filepath=filepath,
                rel_path=rel_path,
                target_file=target_file,
                target_rel_path=target_rel_path,
                poster_path=poster_path,
                probe=probe,
                use_noautorotate=use_noautorotate,
                eff_w=eff_w,
                eff_h=eff_h,
                target_max_w=target_max_w,
                target_max_h=target_max_h,
                out_w=out_w,
                out_h=out_h,
                video_stream_compatible=True,
                format_compatible=True,
                within_fast_path_bitrate=True,
                vaapi_avg_rate=vaapi_avg_rate,
                max_rate=max_rate,
                buf_size=buf_size,
                cpu_preset=cpu_preset,
                nvenc_preset=nvenc_preset,
            )
        reoptimizing_wp_optimized = True

    # 2. Non-MP4 source whose sibling target .mp4 is already wp-optimized within limits
    if (
        ext != "mp4"
        and existing_target_probe is not None
        and existing_target_probe.has_video
        and existing_target_probe.wp_optimized
        and wp_optimized_within_limits(
            existing_target_probe.v_width,
            existing_target_probe.v_height,
            existing_target_probe.v_bit_rate,
            existing_target_probe.fmt_bit_rate,
            existing_target_probe.has_audio,
            existing_target_probe.a_bit_rate,
            existing_target_probe.v_fps,
            existing_target_probe.total_audio_streams > 0,
            config,
        )
    ):
        return TranscodeDecision(
            action="sync_existing_target",
            reason="existing_target_mp4",
            filepath=filepath,
            rel_path=rel_path,
            target_file=target_file,
            target_rel_path=target_rel_path,
            poster_path=poster_path,
            probe=probe,
            existing_target_probe=existing_target_probe,
            use_noautorotate=use_noautorotate,
            eff_w=eff_w,
            eff_h=eff_h,
            target_max_w=target_max_w,
            target_max_h=target_max_h,
            out_w=out_w,
            out_h=out_h,
            vaapi_avg_rate=vaapi_avg_rate,
            max_rate=max_rate,
            buf_size=buf_size,
            cpu_preset=cpu_preset,
            nvenc_preset=nvenc_preset,
        )

    # 3. Video stream & container/audio compatibility evaluation
    video_stream_compatible = True
    apply_fps_cap = False
    if use_noautorotate:
        video_stream_compatible = False
    if probe.v_codec != "h264" or probe.v_pix_fmt != "yuv420p":
        video_stream_compatible = False
    if probe.v_color_range in ("pc", "jpeg"):
        video_stream_compatible = False
    if probe.is_hdr:
        video_stream_compatible = False
    if probe.rotation != 0:
        video_stream_compatible = False
    if probe.v_width > target_max_w or probe.v_height > target_max_h:
        video_stream_compatible = False
    if (probe.v_width % 2) != 0 or (probe.v_height % 2) != 0:
        video_stream_compatible = False
    if not fps_within_cap(probe.v_fps, int(config.get("max_fps", 0))):
        video_stream_compatible = False
        apply_fps_cap = True

    format_compatible = video_stream_compatible
    remux_reasons: List[str] = []

    if ext != "mp4":
        format_compatible = False
        remux_reasons.append(f"ext:{ext}")
    if probe.major_brand == "qt":
        format_compatible = False
        remux_reasons.append("brand:qt")
    if "mp4" not in probe.format_name:
        format_compatible = False
        remux_reasons.append(f"container:{probe.format_name}")

    if config.get("remove_audio"):
        if probe.any_audio:
            format_compatible = False
            remux_reasons.append("remove_audio")
    else:
        if probe.skipped_audio_count > 0:
            format_compatible = False
            remux_reasons.append(f"unsupported_audio:{probe.skipped_audio_list}")
        if probe.has_audio:
            audio_compatible = (
                probe.a_codec == "aac"
                and probe.a_channels in (1, 2)
                and probe.a_sample_rate in (44100, 48000)
            )
            if not audio_compatible:
                format_compatible = False
                remux_reasons.append(f"audio:{probe.a_codec}/{probe.a_channels}ch/{probe.a_sample_rate}Hz")

    within_fast_path_bitrate = bitrate_within_cap(
        int(config.get("max_bitrate", DEFAULT_MAX_BITRATE)),
        probe.v_bit_rate,
        probe.fmt_bit_rate,
        has_audio=probe.has_audio,
        a_bit_rate=probe.a_bit_rate,
        cfg_audio_bitrate=str(config.get("audio_bitrate", DEFAULT_AUDIO_BITRATE)),
    )

    if format_compatible and within_fast_path_bitrate:
        action = "fast_path"
        reason = "compliant"
    elif video_stream_compatible and not format_compatible and within_fast_path_bitrate:
        action = "remux"
        reason = "container_or_audio_remux"
    else:
        action = "transcode"
        reason = "reoptimize_wp_optimized" if reoptimizing_wp_optimized else "encode_required"

    return TranscodeDecision(
        action=action,
        reason=reason,
        filepath=filepath,
        rel_path=rel_path,
        target_file=target_file,
        target_rel_path=target_rel_path,
        poster_path=poster_path,
        probe=probe,
        existing_target_probe=existing_target_probe,
        use_noautorotate=use_noautorotate,
        apply_fps_cap=apply_fps_cap,
        needs_tonemap=probe.is_hdr,
        eff_w=eff_w,
        eff_h=eff_h,
        target_max_w=target_max_w,
        target_max_h=target_max_h,
        out_w=out_w,
        out_h=out_h,
        video_stream_compatible=video_stream_compatible,
        format_compatible=format_compatible,
        within_fast_path_bitrate=within_fast_path_bitrate,
        remux_reasons=tuple(remux_reasons),
        vaapi_avg_rate=vaapi_avg_rate,
        max_rate=max_rate,
        buf_size=buf_size,
        cpu_preset=cpu_preset,
        nvenc_preset=nvenc_preset,
        size_guard_keep_original_eligible=format_compatible,
        size_guard_remux_fallback_eligible=(video_stream_compatible and not format_compatible),
    )


def probe_and_decide(
    filepath: str,
    raw_settings: Optional[Dict[str, Any]] = None,
    uploads_dir: Optional[str] = None,
    ffprobe_bin: str = "ffprobe",
    ffmpeg_bin: str = "ffmpeg",
    decoders: Optional[Tuple[FrozenSet[str], FrozenSet[str]]] = None,
) -> TranscodeDecision:
    """End-to-end helper: normalize config, probe source (+ sibling .mp4 if present), and decide."""
    config = normalize_config(raw_settings)
    probe = probe_video(filepath, ffprobe_bin=ffprobe_bin, ffmpeg_bin=ffmpeg_bin, decoders=decoders)

    existing_target_probe: Optional[VideoProbe] = None
    base = os.path.basename(filepath)
    if "." in base:
        stem, ext = base.rsplit(".", 1)
        if ext.lower() != "mp4":
            sibling_mp4 = os.path.join(os.path.dirname(filepath), f"{stem}.mp4")
            if os.path.isfile(sibling_mp4):
                try:
                    existing_target_probe = probe_video(
                        sibling_mp4,
                        ffprobe_bin=ffprobe_bin,
                        ffmpeg_bin=ffmpeg_bin,
                        decoders=decoders,
                    )
                except ProbeError:
                    existing_target_probe = None

    return evaluate_transcode_decision(
        probe=probe,
        config=config,
        uploads_dir=uploads_dir,
        existing_target_probe=existing_target_probe,
    )


def _safe_remove(path: Optional[str]) -> None:
    if not path:
        return
    try:
        if os.path.lexists(path):
            os.remove(path)
    except OSError:
        pass


def _file_is_nonempty(path: str) -> bool:
    try:
        return os.path.isfile(path) and os.path.getsize(path) > 0
    except OSError:
        return False


def _run_managed_cmd(
    cmd: Sequence[str],
    *,
    env: Optional[Dict[str, str]] = None,
    stderr_target: Any = None,
    capture_stderr: bool = False,
) -> Tuple[int, str]:
    """Run a subprocess while registering it for clean SIGTERM/SIGINT cancellation."""
    global _ACTIVE_PROC
    if _STOP_EVENT.is_set():
        return 143, "Interrupted by shutdown signal"

    err_pipe = subprocess.PIPE if capture_stderr else stderr_target
    proc = subprocess.Popen(
        list(cmd),
        stdin=subprocess.DEVNULL,
        stdout=subprocess.DEVNULL,
        stderr=err_pipe,
        env=env if env is not None else build_sanitized_child_env(),
        text=capture_stderr,
    )
    with _ACTIVE_PROC_LOCK:
        _ACTIVE_PROC = proc
    try:
        if capture_stderr:
            _, err_text = proc.communicate()
            return proc.returncode, err_text or ""
        rc = proc.wait()
        return rc, ""
    finally:
        with _ACTIVE_PROC_LOCK:
            if _ACTIVE_PROC is proc:
                _ACTIVE_PROC = None


def _read_ffmpeg_progress_sig(prog_file: str) -> str:
    try:
        with open(prog_file, "r", encoding="utf-8", errors="replace") as fh:
            matched = [
                line.strip()
                for line in fh
                if line.startswith(("frame=", "out_time_us=", "total_size="))
            ]
        return "|".join(matched[-3:]) if matched else ""
    except OSError:
        return ""


def run_ffmpeg_with_stall_watchdog(
    ffmpeg_args: Sequence[str],
    driver_override: str = "",
    stall_secs: int = VAAPI_DEFAULT_STALL_SECONDS,
    ffmpeg_bin: str = "ffmpeg",
) -> int:
    """Run a hardware-accelerated FFmpeg command with a progress-based stall watchdog (rc=124 on stall)."""
    global _ACTIVE_PROC
    if _STOP_EVENT.is_set():
        return 143

    effective_stall = stall_secs if stall_secs > 0 else VAAPI_DEFAULT_STALL_SECONDS

    prog_fd, prog_file = tempfile.mkstemp(prefix="svopt-ffmpeg-prog.")
    os.close(prog_fd)
    err_fd, err_file = tempfile.mkstemp(prefix="svopt-ffmpeg-err.")
    os.close(err_fd)

    overrides = {"LIBVA_DRIVER_NAME": driver_override} if driver_override else None
    env = build_sanitized_child_env(overrides)
    cmd = [*build_throttled_cmd([ffmpeg_bin]), "-progress", prog_file, "-nostats", *ffmpeg_args]

    try:
        with open(err_file, "wb") as err_fh:
            proc = subprocess.Popen(
                cmd,
                stdin=subprocess.DEVNULL,
                stdout=subprocess.DEVNULL,
                stderr=err_fh,
                env=env,
            )
            with _ACTIVE_PROC_LOCK:
                _ACTIVE_PROC = proc

            last_sig = ""
            stalled_for = 0.0
            rc: Optional[int] = None
            try:
                while True:
                    try:
                        rc = proc.wait(timeout=1.0)
                        break
                    except subprocess.TimeoutExpired:
                        if _STOP_EVENT.is_set():
                            try:
                                proc.terminate()
                                proc.wait(timeout=2.0)
                            except Exception:
                                try:
                                    proc.kill()
                                    proc.wait(timeout=2.0)
                                except Exception:
                                    pass
                            return 143

                        cur_sig = _read_ffmpeg_progress_sig(prog_file)
                        if cur_sig and cur_sig != last_sig:
                            last_sig = cur_sig
                            stalled_for = 0.0
                        else:
                            stalled_for += 1.0
                            if stalled_for >= effective_stall:
                                log_msg(
                                    "INFO",
                                    f"Hardware encoder unresponsive for {effective_stall}s (pid={proc.pid}) — aborting and moving to next strategy",
                                )
                                try:
                                    proc.terminate()
                                    proc.wait(timeout=2.0)
                                except Exception:
                                    try:
                                        proc.kill()
                                        proc.wait(timeout=2.0)
                                    except Exception:
                                        pass
                                return 124
            finally:
                with _ACTIVE_PROC_LOCK:
                    if _ACTIVE_PROC is proc:
                        _ACTIVE_PROC = None

        if rc is None:
            rc = 1

        if rc != 0 and _file_is_nonempty(err_file):
            try:
                with open(err_file, "r", encoding="utf-8", errors="replace") as ef:
                    raw_err = ef.read()
                err_summary = re.sub(r"\s+", " ", raw_err).strip()[:240]
                if err_summary:
                    log_msg(
                        "DEBUG",
                        f"Hardware encode attempt exited rc={rc} (harmless if moving to fallback strategy): {err_summary}",
                    )
            except OSError:
                pass

        return rc
    finally:
        _safe_remove(prog_file)
        _safe_remove(err_file)


def extract_poster(
    video_file: str,
    duration: float,
    poster_path: str,
    config: Dict[str, Any],
    ffmpeg_bin: str = "ffmpeg",
) -> bool:
    """Extract a JPG poster frame atomically via hidden temporary file."""
    if not config.get("generate_poster", DEFAULT_GENERATE_POSTER):
        return False

    directory = os.path.dirname(poster_path)
    base_poster = os.path.basename(poster_path)
    tmp_poster = os.path.join(directory, f".{base_poster}.svopt.tmp") if directory else f".{base_poster}.svopt.tmp"

    clean_dur = _parse_float(duration, 0.0)
    clean_pct = _parse_float(config.get("poster_position_percent", DEFAULT_POSTER_POSITION_PERCENT), 25.0)
    if clean_dur <= 0.0:
        seek_sec = "0"
    else:
        seek_val = clean_dur * (clean_pct / 100.0)
        if seek_val < 0.0:
            seek_val = 0.0
        if seek_val >= clean_dur:
            seek_val = clean_dur * 0.1
        seek_sec = f"{seek_val:.3f}"

    log_msg("DEBUG", f"Extracting poster at {seek_sec}s -> {poster_path}")
    try:
        cmd1 = build_throttled_cmd(
            [
                ffmpeg_bin,
                "-nostdin",
                "-y",
                "-v",
                "error",
                "-protocol_whitelist",
                "file,pipe",
                "-ss",
                seek_sec,
                "-i",
                video_file,
                "-an",
                "-sn",
                "-dn",
                "-vf",
                "thumbnail=30",
                "-frames:v",
                "1",
                "-q:v",
                "3",
                "-f",
                "image2",
                "-vcodec",
                "mjpeg",
                tmp_poster,
            ]
        )
        rc1, _ = _run_managed_cmd(cmd1)
        if rc1 != 0:
            _safe_remove(tmp_poster)

        # Fallback for ultra-short clips
        if not _file_is_nonempty(tmp_poster):
            cmd2 = build_throttled_cmd(
                [
                    ffmpeg_bin,
                    "-nostdin",
                    "-y",
                    "-v",
                    "error",
                    "-protocol_whitelist",
                    "file,pipe",
                    "-ss",
                    "0",
                    "-i",
                    video_file,
                    "-an",
                    "-sn",
                    "-dn",
                    "-frames:v",
                    "1",
                    "-q:v",
                    "3",
                    "-f",
                    "image2",
                    "-vcodec",
                    "mjpeg",
                    tmp_poster,
                ]
            )
            rc2, _ = _run_managed_cmd(cmd2)
            if rc2 != 0:
                _safe_remove(tmp_poster)
                return False

        if _file_is_nonempty(tmp_poster):
            os.replace(tmp_poster, poster_path)
            return True

        _safe_remove(tmp_poster)
        return False
    except Exception:
        _safe_remove(tmp_poster)
        return False


def _build_job_result(
    rel_path: str,
    poster_rel_path: str,
    status: str,
    codec: str,
    size: int,
    mtime: int,
    width: int,
    height: int,
    duration: float,
    original_size: int,
    source_rel_path: str,
    source_codec: str,
) -> Dict[str, Any]:
    now_ts = time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())
    payload: Dict[str, Any] = {
        "rel_path": rel_path,
        "source_rel_path": source_rel_path,
        "poster_rel_path": poster_rel_path,
        "status": status,
        "codec": codec,
        "source_codec": source_codec,
        "size": size or 0,
        "original_size": original_size or 0,
        "mtime": mtime or 0,
        "width": width or 0,
        "height": height or 0,
        "duration": float(duration or 0.0),
        "timestamp": now_ts,
        "attempts": 0,
    }
    log_msg(
        "INFO",
        f"Result ready: {rel_path} (status={status}, codec={source_codec}->{codec}, {width}x{height}, size={size})",
    )
    return payload


def _ensure_poster(
    video_file: str,
    duration: float,
    poster_path: str,
    config: Dict[str, Any],
    uploads_dir: Optional[str],
    ffmpeg_bin: str = "ffmpeg",
) -> str:
    if not config.get("generate_poster", DEFAULT_GENERATE_POSTER):
        return ""
    if _file_is_nonempty(poster_path):
        return get_rel_path(poster_path, uploads_dir)
    if extract_poster(video_file, duration, poster_path, config, ffmpeg_bin=ffmpeg_bin):
        return get_rel_path(poster_path, uploads_dir)
    return ""


def _probe_video_bitrate(filepath: str, ffprobe_bin: str = "ffprobe") -> int:
    try:
        raw = run_ffprobe(filepath, ffprobe_bin=ffprobe_bin)
        for stream in raw.get("streams") or []:
            if isinstance(stream, dict) and stream.get("codec_type") == "video":
                return _parse_floor_int(stream.get("bit_rate"), 0)
    except ProbeError:
        pass
    return 0


def process_video(
    filepath: str,
    raw_settings: Optional[Dict[str, Any]] = None,
    uploads_dir: Optional[str] = None,
    state_dir: Optional[str] = None,
    status_callback: Optional[Callable[[str, str, str], None]] = None,
    stall_secs: int = VAAPI_DEFAULT_STALL_SECONDS,
    ffmpeg_bin: str = "ffmpeg",
    ffprobe_bin: str = "ffprobe",
) -> Optional[Dict[str, Any]]:
    """Inspect, fast-path, remux, or transcode a single video file and return its metadata dict."""
    if not filepath or not os.path.isfile(filepath):
        return None
    if is_ignored_file(filepath, state_dir=state_dir):
        return None

    config = normalize_config(raw_settings)
    if not is_supported_video(filepath, config, state_dir=state_dir):
        return None

    try:
        current_size = os.path.getsize(filepath)
    except OSError:
        current_size = 0
    if current_size <= 0:
        log_msg("DEBUG", f"Skipping empty file: {filepath}")
        return None

    if not config["enabled"]:
        log_msg("INFO", f"Optimization disabled via config; skipping {filepath}")
        return None

    def notify(state: str, current_file: str = "", current_codec: str = "") -> None:
        if status_callback is not None:
            status_callback(state, current_file, current_codec)

    try:
        decision = probe_and_decide(
            filepath,
            raw_settings=config,
            uploads_dir=uploads_dir,
            ffprobe_bin=ffprobe_bin,
            ffmpeg_bin=ffmpeg_bin,
        )
    except ProbeError:
        log_msg("WARN", f"ffprobe failed for {filepath}")
        raise TranscodeError(f"ffprobe failed for {filepath}")

    probe = decision.probe
    if decision.action == "skip_no_video":
        log_msg("WARN", f"No decodable video stream found in {filepath}")
        return None

    skip_log = probe.audio_skip_log_message(decision.rel_path)
    if skip_log is not None:
        log_msg(skip_log[0], skip_log[1])

    rel_path = decision.rel_path
    target_file = decision.target_file
    target_rel_path = decision.target_rel_path
    poster_path = decision.poster_path

    # 1. Fast-path: already tagged wp-optimized within limits
    if decision.action == "fast_path" and decision.reason == "wp_optimized":
        log_msg(
            "INFO",
            f"Already tagged wp-optimized and within fast-path limits ({probe.v_width}x{probe.v_height}, "
            f"fps={probe.v_fps:.3f}, bitrate={probe.bit_rate} <= max={config['max_bitrate']}); "
            f"skipping re-encode: {rel_path}",
        )
        poster_rel = _ensure_poster(filepath, probe.duration, poster_path, config, uploads_dir, ffmpeg_bin=ffmpeg_bin)
        opt_mtime = int(os.path.getmtime(filepath))
        result = _build_job_result(
            rel_path,
            poster_rel,
            "fast_path",
            "h264",
            current_size,
            opt_mtime,
            probe.v_width,
            probe.v_height,
            probe.duration,
            current_size,
            rel_path,
            "h264",
        )
        notify("idle", "", "")
        return result

    if decision.reason == "reoptimize_wp_optimized":
        log_msg(
            "INFO",
            f"Previously wp-optimized file exceeds current settings ({probe.v_width}x{probe.v_height} vs "
            f"{decision.target_max_w}x{decision.target_max_h}, fps={probe.v_fps:.3f} vs max_fps={config['max_fps']}, "
            f"bitrate={probe.bit_rate} vs max={config['max_bitrate']}, "
            f"remove_audio={'true' if config['remove_audio'] else 'false'}); re-optimizing: {rel_path}",
        )

    # 2. Pre-existing sibling .mp4 already wp-optimized within limits
    if decision.action == "sync_existing_target" and decision.existing_target_probe is not None:
        tgt = decision.existing_target_probe
        log_msg(
            "INFO",
            f"Target MP4 already exists and is optimized within current limits, syncing source {rel_path} -> {target_rel_path}",
        )
        tgt_size = os.path.getsize(target_file)
        tgt_mtime = int(os.path.getmtime(target_file))
        poster_rel = _ensure_poster(target_file, tgt.duration, poster_path, config, uploads_dir, ffmpeg_bin=ffmpeg_bin)
        result = _build_job_result(
            target_rel_path,
            poster_rel,
            "transcoded",
            "h264",
            tgt_size,
            tgt_mtime,
            tgt.v_width,
            tgt.v_height,
            tgt.duration,
            current_size,
            rel_path,
            probe.v_codec,
        )
        notify("idle", "", "")
        return result

    # 3. Fast-path: compliant H.264 MP4 within max_bitrate
    if decision.action == "fast_path":
        log_msg(
            "INFO",
            f"Fast-path approved (already compliant, {probe.v_width}x{probe.v_height}, "
            f"bitrate={probe.bit_rate} <= max={config['max_bitrate']}): {target_rel_path}",
        )
        cur_mtime = int(os.path.getmtime(target_file))
        poster_rel = _ensure_poster(target_file, probe.duration, poster_path, config, uploads_dir, ffmpeg_bin=ffmpeg_bin)
        result = _build_job_result(
            target_rel_path,
            poster_rel,
            "fast_path",
            "h264",
            current_size,
            cur_mtime,
            probe.v_width,
            probe.v_height,
            probe.duration,
            current_size,
            target_rel_path,
            probe.v_codec,
        )
        notify("idle", "", "")
        return result

    # 4. Remux or transcode using atomic hidden temporary file
    directory = os.path.dirname(target_file)
    target_base = os.path.basename(target_file)
    tmp_out = os.path.join(directory, f".{target_base}.svopt.tmp") if directory else f".{target_base}.svopt.tmp"
    tmp_remux = f"{tmp_out}.remux"
    _safe_remove(tmp_out)
    _safe_remove(tmp_remux)

    common_out_args = [
        "-map",
        f"0:{probe.v_index}",
        "-dn",
        "-sn",
        "-map_metadata",
        "-1",
        "-metadata",
        "comment=wp-optimized",
        "-movflags",
        "+faststart",
        "-colorspace",
        "bt709",
        "-color_primaries",
        "bt709",
        "-color_trc",
        "bt709",
        "-color_range",
        "tv",
        "-f",
        "mp4",
    ]

    input_args = ["-protocol_whitelist", "file,pipe"]
    if decision.use_noautorotate:
        log_msg(
            "INFO",
            f"Detected RPReplay landscape quirk ({os.path.basename(filepath)}: {probe.v_width}x{probe.v_height}, "
            f"rotation={probe.rotation}), applying -noautorotate",
        )
        input_args.append("-noautorotate")
        if ffmpeg_supports_display_rotation(ffmpeg_bin=ffmpeg_bin):
            input_args.extend(["-display_rotation:v:0", "0"])
        else:
            common_out_args.extend(["-metadata:s:v:0", "rotate=0"])
    input_args.extend(["-i", filepath])

    if config["remove_audio"]:
        audio_args = ["-an"]
    elif probe.has_audio and probe.a_index is not None:
        audio_args = [
            "-map",
            f"0:{probe.a_index}",
            "-c:a",
            "aac",
            "-ac",
            "2",
            "-ar",
            "48000",
            "-b:a",
            str(config["audio_bitrate"]),
        ]
    else:
        audio_args = ["-an"]

    encoded_codec = ""
    transcode_ok = False
    out_w, out_h = decision.out_w, decision.out_h
    vaapi_avg_rate = decision.vaapi_avg_rate
    max_rate = decision.max_rate
    buf_size = decision.buf_size

    try:
        # Tier -1: Direct lossless H.264 remux (container/audio/apac/remove_audio fix without touching video frames)
        if decision.action == "remux":
            reason_note = f", reason={decision.remux_reasons_str}" if decision.remux_reasons else ""
            log_msg(
                "INFO",
                f"Remuxing compatible H.264 stream losslessly (h264_copy, {probe.v_width}x{probe.v_height}, "
                f"bitrate={probe.bit_rate} <= max={config['max_bitrate']}{reason_note}): {rel_path} -> {target_rel_path}",
            )
            notify("processing", rel_path, "h264_copy")
            remux_cmd = build_throttled_cmd(
                [
                    ffmpeg_bin,
                    "-nostdin",
                    "-y",
                    "-v",
                    "error",
                    "-protocol_whitelist",
                    "file,pipe",
                    "-i",
                    filepath,
                    "-map",
                    f"0:{probe.v_index}",
                    "-c:v",
                    "copy",
                    *audio_args,
                    "-dn",
                    "-sn",
                    "-map_metadata",
                    "-1",
                    "-metadata",
                    "comment=wp-optimized",
                    "-movflags",
                    "+faststart",
                    "-f",
                    "mp4",
                    tmp_out,
                ]
            )
            rc_remux, _ = _run_managed_cmd(remux_cmd)
            if rc_remux == 0 and _file_is_nonempty(tmp_out):
                transcode_ok = True
                encoded_codec = "h264_copy"
            else:
                _safe_remove(tmp_out)
                log_msg("INFO", f"Lossless H.264 remux unavailable for {rel_path} — falling back to video transcode")

        hw = detect_hw_accel() if not transcode_ok else None
        fps_vf_prefix = f"fps={config['max_fps']}," if decision.apply_fps_cap else ""
        fps_log_note = f", fps_cap={config['max_fps']}" if decision.apply_fps_cap else ""
        hdr_tonemap_vf = ""
        if not transcode_ok and decision.needs_tonemap:
            hdr_tonemap_vf = build_hdr_tonemap_vf(decision, config, ffmpeg_bin=ffmpeg_bin)
            log_msg(
                "INFO",
                f"Applying HDR-to-SDR BT.709 tone-mapping (hdr={probe.hdr_format}, "
                f"{probe.v_pix_fmt or 'unknown'} -> yuv420p): {rel_path}",
            )

        # Tier 0: NVIDIA NVENC hardware acceleration
        if not transcode_ok and hw is not None and hw["nvenc_available"] and config["prefer_vaapi"]:
            nvenc_vf = hdr_tonemap_vf if decision.needs_tonemap else f"{fps_vf_prefix}scale={out_w}:{out_h}:flags=lanczos,format=yuv420p"
            log_msg(
                "INFO",
                f"Transcoding with h264_nvenc (preset={decision.nvenc_preset}): {rel_path} -> {target_rel_path} "
                f"({out_w}x{out_h}, target {vaapi_avg_rate}, cap {max_rate} bps{fps_log_note})",
            )
            notify("processing", rel_path, "h264_nvenc")
            nvenc_args = [
                "-nostdin",
                "-y",
                "-v",
                "error",
                *input_args,
                "-vf",
                nvenc_vf,
                "-c:v",
                "h264_nvenc",
                "-preset",
                decision.nvenc_preset,
                "-rc",
                "vbr",
                "-cq",
                str(config["vaapi_qp"]),
                "-b:v",
                str(vaapi_avg_rate),
                "-maxrate",
                str(max_rate),
                "-bufsize",
                str(buf_size),
                "-pix_fmt",
                "yuv420p",
                "-profile:v",
                "high",
                "-level:v",
                "4.1",
                *audio_args,
                *common_out_args,
                tmp_out,
            ]
            rc_nv = run_ffmpeg_with_stall_watchdog(nvenc_args, stall_secs=stall_secs, ffmpeg_bin=ffmpeg_bin)
            if rc_nv == 0 and _file_is_nonempty(tmp_out):
                transcode_ok = True
                encoded_codec = "h264_nvenc"
            else:
                _safe_remove(tmp_out)
                log_msg("INFO", f"NVENC unavailable for {rel_path} — moving to next strategy: VAAPI / CPU libx264")

        # Tier 1: Intel / AMD VAAPI hardware acceleration (VBR -> guarded CQP -> sw-decode -> i965)
        if not transcode_ok and hw is not None and hw["vaapi_available"] and config["prefer_vaapi"]:
            vaapi_device = os.environ.get("VAAPI_DEVICE", "/dev/dri/renderD128")
            env_libva = os.environ.get("LIBVA_DRIVER_NAME", "").strip()
            sess_key = (vaapi_device, env_libva, str(hw["vaapi_vendor"]))
            sess = _VAAPI_SESSION_STATE.setdefault(sess_key, {"driver_mode": "", "rc_mode": ""})

            if env_libva or hw["vaapi_vendor"] == "amd":
                vaapi_drivers = [""]
            elif sess["driver_mode"] == "i965":
                vaapi_drivers = ["i965"]
            else:
                vaapi_drivers = ["", "i965"]

            if decision.needs_tonemap:
                dec_modes = ["sw"]
                log_msg(
                    "INFO",
                    f"HDR stream ({probe.hdr_format}) requires CPU tone-mapping — running software decode + tone-map + GPU VAAPI encode for {rel_path}",
                )
            elif probe.v_codec in VAAPI_SW_DECODE_ONLY_CODECS:
                dec_modes = ["sw"]
                log_msg(
                    "INFO",
                    f"Codec {probe.v_codec} uses software decode — running software decode + GPU VAAPI scale/encode for {rel_path}",
                )
            else:
                dec_modes = ["hw", "sw"]

            stop_vaapi_tiers = False
            for drv in vaapi_drivers:
                if stop_vaapi_tiers or _STOP_EVENT.is_set():
                    break
                driver_label = drv or env_libva or "auto"
                driver_worked = False

                for dec_mode in dec_modes:
                    if stop_vaapi_tiers or _STOP_EVENT.is_set():
                        break
                    vaapi_out_args = list(common_out_args)
                    if dec_mode == "hw":
                        if decision.use_noautorotate or probe.rotation == 0:
                            vaapi_in_args = [
                                "-hwaccel",
                                "vaapi",
                                "-hwaccel_device",
                                vaapi_device,
                                "-hwaccel_output_format",
                                "vaapi",
                                *input_args,
                            ]
                            vaapi_vf = f"scale_vaapi=w={out_w}:h={out_h}:format=nv12:out_color_matrix=bt709:out_range=tv"
                            if decision.apply_fps_cap:
                                vaapi_out_args = ["-r", str(config["max_fps"]), *common_out_args]
                        else:
                            vaapi_in_args = [
                                "-hwaccel",
                                "vaapi",
                                "-hwaccel_device",
                                vaapi_device,
                                *input_args,
                            ]
                            vaapi_vf = (
                                f"{fps_vf_prefix}format=nv12,hwupload,"
                                f"scale_vaapi=w={out_w}:h={out_h}:format=nv12:out_color_matrix=bt709:out_range=tv"
                            )
                    else:
                        vaapi_in_args = ["-vaapi_device", vaapi_device, *input_args]
                        if decision.needs_tonemap:
                            vaapi_vf = f"{hdr_tonemap_vf},format=nv12,hwupload"
                        else:
                            vaapi_vf = (
                                f"{fps_vf_prefix}format=nv12,hwupload,"
                                f"scale_vaapi=w={out_w}:h={out_h}:format=nv12:out_color_matrix=bt709:out_range=tv"
                            )

                    log_msg(
                        "INFO",
                        f"Transcoding with h264_vaapi ({vaapi_device}, driver={driver_label}, decode={dec_mode}): "
                        f"{rel_path} -> {target_rel_path} ({out_w}x{out_h}, target {vaapi_avg_rate}, "
                        f"cap {max_rate} bps{fps_log_note})",
                    )
                    notify("processing", rel_path, "h264_vaapi")

                    # Sub-tier 1a: VAAPI VBR
                    if sess["rc_mode"] in ("", "VBR"):
                        vbr_args = [
                            "-nostdin",
                            "-y",
                            "-v",
                            "error",
                            *vaapi_in_args,
                            "-vf",
                            vaapi_vf,
                            "-c:v",
                            "h264_vaapi",
                            "-rc_mode",
                            "VBR",
                            "-b:v",
                            str(vaapi_avg_rate),
                            "-maxrate",
                            str(max_rate),
                            "-bufsize",
                            str(buf_size),
                            "-profile:v",
                            "high",
                            "-level:v",
                            "4.1",
                            *audio_args,
                            *vaapi_out_args,
                            tmp_out,
                        ]
                        rc_vbr = run_ffmpeg_with_stall_watchdog(
                            vbr_args,
                            driver_override=drv,
                            stall_secs=stall_secs,
                            ffmpeg_bin=ffmpeg_bin,
                        )
                        if rc_vbr == 0 and _file_is_nonempty(tmp_out):
                            transcode_ok = True
                            encoded_codec = "h264_vaapi"
                            sess["driver_mode"] = drv or "default"
                            sess["rc_mode"] = "VBR"
                            driver_worked = True
                            stop_vaapi_tiers = True
                            break
                        _safe_remove(tmp_out)
                        if dec_mode == "hw" and sess["rc_mode"] == "VBR":
                            log_msg(
                                "INFO",
                                f"Hardware decode not supported for {probe.v_codec} on {rel_path} "
                                f"(normal for formats like AV1/ProRes) — moving to next strategy: software decode + GPU VAAPI encode",
                            )
                            continue
                        log_msg(
                            "INFO",
                            f"VAAPI VBR unavailable on driver={driver_label} ({dec_mode}) for {rel_path} — "
                            f"moving to next strategy: guarded CQP (qp={config['vaapi_qp']})",
                        )

                    # Sub-tier 1b: Guarded CQP (verify bitrate ceiling; retry once at qp+4 up to 35 or fall back to CPU)
                    if not transcode_ok:
                        cqp_args = [
                            "-nostdin",
                            "-y",
                            "-v",
                            "error",
                            *vaapi_in_args,
                            "-vf",
                            vaapi_vf,
                            "-c:v",
                            "h264_vaapi",
                            "-rc_mode",
                            "CQP",
                            "-qp",
                            str(config["vaapi_qp"]),
                            "-profile:v",
                            "high",
                            "-level:v",
                            "4.1",
                            *audio_args,
                            *vaapi_out_args,
                            tmp_out,
                        ]
                        rc_cqp = run_ffmpeg_with_stall_watchdog(
                            cqp_args,
                            driver_override=drv,
                            stall_secs=stall_secs,
                            ffmpeg_bin=ffmpeg_bin,
                        )
                        if rc_cqp == 0 and _file_is_nonempty(tmp_out):
                            driver_worked = True
                            sess["driver_mode"] = drv or "default"
                            sess["rc_mode"] = "CQP"
                            cqp_br = _probe_video_bitrate(tmp_out, ffprobe_bin=ffprobe_bin)
                            cqp_limit = (max_rate * 115) // 100
                            if cqp_br > 0 and cqp_br > cqp_limit:
                                retry_qp = min(35, int(config["vaapi_qp"]) + 4)
                                if retry_qp > int(config["vaapi_qp"]):
                                    log_msg(
                                        "INFO",
                                        f"VAAPI CQP output ({cqp_br} bps) exceeded cap ({max_rate} bps) — "
                                        f"moving to next strategy: CQP at qp={retry_qp}",
                                    )
                                    _safe_remove(tmp_out)
                                    retry_args = [
                                        "-nostdin",
                                        "-y",
                                        "-v",
                                        "error",
                                        *vaapi_in_args,
                                        "-vf",
                                        vaapi_vf,
                                        "-c:v",
                                        "h264_vaapi",
                                        "-rc_mode",
                                        "CQP",
                                        "-qp",
                                        str(retry_qp),
                                        "-profile:v",
                                        "high",
                                        "-level:v",
                                        "4.1",
                                        *audio_args,
                                        *vaapi_out_args,
                                        tmp_out,
                                    ]
                                    rc_retry = run_ffmpeg_with_stall_watchdog(
                                        retry_args,
                                        driver_override=drv,
                                        stall_secs=stall_secs,
                                        ffmpeg_bin=ffmpeg_bin,
                                    )
                                    if rc_retry == 0 and _file_is_nonempty(tmp_out):
                                        cqp_br = _probe_video_bitrate(tmp_out, ffprobe_bin=ffprobe_bin)
                                        if cqp_br <= cqp_limit or cqp_br == 0:
                                            transcode_ok = True
                                            encoded_codec = "h264_vaapi"
                                            stop_vaapi_tiers = True
                                            break
                                        log_msg(
                                            "INFO",
                                            f"VAAPI CQP output ({cqp_br} bps) still above cap ({max_rate} bps) — "
                                            f"moving to next strategy: libx264 CPU encoder",
                                        )
                                        _safe_remove(tmp_out)
                                        stop_vaapi_tiers = True
                                        break
                                    log_msg(
                                        "INFO",
                                        f"VAAPI CQP retry did not complete for {rel_path} — "
                                        f"moving to next strategy: libx264 CPU encoder",
                                    )
                                    _safe_remove(tmp_out)
                                    stop_vaapi_tiers = True
                                    break
                                log_msg(
                                    "INFO",
                                    f"VAAPI CQP output ({cqp_br} bps) exceeded cap ({max_rate} bps) — "
                                    f"moving to next strategy: libx264 CPU encoder",
                                )
                                _safe_remove(tmp_out)
                                stop_vaapi_tiers = True
                                break

                            transcode_ok = True
                            encoded_codec = "h264_vaapi"
                            stop_vaapi_tiers = True
                            break

                        _safe_remove(tmp_out)
                        if dec_mode == "hw":
                            log_msg(
                                "INFO",
                                f"Hardware decode not supported for {probe.v_codec} on {rel_path} "
                                f"(normal for formats like AV1/ProRes) — moving to next strategy: software decode + GPU VAAPI encode",
                            )

                if driver_worked or stop_vaapi_tiers:
                    break

                sess["rc_mode"] = ""
                if not drv and not env_libva and hw["vaapi_vendor"] != "amd":
                    log_msg(
                        "INFO",
                        f"VAAPI driver={driver_label} unavailable for {rel_path} — moving to next strategy: LIBVA_DRIVER_NAME=i965",
                    )
                else:
                    log_msg(
                        "INFO",
                        f"VAAPI unavailable for {rel_path} (driver={driver_label}) — moving to next strategy: libx264 CPU encoder",
                    )

        # Tier 2: CPU libx264 fallback (constrained CRF capped by max_rate)
        if not transcode_ok and not _STOP_EVENT.is_set():
            if decision.needs_tonemap:
                cpu_vf = hdr_tonemap_vf
            else:
                cpu_vf = (
                    f"{fps_vf_prefix}scale={out_w}:{out_h}:out_color_matrix=bt709:out_range=tv,"
                    f"format=yuv420p,setparams=colorspace=bt709:color_primaries=bt709:color_trc=bt709:range=tv"
                )
            log_msg(
                "INFO",
                f"Transcoding with libx264 (CPU, preset={decision.cpu_preset}): {rel_path} -> {target_rel_path} "
                f"({out_w}x{out_h}, cap {max_rate} bps{fps_log_note})",
            )
            notify("processing", rel_path, "libx264")
            cpu_cmd = build_throttled_cmd(
                [
                    ffmpeg_bin,
                    "-nostdin",
                    "-y",
                    "-v",
                    "error",
                    *input_args,
                    "-vf",
                    cpu_vf,
                    "-c:v",
                    "libx264",
                    "-preset",
                    decision.cpu_preset,
                    "-crf",
                    str(config["crf"]),
                    "-maxrate",
                    str(max_rate),
                    "-bufsize",
                    str(buf_size),
                    "-profile:v",
                    "high",
                    "-level:v",
                    "4.1",
                    "-pix_fmt",
                    "yuv420p",
                    *audio_args,
                    *common_out_args,
                    tmp_out,
                ]
            )
            rc_cpu, _ = _run_managed_cmd(cpu_cmd)
            if rc_cpu == 0 and _file_is_nonempty(tmp_out):
                transcode_ok = True
                encoded_codec = "libx264"

        if not transcode_ok or not _file_is_nonempty(tmp_out):
            log_msg("ERROR", f"All transcode attempts failed for {filepath}")
            _safe_remove(tmp_out)
            notify("idle", "", "")
            raise TranscodeError(f"All transcode attempts failed for {filepath}")

        # Size Guard 1: never replace an already-compatible H.264 MP4 with a larger re-encoded file
        new_size = os.path.getsize(tmp_out)
        if decision.size_guard_keep_original_eligible and new_size >= current_size:
            log_msg(
                "INFO",
                f"Keeping already-compatible original ({target_rel_path}: transcoded {new_size} bytes >= original {current_size} bytes)",
            )
            _safe_remove(tmp_out)
            poster_rel = _ensure_poster(target_file, probe.duration, poster_path, config, uploads_dir, ffmpeg_bin=ffmpeg_bin)
            cur_mtime = int(os.path.getmtime(target_file))
            result = _build_job_result(
                target_rel_path,
                poster_rel,
                "fast_path",
                "h264",
                current_size,
                cur_mtime,
                probe.v_width,
                probe.v_height,
                probe.duration,
                current_size,
                target_rel_path,
                probe.v_codec,
            )
            notify("idle", "", "")
            return result

        # Size Guard 2: use lossless H.264 remux if re-encoding a compatible non-MP4 stream bloated the file
        if encoded_codec != "h264_copy" and decision.size_guard_remux_fallback_eligible and new_size >= current_size:
            _safe_remove(tmp_remux)
            remux_fallback_cmd = build_throttled_cmd(
                [
                    ffmpeg_bin,
                    "-nostdin",
                    "-y",
                    "-v",
                    "error",
                    "-protocol_whitelist",
                    "file,pipe",
                    "-i",
                    filepath,
                    "-map",
                    f"0:{probe.v_index}",
                    "-c:v",
                    "copy",
                    *audio_args,
                    "-dn",
                    "-sn",
                    "-map_metadata",
                    "-1",
                    "-metadata",
                    "comment=wp-optimized",
                    "-movflags",
                    "+faststart",
                    "-f",
                    "mp4",
                    tmp_remux,
                ]
            )
            rc_rf, _ = _run_managed_cmd(remux_fallback_cmd)
            if rc_rf == 0 and _file_is_nonempty(tmp_remux):
                remux_size = os.path.getsize(tmp_remux)
                if remux_size < new_size:
                    os.replace(tmp_remux, tmp_out)
                    new_size = remux_size
                    encoded_codec = "h264_copy"
                    log_msg(
                        "INFO",
                        f"Using lossless H.264 remux ({target_rel_path}: {remux_size} bytes vs larger re-encode)",
                    )
                else:
                    _safe_remove(tmp_remux)
            else:
                _safe_remove(tmp_remux)

        # Re-probe staged output and extract poster before atomic replacement
        final_w = decision.eff_w
        final_h = decision.eff_h
        final_dur = probe.duration
        try:
            final_probe = probe_video(tmp_out, ffprobe_bin=ffprobe_bin, ffmpeg_bin=ffmpeg_bin)
            if final_probe.has_video:
                final_w = final_probe.v_width or final_w
                final_h = final_probe.v_height or final_h
                final_dur = final_probe.duration or final_dur
        except ProbeError:
            pass

        poster_rel = ""
        if config["generate_poster"]:
            if extract_poster(tmp_out, final_dur, poster_path, config, ffmpeg_bin=ffmpeg_bin):
                poster_rel = get_rel_path(poster_path, uploads_dir)

        os.utime(tmp_out, None)
        new_size = os.path.getsize(tmp_out)
        new_mtime = int(os.path.getmtime(tmp_out))
        os.replace(tmp_out, target_file)

        result = _build_job_result(
            target_rel_path,
            poster_rel,
            "transcoded",
            encoded_codec,
            new_size,
            new_mtime,
            final_w,
            final_h,
            final_dur,
            current_size,
            rel_path,
            probe.v_codec,
        )
        notify("idle", "", "")
        return result
    finally:
        _safe_remove(tmp_out)
        _safe_remove(tmp_remux)


def _write_cli_status(
    status_file: str,
    state: str,
    current_file: str,
    current_codec: str,
    last_completed_file: str,
    last_completed_status: str,
    last_completed_at: int,
    last_error: str,
) -> None:
    hw = detect_hw_accel()
    payload = {
        "state": state,
        "current_file": current_file,
        "current_codec": current_codec,
        "vaapi_available": hw["vaapi_available"],
        "vaapi_vendor": hw["vaapi_vendor"],
        "nvenc_available": hw["nvenc_available"],
        "hw_accel_label": hw["hw_accel_label"],
        "vaapi_device": os.environ.get("VAAPI_DEVICE", "/dev/dri/renderD128"),
        "cpu_cores": os.environ.get("CPU_CORES", "") or "all",
        "started_at": 0,
        "updated_at": int(time.time()),
        "last_completed_file": last_completed_file,
        "last_completed_status": last_completed_status,
        "last_completed_at": last_completed_at,
        "last_error": last_error,
    }
    status_dir = os.path.dirname(status_file)
    if status_dir:
        os.makedirs(status_dir, exist_ok=True)
    tmp_status = f"{status_file}.svopt.tmp"
    try:
        with open(tmp_status, "w", encoding="utf-8") as fh:
            json.dump(payload, fh, separators=(",", ":"))
            fh.write("\n")
        os.replace(tmp_status, status_file)
    except OSError:
        _safe_remove(tmp_status)


def main(argv: Optional[Sequence[str]] = None) -> int:
    """CLI entry point supporting `--process-once [--force-sync] <filepath>`."""
    args = list(sys.argv[1:] if argv is None else argv)
    prog = sys.argv[0] if sys.argv else "transcoder.py"

    if not args or args[0] != "--process-once":
        log_msg("ERROR", f"Usage: {prog} --process-once [--force-sync] <filepath>")
        return 1

    target_arg = args[1] if len(args) >= 2 else ""
    if target_arg == "--force-sync":
        target_arg = args[2] if len(args) >= 3 else ""

    if not target_arg:
        log_msg("ERROR", f"Usage: {prog} --process-once [--force-sync] <filepath>")
        return 1

    uploads_dir = os.environ.get("UPLOADS_DIR", "/uploads")
    if uploads_dir != "/":
        uploads_dir = uploads_dir.rstrip("/")
    state_dir = os.environ.get("STATE_DIR", "/tmp/svopt-state")
    config_file = os.environ.get("CONFIG_FILE", os.path.join(state_dir, "config.json"))
    queue_file = os.environ.get("QUEUE_FILE", os.path.join(state_dir, "queue"))
    status_file = os.environ.get("STATUS_FILE", os.path.join(state_dir, "status.json"))

    os.makedirs(state_dir, exist_ok=True)

    raw_settings: Optional[Dict[str, Any]] = None
    if config_file and os.path.isfile(config_file):
        try:
            with open(config_file, "r", encoding="utf-8") as fh:
                parsed = json.load(fh)
            if isinstance(parsed, dict):
                raw_settings = parsed
            else:
                log_msg("WARN", f"Invalid JSON in {config_file}, using built-in defaults.")
        except (OSError, ValueError):
            log_msg("WARN", f"Invalid JSON in {config_file}, using built-in defaults.")

    cli_state: Dict[str, Any] = {
        "last_completed_file": "",
        "last_completed_status": "",
        "last_completed_at": 0,
        "last_error": "",
    }

    def on_status(state: str, current_file: str, current_codec: str) -> None:
        if state == "processing":
            _write_cli_status(
                status_file,
                state,
                current_file,
                current_codec,
                cli_state["last_completed_file"],
                cli_state["last_completed_status"],
                cli_state["last_completed_at"],
                cli_state["last_error"],
            )

    def _on_signal(_signum: int, _frame: Any) -> None:
        log_msg("INFO", "Received termination signal, cleaning up...")
        terminate_active_process()
        _write_cli_status(
            status_file,
            "stopped",
            "",
            "",
            cli_state["last_completed_file"],
            cli_state["last_completed_status"],
            cli_state["last_completed_at"],
            cli_state["last_error"],
        )
        sys.exit(0)

    signal.signal(signal.SIGTERM, _on_signal)
    signal.signal(signal.SIGINT, _on_signal)

    try:
        result = process_video(
            target_arg,
            raw_settings=raw_settings,
            uploads_dir=uploads_dir,
            state_dir=state_dir,
            status_callback=on_status,
        )
    except TranscodeError as exc:
        cli_state["last_error"] = str(exc)
        _write_cli_status(
            status_file,
            "idle",
            "",
            "",
            cli_state["last_completed_file"],
            cli_state["last_completed_status"],
            cli_state["last_completed_at"],
            cli_state["last_error"],
        )
        return 1

    if result is not None:
        queue_dir = os.path.dirname(queue_file)
        if queue_dir:
            os.makedirs(queue_dir, exist_ok=True)
        with open(queue_file, "a", encoding="utf-8") as qf:
            qf.write(json.dumps(result, separators=(",", ":")) + "\n")
        cli_state["last_completed_file"] = str(result.get("rel_path", ""))
        cli_state["last_completed_status"] = str(result.get("status", ""))
        cli_state["last_completed_at"] = int(time.time())
        cli_state["last_error"] = ""
        _write_cli_status(
            status_file,
            "idle",
            "",
            "",
            cli_state["last_completed_file"],
            cli_state["last_completed_status"],
            cli_state["last_completed_at"],
            cli_state["last_error"],
        )

    return 0


if __name__ == "__main__":
    sys.exit(main())
