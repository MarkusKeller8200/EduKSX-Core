# PHP 8.5 für die Testumgebung (#99): pdo_pgsql, pcov, Composer, OpenSSL (Zertifikate unter Windows) und Python (release.py in ci:check).
FROM php:8.5-cli
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev unzip git openssl python3 \
    && docker-php-ext-install pdo_pgsql \
    && pecl install pcov && docker-php-ext-enable pcov \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
