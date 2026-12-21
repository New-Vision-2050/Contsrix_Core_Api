# Official PHP image (always pulled at latest patch: the CI build uses pull: true)
# Built in GitHub Actions, not on the server. Contains no secrets: .env is mounted at runtime.
FROM php:8.4-cli-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
    nginx supervisor git curl ca-certificates zip unzip \
    libzip-dev libpng-dev libjpeg-dev libfreetype6-dev libwebp-dev \
    libicu-dev libonig-dev libxml2-dev \
    libmagickwand-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j"$(nproc)" zip gd bcmath intl exif pcntl sockets pdo_mysql mysqli opcache \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && pecl install timezonedb \
    && docker-php-ext-enable timezonedb \
    && pecl install imagick \
    && docker-php-ext-enable imagick \
    && ln -sf /dev/stdout /var/log/nginx/access.log \
    && ln -sf /dev/stderr /var/log/nginx/error.log \
    && mkdir -p /etc/nginx/sites-enabled /var/log/nginx \
    && rm -f /etc/nginx/sites-enabled/default \
    && apt-get clean && rm -rf /var/lib/apt/lists/* /tmp/pear

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN php -r '$v=PHP_VERSION; $min=["8.2"=>"8.2.35","8.3"=>"8.3.36","8.4"=>"8.4.27","8.5"=>"8.5.12"]; $b=PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION; if(!isset($min[$b])||version_compare($v,$min[$b],"<")){fwrite(STDERR,"Vulnerable or unsupported PHP $v (RCE CVEs). Update base image.\n");exit(1);} echo "PHP $v OK\n";'

## Set working directory
WORKDIR /var/www

# RoadRunner is installed before the app code is copied so this layer stays cached on
# code-only changes. Octane looks for it at /var/www/rr, so it is copied there too
# (the entrypoint no longer runs `octane:install`, which downloaded it on every start).
# Pin the binary to spiral/roadrunner v2025.1.15 from composer.lock.
# `rr get-binary` follows GitHub "latest". Release v3.2.0 publishes
# roadrunner-3.2.0-linux-amd64.rpm, and spiral/roadrunner-cli 2.7.2 cannot open RPM files.
ARG TARGETARCH
ARG ROADRUNNER_VERSION=2025.1.15
RUN set -eux; \
    arch="${TARGETARCH:-amd64}"; \
    case "$arch" in \
        amd64|arm64) ;; \
        *) echo "Unsupported architecture: $arch"; exit 1 ;; \
    esac; \
    curl -fsSL -o /tmp/rr.tar.gz \
        "https://github.com/roadrunner-server/roadrunner/releases/download/v${ROADRUNNER_VERSION}/roadrunner-${ROADRUNNER_VERSION}-linux-${arch}.tar.gz"; \
    tar -xzf /tmp/rr.tar.gz -C /tmp; \
    install -m 0755 "$(find /tmp -type f -name rr -print -quit)" /usr/local/bin/rr; \
    rm -rf /tmp/rr.tar.gz "/tmp/roadrunner-${ROADRUNNER_VERSION}-linux-${arch}"; \
    cp /usr/local/bin/rr /var/www/rr; \
    chown www-data:www-data /var/www/rr; \
    rr --version

## Install PHP dependencies first. This layer is only invalidated when
## composer.json/composer.lock change, instead of on every code change.
## vendor is chowned in the same layer it is created in, so it costs nothing
## extra on later builds (this layer stays cached).
COPY --chown=www-data:www-data composer.json composer.lock ./
RUN composer install --no-scripts --no-autoloader --optimize-autoloader \
    && chown -R www-data:www-data vendor

## Copy Laravel application, already owned by www-data.
## Do NOT add a `chown -R /var/www` later: it rewrites every file (vendor + code)
## into a new layer and was taking 4-15 minutes of every deploy.
COPY --chown=www-data:www-data . .

## Regenerate the autoloader now that the app code is present
RUN composer dump-autoload --optimize --no-scripts \
    && chown -R www-data:www-data vendor/composer vendor/autoload.php

COPY devops/nginx/nginx.conf /etc/nginx/nginx.conf
COPY devops/nginx/sites-enabled/default.conf /etc/nginx/sites-enabled/default.conf
COPY devops/supervisord.conf /etc/supervisord.conf

RUN echo "upload_max_filesize=500M" > /usr/local/etc/php/conf.d/uploads.ini && \
    echo "post_max_size=500M" >> /usr/local/etc/php/conf.d/uploads.ini && \
    echo "memory_limit=512M" >> /usr/local/etc/php/conf.d/uploads.ini && \
    echo "max_execution_time=300" >> /usr/local/etc/php/conf.d/uploads.ini && \
    echo "max_input_time=300" >> /usr/local/etc/php/conf.d/uploads.ini && \
    echo "output_buffering=Off" >> /usr/local/etc/php/conf.d/uploads.ini

RUN { \
    echo "opcache.enable=1"; \
    echo "opcache.enable_cli=1"; \
    echo "opcache.memory_consumption=256"; \
    echo "opcache.interned_strings_buffer=32"; \
    echo "opcache.max_accelerated_files=30000"; \
    echo "opcache.validate_timestamps=0"; \
    echo "realpath_cache_size=4096K"; \
    echo "realpath_cache_ttl=600"; \
    } > /usr/local/etc/php/conf.d/performance.ini

RUN mkdir -p storage/framework/sessions && \
    mkdir -p storage/framework/views && \
    mkdir -p storage/framework/cache && \
    mkdir -p storage/logs && \
    chmod -R 775 storage/framework && \
    chmod -R 775 storage/logs

RUN mkdir -p bootstrap/cache && \
   chmod -R 775 bootstrap/cache

EXPOSE 80

# Health check. deploy.sh waits for "healthy" before removing the old container,
# and Traefik only routes to healthy containers. The entrypoint (migrations,
# seeders, caches) takes a few minutes, so failures during the first 10 minutes
# don't count; the first success marks the container healthy.
HEALTHCHECK --interval=3s --timeout=5s --start-period=600s --retries=3 \
    CMD curl -f http://localhost/health || exit 1

# Set permissions. Code and vendor are already owned by www-data (COPY --chown above);
# only fix the directories this Dockerfile created as root.
RUN chown www-data:www-data /var/www \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod +x /usr/bin/supervisord

RUN chmod +x devops/entrypoint.sh

ENTRYPOINT ["devops/entrypoint.sh"]
# Start Supervisor to manage NGINX and PHP-FPM
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisord.conf"]
