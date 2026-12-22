#!/bin/sh
# This is a manual script for entering maintenance mode and
# migrating the database during an upgrade of Control Center.
#
# WARNING:
# This script does not perform any validation steps or
# otherwise ensures that it is doing the right thing at the
# right time.
#
# VATSSA: every artisan command runs as www-data, the user Apache serves as. Run as root
# (docker exec defaults to root), optimize:clear recreates cache folders www-data cannot
# write, and cached pages answer 500.
artisan() {
    if [ "$(id -u)" = "0" ]; then
        su -s /bin/sh www-data -c 'exec php artisan "$@"' sh "$@"
    else
        php artisan "$@"
    fi
}

# Turn maintenance mode on, unless it's the initial run
artisan down --render="errors.maintenance"

# Artisan magic
artisan migrate

# Clear all of the cache
artisan optimize:clear

# Turn maintenance mode off
artisan up
