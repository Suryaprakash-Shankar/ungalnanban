FROM php:8.3-apache

# Install required system libraries and PHP extensions (PDO MySQL, GD, mbstring, curl)
RUN apt-get update && apt-get install -y \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libzip-dev \
    zip \
    unzip \
    curl \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) pdo_mysql gd zip \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Enable Apache mod_rewrite for REST API front-controller routing
RUN a2enmod rewrite headers

# Configure Apache DocumentRoot to point directly to backend/public
ENV APACHE_DOCUMENT_ROOT=/var/www/html/backend/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/000-default.conf
RUN sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Allow .htaccess overrides in DocumentRoot
RUN echo '<Directory /var/www/html/backend/public>\n\
    Options -Indexes +FollowSymLinks\n\
    AllowOverride All\n\
    Require all granted\n\
</Directory>' > /etc/apache2/conf-available/override.conf \
    && a2enconf override

# Set working directory
WORKDIR /var/www/html

# Copy application files (root repository including backend, admin, and docs)
COPY . /var/www/html/

# Ensure uploads directory exists and is writeable by www-data
RUN mkdir -p /var/www/html/backend/public/uploads/marketplace \
    && chown -R www-data:www-data /var/www/html/backend/public/uploads

# Configure Render dynamic port binding (default 10000 or 80)
EXPOSE 80 10000
CMD sed -i "s/80/${PORT:-80}/g" /etc/apache2/ports.conf /etc/apache2/sites-available/000-default.conf && apache2-foreground
