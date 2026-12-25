#!/bin/sh -e
# Wrapper for ttrss-updater: run resend.php every 5 min in background
# (output goes to Docker stdout -> docker logs -f ttrss-updater),
# then exec the original update daemon entrypoint.

# Run resend loop in background; its stdout is inherited from Docker's fd 1.
(
    while true; do
        /usr/bin/php85 /var/www/html/tt-rss/plugins.local/af_telegram_alerts/resend.php 2>&1
        sleep 300
    done
) &

exec /opt/tt-rss/updater.sh "$@"
