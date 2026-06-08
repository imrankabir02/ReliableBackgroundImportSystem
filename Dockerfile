FROM php:8.4-cli

# Install system dependencies
RUN apt-get update && apt-get install -y \
    git \
    unzip \
    sqlite3 \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libicu-dev \
    libzip-dev \
    libsqlite3-dev \
    && rm -rf /var/lib/apt/lists/*

# Configure and install PHP extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) gd intl bcmath zip pdo_mysql pdo_sqlite pcntl

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www/html

# Clone the baseline Monica CRM codebase
RUN git clone --depth 1 https://github.com/monicahq/monica.git .

# Copy submission files on top of the cloned project
COPY app/ app/
COPY database/ database/
COPY resources/ resources/
COPY routes/ routes/
COPY tests/ tests/
COPY test_contacts.csv test_contacts.csv

# Set up test environment variables in .env
RUN cp .env.example .env && \
    sed -i 's/DB_CONNECTION=mysql/DB_CONNECTION=sqlite/g' .env && \
    sed -i 's/DB_DATABASE=monica/DB_DATABASE=database\/database-test.sqlite/g' .env && \
    sed -i 's/QUEUE_CONNECTION=sync/QUEUE_CONNECTION=sync/g' .env

# Install composer dependencies
RUN composer install --no-interaction --no-progress --no-scripts --ignore-platform-reqs

# Generate key, touch the sqlite database file, run migrations, and execute tests
CMD php artisan key:generate && \
    touch database/database-test.sqlite && \
    php artisan migrate --database=testing --force && \
    vendor/bin/phpunit --filter=ImportSystemTest
