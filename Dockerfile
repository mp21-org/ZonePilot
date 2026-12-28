FROM php:8.6-apache AS application
RUN apt-get update && apt-get install -y --no-install-recommends libcurl4-openssl-dev && docker-php-ext-install pdo_mysql curl && rm -rf /var/lib/apt/lists/*
COPY install/apache-docker.conf /etc/apache2/sites-available/000-default.conf
WORKDIR /opt/zonepilot
COPY src src
COPY public public
COPY bin bin
COPY install/schema.sql install/schema.sql

# PHPUnit requires mbstring; keep it confined to the integration-test image.
FROM application AS integration-test
RUN apt-get update && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install -j"$(nproc)" mbstring \
    && rm -rf /var/lib/apt/lists/*

# The default target remains the original production image.
FROM application AS production
