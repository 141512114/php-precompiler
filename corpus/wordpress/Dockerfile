# WordPress-Korpus: PHP-FPM + nginx, FPM ist nicht PID 1
FROM php:8.4-fpm

ARG WPCLI_VERSION

RUN apt-get update && apt-get install -y --no-install-recommends \
	nginx \
	mariadb-client \
	libpng-dev \
	libjpeg-dev \
	libfreetype6-dev \
	libzip-dev \
	libicu-dev \
	unzip \
	curl \
	ca-certificates \
	&& rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
	&& docker-php-ext-install -j$(nproc) \
	mysqli \
	pdo_mysql \
	gd \
	intl \
	zip \
	bcmath \
	exif \
	opcache

RUN curl -fsSL -o /usr/local/bin/wp \
	"https://github.com/wp-cli/wp-cli/releases/download/v${WPCLI_VERSION}/wp-cli-${WPCLI_VERSION}.phar" \
	&& chmod +x /usr/local/bin/wp && wp --allow-root --version

# Standard-Pools des Images entfernen, eigener Pool
RUN rm -f /usr/local/etc/php-fpm.d/*.conf
COPY fpm-pool.conf /usr/local/etc/php-fpm.d/www.conf
COPY php/corpus.ini /usr/local/etc/php/conf.d/zz-corpus.ini
COPY php/preload.ini.disabled /usr/local/etc/php/preload.ini.disabled
COPY nginx.conf /etc/nginx/nginx.conf
COPY start.sh /usr/local/bin/start.sh
RUN chmod +x /usr/local/bin/start.sh

EXPOSE 80
CMD ["/usr/local/bin/start.sh"]
