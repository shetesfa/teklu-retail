# Teklu Retail (Aleltu POS) — Docker image for Render (free tier)
# PHP + Apache, MySQL via mysqli/PDO. No secrets in this file: all
# database credentials come from environment variables at runtime
# (see config.php — DB_HOST, DB_USER, DB_PASS, DB_NAME).
# Database is EXTERNAL MySQL — Render has no managed MySQL, and
# TiDB is NOT used for this app (per owner decision, 2026-11-27).
FROM php:8.2-apache

# PhpSpreadsheet 5.9 needs gd + zip + mbstring (+ dom/xml, built in).
# The app itself uses mysqli (config.php) and PDO MySQL in places.
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates libpng-dev libjpeg-dev libfreetype6-dev libzip-dev libonig-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) mysqli pdo_mysql mbstring zip gd calendar \
    && a2enmod rewrite headers

# Production PHP settings: never show errors (paths, SQL) to visitors;
# log them to the container log instead.
RUN printf 'display_errors=Off\nlog_errors=On\n' > /usr/local/etc/php/conf.d/production.ini

# Copy the whole app into the Apache document root.
COPY . /var/www/html/

# Render injects a $PORT env var (default 10000) and expects the service
# to listen on it; Apache defaults to 80. The entrypoint rewrites the
# Listen/VirtualHost port when $PORT is set, and is a no-op otherwise
# (local Docker runs keep working on port 80).
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 80

CMD ["docker-entrypoint.sh"]
