FROM php:8.4.28-cli@sha256:150f2510d8d74a01a9dffa2fcaf1ec59050b9b8d6cf5c29ffa32b668f4fa0f01

RUN apt-get update \
    && apt-get install -y --no-install-recommends curl libcurl4-openssl-dev libpng-dev libxml2-dev libzip-dev \
    && docker-php-ext-install -j2 bcmath curl gd pdo_mysql soap zip \
    && rm -rf /var/lib/apt/lists/*
