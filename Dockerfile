FROM php:8.6-apache
RUN apt-get update && apt-get install -y --no-install-recommends libcurl4-openssl-dev && docker-php-ext-install pdo_mysql curl && rm -rf /var/lib/apt/lists/*
COPY install/apache-docker.conf /etc/apache2/sites-available/000-default.conf
WORKDIR /opt/zonepilot
COPY src src
COPY public public
COPY bin bin
COPY install/schema.sql install/schema.sql
