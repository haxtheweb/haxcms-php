# HAXcms load-test server: the production shape (Ubuntu 24.04, Apache event
# MPM -> PHP 8.3-FPM over proxy_fcgi), built the way scripts/install/ubuntu24.04.sh
# builds a box. Unlike the shipped Dockerfile (mod_php), this image exists to
# measure what a PHP-FPM host can serve.
#
# scripts/haxcms-tune.sh runs when the container STARTS, not at build time, so
# the FPM pool is sized from the capacity the container is given
# (--cpuset-cpus, --memory), exactly as it sizes a VM from its own CPUs/RAM.
#
#   docker build -f test/perf/docker/Dockerfile -t haxcms-perf .
#   docker run -d --name haxcms-perf --cpuset-cpus=1 --memory=4g haxcms-perf
#
# See test/perf/README.md. Test-only: fixed admin credentials, FPM status page
# open to private networks. Never deploy this image.
ARG BASE=ubuntu:24.04
FROM ${BASE}
ENV DEBIAN_FRONTEND=noninteractive
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl git procps ncurses-bin \
       apache2 php8.3-fpm php8.3-curl php8.3-zip php8.3-gd php8.3-xml php8.3-mbstring \
       php8.3-yaml php8.3-apcu php8.3-cli \
    && rm -rf /var/lib/apt/lists/*
# same Apache shape as scripts/install/ubuntu24.04.sh
RUN a2enmod proxy_fcgi setenvif rewrite headers \
    && a2enconf php8.3-fpm \
    && a2dismod mpm_prefork \
    && a2enmod mpm_event \
    && echo "ServerName localhost" > /etc/apache2/conf-available/servername.conf \
    && a2enconf servername
COPY scripts/haxcms.conf /etc/apache2/conf-available/haxcms.conf
RUN a2enconf haxcms
# FPM status page for the harness (pm.status_path), on its own port (8081)
# so HAXcms' rewrite rules never see it; reachable from private networks only.
# Not part of a real install.
RUN <<EOF
set -e
echo "pm.status_path = /fpm-status" > /etc/php/8.3/fpm/pool.d/zz-perf-status.conf
mkdir -p /var/www/fpm-status
cat > /etc/apache2/sites-available/fpm-status.conf <<'CONF'
Listen 8081
<VirtualHost *:8081>
  DocumentRoot /var/www/fpm-status
  <Location "/fpm-status">
    Require ip 127.0.0.1 10.0.0.0/8 172.16.0.0/12 192.168.0.0/16
    SetHandler "proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost/fpm-status"
  </Location>
</VirtualHost>
CONF
a2ensite fpm-status
EOF
# HAXcms itself, installed the way scripts/haxtheweb.sh does
RUN rm -rf /var/www/html
COPY --chown=www-data:www-data . /var/www/html
ARG HAXCMS_PERF_PASSWORD=perf-load-test-only
RUN cd /var/www/html \
    && TERM=dumb bash scripts/haxtheweb.sh admin "$HAXCMS_PERF_PASSWORD" >/tmp/install.log 2>&1 \
    && chown -R www-data:www-data /var/www/html
# start: size FPM to this container, then run php-fpm + Apache in the foreground
RUN <<EOF
set -e
cat > /usr/local/bin/haxcms-perf-start <<'SH'
#!/bin/bash
set -e
mkdir -p /run/php
service php8.3-fpm start >/dev/null
# the defaults under test: opcache, APCu and a pool sized from this container
bash /var/www/html/scripts/haxcms-tune.sh 8.3 | tee /var/log/haxcms-tune.log
service php8.3-fpm restart >/dev/null
# docker run -e HAXCMS_PAGE_CACHE=off|file reaches PHP-FPM through Apache
if [ -n "${HAXCMS_PAGE_CACHE:-}" ]; then
  echo "SetEnv HAXCMS_PAGE_CACHE ${HAXCMS_PAGE_CACHE}" > /etc/apache2/conf-enabled/zz-page-cache.conf
fi
exec apache2ctl -D FOREGROUND
SH
chmod +x /usr/local/bin/haxcms-perf-start
EOF
EXPOSE 80
CMD ["/usr/local/bin/haxcms-perf-start"]
