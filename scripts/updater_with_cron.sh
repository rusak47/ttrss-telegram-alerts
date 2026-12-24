#!/bin/sh -e
# Wrapper for ttrss-updater: start crond (reads TG_* env from the container)
# then exec the update daemon as before.

# Install the crontab entry if not already present (idempotent).
if ! crontab -l 2>/dev/null | grep -q 'af_telegram_alerts/resend.php'; then
    # Build new crontab file
    tmpfile=$(mktemp)
    cat /dev/null > "$tmpfile"
    # Copy existing crontab, removing any old resend.php lines
    crontab -l 2>/dev/null | grep -v 'af_telegram_alerts/resend.php' > "$tmpfile" 2>/dev/null || true
    # Append the new entry
    echo '*/5 * * * * /usr/bin/php85 /var/www/html/tt-rss/plugins.local/af_telegram_alerts/resend.php 2>&1' >> "$tmpfile"
    crontab "$tmpfile"
    rm -f "$tmpfile"
    echo "Installed af_telegram_alerts resend crontab entry."
fi

# Start crond; it inherits the container env (TG_ALERTS_ENDPOINT, TG_ALERTS_TOKEN).
# crond writes to stdout, so `docker logs -f ttrss-updater` shows the resend output.
crond

# Delegate to the original updater entrypoint.
exec /opt/tt-rss/updater.sh "$@"