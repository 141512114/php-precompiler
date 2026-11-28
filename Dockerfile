# Apache PHP image with common extensions
FROM php:8.4-apache

# Install system dependencies required by PHP extensions
RUN apt-get update && apt-get install -y \
	libpng-dev \
	libjpeg-dev \
	libfreetype6-dev \
	libzip-dev \
	libicu-dev \
	libonig-dev \
	cron \
	unzip \
	curl \
	&& rm -rf /var/lib/apt/lists/*

# Configure and install PHP extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
	&& docker-php-ext-install -j$(nproc) \
	pdo_mysql \
	mysqli \
	gd \
	zip \
	intl \
	mbstring \
	opcache \
	bcmath

# Enable Apache modules commonly needed for PHP apps
RUN a2enmod rewrite headers expires

# Copy virtual host configuration over
COPY apache-vhost.conf /etc/apache2/sites-available/000-default.conf

# Set the working directory
WORKDIR /var/www/html/

# For a shell: container exec -it php-precompiler bash
CMD ["apache2-foreground"]
