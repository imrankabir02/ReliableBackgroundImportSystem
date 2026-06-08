#!/bin/bash
set -e

# Change directory to the script's directory (submission folder)
CDIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" >/dev/null 2>&1 && pwd )"
cd "$CDIR"

# Ensure Laravel storage structure exists
mkdir -p storage/app/public
mkdir -p storage/framework/{cache/data,sessions,views,testing}
mkdir -p storage/logs

echo "=================================================================="
echo " Monica CRM Reliable Background Import System - Verification Tool"
echo "=================================================================="

# Scenario 1: Running directly inside a standalone project root (this folder itself)
if [ -f "./artisan" ] && [ -d "app" ] && [ -d "config" ]; then
    echo "Detected standalone project root..."
    
    # We make sure we don't accidentally copy overlay files if we are standalone
    if [ ! -d "vendor" ]; then
        echo "vendor/ directory not found. Running composer install..."
        if command -v composer &> /dev/null; then
            composer install --ignore-platform-reqs
        else
            echo "Error: Composer is not installed on the host. Please install it or use Docker verification."
            exit 1
        fi
    fi
    
    echo "Step 1: Preparing SQLite database for tests..."
    touch database/database-test.sqlite
    
    echo "Step 2: Running migrations..."
    php artisan migrate --database=testing --force
    
    echo "Step 3: Running PHPUnit test suite..."
    DB_TEST_DATABASE=database/database-test.sqlite vendor/bin/phpunit --filter=ImportSystemTest
    
    echo "=================================================================="
    echo " SUCCESS: Standalone verification completed successfully."
    echo "=================================================================="
    exit 0
fi

# Scenario 2: Running inside a subfolder of another Monica CRM instance
if [ -f "../artisan" ] && [ -f "../vendor/bin/phpunit" ]; then
    echo "Detected parent Monica CRM repository. Running local verification tests..."
    echo "Step 1: Synchronizing latest submission files to parent repository..."
    cp -r app/* ../app/
    cp -r database/migrations/* ../database/migrations/
    cp -r resources/js/Pages/Vault/Import/* ../resources/js/Pages/Vault/Import/ 2>/dev/null || true
    cp -r tests/Feature/* ../tests/Feature/
    cp routes/api.php ../routes/api.php
    cp routes/console.php ../routes/console.php
    cp routes/web.php ../routes/web.php
    
    echo "Step 2: Preparing local SQLite database for tests..."
    touch ../database/database-test.sqlite
    
    echo "Step 3: Running migrations..."
    (cd .. && php artisan migrate --database=testing --force)
    
    echo "Step 4: Running PHPUnit test suite..."
    (cd .. && DB_TEST_DATABASE=database/database-test.sqlite vendor/bin/phpunit --filter=ImportSystemTest)
    
    echo "=================================================================="
    echo " SUCCESS: Local verification completed successfully."
    echo "=================================================================="
    exit 0
fi

# Scenario 3: Falling back to Docker
if command -v docker &> /dev/null && (command -v docker-compose &> /dev/null || docker compose version &> /dev/null); then
    echo "Using Docker to spin up verification sandbox container..."
    echo "Building and running tests in Docker..."
    
    if command -v docker-compose &> /dev/null; then
        docker-compose up --build --exit-code-from test-verifier
    else
        docker compose up --build --exit-code-from test-verifier
    fi
    
    echo "=================================================================="
    echo " SUCCESS: Docker verification completed successfully."
    echo "=================================================================="
    exit 0
fi

echo "Error: Could not run verification automatically."
echo "Please install Composer and run 'composer install' locally, or install Docker/Docker Compose."
exit 1
