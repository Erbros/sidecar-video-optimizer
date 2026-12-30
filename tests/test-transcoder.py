#!/usr/bin/env python3
"""Unit and real-ffprobe tests for docker/transcoder.py."""

import os
import shutil
import subprocess
import sys
import tempfile
import unittest

REPO_ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), ".."))
DOCKER_DIR = os.path.join(REPO_ROOT, "docker")
if DOCKER_DIR not in sys.path:
    sys.path.insert(0, DOCKER_DIR)

import transcoder  # noqa: E402


SAMPLE_CODECS_OUTPUT = """
Codecs:
 D..... = Decoding supported
 .E.... = Encoding supported
 ..V... = Video codec
 ..A... = Audio codec
 ..S... = Subtitle codec
 -------
 DEV.LS h264                 H.264 / AVC / MPEG-4 AVC / MPEG-4 part 10
 DEV.L. hevc                 H.265 / HEVC (High Efficiency Video Coding)
 D.V.L. vp9                  Google VP9
 D.V.L. av1                  Alliance for Open Media AV1
 .EV.L. enc_only_vid         Encode-only test video
 DEA.L. aac                  AAC (Advanced Audio Coding)
 DEA.L. ac3                  ATSC A/52A (AC-3)
 ..A.L. apac                 Apple Positional Audio Codec (undecodable)
 .EA.L. enc_only_aud         Encode-only test audio
 DES... mov_text             3GPP Timed Text subtitle
"""

SYNTHETIC_DECODERS = transcoder.parse_ffmpeg_decoders(SAMPLE_CODECS_OUTPUT)


def make_probe_dict(
    *,
    v_codec="h264",
    pix_fmt="yuv420p",
    width=1280,
    height=720,
    color_range="tv",
    color_space="bt709",
    color_primaries="bt709",
    color_transfer="bt709",
    v_codec_tag="",
    avg_frame_rate="30/1",
    r_frame_rate="30/1",
    v_bit_rate="1500000",
    fmt_bit_rate="1650000",
    duration="10.0",
    format_name="mov,mp4,m4a,3gp,3g2,mj2",
    major_brand="isom",
    comment="",
    rotation_tag=None,
    side_data_rotation=None,
    extra_side_data=None,
    audio_streams=None,
    extra_video_streams=None,
    include_video=True,
):
    streams = []
    next_idx = 0
    if extra_video_streams:
        for ev in extra_video_streams:
            entry = dict(ev)
            entry.setdefault("index", next_idx)
            streams.append(entry)
            next_idx += 1

    if include_video:
        v_stream = {
            "index": next_idx,
            "codec_type": "video",
            "codec_name": v_codec,
            "pix_fmt": pix_fmt,
            "width": width,
            "height": height,
            "color_range": color_range,
            "color_space": color_space,
            "color_primaries": color_primaries,
            "color_transfer": color_transfer,
            "avg_frame_rate": avg_frame_rate,
            "r_frame_rate": r_frame_rate,
            "disposition": {"attached_pic": 0},
        }
        if v_codec_tag:
            v_stream["codec_tag_string"] = v_codec_tag
        if v_bit_rate is not None:
            v_stream["bit_rate"] = str(v_bit_rate)
        if rotation_tag is not None:
            v_stream["tags"] = {"rotate": str(rotation_tag)}
        side_data_items = []
        if side_data_rotation is not None:
            side_data_items.append({"side_data_type": "Display Matrix", "rotation": side_data_rotation})
        if extra_side_data:
            side_data_items.extend(extra_side_data)
        if side_data_items:
            v_stream["side_data_list"] = side_data_items
        streams.append(v_stream)
        next_idx += 1

    if audio_streams is None:
        audio_streams = [
            {
                "codec_type": "audio",
                "codec_name": "aac",
                "codec_tag_string": "mp4a",
                "channels": 2,
                "sample_rate": "48000",
                "bit_rate": "128000",
            }
        ]

    for aud in audio_streams:
        entry = dict(aud)
        entry.setdefault("index", next_idx)
        entry.setdefault("codec_type", "audio")
        streams.append(entry)
        next_idx += 1

    fmt_tags = {}
    if major_brand:
        fmt_tags["major_brand"] = major_brand
    if comment:
        fmt_tags["comment"] = comment

    fmt = {
        "format_name": format_name,
        "duration": str(duration),
        "tags": fmt_tags,
    }
    if fmt_bit_rate is not None:
        fmt["bit_rate"] = str(fmt_bit_rate)

    return {"streams": streams, "format": fmt}


class ConfigAndPathTests(unittest.TestCase):
    def test_normalize_config_defaults_and_fallbacks(self):
        cfg = transcoder.normalize_config(None, enable_vaapi=False, allowed_extensions_env="")
        self.assertTrue(cfg["enabled"])
        self.assertEqual(cfg["max_width"], 1920)
        self.assertEqual(cfg["max_height"], 1080)
        self.assertEqual(cfg["max_bitrate"], 6_000_000)
        self.assertEqual(cfg["transcode_max_bitrate"], 6_000_000)
        self.assertEqual(cfg["crf"], 23)
        self.assertEqual(cfg["vaapi_qp"], 24)
        self.assertFalse(cfg["prefer_vaapi"])
        self.assertEqual(cfg["audio_bitrate"], "128k")
        self.assertEqual(cfg["max_fps"], 0)
        self.assertEqual(cfg["encode_preset"], "balanced")
        self.assertFalse(cfg["remove_audio"])
        self.assertIn("mp4", cfg["allowed_extensions"])
        self.assertTrue(cfg["generate_poster"])
        self.assertEqual(cfg["poster_position_percent"], 25)

    def test_transcode_max_bitrate_inherits_max_bitrate_when_omitted(self):
        cfg = transcoder.normalize_config({"max_bitrate": 3_500_000})
        self.assertEqual(cfg["max_bitrate"], 3_500_000)
        self.assertEqual(cfg["transcode_max_bitrate"], 3_500_000)

        cfg_sep = transcoder.normalize_config(
            {"max_bitrate": 6_000_000, "transcode_max_bitrate": 2_500_000}
        )
        self.assertEqual(cfg_sep["max_bitrate"], 6_000_000)
        self.assertEqual(cfg_sep["transcode_max_bitrate"], 2_500_000)

    def test_config_sanitization_extensions_fps_preset_and_booleans(self):
        cfg = transcoder.normalize_config(
            {
                "enabled": "false",
                "max_width": -10,
                "max_height": "bad",
                "crf": "0",
                "allowed_extensions": [" .MP4 ", "mov", "TS!", "mp4", "###"],
                "max_fps": 45,
                "encode_preset": "QUALITY",
                "remove_audio": "yes",
                "prefer_vaapi": "0",
                "generate_poster": False,
                "poster_position_percent": "40",
            },
            enable_vaapi=True,
        )
        self.assertFalse(cfg["enabled"])
        self.assertEqual(cfg["max_width"], 1920)
        self.assertEqual(cfg["max_height"], 1080)
        self.assertEqual(cfg["crf"], 0)
        self.assertEqual(cfg["allowed_extensions"], ("mp4", "mov", "ts"))
        self.assertEqual(cfg["max_fps"], 0)
        self.assertEqual(cfg["encode_preset"], "quality")
        self.assertTrue(cfg["remove_audio"])
        self.assertFalse(cfg["prefer_vaapi"])
        self.assertFalse(cfg["generate_poster"])
        self.assertEqual(cfg["poster_position_percent"], 40)

        for valid_fps in (0, 24, 30, 60):
            self.assertEqual(transcoder.normalize_config({"max_fps": valid_fps})["max_fps"], valid_fps)

    def test_ignored_files_supported_videos_and_rel_path(self):
        cfg = transcoder.normalize_config({"allowed_extensions": ["mp4", "mov"]})
        self.assertEqual(transcoder.get_rel_path("/uploads/2026/12/clip.mp4", "/uploads/"), "2026/12/clip.mp4")
        self.assertEqual(transcoder.get_rel_path("/other/clip.mp4", "/uploads"), "clip.mp4")

        self.assertTrue(transcoder.is_ignored_file("/tmp/state/video.mp4", state_dir="/tmp/state"))
        self.assertTrue(transcoder.is_ignored_file("/uploads/.svopt/staged.mp4"))
        self.assertTrue(transcoder.is_ignored_file("/uploads/.svopt-remote-tmp/job.mp4"))
        self.assertTrue(transcoder.is_ignored_file("/uploads/sidecar-video-optimizer/tmp.mp4"))
        self.assertTrue(transcoder.is_ignored_file("/uploads/2026/12/.hidden.mp4"))
        self.assertTrue(transcoder.is_ignored_file("/uploads/2026/12/clip.mp4.svopt.tmp"))
        self.assertTrue(transcoder.is_ignored_file("/uploads/2026/12/clip-poster.jpg"))

        self.assertTrue(transcoder.is_supported_video("/uploads/2026/12/CLIP.MOV", cfg))
        self.assertFalse(transcoder.is_supported_video("/uploads/2026/12/clip.ts", cfg))
        self.assertFalse(transcoder.is_supported_video("/uploads/2026/12/noext", cfg))


