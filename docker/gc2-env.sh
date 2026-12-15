#!/bin/bash
# Runs a command with the container's environment.
#
# cron starts every job with a bare environment (HOME, LOGNAME, PATH, SHELL),
# and "sudo -u www-data" resets it once more, so a job never sees the variables
# the container was started with, e.g. the POSTGRES_* connection settings.
# entrypoint.sh saves them to /run/gc2-env at start; the cron jobs are run
# through this wrapper, which loads them again:
#
#   sudo -u www-data /usr/local/bin/gc2-env php -f /var/www/geocloud2/app/scripts/scheduler.php
#
# It goes after sudo, not before it. Without the file the command runs as is.

ENV_FILE="${GC2_ENV_FILE:-/run/gc2-env}"
if [ -r "$ENV_FILE" ]; then
    . "$ENV_FILE"
fi
exec "$@"
