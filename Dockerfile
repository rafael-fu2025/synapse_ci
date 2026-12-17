# syntax=docker/dockerfile:1.7
FROM php:8.3-fpm-bookworm AS base

# System dependencies: MariaDB client, ICU, Zip, GD/Imagick libs, Poppler (pdftotext),
# TeX Live (pdflatex for controlled guidance PDFs), and Redis PHP extension.
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        ca-certificates \
        curl \
        git \
        unzip \
        libicu-dev \
        libzip-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libonig-dev \
        mariadb-client \
        poppler-utils \
        texlive-latex-base \
        texlive-latex-recommended \
        texlive-latex-extra \
        texlive-fonts-recommended \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        intl \
        mysqli \
        pdo_mysql \
        mbstring \
        zip \
        gd \
        opcache \
        pcntl \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get purge -y --auto-remove \
    && rm -rf /var/lib/apt/lists/*

# Production PHP hardening defaults
ENV PHP_FPM_MAX_CHILDREN=32
RUN { \
        echo "expose_php = Off"; \
        echo "display_errors = Off"; \
        echo "log_errors = On"; \
        echo "memory_limit = 256M"; \
        echo "max_execution_time = 30"; \
        echo "max_input_time = 15"; \
        echo "upload_max_filesize = 10M"; \
        echo "post_max_size = 12M"; \
        echo "opcache.enable = 1"; \
        echo "opcache.validate_timestamps = 0"; \
        echo "opcache.memory_consumption = 128"; \
    } > /usr/local/etc/php/conf.d/99-synapse.ini

COPY docker/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-synapse.conf

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --optimize-autoloader --no-scripts

COPY . .

RUN mkdir -p writable/cache writable/logs writable/session writable/uploads writable/debugbar \
    && chown -R www-data:www-data writable public/uploads

USER www-data

EXPOSE 9000
CMD ["php-fpm"]