class DecoderAndMathTests(unittest.TestCase):
    def test_decoder_capability_parsing_and_filtering(self):
        vid_dec, aud_dec = SYNTHETIC_DECODERS
        self.assertIn("h264", vid_dec)
        self.assertIn("hevc", vid_dec)
        self.assertIn("vp9", vid_dec)
        self.assertNotIn("enc_only_vid", vid_dec)
        self.assertIn("aac", aud_dec)
        self.assertIn("ac3", aud_dec)
        self.assertNotIn("apac", aud_dec)
        self.assertNotIn("enc_only_aud", aud_dec)

        self.assertTrue(transcoder.ffmpeg_can_decode_video("H264", decoders=SYNTHETIC_DECODERS))
        self.assertFalse(transcoder.ffmpeg_can_decode_video("enc_only_vid", decoders=SYNTHETIC_DECODERS))
        self.assertFalse(transcoder.ffmpeg_can_decode_video("none", decoders=SYNTHETIC_DECODERS))
        self.assertFalse(transcoder.ffmpeg_can_decode_video("", decoders=SYNTHETIC_DECODERS))

        self.assertTrue(transcoder.ffmpeg_can_decode_audio("aac", decoders=SYNTHETIC_DECODERS))
        self.assertFalse(transcoder.ffmpeg_can_decode_audio("apac", decoders=SYNTHETIC_DECODERS))
        self.assertFalse(transcoder.ffmpeg_can_decode_audio("unknown", decoders=SYNTHETIC_DECODERS))

        # Empty decoder table fallback matches watch-videos.sh (still rejects none/unknown/empty)
        empty_dec = (frozenset(), frozenset())
        self.assertTrue(transcoder.ffmpeg_can_decode_audio("aac", decoders=empty_dec))
        self.assertFalse(transcoder.ffmpeg_can_decode_audio("none", decoders=empty_dec))

    def test_bitrate_parsing_and_cap_math(self):
        self.assertEqual(transcoder.parse_bitrate_bps("128k"), 128_000)
        self.assertEqual(transcoder.parse_bitrate_bps("6M"), 6_000_000)
        self.assertEqual(transcoder.parse_bitrate_bps("2500000"), 2_500_000)
        self.assertEqual(transcoder.parse_bitrate_bps("invalid"), 0)

        # Video stream bitrate takes precedence (exact cap, no extra slack)
        self.assertTrue(transcoder.bitrate_within_cap(6_000_000, 6_000_000, 9_000_000))
        self.assertFalse(transcoder.bitrate_within_cap(6_000_000, 6_000_001, 5_000_000))

        # Container format bitrate fallback allows audio bitrate + 32 kbps mux overhead
        self.assertTrue(transcoder.bitrate_within_cap(6_000_000, 0, 6_160_000, has_audio=True, a_bit_rate=128_000))
        self.assertFalse(transcoder.bitrate_within_cap(6_000_000, 0, 6_160_001, has_audio=True, a_bit_rate=128_000))
        # Silent clip gets only 32 kbps container allowance
        self.assertTrue(transcoder.bitrate_within_cap(6_000_000, 0, 6_032_000, has_audio=False, a_bit_rate=0))
        self.assertFalse(transcoder.bitrate_within_cap(6_000_000, 0, 6_032_001, has_audio=False, a_bit_rate=0))
        # Missing both bitrates returns False
        self.assertFalse(transcoder.bitrate_within_cap(6_000_000, 0, 0))

    def test_fps_rotation_dims_and_rate_control_math(self):
        self.assertEqual(transcoder.parse_frame_rate("30000/1001"), 29.97)
        self.assertEqual(transcoder.parse_frame_rate("0/0"), 0.0)
        self.assertEqual(
            transcoder.extract_stream_fps({"avg_frame_rate": "0/0", "r_frame_rate": "60/1"}),
            60.0,
        )
        self.assertTrue(transcoder.fps_within_cap(60.0, 0))
        self.assertTrue(transcoder.fps_within_cap(30.4, 30))
        self.assertFalse(transcoder.fps_within_cap(31.0, 30))

        self.assertEqual(transcoder.normalize_rotation("0"), 0)
        self.assertEqual(transcoder.normalize_rotation("90"), 90)
        self.assertEqual(transcoder.normalize_rotation(-90), 270)
        self.assertEqual(transcoder.normalize_rotation(-270), 90)
        self.assertEqual(transcoder.normalize_rotation("180"), 180)
        self.assertEqual(transcoder.normalize_rotation(-180), 180)
        self.assertEqual(transcoder.normalize_rotation("89.8"), 90)
        self.assertEqual(transcoder.normalize_rotation("45"), 0)
        self.assertEqual(transcoder.normalize_rotation("360"), 0)

        # Target dimensions (even rounding, aspect-ratio preserving downscale, tiny floor)
        self.assertEqual(transcoder.compute_target_dims(1920, 1080, 1920, 1080), (1920, 1080))
        self.assertEqual(transcoder.compute_target_dims(1281, 721, 1920, 1080), (1280, 720))
        self.assertEqual(transcoder.compute_target_dims(1200, 2200, 1080, 1920), (1046, 1920))
        self.assertEqual(transcoder.compute_target_dims(3840, 2160, 1920, 1080), (1920, 1080))
        self.assertEqual(transcoder.compute_target_dims(1, 1, 1920, 1080), (2, 2))

        # Rate control targets
        avg_1080, cap_1080, buf_1080 = transcoder.compute_rate_control_targets(6_000_000, 1920, 1080, 12_000_000)
        self.assertEqual((avg_1080, cap_1080, buf_1080), (4_500_000, 6_000_000, 12_000_000))

        # Low-res 320x240 scales VBR average gently via sqrt(px / 2073600)
        avg_low, cap_low, _ = transcoder.compute_rate_control_targets(6_000_000, 320, 240, 8_000_000)
        self.assertEqual(cap_low, 6_000_000)
        self.assertGreaterEqual(avg_low, 500_000)
        self.assertLessEqual(avg_low, 1_200_000)

        # Low source bitrate caps target, but never below 500 kbps floor
        avg_floor, _, _ = transcoder.compute_rate_control_targets(6_000_000, 1280, 720, 250_000)
        self.assertEqual(avg_floor, 500_000)

        # Compact non-H.264 sources (VP9/AV1/HEVC) cap max_rate at 1.4x source (with 800k floor, never above user ceiling)
        avg_vp9, cap_vp9, buf_vp9 = transcoder.compute_rate_control_targets(
            6_000_000, 1920, 1080, 1_200_000, source_codec="vp9"
        )
        self.assertEqual((avg_vp9, cap_vp9, buf_vp9), (1_260_000, 1_680_000, 3_360_000))

        # 720p 1.0 Mbps VP9 is not double-discounted by sub-1080p scaling
        avg_720_vp9, cap_720_vp9, _ = transcoder.compute_rate_control_targets(
            6_000_000, 1280, 720, 1_000_000, source_codec="vp9"
        )
        self.assertEqual((avg_720_vp9, cap_720_vp9), (1_050_000, 1_400_000))

        # Ultra-low 200 kbps AV1 respects 800 kbps max_rate floor
        avg_av1_lo, cap_av1_lo, _ = transcoder.compute_rate_control_targets(
            6_000_000, 1280, 720, 200_000, source_codec="av1"
        )
        self.assertEqual((avg_av1_lo, cap_av1_lo), (600_000, 800_000))

        # High-bitrate 10 Mbps HEVC never exceeds user ceiling
        avg_hevc_hi, cap_hevc_hi, _ = transcoder.compute_rate_control_targets(
            6_000_000, 1920, 1080, 10_000_000, source_codec="hevc"
        )
        self.assertEqual((avg_hevc_hi, cap_hevc_hi), (4_500_000, 6_000_000))

        # H.264 keeps user max_rate unchanged (so H.264 size guard still governs)
        avg_h264, cap_h264, _ = transcoder.compute_rate_control_targets(
            6_000_000, 1280, 720, 1_000_000, source_codec="h264"
        )
        self.assertEqual((avg_h264, cap_h264), (1_000_000, 6_000_000))


