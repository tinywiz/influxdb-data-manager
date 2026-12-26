FROM php:8.3-apache-bookworm

LABEL org.opencontainers.image.title="InfluxDB Data Manager" \
      org.opencontainers.image.description="Secure web-based InfluxDB 2.x data browser and editor" \
      org.opencontainers.image.source="https://github.com/tinywiz/influxdb-data-manager" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.version="1.1.0"

# curl, pdo_sqlite and sodium (libsodium) are already built into the official
# PHP Apache image. Only Apache's headers module and our configuration are added.
RUN a2enmod headers

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public \
    APP_DATA_DIR=/var/www/html/storage \
    APP_TIMEZONE=Europe/Stockholm

# Apply the document-root relocation used by the official image.
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-idm.ini
COPY docker/apache-idm.conf /etc/apache2/conf-available/idm.conf
COPY docker/entrypoint.sh /usr/local/bin/idm-entrypoint
RUN chmod 0755 /usr/local/bin/idm-entrypoint && a2enconf idm

COPY --chown=www-data:www-data . /var/www/html
RUN mkdir -p /var/www/html/storage/backups \
    && chown -R www-data:www-data /var/www/html/storage \
    && chmod 0770 /var/www/html/storage

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=15s --retries=3 \
  CMD ["php", "-r", "$c=@file_get_contents('http://127.0.0.1/healthz.php'); $j=json_decode((string)$c,true); exit(($j['status']??'')==='ok'?0:1);"]

ENTRYPOINT ["idm-entrypoint"]
CMD ["apache2-foreground"]
