#!/bin/bash

set -e
set -x

# ============================================
# VALIDATE REQUIRED ENVIRONMENT VARIABLES
# ============================================
echo "Validating required environment variables..."

REQUIRED_VARS=(
    "DEPLOYMENT_ID"
    "APP_ENV"
    "APP_DEBUG"
    "DB_HOST"
    "DB_PORT"
    "DB_USERNAME"
    "DB_PASSWORD"
    "DB_NAME"
    "APP_KEY"
    "JWT_SECRET"
    "AWS_KEY"
    "AWS_SECRET"
    "MAIL_HOST"
    "MAIL_PORT"
    "MAIL_USERNAME"
    "MAIL_PASSWORD"
    "MAIL_ENCRYPTION"
    "MAIL_FROM_ADDRESS"
    "GOOGLE_MAPS_API_KEY"
    "SMS_MORA_KEY"
    "SMS_MORA_USER"
    "SMS_MORA_SENDER"
    "TWILIO_SID"
    "TWILIO_AUTH_TOKEN"
    "TWILIO_WHATSAPP_FROM"
    "OPENROUTER_API_KEY"
    "REVERB_APP_ID"
    "REVERB_APP_KEY"
    "REVERB_APP_SECRET"
)

MISSING_VARS=()
for var in "${REQUIRED_VARS[@]}"; do
    if [ -z "${!var}" ]; then
        MISSING_VARS+=("$var")
    fi
done