class DecisionEngineUnitTests(unittest.TestCase):
    def setUp(self):
        self.cfg = transcoder.normalize_config({})

    def _decide(self, probe_dict, filepath="/uploads/2026/12/clip.mp4", cfg=None, existing_target_dict=None):
        active_cfg = cfg if cfg is not None else self.cfg
        probe = transcoder.parse_probe_data(probe_dict, filepath, decoders=SYNTHETIC_DECODERS)
        existing_probe = None
        if existing_target_dict is not None:
            stem = os.path.splitext(filepath)[0]
            existing_probe = transcoder.parse_probe_data(
                existing_target_dict, f"{stem}.mp4", decoders=SYNTHETIC_DECODERS
            )
        return transcoder.evaluate_transcode_decision(
            probe, active_cfg, uploads_dir="/uploads", existing_target_probe=existing_probe
        )

    def test_compliant_mp4_variants_fast_path(self):
        # 48 kHz stereo AAC
        d1 = self._decide(make_probe_dict())
        self.assertEqual(d1.action, "fast_path")
        self.assertEqual(d1.reason, "compliant")

        # 44.1 kHz mono AAC (YouTube / screen recording)
        d2 = self._decide(
            make_probe_dict(
                audio_streams=[
                    {"codec_name": "aac", "channels": 1, "sample_rate": "44100", "bit_rate": "96000"}
                ]
            )
        )
        self.assertEqual(d2.action, "fast_path")

        # Silent MP4
        d3 = self._decide(make_probe_dict(audio_streams=[]))
        self.assertEqual(d3.action, "fast_path")
        self.assertFalse(d3.probe.has_audio)

    def test_non_compliant_video_triggers_transcode(self):
        cases = [
            ("hevc", dict(v_codec="hevc")),
            ("10bit", dict(pix_fmt="yuv420p10le")),
            ("pc_range", dict(pix_fmt="yuvj420p", color_range="pc")),
            ("jpeg_range", dict(color_range="jpeg")),
            ("rotated", dict(side_data_rotation=-90)),
            ("odd_dims", dict(width=1281, height=720)),
            ("over_res", dict(width=3840, height=2160)),
            ("over_bitrate", dict(v_bit_rate="8000000")),
        ]
        for label, overrides in cases:
            with self.subTest(case=label):
                dec = self._decide(make_probe_dict(**overrides))
                self.assertEqual(dec.action, "transcode")
                if label == "over_bitrate":
                    self.assertTrue(dec.size_guard_keep_original_eligible)
                    self.assertFalse(dec.size_guard_remux_fallback_eligible)
                else:
                    self.assertFalse(dec.size_guard_keep_original_eligible)

    def test_rpreplay_quirk_preserves_landscape_and_forces_transcode(self):
        dec = self._decide(
            make_probe_dict(width=1280, height=720, rotation_tag="90"),
            filepath="/uploads/2026/12/RPReplay_Final123.mp4",
        )
        self.assertTrue(dec.use_noautorotate)
        self.assertEqual((dec.eff_w, dec.eff_h), (1280, 720))
        self.assertEqual((dec.out_w, dec.out_h), (1280, 720))
        self.assertEqual(dec.action, "transcode")

        # Non-RPReplay rotated 2200x1200 becomes portrait 1046x1920
        dec_portrait = self._decide(
            make_probe_dict(width=2200, height=1200, side_data_rotation=90),
            filepath="/uploads/2026/12/IMG_1001.mp4",
        )
        self.assertFalse(dec_portrait.use_noautorotate)
        self.assertEqual((dec_portrait.eff_w, dec_portrait.eff_h), (1200, 2200))
        self.assertEqual((dec_portrait.out_w, dec_portrait.out_h), (1046, 1920))

    def test_lossless_h264_remux_triggers_and_reasons(self):
        # 1. .mov with qt brand & compatible H.264 stream
        dec_mov = self._decide(
            make_probe_dict(major_brand="qt"),
            filepath="/uploads/2026/12/clip.mov",
        )
        self.assertEqual(dec_mov.action, "remux")
        self.assertEqual(dec_mov.target_rel_path, "2026/12/clip.mp4")
        self.assertEqual(dec_mov.remux_reasons_str, "ext:mov,brand:qt")
        self.assertTrue(dec_mov.size_guard_remux_fallback_eligible)

        # 2. Non-AAC audio (ac3)
        dec_ac3 = self._decide(
            make_probe_dict(
                audio_streams=[
                    {"codec_name": "ac3", "channels": 2, "sample_rate": "48000", "bit_rate": "192000"}
                ]
            )
        )
        self.assertEqual(dec_ac3.action, "remux")
        self.assertEqual(dec_ac3.remux_reasons_str, "audio:ac3/2ch/48000Hz")

        # 3. 5.1 surround AAC
        dec_51 = self._decide(
            make_probe_dict(
                audio_streams=[
                    {"codec_name": "aac", "channels": 6, "sample_rate": "48000", "bit_rate": "384000"}
                ]
            )
        )
        self.assertEqual(dec_51.action, "remux")
        self.assertEqual(dec_51.remux_reasons_str, "audio:aac/6ch/48000Hz")

        # 4. Apple Spatial Audio apac alongside valid AAC
        dec_apac = self._decide(
            make_probe_dict(
                audio_streams=[
                    {"index": 1, "codec_name": "none", "codec_tag_string": "apac"},
                    {"index": 2, "codec_name": "aac", "codec_tag_string": "mp4a", "channels": 2, "sample_rate": "48000", "bit_rate": "128000"},
                ]
            )
        )
        self.assertEqual(dec_apac.action, "remux")
        self.assertTrue(dec_apac.probe.has_audio)
        self.assertEqual(dec_apac.probe.a_index, 2)
        self.assertEqual(dec_apac.remux_reasons_str, "unsupported_audio:#0:1[none/apac]")
        skip_log = dec_apac.probe.audio_skip_log_message("2026/12/clip.mp4")
        assert skip_log is not None
        level, msg = skip_log
        self.assertEqual(level, "INFO")
        self.assertIn("#0:1[none/apac]", msg)
        self.assertIn("#0:2 (codec=aac)", msg)

        # 5. Only undecodable apac audio + compliant H.264 -> remux stripping audio
        dec_apac_only = self._decide(
            make_probe_dict(
                audio_streams=[{"index": 1, "codec_name": "none", "codec_tag_string": "apac"}]
            )
        )
        self.assertEqual(dec_apac_only.action, "remux")
        self.assertFalse(dec_apac_only.probe.has_audio)
        self.assertTrue(dec_apac_only.probe.any_audio)
        skip_log_only = dec_apac_only.probe.audio_skip_log_message("2026/12/clip.mp4")
        assert skip_log_only is not None
        level_only, msg_only = skip_log_only
        self.assertEqual(level_only, "WARN")
        self.assertIn("transcoding video without audio", msg_only)

        # 6. remove_audio=True on compliant H.264 MP4 with audio -> lossless remux
        cfg_strip = transcoder.normalize_config({"remove_audio": True})
        dec_strip = self._decide(make_probe_dict(), cfg=cfg_strip)
        self.assertEqual(dec_strip.action, "remux")
        self.assertEqual(dec_strip.remux_reasons_str, "remove_audio")

        # 7. .mov with compatible video stream exceeding max_bitrate -> transcode with remux size-guard flag
        cfg_tight = transcoder.normalize_config({"max_bitrate": 500_000, "transcode_max_bitrate": 6_000_000})
        dec_j2 = self._decide(make_probe_dict(major_brand="qt", v_bit_rate="800000"), filepath="/uploads/2026/12/j2.mov", cfg=cfg_tight)
        self.assertEqual(dec_j2.action, "transcode")
        self.assertTrue(dec_j2.size_guard_remux_fallback_eligible)
        self.assertFalse(dec_j2.size_guard_keep_original_eligible)

    def test_attached_pic_skipped_and_audio_only_returns_skip_no_video(self):
        # Attached cover art at index 0 should be skipped in favor of real h264 stream at index 1
        probe_dict = make_probe_dict(
            extra_video_streams=[
                {
                    "index": 0,
                    "codec_type": "video",
                    "codec_name": "mjpeg",
                    "width": 300,
                    "height": 300,
                    "disposition": {"attached_pic": 1},
                }
            ]
        )
        dec = self._decide(probe_dict)
        self.assertEqual(dec.action, "fast_path")
        self.assertEqual(dec.probe.v_index, 1)
        self.assertEqual(dec.probe.v_codec, "h264")

        # No decodable video stream
        dec_none = self._decide(make_probe_dict(include_video=False))
        self.assertEqual(dec_none.action, "skip_no_video")
        self.assertFalse(dec_none.probe.has_video)

    def test_wp_optimized_recheck_and_existing_target_mp4_sync(self):
        # 1. wp-optimized MP4 stays fast_path when <= max_bitrate even if transcode_max_bitrate is lower
        cfg_split = transcoder.normalize_config({"max_bitrate": 6_000_000, "transcode_max_bitrate": 2_000_000})
        dec_keep = self._decide(make_probe_dict(v_bit_rate="3700000", comment="wp-optimized"), cfg=cfg_split)
        self.assertEqual(dec_keep.action, "fast_path")
        self.assertEqual(dec_keep.reason, "wp_optimized")

        # 2. Lowering max_bitrate below exact video bitrate forces re-transcode
        cfg_low_fp = transcoder.normalize_config({"max_bitrate": 3_500_000, "transcode_max_bitrate": 2_000_000})
        dec_reopt = self._decide(make_probe_dict(v_bit_rate="3700000", comment="wp-optimized"), cfg=cfg_low_fp)
        self.assertEqual(dec_reopt.action, "transcode")
        self.assertEqual(dec_reopt.reason, "reoptimize_wp_optimized")

        # 3. Enabling max_fps=30 forces re-transcode on wp-optimized 60 fps clip
        cfg_30fps = transcoder.normalize_config({"max_fps": 30})
        dec_fps = self._decide(make_probe_dict(avg_frame_rate="60/1", comment="wp-optimized"), cfg=cfg_30fps)
        self.assertEqual(dec_fps.action, "transcode")
        self.assertTrue(dec_fps.apply_fps_cap)

        # 4. Enabling remove_audio forces re-optimization (lossless remux) on wp-optimized MP4 with audio
        cfg_mute = transcoder.normalize_config({"remove_audio": True})
        dec_mute = self._decide(make_probe_dict(comment="wp-optimized"), cfg=cfg_mute)
        self.assertEqual(dec_mute.action, "remux")
        self.assertEqual(dec_mute.remux_reasons_str, "remove_audio")

        # 5. Pre-existing .mov with already wp-optimized sibling .mp4 within limits -> sync_existing_target
        dec_sync = self._decide(
            make_probe_dict(v_codec="hevc", major_brand="qt"),
            filepath="/uploads/2026/12/legacy.mov",
            existing_target_dict=make_probe_dict(v_bit_rate="1800000", comment="wp-optimized"),
        )
        self.assertEqual(dec_sync.action, "sync_existing_target")
        self.assertEqual(dec_sync.reason, "existing_target_mp4")
        self.assertEqual(dec_sync.target_rel_path, "2026/12/legacy.mp4")

        # 6. Pre-existing .mov whose sibling .mp4 exceeds lowered max_width -> must re-transcode
        cfg_small = transcoder.normalize_config({"max_width": 640, "max_height": 360})
        dec_resync = self._decide(
            make_probe_dict(v_codec="hevc", major_brand="qt"),
            filepath="/uploads/2026/12/legacy.mov",
            cfg=cfg_small,
            existing_target_dict=make_probe_dict(width=1280, height=720, comment="wp-optimized"),
        )
        self.assertEqual(dec_resync.action, "transcode")

    def test_hdr_and_high_bit_depth_classification_and_decision(self):
        # High-bit-depth pixel format detection
        for fmt_8bit in ("yuv420p", "yuvj420p", "nv12", "nv21", "nv16", "yuv422p", "yuv444p", "rgb24", ""):
            self.assertFalse(transcoder.is_high_bit_depth_pix_fmt(fmt_8bit), fmt_8bit)
        for fmt_hi in ("yuv420p10le", "yuv422p10be", "p010le", "yuv420p12le", "gbrp10le", "gbrpf32le", "v210"):
            self.assertTrue(transcoder.is_high_bit_depth_pix_fmt(fmt_hi), fmt_hi)

        # 1. Standard 8-bit BT.709 SDR and untagged SDR stay on zero-overhead SDR path
        dec_sdr = self._decide(make_probe_dict())
        self.assertFalse(dec_sdr.probe.is_high_bit_depth)
        self.assertFalse(dec_sdr.probe.is_hdr)
        self.assertEqual(dec_sdr.probe.hdr_format, "")
        self.assertFalse(dec_sdr.needs_tonemap)
        self.assertEqual(dec_sdr.action, "fast_path")

        dec_untagged = self._decide(make_probe_dict(color_space="", color_primaries="", color_transfer=""))
        self.assertFalse(dec_untagged.probe.is_hdr)
        self.assertFalse(dec_untagged.needs_tonemap)
        self.assertEqual(dec_untagged.action, "fast_path")

        # 2. 10-bit BT.709 SDR is high-bit-depth, NOT HDR (must skip HDR tone-mapping)
        dec_10bit_sdr = self._decide(
            make_probe_dict(v_codec="hevc", pix_fmt="yuv420p10le", color_space="bt709", color_primaries="bt709", color_transfer="bt709")
        )
        self.assertTrue(dec_10bit_sdr.probe.is_high_bit_depth)
        self.assertFalse(dec_10bit_sdr.probe.is_hdr)
        self.assertFalse(dec_10bit_sdr.needs_tonemap)
        self.assertEqual(dec_10bit_sdr.action, "transcode")

        # 3. 10-bit HLG (arib-std-b67 / bt2020nc)
        dec_hlg = self._decide(
            make_probe_dict(
                v_codec="hevc",
                pix_fmt="yuv420p10le",
                color_space="bt2020nc",
                color_primaries="bt2020",
                color_transfer="arib-std-b67",
            ),
            filepath="/uploads/2026/12/IMG_HDR_HLG.mov",
        )
        self.assertTrue(dec_hlg.probe.is_high_bit_depth)
        self.assertTrue(dec_hlg.probe.is_hdr)
        self.assertFalse(dec_hlg.probe.has_dovi)
        self.assertEqual(dec_hlg.probe.hdr_format, "hlg")
        self.assertTrue(dec_hlg.needs_tonemap)
        self.assertEqual(dec_hlg.action, "transcode")

        # 4. iPhone Dolby Vision Profile 8.4 (HLG base layer + DOVI configuration record)
        dec_dovi_hlg = self._decide(
            make_probe_dict(
                v_codec="hevc",
                v_codec_tag="hvc1",
                pix_fmt="yuv420p10le",
                color_space="bt2020nc",
                color_primaries="bt2020",
                color_transfer="arib-std-b67",
                extra_side_data=[{"side_data_type": "DOVI configuration record", "dv_profile": 8}],
            ),
            filepath="/uploads/2026/12/IMG_DOVI_84.mov",
        )
        self.assertTrue(dec_dovi_hlg.probe.is_hdr)
        self.assertTrue(dec_dovi_hlg.probe.has_dovi)
        self.assertEqual(dec_dovi_hlg.probe.hdr_format, "dovi_hlg")
        self.assertTrue(dec_dovi_hlg.needs_tonemap)

        # 5. 10-bit PQ / HDR10 (smpte2084)
        dec_pq = self._decide(
            make_probe_dict(
                v_codec="hevc",
                pix_fmt="yuv420p10le",
                color_space="bt2020nc",
                color_primaries="bt2020",
                color_transfer="smpte2084",
            )
        )
        self.assertTrue(dec_pq.probe.is_high_bit_depth)
        self.assertTrue(dec_pq.probe.is_hdr)
        self.assertEqual(dec_pq.probe.hdr_format, "pq")
        self.assertTrue(dec_pq.needs_tonemap)

        # 6. Dolby Vision Profile 5 (dvh1 codec tag with unspecified transfer)
        dec_dovi5 = self._decide(
            make_probe_dict(
                v_codec="hevc",
                v_codec_tag="dvh1",
                pix_fmt="yuv420p10le",
                color_space="",
                color_primaries="",
                color_transfer="",
            )
        )
        self.assertTrue(dec_dovi5.probe.is_hdr)
        self.assertTrue(dec_dovi5.probe.has_dovi)
        self.assertEqual(dec_dovi5.probe.hdr_format, "dovi")
        self.assertTrue(dec_dovi5.needs_tonemap)

        # 7. 8-bit H.264 MP4 carrying HDR transfer must NOT fast-path or h264_copy remux
        dec_8bit_hdr = self._decide(
            make_probe_dict(
                v_codec="h264",
                pix_fmt="yuv420p",
                color_space="bt2020nc",
                color_primaries="bt2020",
                color_transfer="smpte2084",
            )
        )
        self.assertTrue(dec_8bit_hdr.probe.is_hdr)
        self.assertFalse(dec_8bit_hdr.video_stream_compatible)
        self.assertTrue(dec_8bit_hdr.needs_tonemap)
        self.assertEqual(dec_8bit_hdr.action, "transcode")

    def test_hdr_tonemap_filter_builder_zscale_and_colorspace_fallback(self):
        zscale_filters = frozenset(("zscale", "tonemap", "colorspace"))
        fallback_filters = frozenset(("tonemap", "colorspace"))

        # 1. 4K HLG -> 1080p BT.709 with zscale + tonemap=hable:desat=0
        cfg_30fps = transcoder.normalize_config({"max_fps": 30})
        dec_hlg = self._decide(
            make_probe_dict(
                v_codec="hevc",
                pix_fmt="yuv420p10le",
                width=3840,
                height=2160,
                avg_frame_rate="60/1",
                color_space="bt2020nc",
                color_primaries="bt2020",
                color_transfer="arib-std-b67",
            ),
            cfg=cfg_30fps,
        )
        vf_zscale = transcoder.build_hdr_tonemap_vf(dec_hlg, cfg_30fps, available_filters=zscale_filters)
        self.assertTrue(vf_zscale.startswith("fps=30,setparams=colorspace=bt2020nc:color_primaries=bt2020:color_trc=arib-std-b67:range=tv,"))
        self.assertIn(
            "zscale=w=1920:h=1080:t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv,format=yuv420p",
            vf_zscale,
        )

        # 2. Dolby Vision Profile 5 with missing VUI tags gets safe bt2020nc/bt2020/smpte2084 defaults
        dec_dovi = self._decide(
            make_probe_dict(
                v_codec="hevc",
                v_codec_tag="dvh1",
                pix_fmt="yuv420p10le",
                color_space="",
                color_primaries="",
                color_transfer="",
            )
        )
        vf_dovi = transcoder.build_hdr_tonemap_vf(dec_dovi, self.cfg, available_filters=zscale_filters)
        self.assertIn("setparams=colorspace=bt2020nc:color_primaries=bt2020:color_trc=smpte2084:range=tv", vf_dovi)

        # 3. Fallback when zscale is absent from host ffmpeg (uses colorspace + tonemap=hable:desat=0)
        vf_fallback = transcoder.build_hdr_tonemap_vf(dec_hlg, cfg_30fps, available_filters=fallback_filters)
        self.assertNotIn("zscale=", vf_fallback)
        self.assertIn("colorspace=all=bt709:trc=linear:", vf_fallback)
        self.assertIn("tonemap=hable:desat=0", vf_fallback)
        self.assertIn("format=yuv420p", vf_fallback)

    def test_compact_non_h264_webm_container_bitrate_cap(self):
        # WebM VP9 clip with omitted per-stream v_bit_rate and 128k Opus audio -> estimates 1.2 Mbps video -> 1.68 Mbps cap
        dec_webm = self._decide(
            make_probe_dict(
                v_codec="vp9",
                width=1920,
                height=1080,
                v_bit_rate=None,
                fmt_bit_rate="1328000",
                format_name="matroska,webm",
                major_brand="",
                audio_streams=[
                    {"codec_name": "aac", "channels": 2, "sample_rate": "48000", "bit_rate": "128000"}
                ],
            ),
            filepath="/uploads/2026/12/screen_rec.webm",
        )
        self.assertEqual(dec_webm.action, "transcode")
        self.assertEqual(dec_webm.max_rate, 1_680_000)
        self.assertEqual(dec_webm.vaapi_avg_rate, 1_260_000)
        self.assertEqual(dec_webm.buf_size, 3_360_000)

        # Compact AV1 clip in MP4 caps max_rate to 1.4x source bitrate
        dec_av1 = self._decide(
            make_probe_dict(v_codec="av1", width=1920, height=1080, v_bit_rate="1000000", fmt_bit_rate="1150000")
        )
        self.assertEqual(dec_av1.action, "transcode")
        self.assertEqual(dec_av1.max_rate, 1_400_000)
        self.assertEqual(dec_av1.vaapi_avg_rate, 1_050_000)


