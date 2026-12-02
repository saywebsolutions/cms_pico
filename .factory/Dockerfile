FROM rockstar-dev/sandbox-python:local
# PHP 8.2, Composer, the Nextcloud server the site runs (its classes, for the tests) and the app's
# Composer packages. The sandbox cannot reach Packagist, so the packages are in the image: after a change
# to composer.json or composer.lock, copy both to .factory/docker/ (pico-check deps says when).
RUN apt-get update \
    && apt-get install -y --no-install-recommends bzip2 unzip composer php-cli php-xml php-mbstring php-curl php-zip php-gd php-intl php-sqlite3 \
    && rm -rf /var/lib/apt/lists/*
RUN curl -fsSL -o /tmp/nextcloud.tar.bz2 https://download.nextcloud.com/server/releases/nextcloud-33.0.7.tar.bz2 \
    && echo "bae1a82fcbbf4d69994d2d58d4e815166fbf4fed5ad3a55121f38ce07ede9913  /tmp/nextcloud.tar.bz2" | sha256sum -c - \
    && tar -xjf /tmp/nextcloud.tar.bz2 -C /opt \
    && rm /tmp/nextcloud.tar.bz2
COPY composer.json composer.lock bootstrap.php /opt/pico/
COPY pico-check /usr/local/bin/pico-check
RUN chmod 755 /usr/local/bin/pico-check \
    && cd /opt/pico && composer install --no-interaction --no-progress --no-scripts
