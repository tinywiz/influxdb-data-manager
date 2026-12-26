FROM php:8.3-apache
LABEL org.opencontainers.image.title="InfluxDB Data Manager" \
      org.opencontainers.image.description="Web-based InfluxDB 2.x data browser and editor" \
      org.opencontainers.image.source="https://github.com/tinywiz/influxdb-data-manager" \
      org.opencontainers.image.licenses="MIT"
RUN apt-get update && apt-get install -y --no-install-recommends libcurl4-openssl-dev libsqlite3-dev \
    && docker-php-ext-install curl pdo_sqlite \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf
COPY . /var/www/html
RUN mkdir -p /var/www/html/storage/backups && chown -R www-data:www-data /var/www/html/storage
EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 CMD ["php", "-r", "$s=@fsockopen('127.0.0.1',80); exit($s?0:1);"]
