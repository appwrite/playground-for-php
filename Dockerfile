FROM composer AS composer

COPY composer.json composer.json

RUN composer install --no-dev --no-interaction --no-progress --no-scripts --optimize-autoloader

FROM php:8.5-cli-alpine@sha256:4ed2b01b67270546ce31cb7db717cc2c9e838d3119f7720a7d38d68758bab86b

COPY --from=composer /app/vendor /app/vendor
COPY global.inc.php /app/global.inc.php
COPY playground.php /app/playground.php
COPY test.txt /app/test.txt
COPY resources /app/resources

WORKDIR /app
CMD ["php", "playground.php"]
