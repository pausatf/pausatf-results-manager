FROM php:8.4-cli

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

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /app
RUN chown www-data:www-data /app
USER www-data
ENV COMPOSER_HOME=/tmp/composer

# Copy composer files first for caching
COPY --chown=www-data:www-data composer.json composer.lock ./

RUN composer install --no-interaction --prefer-dist --no-progress --no-scripts --no-autoloader

COPY --chown=www-data:www-data codeception.yml ./
COPY --chown=www-data:www-data tests/*.php tests/*.yml tests/
COPY --chown=www-data:www-data tests/_data/*.sql tests/_data/
COPY --chown=www-data:www-data tests/_support/*.php tests/_support/
COPY --chown=www-data:www-data tests/_support/Helper/*.php tests/_support/Helper/
COPY --chown=www-data:www-data tests/acceptance/*.php tests/acceptance/
COPY --chown=www-data:www-data tests/api/*.php tests/api/

# Only reports and generated Codeception actors need write access.
RUN composer dump-autoload --no-scripts && install -d -m 0750 \
    tests/_output tests/_support/_generated

# Compose supplies the suite parameters when the runner starts.
ENTRYPOINT ["sh", "-ec", "vendor/bin/codecept build && exec \"$@\"", "runner"]
CMD ["vendor/bin/codecept", "run", "--no-colors"]
