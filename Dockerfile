FROM php:8.1-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        libmagickwand-dev \
        zbar-tools \
        unzip \
        git \
    && pecl install imagick \
    && docker-php-ext-enable imagick \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
