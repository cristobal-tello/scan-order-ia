FROM php:8.1-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        libmagickwand-dev \
        python3-pip \
        python3-pil \
        unzip \
        git \
    && pecl install imagick \
    && docker-php-ext-enable imagick \
    && python3 -m pip install --break-system-packages zxing-cpp==3.2.2 \
    && apt-get clean && rm -rf /var/lib/apt/lists/* \
    && git config --system --add safe.directory '*'

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