if [ ${#MISSING_VARS[@]} -ne 0 ]; then
    echo "ERROR: Missing required environment variables:"
    printf '  - %s\n' "${MISSING_VARS[@]}"
    echo ""
    echo "Please ensure all required GitHub secrets are configured in your repository."
    exit 1
fi

echo "✓ All required environment variables are present"

# ============================================
# DEPLOYMENT CONFIGURATION
# ============================================

# Generate a unique cache bust value using the current timestamp
CACHEBUST=$(date +%s)

# Generate a random suffix for the docker compose project name
RANDOM_SUFFIX=$(head /dev/urandom | tr -dc 'a-z0-9' | head -c 8)
DOCKER_NAMESPACE="${DEPLOYMENT_ID}-${RANDOM_SUFFIX}"

# Export variables as environment variables so Docker Compose can use them
export CACHEBUST

# Deployment directory configuration
DEPLOY_DIR="${DEPLOY_BASE_DIR:-/home/deployer/laravel/deployments}/$DEPLOYMENT_ID/code"

echo "Deployment ID: $DEPLOYMENT_ID"
echo "Deployment Directory: $DEPLOY_DIR"
echo "Docker Namespace: $DOCKER_NAMESPACE"
echo "Environment: $APP_ENV"

# Navigate to deployment directory
mkdir -p $DEPLOY_DIR
cd $DEPLOY_DIR

# Find containers and images related to the existing deployment
OLD_CONTAINERS=$(docker ps -a --filter "name=${DEPLOYMENT_ID}-" --format "{{.ID}}" | tr '\n' ' ')
OLD_IMAGES=$(docker images --filter "reference=*${DEPLOYMENT_ID}-*" --format "{{.ID}}" | tr '\n' ' ')
echo "Found old containers: $OLD_CONTAINERS"
echo "Found old images: $OLD_IMAGES"

# ============================================
# ENVIRONMENT-SPECIFIC CONFIGURATION
# ============================================

# Set replicas based on environment (can be overridden via env var)
if [ -z "$REPLICAS" ]; then
    if [ "$APP_ENV" == "production" ]; then
        REPLICAS=1
    else
        REPLICAS=1
    fi
fi

export REPLICAS

# Application configuration
APP_NAME="${APP_NAME:-Constrix}"
APP_URL="${APP_URL:-core-be-$DEPLOYMENT_ID.constrix-nv.com}"

if [[ "$DEPLOYMENT_ID" == *"pr"* && "$APP_ENV" != "production" ]]; then
  DB_NAME="$DB_NAME-pr"
else
  DB_NAME="$DB_NAME-$DEPLOYMENT_ID"
fi

# ============================================
# CREATE .ENV FILE FROM ENVIRONMENT VARIABLES
# ============================================

# AWS/Storage configuration (with defaults)
AWS_DEFAULT_REGION="${AWS_DEFAULT_REGION:-us-east-1}"
AWS_ENDPOINT="${AWS_ENDPOINT:-https://constrix.fra1.digitaloceanspaces.com}"
AWS_USE_PATH_STYLE_ENDPOINT="${AWS_USE_PATH_STYLE_ENDPOINT:-true}"
MINIO_PUBLIC_BUCKET="${MINIO_PUBLIC_BUCKET:-contrix}"
MINIO_PRIVATE_BUCKET="${MINIO_PRIVATE_BUCKET:-contrix-archive-private}"

# AWS Rekognition (face verification) — optional feature, defaults to disabled.
# These are REAL AWS credentials, separate from AWS_KEY/AWS_SECRET (DigitalOcean Spaces).
FACE_RECOGNITION_ENABLED="${FACE_RECOGNITION_ENABLED:-false}"
AWS_REKOGNITION_REGION="${AWS_REKOGNITION_REGION:-us-east-1}"
FACE_MATCH_SIMILARITY_THRESHOLD="${FACE_MATCH_SIMILARITY_THRESHOLD:-80}"
FACE_LIVENESS_CONFIDENCE_THRESHOLD="${FACE_LIVENESS_CONFIDENCE_THRESHOLD:-90}"

# ============================================
# GENERATE APP_KEY IF NOT PROVIDED
# ============================================
if [ -z "$APP_KEY" ] || [ "$APP_KEY" = "" ]; then
    echo "APP_KEY not provided. Generating new APP_KEY..."
    # Generate a random base64 key (32 bytes = 44 characters in base64)
    GENERATED_KEY=$(openssl rand -base64 32)
    APP_KEY="base64:${GENERATED_KEY}"
    echo "✓ APP_KEY generated successfully"
else
    echo "✓ Using APP_KEY from environment variable"
fi

echo "Creating .env file..."

cat <<EOF > .env
APP_NAME="${APP_NAME}"
APP_ENV="${APP_ENV}"
APP_URL="${APP_URL}"
APP_DEBUG="${APP_DEBUG}"
LOG_CHANNEL=daily
LOG_DAILY_DAYS="${LOG_DAILY_DAYS:-14}"
DB_CONNECTION=mysql
DB_HOST="${DB_HOST}"
DB_PORT="${DB_PORT}"
DB_USERNAME="${DB_USERNAME}"
DB_PASSWORD="${DB_PASSWORD}"
DB_DATABASE="${DB_NAME}"
QUEUE_CONNECTION=database
SESSION_DRIVER=database
CACHE_STORE=redis
CACHE_PREFIX="${DEPLOYMENT_ID}"
REDIS_CLIENT=phpredis
REDIS_HOST=backend-redis
REDIS_PORT=6379
APP_KEY="${APP_KEY}"
JWT_SECRET="${JWT_SECRET}"
MAIL_MAILER=smtp
MAIL_HOST="${MAIL_HOST}"
MAIL_PORT="${MAIL_PORT}"
MAIL_USERNAME="${MAIL_USERNAME}"
MAIL_PASSWORD="${MAIL_PASSWORD}"
MAIL_ENCRYPTION="${MAIL_ENCRYPTION}"
MAIL_FROM_ADDRESS="${MAIL_FROM_ADDRESS}"
MAIL_FROM_NAME="${APP_NAME}"
AWS_ACCESS_KEY_ID="${AWS_KEY}"
AWS_SECRET_ACCESS_KEY="${AWS_SECRET}"
AWS_DEFAULT_REGION="${AWS_DEFAULT_REGION}"
AWS_ENDPOINT="${AWS_ENDPOINT}"
AWS_USE_PATH_STYLE_ENDPOINT="${AWS_USE_PATH_STYLE_ENDPOINT}"
MINIO_PUBLIC_BUCKET="${MINIO_PUBLIC_BUCKET}"
MINIO_PRIVATE_BUCKET="${MINIO_PRIVATE_BUCKET}"
GOOGLE_MAPS_API_KEY="${GOOGLE_MAPS_API_KEY}"
SMS_MORA_KEY="${SMS_MORA_KEY}"
SMS_MORA_USER="${SMS_MORA_USER}"
SMS_MORA_SENDER="${SMS_MORA_SENDER}"
TWILIO_SID="${TWILIO_SID}"
TWILIO_AUTH_TOKEN="${TWILIO_AUTH_TOKEN}"
TWILIO_WHATSAPP_FROM="${TWILIO_WHATSAPP_FROM}"
TWILIO_VOICE_API_KEY_SID="${TWILIO_VOICE_API_KEY_SID}"
TWILIO_VOICE_API_KEY_SECRET="${TWILIO_VOICE_API_KEY_SECRET}"
TWILIO_VOICE_FROM="${TWILIO_VOICE_FROM}"
OPENROUTER_API_KEY="${OPENROUTER_API_KEY}"
BROADCAST_CONNECTION=reverb
REVERB_APP_ID="${REVERB_APP_ID}"
REVERB_APP_KEY="${REVERB_APP_KEY}"
REVERB_APP_SECRET="${REVERB_APP_SECRET}"
REVERB_HOST="0.0.0.0"
REVERB_PORT=8081
REVERB_SCHEME="http"
PCLOUD_ENABLED="${PCLOUD_ENABLED:-true}"
PCLOUD_EMAIL="${PCLOUD_EMAIL}"
PCLOUD_PASSWORD="${PCLOUD_PASSWORD}"
PCLOUD_ROOT_FOLDER="${PCLOUD_ROOT_FOLDER:-Constrix Archive}"
PCLOUD_DISPATCH="${PCLOUD_DISPATCH:-queue}"
FACE_RECOGNITION_ENABLED="${FACE_RECOGNITION_ENABLED}"
AWS_REKOGNITION_ACCESS_KEY_ID="${AWS_REKOGNITION_ACCESS_KEY_ID}"
AWS_REKOGNITION_SECRET_ACCESS_KEY="${AWS_REKOGNITION_SECRET_ACCESS_KEY}"
AWS_REKOGNITION_REGION="${AWS_REKOGNITION_REGION}"
FACE_MATCH_SIMILARITY_THRESHOLD="${FACE_MATCH_SIMILARITY_THRESHOLD}"
FACE_LIVENESS_CONFIDENCE_THRESHOLD="${FACE_LIVENESS_CONFIDENCE_THRESHOLD}"

EOF

if [ "${FACE_RECOGNITION_ENABLED}" = "true" ] && { [ -z "${AWS_REKOGNITION_ACCESS_KEY_ID}" ] || [ -z "${AWS_REKOGNITION_SECRET_ACCESS_KEY}" ]; }; then
  echo "WARNING: FACE_RECOGNITION_ENABLED=true but AWS_REKOGNITION_ACCESS_KEY_ID / AWS_REKOGNITION_SECRET_ACCESS_KEY are empty."
  echo "Add GitHub Actions secrets AWS_REKOGNITION_ACCESS_KEY_ID and AWS_REKOGNITION_SECRET_ACCESS_KEY, then redeploy."
fi

if [ -z "${PCLOUD_EMAIL}" ] || [ -z "${PCLOUD_PASSWORD}" ]; then
  echo "WARNING: PCLOUD_EMAIL / PCLOUD_PASSWORD are empty — archive files will NOT sync to pCloud."
  echo "Add GitHub Actions secrets PCLOUD_EMAIL and PCLOUD_PASSWORD, then redeploy."
else
  echo "✓ pCloud credentials present (enabled=${PCLOUD_ENABLED})"
fi

echo "APP_ENV: $APP_ENV"

cat .env

# Secure the .env file
chmod 600 .env

cd "$DEPLOY_DIR/devops"

# Only one backend build at a time on this server. dev and production pushes
# used to build in parallel and slowed each other down to ~20 minutes.
# The lock waits (it does not cancel anything) and is released when this script exits.
DEPLOY_LOCK_FILE="${DEPLOY_LOCK_FILE:-/tmp/constrix-backend-deploy.lock}"
exec 9>"$DEPLOY_LOCK_FILE"
echo "Waiting for deploy lock $DEPLOY_LOCK_FILE ..."
flock 9
echo "✓ Got deploy lock"

# Build the Docker images, reusing cached layers where possible.
# --pull still ensures the base image is refreshed when a newer patch is available.
docker compose build --pull

# Start the containers with the new unique namespace and remove any orphaned containers.
# The old containers keep serving traffic until the new one is healthy.
docker compose -p $DOCKER_NAMESPACE up --force-recreate --remove-orphans -d

# ============================================
# ZERO-DOWNTIME SWITCH: wait for the new container to be healthy
# ============================================
# The entrypoint runs migrations, seeders and caches before the app starts
# (~2 minutes). Traefik only routes to containers whose health check passes,
# so the old container must stay up until then.
NEW_CONTAINERS=$(docker compose -p $DOCKER_NAMESPACE ps -q)
if [ -z "$NEW_CONTAINERS" ]; then
    echo "ERROR: no new containers found for $DOCKER_NAMESPACE. Keeping the old containers running."
    exit 1
fi
HEALTH_TIMEOUT="${HEALTH_TIMEOUT:-600}"
echo "Waiting up to ${HEALTH_TIMEOUT}s for new containers to become healthy..."
SECONDS_WAITED=0
while true; do
    ALL_HEALTHY=true
    for cid in $NEW_CONTAINERS; do
        STATUS=$(docker inspect -f '{{if .State.Health}}{{.State.Health.Status}}{{else}}{{.State.Status}}{{end}}' "$cid" 2>/dev/null || echo "missing")
        # The entrypoint exits on a failed migration and Docker restarts it: treat that as a failure.
        RESTARTS=$(docker inspect -f '{{.RestartCount}}' "$cid" 2>/dev/null || echo 0)
        if [ "$RESTARTS" -gt 0 ]; then STATUS="exited"; fi
        case "$STATUS" in
            healthy) ;;
            unhealthy|exited|dead|missing)
                echo "ERROR: new container $cid is $STATUS. Keeping the old containers running."
                docker logs --tail 100 "$cid" || true
                docker compose -p $DOCKER_NAMESPACE down || true
                exit 1
                ;;
            *) ALL_HEALTHY=false ;;
        esac
    done
    if [ "$ALL_HEALTHY" = true ]; then
        echo "✓ New containers are healthy after ${SECONDS_WAITED}s"
        break
    fi
    if [ "$SECONDS_WAITED" -ge "$HEALTH_TIMEOUT" ]; then
        echo "ERROR: new containers not healthy after ${HEALTH_TIMEOUT}s. Keeping the old containers running."
        for cid in $NEW_CONTAINERS; do docker logs --tail 100 "$cid" || true; done
        docker compose -p $DOCKER_NAMESPACE down || true
        exit 1
    fi
    sleep 5
    SECONDS_WAITED=$((SECONDS_WAITED + 5))
