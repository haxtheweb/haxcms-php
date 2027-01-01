FROM php:8.3-apache@sha256:a2d500abd37ddb8b999e52c11f7bb340772ad5665b254bbb0b2762d6f131acb9
# Adds jpeg-support for gd
RUN apt-get update && apt-get install -y \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libcurl4-openssl-dev \
        git \
    && docker-php-ext-configure gd --with-freetype=/usr/include/ --with-jpeg=/usr/include/ \
    && docker-php-ext-install -j$(nproc) gd curl opcache
# Performance: the official php image ships opcache disabled, so every request
# recompiled the ~290 PHP files HAXcms includes (~48ms vs ~9ms warm). Timestamp
# checks stay on (every 2s) so mounted or in-place-upgraded code is picked up.
COPY ./scripts/docker/opcache.ini /usr/local/etc/php/conf.d/zz-haxcms-opcache.ini
# Performance: APCu. HAXcms keeps its parsed YAML (API specs, entities.yaml,
# plugin files), plugin manifest checks and Unicode slug tables there, shared by
# every Apache worker, instead of re-reading JSON copies from _config/cache on
# every request (lib/OpenApiSpecCache.php). Pinned release from PECL.
RUN pecl install apcu-5.1.28 \
    && docker-php-ext-enable apcu \
    && rm -rf /tmp/pear
COPY ./scripts/docker/apcu.ini /usr/local/etc/php/conf.d/zz-haxcms-apcu.ini
# Security: the official image ships no php.ini at all, which means the
# development-leaning built-in defaults (expose_php=On, display_errors
# follows the SAPI default, ...). Start from php.ini-production so version
# banners and error details stay out of responses.
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
# Enable rewrite + headers (headers is required by the .htaccess security
# headers: X-Content-Type-Options, forced download of HTML in files/)
RUN a2enmod rewrite headers
# Copy custom apache conf
COPY ./scripts/docker/apache2.conf /etc/apache2/apache2.conf
# Customize the php entrypoint to clean up permissions
COPY ./scripts/docker/docker-php-entrypoint /usr/local/bin/
# Make sure the entrypoint is executable
RUN chmod +x /usr/local/bin/docker-php-entrypoint
# Copy HAXcms into the web root directory
COPY --chown=www-data:www-data . /var/www/html
# Security (SEC-DEPLOY): runtime state (config.php, SALT.txt, keys, user data,
# sites) lives in these directories; declare them as volumes so they persist
# across image upgrades and are never baked into an image layer. They are
# created up front owned by www-data so fresh named volumes inherit that
# ownership and the installer (install.php) can populate them.
# Security (SEC-DEPLOY): _config holds the keys and the password hash, so it is
# outside the web root; what Apache serves only has a link to it. Its volume is
# still named by the link, /var/www/html/_config, and Docker follows that to
# where the files are. Never declare /var/lib/haxcms/_config as well: Docker
# would put an empty volume over the one people mount at the link.
RUN mkdir -p /var/lib/haxcms/_config /var/www/html/_sites /var/www/html/_published /var/www/html/_archived \
    && ln -s /var/lib/haxcms/_config /var/www/html/_config \
    && chown -h www-data:www-data /var/lib/haxcms /var/lib/haxcms/_config /var/www/html/_config /var/www/html/_sites /var/www/html/_published /var/www/html/_archived
VOLUME ["/var/www/html/_config", "/var/www/html/_sites", "/var/www/html/_published", "/var/www/html/_archived"]
EXPOSE 80
