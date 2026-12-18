# Immagine di produzione (Northflank, servizio combinato): asset compilati con Node, poi PHP 8.4 + Apache.
# All'avvio parte solo Apache: niente migration, seed o comandi demo (li lancia deploy.yml / demo-cron.yml).

# 1) asset front-end con Vite (richiede Node >= 20.19)
FROM node:22-bookworm-slim@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.js ./
COPY resources ./resources
# local packages imported by the front end (alias in vite.config.js), e.g. svg-avatar
COPY packages ./packages
RUN npm run build

# 2) applicazione Laravel 13 (PHP >= 8.3)
FROM php:8.4-apache@sha256:95c1a1dfaaffef4bcfee563838c50620457a3c00196c4bf5ddb66934d707fea2

RUN apt-get update \
    && apt-get install -y git unzip libpng-dev libjpeg-dev libfreetype6-dev libonig-dev libxml2-dev libpq-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo_mysql pdo_pgsql mbstring exif pcntl bcmath gd \
    && rm -rf /var/lib/apt/lists/*

# Apache serve public/ (prima la DocumentRoot era la radice del progetto) con mod_rewrite per index.php
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
    && a2enmod rewrite

WORKDIR /var/www/html
COPY --from=composer:2@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1

# dipendenze PHP in un layer a parte: si riscaricano solo se cambiano composer.json o composer.lock.
# --no-scripts e --no-autoloader: package:discover e l'autoload ottimizzato richiedono il codice, copiato sotto
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-scripts --no-autoloader

COPY . .
COPY --from=assets /app/public/build ./public/build

RUN composer dump-autoload --optimize --no-dev --no-interaction \
    && chown -R www-data:www-data storage bootstrap/cache

# Apache ascolta su $PORT se il provider la imposta (default 80)
EXPOSE 80

# controllo di vita: la home è una vista Blade senza database né chiamate esterne (il fallback SPA
# risponde 200 anche per URL sconosciuti: il controllo verifica Apache, PHP e l'avvio di Laravel).
# Non si usa /api/payments/config: con driver Braintree chiamerebbe il servizio di pagamento a ogni controllo.
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD curl -fsS -o /dev/null "http://127.0.0.1:${PORT:-80}/" || exit 1
CMD ["sh", "-c", "sed -ri \"s/^Listen [0-9]+/Listen ${PORT:-80}/\" /etc/apache2/ports.conf && sed -ri \"s/:[0-9]+>/:${PORT:-80}>/\" /etc/apache2/sites-available/000-default.conf && exec apache2-foreground"]
