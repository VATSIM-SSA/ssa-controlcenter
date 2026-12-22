#!/bin/bash
set -e

CONTROL_CENTER_ROOT=/app
SELF_SIGNED_KEY=/etc/ssl/private/apache-selfsigned.key
SELF_SIGNED_CERT=/etc/ssl/certs/apache-selfsigned.crt

if [ ! -f "$SELF_SIGNED_KEY" ] || [ ! -f "$SELF_SIGNED_CERT" ]; then
    # Generate a self-signed cert to support SSL connections
    openssl req -x509 -nodes -days 358000 -newkey rsa:2048 -keyout "$SELF_SIGNED_KEY" -out "$SELF_SIGNED_CERT" -subj "/O=Your vACC/CN=Control Center"
fi

if [ -z "$APP_KEY" ] && [ ! -f "$CONTROL_CENTER_ROOT/.env" ]; then
    echo "################################################################################"
    echo "WARNING: You need to follow the configuration guide for Control Center"
    echo "################################################################################"
    echo "WARNING: Copying over example .env file"
    cp container/example-prod.env .env
    echo "WARNING: Temporarily updating the application key"
    php artisan key:generate
fi

# VATSSA: Apache runs as www-data and must own storage. A storage volume keeps the ownership
# of the image that first created it, and any artisan command run as root (docker exec
# defaults to root) creates root-owned cache folders that www-data cannot write into.
# storage-owner.sh checks the cache, sessions and logs fully and the rest only near the top,
# so a large uploads folder never delays the start.
sh "$CONTROL_CENTER_ROOT/container/storage-owner.sh" "$CONTROL_CENTER_ROOT/storage" www-data

exec docker-php-entrypoint "$@"