done

# Stop and remove old containers related to this deployment
if [ -n "$OLD_CONTAINERS" ]; then
    echo "Stopping and removing old containers for deployment $DEPLOYMENT_ID"
    for container_id in $OLD_CONTAINERS; do
        echo "Removing container $container_id"
        docker rm -f $container_id || true
    done
fi

# Remove old images related to this deployment
if [ -n "$OLD_IMAGES" ]; then
    echo "Removing old Docker images for deployment $DEPLOYMENT_ID"
    for img_id in $OLD_IMAGES; do
        # Check if the image is not being used by any container
        if ! docker ps -a --filter "ancestor=$img_id" --format "{{.ID}}" | grep -q .; then
            echo "Removing image $img_id"
            docker rmi -f $img_id || true
        else
            echo "Image $img_id is still in use, skipping removal"
        fi
    done
fi

# Clean up any dangling images
docker image prune -f --filter "until=24h"

# System cleanup functions
cleanup_server() {
    echo "Performing server cleanup..."

    # Clean up Docker resources
    echo "Cleaning up unused Docker resources..."
    # Remove all stopped containers
    docker container prune -f
    # Remove unused networks
    docker network prune -f
    # Remove unused volumes (use with caution)
    docker volume prune -f
    # Remove all dangling images
    docker image prune -f
    # NOTE: BuildKit build cache is intentionally NOT pruned here anymore.
    # Pruning it on every deploy forced every build to start from scratch
    # (composer install, apt-get, etc.), which is what made deploys so slow.
    # Prune it periodically instead, e.g. via a nightly cron job:
    #   docker builder prune -af --filter "until=72h"

    # Clean up system temp files
    echo "Cleaning up system temporary files..."
    # Clean apt cache
    if command -v apt-get &> /dev/null; then
        apt-get clean -y || true
        apt-get autoclean -y || true
    fi

    # Clean /tmp directory (files older than 7 days)
    find /tmp -type f -atime +7 -delete 2>/dev/null || true

    # Clean log files (keep some history)
    find /var/log -type f -name "*.gz" -delete 2>/dev/null || true
    find /var/log -type f -name "*.1" -delete 2>/dev/null || true

    # Check disk space after cleanup
    echo "Disk space after cleanup:"
    df -h /
}

# Run server cleanup
cleanup_server

echo "Deployment completed successfully with new docker namespace: $DOCKER_NAMESPACE"
