# FrankenPHP (Caddy + PHP) like the dashboard: live log streams keep a request open, each one
# occupies a PHP thread, so the number of threads grows on demand (max_threads)
FROM dunglas/frankenphp:1-php8.4-alpine
RUN printf 'opcache.validate_timestamps=0\nexpose_php=0\nvariables_order=EGPCS\n' > /usr/local/etc/php/conf.d/zz-gateway.ini \
 # Port 8080 needs no capability, so run as www-data without one
 && setcap -r /usr/local/bin/frankenphp \
 && chown -R www-data:www-data /config/caddy /data/caddy
# Plain HTTP on :8080 in an internal network, no admin API
ENV SERVER_NAME=:8080 \
    CADDY_GLOBAL_OPTIONS="admin off" \
    FRANKENPHP_CONFIG="max_threads 64"
# public/index.php answers every request (unknown paths fall back to it), nothing else is served
COPY gateway.php /app/gateway.php
COPY public/index.php /app/public/index.php
# The Docker socket is made accessible via group_add (its GID differs per host), see docker-compose.yml
USER www-data
EXPOSE 8080
# The base image checks Caddy's admin API, which is disabled here
HEALTHCHECK --interval=30s --timeout=3s --start-period=5s CMD curl -fsS -o /dev/null http://localhost:8080/health || exit 1
