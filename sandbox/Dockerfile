FROM python:3.11-slim

# PHP + Composer for running this port's test suite, and the tools udocker needs.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        composer \
        curl \
        git \
        gzip \
        php-cli \
        php-curl \
        php-mbstring \
        php-xml \
        php-zip \
        procps \
        tar \
        unzip \
    && rm -rf /var/lib/apt/lists/*

# udocker is a Python tool; pin the Python helper dependencies too.
RUN pip install --no-cache-dir udocker pyyaml

RUN useradd --create-home --uid 1000 --shell /bin/sh udocker

USER udocker
WORKDIR /home/udocker
ENV HOME=/home/udocker
ENV PATH="/home/udocker/.local/bin:${PATH}"

# Bake the PRoot helper into the image so tests only need network for images.
RUN udocker install
