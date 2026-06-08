#!/bin/bash
set -e

echo "=================================================================="
echo " Monica CRM Reliable Background Import System - Installer"
echo "=================================================================="

# Determine target directory
TARGET_DIR=""

if [ -n "$1" ]; then
    TARGET_DIR="$1"
else
    # Check if run as a subdirectory of Monica CRM
    if [ -f "../artisan" ] && [ -f "../composer.json" ]; then
        TARGET_DIR=".."
    fi
fi

if [ -z "$TARGET_DIR" ]; then
    echo "Error: Target Monica CRM directory not specified, and not running as a subfolder."
    echo "Usage: ./install.sh <path-to-monica-crm-root>"
    echo "Example: ./install.sh /var/www/monica"
    exit 1
fi

# Resolve absolute path
TARGET_DIR=$(realpath "$TARGET_DIR")

if [ ! -f "$TARGET_DIR/artisan" ]; then
    echo "Error: Directory '$TARGET_DIR' does not appear to be a Monica CRM installation (artisan file not found)."
    exit 1
fi

echo "Installing files to: $TARGET_DIR"

# Ensure target subdirectories exist
mkdir -p "$TARGET_DIR/app"
mkdir -p "$TARGET_DIR/database/migrations"
mkdir -p "$TARGET_DIR/resources/js/Pages/Vault/Import"
mkdir -p "$TARGET_DIR/tests/Feature"
mkdir -p "$TARGET_DIR/routes"

# Copy the files
cp -r app/* "$TARGET_DIR/app/"
cp -r database/migrations/* "$TARGET_DIR/database/migrations/"
cp -r resources/js/Pages/Vault/Import/* "$TARGET_DIR/resources/js/Pages/Vault/Import/" 2>/dev/null || true
cp -r tests/Feature/* "$TARGET_DIR/tests/Feature/"
cp routes/api.php "$TARGET_DIR/routes/api.php"
cp routes/console.php "$TARGET_DIR/routes/console.php"
cp routes/web.php "$TARGET_DIR/routes/web.php"

echo "=================================================================="
echo " SUCCESS: Installation complete!"
echo "=================================================================="
echo "Next steps in your Monica CRM directory ($TARGET_DIR):"
echo "  1. Run database migrations:"
echo "     php artisan migrate"
echo "  2. Run the test suite:"
echo "     php artisan test --filter=ImportSystemTest"
echo "  3. Start the queue worker (for background importing):"
echo "     php artisan queue:work"
echo "=================================================================="