class RealFFprobeIntegrationTests(unittest.TestCase):
    def setUp(self):
        self.tmpdir = tempfile.mkdtemp(prefix="svopt-transcoder-test-")
        self.uploads = os.path.join(self.tmpdir, "uploads")
        os.makedirs(os.path.join(self.uploads, "2026", "12"), exist_ok=True)
        transcoder.clear_capability_caches()

    def tearDown(self):
        shutil.rmtree(self.tmpdir, ignore_errors=True)

    @staticmethod
    def _patch_first_aac_to_apac(filepath):
        with open(filepath, "rb") as fh:
            data = bytearray(fh.read())
        idx = data.find(b"mp4a")
        assert idx > 0
        data[idx : idx + 4] = b"apac"
        esds = data.find(b"esds", idx, idx + 200)
        assert esds > 0
        data[esds : esds + 4] = b"apca"
        with open(filepath, "wb") as fh:
            fh.write(data)

    def test_real_compliant_mp4_and_mov_remux(self):
        mp4_path = os.path.join(self.uploads, "2026", "12", "compliant_44k.mp4")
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
                "testsrc2=size=640x360:rate=24:duration=2",
                "-f",
                "lavfi",
                "-i",
                "sine=frequency=440:sample_rate=44100:duration=2",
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
                "44100",
                "-b:a",
                "128k",
                "-f",
                "mp4",
                mp4_path,
            ],
            check=True,
        )
        dec_mp4 = transcoder.probe_and_decide(mp4_path, uploads_dir=self.uploads)
        self.assertEqual(dec_mp4.action, "fast_path")
        self.assertEqual(dec_mp4.rel_path, "2026/12/compliant_44k.mp4")
        self.assertEqual(dec_mp4.probe.v_codec, "h264")
        self.assertEqual(dec_mp4.probe.a_codec, "aac")
        self.assertEqual(dec_mp4.probe.a_sample_rate, 44100)

        mov_path = os.path.join(self.uploads, "2026", "12", "camera.mov")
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
                "testsrc2=size=640x360:rate=24:duration=2",
                "-f",
                "lavfi",
                "-i",
                "sine=frequency=440:sample_rate=44100:duration=2",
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
                "1",
                "-ar",
                "44100",
                "-b:a",
                "96k",
                "-f",
                "mov",
                mov_path,
            ],
            check=True,
        )
        dec_mov = transcoder.probe_and_decide(mov_path, uploads_dir=self.uploads)
        self.assertEqual(dec_mov.action, "remux")
        self.assertEqual(dec_mov.target_rel_path, "2026/12/camera.mp4")
        self.assertIn("ext:mov", dec_mov.remux_reasons)
        self.assertIn("brand:qt", dec_mov.remux_reasons)

    def test_real_iphone_apac_track_filtering_remux_and_transcode(self):
        # Compliant video + apac (#0:1) + valid AAC (#0:2) -> lossless remux selecting #0:2
        apac_remux_path = os.path.join(self.uploads, "2026", "12", "iphone_apac_remux.mp4")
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
                "testsrc2=size=640x360:rate=24:duration=2",
                "-f",
                "lavfi",
                "-i",
                "sine=frequency=440:sample_rate=48000:duration=2",
                "-f",
                "lavfi",
                "-i",
                "sine=frequency=880:sample_rate=48000:duration=2",
                "-map",
                "0:v:0",
                "-map",
                "1:a:0",
                "-map",
                "2:a:0",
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
                apac_remux_path,
            ],
            check=True,
        )
        self._patch_first_aac_to_apac(apac_remux_path)

        dec_remux = transcoder.probe_and_decide(apac_remux_path, uploads_dir=self.uploads)
        self.assertEqual(dec_remux.action, "remux")
        self.assertTrue(dec_remux.probe.has_audio)
        self.assertEqual(dec_remux.probe.a_index, 2)
        self.assertEqual(dec_remux.probe.a_codec, "aac")
        self.assertEqual(dec_remux.probe.skipped_audio_count, 1)
        self.assertEqual(dec_remux.probe.skipped_audio[0].index, "1")
        self.assertEqual(dec_remux.probe.skipped_audio[0].tag, "apac")
        self.assertTrue(dec_remux.probe.skipped_audio[0].label.startswith("#0:1["))
        self.assertTrue(dec_remux.probe.skipped_audio[0].label.endswith("/apac]"))
        self.assertIn(f"unsupported_audio:{dec_remux.probe.skipped_audio[0].label}", dec_remux.remux_reasons)

        # Full-range yuvj420p video + apac (#0:1) + valid AAC (#0:2) -> transcode selecting #0:2
        apac_trans_path = os.path.join(self.uploads, "2026", "12", "iphone_apac_trans.mp4")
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
                "testsrc2=size=640x360:rate=24:duration=2",
                "-f",
                "lavfi",
                "-i",
                "sine=frequency=440:sample_rate=48000:duration=2",
                "-f",
                "lavfi",
                "-i",
                "sine=frequency=880:sample_rate=48000:duration=2",
                "-map",
                "0:v:0",
                "-map",
                "1:a:0",
                "-map",
                "2:a:0",
                "-c:v",
                "libx264",
                "-pix_fmt",
                "yuvj420p",
                "-color_range",
                "pc",
                "-c:a",
                "aac",
                "-ac",
                "2",
                "-ar",
                "48000",
                "-f",
                "mp4",
                apac_trans_path,
            ],
            check=True,
        )
        self._patch_first_aac_to_apac(apac_trans_path)

        dec_trans = transcoder.probe_and_decide(apac_trans_path, uploads_dir=self.uploads)
        self.assertEqual(dec_trans.action, "transcode")
        self.assertTrue(dec_trans.probe.has_audio)
        self.assertEqual(dec_trans.probe.a_index, 2)
        self.assertEqual(dec_trans.probe.skipped_audio[0].index, "1")
        self.assertEqual(dec_trans.probe.skipped_audio[0].tag, "apac")
        self.assertTrue(dec_trans.probe.skipped_audio[0].label.endswith("/apac]"))

    def test_protocol_whitelist_blocks_disguised_hls_playlist(self):
        evil_path = os.path.join(self.uploads, "2026", "12", "evil_playlist.mp4")
        with open(evil_path, "w", encoding="utf-8") as fh:
            fh.write(
                "#EXTM3U\n"
                "#EXT-X-VERSION:3\n"
                "#EXT-X-TARGETDURATION:10\n"
                "#EXTINF:10.0,\n"
                "http://127.0.0.1:9/ssrf-test.ts\n"
                "#EXTINF:10.0,\n"
                "file:///etc/passwd\n"
                "#EXT-X-ENDLIST\n"
            )
        with self.assertRaises(transcoder.ProbeError):
            transcoder.probe_video(evil_path)

    def test_real_sdr_vs_10bit_hlg_and_pq_probing(self):
        # 1. Standard 8-bit BT.709 SDR clip -> skips HDR tone-mapping and fast-paths
        sdr_path = os.path.join(self.uploads, "2026", "12", "synth_sdr.mp4")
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
                "testsrc2=size=640x360:rate=24:duration=1",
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
                "-an",
                "-f",
                "mp4",
                sdr_path,
            ],
            check=True,
        )
        dec_sdr = transcoder.probe_and_decide(sdr_path, uploads_dir=self.uploads)
        self.assertFalse(dec_sdr.probe.is_hdr)
        self.assertFalse(dec_sdr.probe.is_high_bit_depth)
        self.assertEqual(dec_sdr.probe.hdr_format, "")
        self.assertFalse(dec_sdr.needs_tonemap)
        self.assertEqual(dec_sdr.action, "fast_path")

        # 2. Synthetic 10-bit HEVC HLG clip (iPhone-style bt2020nc / arib-std-b67 / yuv420p10le)
        hlg_path = os.path.join(self.uploads, "2026", "12", "synth_10bit_hlg.mov")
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
                "testsrc2=size=640x360:rate=24:duration=1",
                "-c:v",
                "libx265",
                "-preset",
                "ultrafast",
                "-pix_fmt",
                "yuv420p10le",
                "-x265-params",
                "log-level=error:colorprim=bt2020:transfer=arib-std-b67:colormatrix=bt2020nc",
                "-colorspace",
                "bt2020nc",
                "-color_primaries",
                "bt2020",
                "-color_trc",
                "arib-std-b67",
                "-an",
                "-f",
                "mov",
                hlg_path,
            ],
            check=True,
        )
        dec_hlg = transcoder.probe_and_decide(hlg_path, uploads_dir=self.uploads)
        self.assertTrue(dec_hlg.probe.is_high_bit_depth)
        self.assertTrue(dec_hlg.probe.is_hdr)
        self.assertEqual(dec_hlg.probe.hdr_format, "hlg")
        self.assertEqual(dec_hlg.probe.v_color_transfer, "arib-std-b67")
        self.assertEqual(dec_hlg.probe.v_color_primaries, "bt2020")
        self.assertTrue(dec_hlg.needs_tonemap)
        self.assertEqual(dec_hlg.action, "transcode")

        # 3. Synthetic 10-bit HEVC PQ / HDR10 clip (bt2020nc / smpte2084 / yuv420p10le)
        pq_path = os.path.join(self.uploads, "2026", "12", "synth_10bit_pq.mp4")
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
                "testsrc2=size=640x360:rate=24:duration=1",
                "-c:v",
                "libx265",
                "-preset",
                "ultrafast",
                "-pix_fmt",
                "yuv420p10le",
                "-x265-params",
                "log-level=error:colorprim=bt2020:transfer=smpte2084:colormatrix=bt2020nc",
                "-colorspace",
                "bt2020nc",
                "-color_primaries",
                "bt2020",
                "-color_trc",
                "smpte2084",
                "-an",
                "-f",
                "mp4",
                pq_path,
            ],
            check=True,
        )
        dec_pq = transcoder.probe_and_decide(pq_path, uploads_dir=self.uploads)
        self.assertTrue(dec_pq.probe.is_high_bit_depth)
        self.assertTrue(dec_pq.probe.is_hdr)
        self.assertEqual(dec_pq.probe.hdr_format, "pq")
        self.assertEqual(dec_pq.probe.v_color_transfer, "smpte2084")
        self.assertEqual(dec_pq.probe.v_color_primaries, "bt2020")
        self.assertTrue(dec_pq.needs_tonemap)
        self.assertEqual(dec_pq.action, "transcode")


