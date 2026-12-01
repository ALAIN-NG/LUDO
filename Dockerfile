# Image de production du Ludo : nginx + PHP-FPM + serveur WebSocket Node,
# dans un seul conteneur (adapté aux hébergeurs qui exposent un seul port).
FROM php:8.3-fpm-alpine

RUN apk add --no-cache nginx nodejs npm supervisor gettext ca-certificates \
    && docker-php-ext-install pdo_mysql opcache \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php.ini $PHP_INI_DIR/conf.d/zz-ludo.ini
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-ludo.conf
COPY docker/supervisord.conf /etc/supervisord.conf
COPY docker/nginx.conf.template /etc/nginx/ludo.conf.template
COPY docker/entrypoint.sh /usr/local/bin/ludo-entrypoint

WORKDIR /var/www/ludo

# Dépendances du serveur WebSocket d'abord (meilleur cache des couches).
COPY realtime/package.json realtime/package-lock.json realtime/
RUN cd realtime && npm ci --omit=dev --no-audit --no-fund

COPY . .
RUN rm -f config.local.php \
    && chown -R www-data:www-data /var/www/ludo \
    && chmod +x /usr/local/bin/ludo-entrypoint

ENV PORT=10000 \
    LUDO_REALTIME=1
EXPOSE 10000

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s \
    CMD wget -qO- "http://127.0.0.1:${PORT}/healthz" >/dev/null || exit 1

ENTRYPOINT ["ludo-entrypoint"]
