FROM php:8.4-apache-bookworm

RUN docker-php-ext-install pdo_mysql \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && sed -ri 's!DocumentRoot[[:space:]]+/var/www/html[[:space:]]*$!DocumentRoot /var/www/html/public!' /etc/apache2/sites-available/000-default.conf \
    && grep -Fq 'DocumentRoot /var/www/html/public' /etc/apache2/sites-available/000-default.conf \
    && php -r 'exit(extension_loaded("pdo_mysql") && extension_loaded("curl") ? 0 : 1);'

COPY app/ /var/www/html/app/
COPY public/ /var/www/html/public/
