FROM php:8.1-apache

# Enable Apache rewrite
RUN a2enmod rewrite

# Install zip/unzip for composer
RUN apt-get update && apt-get install -y unzip && rm -rf /var/lib/apt/lists/*

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www/html

# Copy composer files first (cache layer)
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader

# Copy application code
COPY index.php ./

# Create uploads directory
RUN mkdir -p uploads && chown www-data:www-data uploads

# Expose port (Render uses $PORT)
EXPOSE 80

# Use PORT env variable (Render requirement)
RUN sed -i 's/80/${PORT}/g' /etc/apache2/sites-available/000-default.conf /etc/apache2/ports.conf

CMD ["apache2-foreground"]
