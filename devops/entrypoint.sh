#!/bin/sh

set -e

# Function to log with timestamp
log() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $1"
}

# Function to handle errors
handle_error() {
    log "ERROR: $1"
    exit 1
}

START_TS=$(date +%s)
log "Starting container initialization..."
step_done() { log "  done: $1 (+$(( $(date +%s) - START_TS ))s since start)"; }

# The image does not contain .env (it is built in CI and pushed to a registry).
# deploy.sh mounts the server's .env here; copy it in, owned by www-data like before.
if [ -f /run/secrets/app.env ]; then
    cp /run/secrets/app.env /var/www/.env
    chown www-data:www-data /var/www/.env
    chmod 600 /var/www/.env
fi

# Check if .env file exists
if [ ! -f /var/www/.env ]; then
    handle_error ".env file not found. Container cannot start without environment configuration."
fi

# Ensure storage/logs directory exists and has correct permissions
log "Setting up storage directories and permissions..."
mkdir -p /var/www/storage/logs
mkdir -p /var/www/storage/framework/sessions
mkdir -p /var/www/storage/framework/views
mkdir -p /var/www/storage/framework/cache
mkdir -p /var/www/bootstrap/cache

chmod -R 775 /var/www/storage
chmod -R 775 /var/www/bootstrap/cache
chown -R www-data:www-data /var/www/storage
chown -R www-data:www-data /var/www/bootstrap/cache

# (No separate DB connection test and no composer dump-autoload here: `migrate` fails
# loudly if the database is unreachable, and the optimized autoloader is built into the image.
# Each extra artisan call boots the whole framework, which costs seconds per start.)

log "Creating storage link..."
php artisan storage:link || log "Storage link already exists or failed (non-critical)"

log "Running database migrations..."
php artisan migrate --force || handle_error "Database migration failed"
step_done migrate

# Optional: Run seeders (uncomment if needed)
log "Running database seeders..."
php artisan db:seed --force || log "Database seeding failed (non-critical)"
step_done db:seed
php artisan tenant:seed --force || log "Database Tenant seeding failed (non-critical)"
step_done tenant:seed
# Seeders and permission commands can change permissions with bulk queries that skip model
# events. Start every release with a fresh permission cache.
php artisan permission:cache-reset || log "Permission cache reset failed (non-critical)"

# Clear and cache configuration
log "Optimizing Laravel..."
php artisan config:cache || log "Config cache failed (non-critical)"
php artisan route:cache || log "Route cache failed (non-critical)"
php artisan view:cache || log "View cache failed (non-critical)"
php artisan event:cache || log "Event cache failed (non-critical)"

# RoadRunner binary is baked into the image at /var/www/rr; only install if it is missing.
if [ ! -x /var/www/rr ]; then
    log "Setting up Octane (rr missing from image)..."
    php artisan octane:install --server=roadrunner --no-interaction || log "Octane install failed (non-critical)"
fi

log "Container initialization completed successfully in $(( $(date +%s) - START_TS ))s"

# Fix permissions again in case artisan commands created root-owned files
log "Fixing permissions..."
chown -R www-data:www-data /var/www/storage
chown -R www-data:www-data /var/www/bootstrap/cache
chmod -R 775 /var/www/storage
chmod -R 775 /var/www/bootstrap/cache

# Start Supervisor
log "Starting supervisord..."
exec "$@"
