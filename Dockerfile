FROM php:8.5.12-fpm as app



RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libzip-dev \
    libpq-dev \
    zip \
    unzip \
    netcat-openbsd \
    git \
    curl \
    supervisor \
    libxml2-dev \
    libonig-dev \
    pkg-config \
    ; \
    \
    pg_config --version; \
    \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" \
    pdo_pgsql \
    pgsql \
    mbstring \
    exif \
    pcntl \
    bcmath \
    gd \
    zip; \
    \
    pecl install redis; \
    docker-php-ext-enable redis; \
    \
    apt-get clean; \
    rm -rf /var/lib/apt/lists/*


COPY --from=composer:2.11.1 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/UBMagerAPI

COPY php.ini /usr/local/etc/php/php.ini

COPY . .

COPY supervisord.conf /etc/supervisor/supervisord.conf

COPY composer.json ./

RUN composer install --no-scripts --no-dev --prefer-dist --no-interaction

COPY entrypoint.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["entrypoint.sh"]

EXPOSE 9000
CMD ["php-fpm"]

FROM nginx:alpine AS web
COPY nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/UBMagerAPI/public /var/www/UBMagerAPI/public