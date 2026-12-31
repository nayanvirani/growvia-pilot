#!/usr/bin/env bash
# Load test on this computer, in its own database (<name>_load), which is removed afterwards. Takes about a minute.
set -euo pipefail
cd "$(dirname "$0")/../.."
export APP_ENV=local APP_DEBUG=false MAIL_MAILER=array APP_URL=http://127.0.0.1:8099 CACHE_PREFIX=load_
export DB_DATABASE="$(php artisan tinker --execute='echo config("database.connections.mysql.database");' | tr -d '[:space:]')_load"
[[ "$DB_DATABASE" == *_load ]] || exit 1
sql() { DB_DATABASE="" php -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); config(["database.connections.mysql.database"=>null]); Illuminate\Support\Facades\DB::connection("mysql")->statement($argv[1]);' "$1"; }
SERVER=""
finish() { [ -n "$SERVER" ] && kill "$SERVER" 2>/dev/null || true; sql "DROP DATABASE IF EXISTS \`$DB_DATABASE\`"; }
trap finish EXIT
sql "CREATE DATABASE IF NOT EXISTS \`$DB_DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
php artisan migrate:fresh --force --quiet
php tests/load/seed.php
(cd public && PHP_CLI_SERVER_WORKERS=4 exec php -d opcache.enable_cli=1 -S 127.0.0.1:8099 ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php >/dev/null 2>&1) &
SERVER=$!
sleep 1.5
echo "--- pages (4 PHP processes)"; node tests/load/web.mjs http://127.0.0.1:8099
echo "--- background jobs"; php tests/load/queue.php
