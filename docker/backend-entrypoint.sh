#!/bin/sh
set -eu

cd /var/www/html

mkdir -p \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

chown -R www-data:www-data storage bootstrap/cache

# The bind mount hides files installed while building the image on some Docker
# versions. The named vendor volume normally avoids this, and this fallback
# also keeps a fresh checkout usable.
if [ ! -f vendor/autoload.php ]; then
    composer install --no-interaction --prefer-dist --no-progress
fi

echo "Waiting for MySQL..."
attempt=0
until php -r '
try {
    new PDO(
        "mysql:host=" . getenv("DB_HOST") . ";port=" . getenv("DB_PORT") . ";dbname=" . getenv("DB_DATABASE"),
        getenv("DB_USERNAME"),
        getenv("DB_PASSWORD")
    );
} catch (Throwable $error) {
    exit(1);
}
'; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 30 ]; then
        echo "MySQL did not become available in time." >&2
        exit 1
    fi
    sleep 2
done

# Seed only a brand-new database. Existing development data is never reset or
# overwritten when containers restart.
database_is_empty="$(php -r '
$pdo = new PDO(
    "mysql:host=" . getenv("DB_HOST") . ";port=" . getenv("DB_PORT") . ";dbname=" . getenv("DB_DATABASE"),
    getenv("DB_USERNAME"),
    getenv("DB_PASSWORD")
);
echo $pdo->query("SHOW TABLES")->rowCount() === 0 ? "yes" : "no";
')"

php artisan migrate --force

if [ "${AUTO_SEED:-true}" = "true" ] && [ "$database_is_empty" = "yes" ]; then
    php artisan db:seed --force
fi

exec "$@"
