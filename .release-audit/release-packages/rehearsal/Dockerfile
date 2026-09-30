FROM php:8.2-cli
RUN apt-get update -qq && apt-get install -y -qq --no-install-recommends libpng-dev libjpeg-dev libwebp-dev libzip-dev libgmp-dev libonig-dev libxml2-dev procps rsync mariadb-client >/dev/null \
 && docker-php-ext-configure gd --with-jpeg --with-webp >/dev/null \
 && docker-php-ext-install -j2 pdo_mysql mysqli bcmath gd zip gmp mbstring exif pcntl >/dev/null \
 && rm -rf /var/lib/apt/lists/*
# Tests shell out to a bare `mysql -u root <db>`; route it to the MariaDB rehearsal container.
RUN printf '#!/bin/sh\nargs=""\nfor a in "$@"; do case "$a" in -h127.0.0.1|-hlocalhost) ;; *) args="$args \"$a\"" ;; esac; done\neval exec mariadb --skip-ssl -h sadms-mariadb-rehearsal $args\n' > /usr/local/bin/mysql && chmod +x /usr/local/bin/mysql
