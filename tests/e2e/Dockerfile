FROM php:8.5-cli@sha256:71fd4f9b2dfdc0d9398a8f5ee2318c71d94cbc5c21c4bb5f74e1d5e38732a807 AS runtime

# Install system dependencies
RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    unzip \
    curl \
    libonig-dev \
    libzip-dev \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    mariadb-client \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        mbstring \
        pdo_mysql \
        mysqli \
        zip \
        gd \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

FROM runtime AS dependencies
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --chmod=0444 composer.json composer.lock ./
RUN install -d -o www-data -g www-data vendor
USER www-data
ENV COMPOSER_HOME=/tmp/composer
RUN composer install --no-interaction --prefer-dist --no-progress --no-scripts --no-plugins

FROM runtime
COPY --from=dependencies --chown=0:0 /app/vendor/ vendor/
COPY --chmod=0444 composer.json composer.lock codeception.yml ./
COPY tests/*.php tests/*.yml tests/
COPY tests/_data/*.sql tests/_data/
COPY tests/_support/*.php tests/_support/
COPY tests/_support/Helper/*.php tests/_support/Helper/
COPY tests/acceptance/*.php tests/acceptance/
COPY tests/api/*.php tests/api/

# Only reports and generated Codeception actors need write access.
RUN chmod -R go-w tests vendor && install -d -m 0750 -o www-data -g www-data tests/_output tests/_support/_generated
USER www-data

# Compose supplies the suite parameters when the runner starts.
ENTRYPOINT ["sh", "-ec", "vendor/bin/codecept build && exec \"$@\"", "runner"]
CMD ["vendor/bin/codecept", "run", "--no-colors"]
