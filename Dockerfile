FROM composer AS composer

COPY composer.json composer.json

RUN composer install --no-dev --no-interaction --no-progress --no-scripts --optimize-autoloader

FROM php:8.5-cli-alpine@sha256:b87f76bd4f231be81670f6951bbd33c7670f19ba4d506949ccf17b5e41145285

COPY --from=composer /app/vendor /app/vendor
COPY global.inc.php /app/global.inc.php
COPY playground.php /app/playground.php
COPY test.txt /app/test.txt
COPY resources /app/resources

WORKDIR /app
CMD ["php", "playground.php"]
