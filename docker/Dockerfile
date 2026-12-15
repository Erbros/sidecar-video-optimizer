FROM debian:bookworm-slim

ENV DEBIAN_FRONTEND=noninteractive

RUN if [ -f /etc/apt/sources.list.d/debian.sources ]; then \
        sed -i 's/^Components: main$/Components: main contrib non-free non-free-firmware/' /etc/apt/sources.list.d/debian.sources; \
    fi \
    && apt-get update \
    && apt-get install -y --no-install-recommends \
        ffmpeg \
        jq \
        gosu \
        util-linux \
        coreutils \
        procps \
        python3 \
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

COPY entrypoint.sh watch-videos.sh remote-worker.py /usr/local/bin/

ARG SVOPT_WORKER_VERSION=dev

ENV SVOPT_WORKER_VERSION=${SVOPT_WORKER_VERSION} \
    PUID=33 \
    PGID=33 \
    ALLOW_INSECURE_HTTP=false \
    WORKER_ID="" \
    ENABLE_VAAPI=true \
    VAAPI_DEVICE=/dev/dri/renderD128 \
    ENABLE_NVENC=auto \
    CPU_CORES="" \
    NICE_LEVEL=19 \
    LOG_LEVEL=info

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD pgrep -f 'remote-worker\.py' >/dev/null || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["python3", "/usr/local/bin/remote-worker.py"]