class ExecutionTierAndWatchdogTests(unittest.TestCase):
    def setUp(self):
        self.tmpdir = tempfile.mkdtemp(prefix="svopt-exec-test-")
        self.uploads = os.path.join(self.tmpdir, "uploads")
        os.makedirs(os.path.join(self.uploads, "2026", "12"), exist_ok=True)
        self.orig_env = os.environ.copy()
        transcoder.clear_capability_caches()
        transcoder.reset_stop_event()

    def tearDown(self):
        os.environ.clear()
        os.environ.update(self.orig_env)
        transcoder.clear_capability_caches()
        transcoder.reset_stop_event()
        shutil.rmtree(self.tmpdir, ignore_errors=True)

    def test_stall_watchdog_aborts_hung_encoder_with_rc_124(self):
        mock_bin = os.path.join(self.tmpdir, "mock-bin")
        os.makedirs(mock_bin, exist_ok=True)
        hung_ffmpeg = os.path.join(mock_bin, "ffmpeg")
        with open(hung_ffmpeg, "w", encoding="utf-8") as fh:
            fh.write("#!/usr/bin/env bash\nsleep 30\n")
        os.chmod(hung_ffmpeg, 0o755)

        rc = transcoder.run_ffmpeg_with_stall_watchdog(
            ["-i", "ignored"],
            stall_secs=2,
            ffmpeg_bin=hung_ffmpeg,
        )
        self.assertEqual(rc, 124)

    def test_process_video_in_process_with_status_callback_and_poster(self):
        clip = os.path.join(self.uploads, "2026", "12", "raw_clip.mov")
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
                "-c:a",
                "aac",
                "-ac",
                "1",
                "-ar",
                "44100",
                "-f",
                "mov",
                clip,
            ],
            check=True,
        )
        os.environ["ENABLE_VAAPI"] = "false"
        os.environ["ENABLE_NVENC"] = "false"
        transitions = []

        result = transcoder.process_video(
            clip,
            raw_settings={"enabled": True, "prefer_vaapi": False, "generate_poster": True},
            uploads_dir=self.uploads,
            status_callback=lambda st, f, c: transitions.append((st, f, c)),
        )
        self.assertIsNotNone(result)
        self.assertEqual(result["status"], "transcoded")
        self.assertEqual(result["codec"], "libx264")
        self.assertEqual(result["rel_path"], "2026/12/raw_clip.mp4")
        self.assertEqual(result["source_rel_path"], "2026/12/raw_clip.mov")
        self.assertEqual(result["poster_rel_path"], "2026/12/raw_clip-poster.jpg")
        self.assertTrue(os.path.isfile(os.path.join(self.uploads, "2026", "12", "raw_clip.mp4")))
        self.assertTrue(os.path.isfile(os.path.join(self.uploads, "2026", "12", "raw_clip-poster.jpg")))
        self.assertIn(("processing", "2026/12/raw_clip.mov", "libx264"), transitions)
        self.assertEqual(transitions[-1], ("idle", "", ""))

    def test_vaapi_vbr_to_guarded_cqp_retry_and_cpu_fallback(self):
        real_ffmpeg = shutil.which("ffmpeg")
        self.assertTrue(real_ffmpeg)

        mock_bin = os.path.join(self.tmpdir, "mock-vaapi-bin")
        os.makedirs(mock_bin, exist_ok=True)
        mock_log = os.path.join(self.tmpdir, "vaapi.log")
        mock_dri = os.path.join(self.tmpdir, "renderD128")
        with open(mock_dri, "wb"):
            pass

        with open(os.path.join(mock_bin, "vainfo"), "w", encoding="utf-8") as fh:
            fh.write("#!/usr/bin/env bash\necho 'vainfo: Driver version: Intel iHD driver 24.1.0'\n")
        os.chmod(os.path.join(mock_bin, "vainfo"), 0o755)

        mock_ffmpeg = os.path.join(mock_bin, "ffmpeg")
        with open(mock_ffmpeg, "w", encoding="utf-8") as fh:
            fh.write(
                f"""#!/usr/bin/env bash
args="$*"
if [[ "$args" == *"-rc_mode VBR"* ]]; then
  echo "VBR" >> "{mock_log}"
  exit 1
fi
if [[ "$args" == *"-rc_mode CQP"* ]]; then
  qp="$(printf '%s' "$args" | sed -n 's/.*-qp \\([0-9]*\\).*/\\1/p')"
  echo "CQP:$qp" >> "{mock_log}"
  out="${{@: -1}}"
  # Produce a deliberately high-bitrate MP4 (> 1.15x 1 Mbps cap) so CQP guard retries at qp+4 then falls back to CPU
  exec "{real_ffmpeg}" -nostdin -y -v error \
    -f lavfi -i "nullsrc=size=1280x720:rate=30:duration=2" \
    -vf "noise=alls=40:allf=t" \
    -c:v libx264 -preset ultrafast -pix_fmt yuv420p -b:v 3000k -minrate 2500k -maxrate 3500k -bufsize 3500k \
    -an -f mp4 "$out"
fi
if [[ "$args" == *"libx264"* ]]; then
  echo "CPU" >> "{mock_log}"
fi
exec "{real_ffmpeg}" "$@"
"""
            )
        os.chmod(mock_ffmpeg, 0o755)

        clip = os.path.join(self.uploads, "2026", "12", "cqp_guard.mp4")
        subprocess.run(
            [
                real_ffmpeg,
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
                "yuvj420p",
                "-color_range",
                "pc",
                "-an",
                "-f",
                "mp4",
                clip,
            ],
            check=True,
        )

        os.environ["PATH"] = f"{mock_bin}:{os.environ.get('PATH', '')}"
        os.environ["ENABLE_VAAPI"] = "true"
        os.environ["VAAPI_DEVICE"] = mock_dri
        os.environ["ENABLE_NVENC"] = "false"
        transcoder.clear_capability_caches()

        result = transcoder.process_video(
            clip,
            raw_settings={
                "enabled": True,
                "prefer_vaapi": True,
                "max_bitrate": 1_000_000,
                "transcode_max_bitrate": 1_000_000,
                "vaapi_qp": 24,
                "generate_poster": False,
            },
            uploads_dir=self.uploads,
        )
        self.assertIsNotNone(result)
        self.assertEqual(result["codec"], "libx264")

        with open(mock_log, "r", encoding="utf-8") as fh:
            events = [line.strip() for line in fh if line.strip()]
        self.assertEqual(events, ["VBR", "CQP:24", "CQP:28", "CPU"])


if __name__ == "__main__":
    unittest.main(verbosity=2)
