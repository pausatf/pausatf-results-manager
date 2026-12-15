FROM php:8.6-cli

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

# Copy composer files first for caching
COPY composer.json composer.lock ./

RUN composer install --no-interaction --prefer-dist --no-scripts

COPY codeception.yml ./
COPY tests/*.php tests/*.yml tests/
COPY tests/_data/*.sql tests/_data/
COPY tests/_support/*.php tests/_support/
COPY tests/_support/Helper/*.php tests/_support/Helper/
COPY tests/acceptance/*.php tests/acceptance/
COPY tests/api/*.php tests/api/

# Only reports and generated Codeception actors need write access.
RUN install -d -m 0750 -o www-data -g www-data \
    tests/_output tests/_support/_generated

USER www-data
CMD ["vendor/bin/codecept", "run", "--steps"]
