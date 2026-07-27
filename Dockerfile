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

# Install ssh
RUN apt-get update && apt-get install -y openssh-server \
    && mkdir -p /var/run/sshd \
    && ssh-keygen -A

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

# Configure OpenSSH for local-only use:
#   - Both password and public key auth enabled (no brute-force risk on loopback)
#   - UseDNS no             — skip reverse DNS lookup, avoids multi-second connect delay
#   - GSSAPIAuthentication no — skip GSSAPI negotiation, faster handshake
RUN sed -i 's/^#\?PermitRootLogin.*/PermitRootLogin no/'                    /etc/ssh/sshd_config \
	&& sed -i 's/^#\?PasswordAuthentication.*/PasswordAuthentication yes/'     /etc/ssh/sshd_config \
	&& sed -i 's/^#\?PubkeyAuthentication.*/PubkeyAuthentication yes/'         /etc/ssh/sshd_config \
	&& echo 'UseDNS no'               >> /etc/ssh/sshd_config \
	&& echo 'GSSAPIAuthentication no' >> /etc/ssh/sshd_config \
	&& systemctl enable ssh

RUN systemctl mask getty@.service systemd-logind.service \
    apt-daily.timer apt-daily-upgrade.timer fstrim.timer || true

EXPOSE 22
STOPSIGNAL SIGRTMIN+3
CMD ["apache2-foreground"]
