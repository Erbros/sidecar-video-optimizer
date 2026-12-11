FROM debian:bookworm-slim

ENV DEBIAN_FRONTEND=noninteractive

RUN if [ -f /etc/apt/sources.list.d/debian.sources ]; then \
        sed -i 's/^Components: main$/Components: main contrib non-free non-free-firmware/' /etc/apt/sources.list.d/debian.sources; \
    fi \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        ffmpeg \
        inotify-tools \
        jq \
        gosu \
        util-linux \
        coreutils \
        procps \
        ca-certificates \
        libva2 \
        libva-drm2 \
        vainfo \
        mesa-va-drivers \
    && if [ "$(dpkg --print-architecture)" = "amd64" ]; then \
        apt-get install -y --no-install-recommends \
            intel-media-va-driver-non-free \
            i965-va-driver-shaders; \
    fi \
    && rm -rf /var/lib/apt/lists/*

COPY entrypoint.sh watch-videos.sh /usr/local/bin/

ENV PUID=33 \
    PGID=33 \
    UPLOADS_DIR=/uploads \
    CONFIG_FILE=/uploads/.sidecar-video-optimizer-config.json \
    QUEUE_FILE=/uploads/.sidecar-video-optimizer.queue \
    PROCESSED_LOG=/uploads/.sidecar-video-optimizer-processed.log \
    STATUS_FILE=/uploads/.sidecar-video-optimizer-status.json \
    SCAN_TRIGGER_FILE=/uploads/.sidecar-video-optimizer.scan \
    HEARTBEAT_INTERVAL=15 \
    VAAPI_DEVICE=/dev/dri/renderD128 \
    ENABLE_VAAPI=true \
    VAAPI_STALL_SECONDS=30 \
    CPU_CORES="" \
    NICE_LEVEL=19 \
    MAX_WIDTH=1920 \
    MAX_HEIGHT=1080 \
    MAX_BITRATE=6000000 \
    TRANSCODE_MAX_BITRATE=6000000 \
    CRF=23 \
    VAAPI_QP=24 \
    AUDIO_BITRATE=128k \
    ALLOWED_EXTENSIONS=mp4,mov,m4v,webm,mkv,avi,3gp,3g2,wmv,ogv,mpg,mpeg,flv \
    GENERATE_POSTER=true \
    POSTER_POSITION_PERCENT=25 \
    SCAN_EXISTING_ON_START=false \
    SETTLE_SECONDS=2 \
    LOG_LEVEL=info

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD pgrep -f watch-videos.sh >/dev/null || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/local/bin/watch-videos.sh"]
