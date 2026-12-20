ARG PHP_VERSION=8.3
FROM php:${PHP_VERSION}-cli-alpine

RUN apk add --no-cache git oniguruma-dev sqlite-dev postgresql-dev unzip \
    && if ! php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'; then docker-php-ext-install pdo_sqlite; fi \
    && if ! php -r 'exit(extension_loaded("mbstring") ? 0 : 1);'; then docker-php-ext-install mbstring; fi \
    && if ! php -r 'exit(extension_loaded("pdo_pgsql") ? 0 : 1);'; then docker-php-ext-install pdo_pgsql; fi \
    && if ! php -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);'; then docker-php-ext-install pdo_mysql; fi

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN composer global config allow-plugins.symfony/flex true \
    && composer global require symfony/flex --no-interaction --no-progress

WORKDIR /app
