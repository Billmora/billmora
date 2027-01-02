# Stage 1: Compile Vite theme assets (admin, client, portal)
FROM node:22-alpine AS asset-builder
WORKDIR /app

COPY package*.json ./
RUN npm install

COPY . .
RUN npx vite build --config=resources/themes/admin/moraine/vite.config.js && \
    npx vite build --config=resources/themes/client/moraine/vite.config.js && \
    npx vite build --config=resources/themes/portal/moraine/vite.config.js

# Stage 2: Production (PHP 8.3 FPM + Nginx via serversideup/php)
FROM serversideup/php:8.3-fpm-nginx

LABEL org.opencontainers.image.title="Billmora"
LABEL org.opencontainers.image.description="Billmora — Billing & Automation Platform"
LABEL org.opencontainers.image.source="https://github.com/billmora/billmora"
LABEL org.opencontainers.image.licenses="BUSL-1.1"

WORKDIR /var/www/html

USER root

# PHP extensions required by linux-server.md
RUN install-php-extensions \
    bcmath \
    curl \
    gd \
    intl \
    mbstring \
    pdo_mysql \
    redis \
    xml \
    zip

ENV BILLMORA_DOCKER=true \
    BILLMORA_SELF_UPDATE=false

COPY --from=asset-builder --chown=www-data:www-data /app /var/www/html

COPY .github/docker/entrypoint.sh /etc/entrypoint.d/99-ensure-env.sh
RUN chmod +x /etc/entrypoint.d/99-ensure-env.sh

RUN rm -rf node_modules tests .git .github

# Snapshot built-in plugins & themes so entrypoint can refresh core items
# inside persistent volumes on image upgrade without touching custom add-ons.
RUN mkdir -p /opt/billmora-defaults/plugin /opt/billmora-defaults/resources/themes /opt/billmora-defaults/public/themes && \
    cp -a /var/www/html/plugin/. /opt/billmora-defaults/plugin/ && \
    cp -a /var/www/html/resources/themes/. /opt/billmora-defaults/resources/themes/ && \
    cp -a /var/www/html/public/themes/. /opt/billmora-defaults/public/themes/ && \
    find /opt/billmora-defaults -type f | sort | xargs sha256sum | sha256sum | awk '{print $1}' > /opt/billmora-defaults/.manifest

# Temporarily switch to www-data for safe Composer installation
USER www-data
RUN composer install --no-dev --optimize-autoloader --no-interaction

RUN chmod -R 775 storage bootstrap/cache

# Privileges will be automatically dropped to www-data after initialization.
USER root

EXPOSE 8080
