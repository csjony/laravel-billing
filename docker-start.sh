#!/bin/sh
# Container start: database URL, app key, migrations, the optional demo, then Apache.
set -e
# Hosted demo: build the database URL from a Neon connection string and a database name.
if [ -z "$DB_URL" ] && [ -n "$NEON_URL" ]; then
  DB_URL=$(php -r '$u = parse_url(getenv("NEON_URL")); echo "pgsql://".rawurlencode(urldecode($u["user"])).":".rawurlencode(urldecode($u["pass"] ?? ""))."@".$u["host"].(isset($u["port"]) ? ":".$u["port"] : "")."/".(getenv("DEMO_DB") ?: "billing").(isset($u["query"]) ? "?".$u["query"] : "");')
  export DB_URL
fi
# Render's generated values are plain base64; Laravel expects the "base64:" prefix.
case "$APP_KEY" in base64:*|"") ;; *) export APP_KEY="base64:$APP_KEY" ;; esac
php artisan migrate --force
if [ "$BILLING_DEMO" = "true" ]; then php artisan billing:demo; fi
php artisan config:cache
php artisan route:cache
exec apache2-foreground
