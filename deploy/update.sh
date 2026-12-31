#!/usr/bin/env bash
# Updates the app to the newest version on its branch: bash deploy/update.sh
# The new version is prepared beside the running one. If that fails, the site is not touched.
set -euo pipefail

stage=prepare
work=
stop() {
    code=$?
    [[ -z $work ]] || { git worktree remove --force "$work/app" 2>/dev/null || true; rm -rf "$work"; git worktree prune; }
    if (( code )); then
        case $stage in
            prepare) echo "The update stopped. The site still runs the old version." ;;
            backup) php artisan up --quiet; echo "The backup failed, so nothing was updated. The site is open again." ;;
            switch) echo "The update stopped halfway. The site shows the maintenance page. A backup from just before is in storage/app/backups. Correct the error above, then run: php artisan package:discover && php artisan migrate --force && php artisan queue:restart && php artisan up" ;;
        esac
    fi
    exit "$code"
}

main() {
    [[ $EUID -ne 0 ]] || { echo "Run without sudo, as the user who owns the project."; exit 1; }
    cd "$(dirname "${BASH_SOURCE[0]}")/.."
    exec 9> storage/framework/update.lock
    flock -n 9 || { echo "Another update is running."; exit 1; }
    git diff --quiet HEAD || { echo "Files were changed on this server. Commit or undo that first: git status"; exit 1; }

    git fetch --quiet
    new=$(git rev-parse '@{upstream}')
    [[ $new != "$(git rev-parse HEAD)" ]] || { echo "Already up to date."; exit 0; }
    git merge-base --is-ancestor HEAD "$new" || { echo "This server has commits that are not in the shared version. Push or undo them first."; exit 1; }

    trap stop EXIT
    echo "Preparing the new version"
    mkdir -p "${XDG_CACHE_HOME:-$HOME/.cache}"
    work=$(mktemp -d "${XDG_CACHE_HOME:-$HOME/.cache}/growvia-update.XXXXXX")
    git worktree add --quiet --detach "$work/app" "$new"
    dev=--no-dev
    grep -qE '^APP_ENV="?production' .env || dev=
    (
        cd "$work/app"
        composer install $dev --no-scripts --no-interaction --no-progress --quiet --optimize-autoloader
        npm ci --silent --no-audit --no-fund
        npm run build --silent -- --logLevel warn
    )

    php artisan down --retry=30 --quiet
    stage=backup
    php artisan growvia:backup

    stage=switch
    git merge --quiet --ff-only "$new"
    rm -rf vendor public/build
    mv "$work/app/vendor" vendor
    mv "$work/app/public/build" public/build
    # The old list of packages can name some that the new version does not have.
    rm -f bootstrap/cache/{packages,services,events}.php bootstrap/cache/routes-*.php
    php artisan package:discover --quiet
    php artisan migrate --force
    # No config:cache here: it would write the saved provider keys to a plain file and freeze the settings.
    if [[ -n $dev ]]; then php artisan route:cache --quiet; php artisan view:cache --quiet; fi
    php artisan queue:restart --quiet
    php artisan up --quiet
    stage=done
    echo "Ready: updated to $(git log -1 --format='%h %s')"
}

# The whole script is read before it runs, because the update replaces this file.
main "$@"; exit
