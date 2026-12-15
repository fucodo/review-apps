FROM php:8.4-cli-alpine
RUN docker-php-ext-enable opcache \
 && printf 'opcache.enable_cli=1\nopcache.validate_timestamps=0\nexpose_php=0\n' > /usr/local/etc/php/conf.d/zz-gateway.ini
WORKDIR /srv
COPY index.php /srv/index.php
# The Docker socket is made accessible via group_add (its GID differs per host), see docker-compose.yml
USER www-data
EXPOSE 8080
# Several workers, so a slow "stop" doesn't block log requests
ENV PHP_CLI_SERVER_WORKERS=4
# index.php is the router script: it answers every request, nothing is served from disk
CMD ["php", "-S", "0.0.0.0:8080", "/srv/index.php"]
