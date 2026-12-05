#!/usr/bin/env bash
set -euo pipefail

revision="${1:?A tested Git revision is required}"
[[ "$revision" =~ ^[a-f0-9]{40}$ ]] || exit 2
base=/home/u715355537/apps/hwnix-bill-staging
shared="$base/shared"
release="$base/releases/$revision"
web=/home/u715355537/domains/hwnix.com/public_html/staging-api
[[ "$(whoami)" == u715355537 ]] || exit 2
[[ "$(realpath "$base")" == "$base" ]] || exit 2
[[ "$(realpath "$shared")" == "$shared" ]] || exit 2
test -s "$shared/.env"
exec 9>"$base/deploy.lock"
flock -w 300 9

# Check the web root before changing the active release.
# Initial physical-directory conversion is an explicit provisioning operation.
[[ -L "$web" && "$(readlink "$web")" == "$base/current" ]] || {
    echo 'Expected provisioned staging symlink; refusing physical-root replacement'; exit 2;
}
[[ "$(realpath "$base/releases")" == "$base/releases" ]] || exit 2
[[ ! -e "$release" && ! -L "$release" ]] || {
    echo 'Release directory already exists; refusing to overwrite an immutable revision'; exit 2;
}

mkdir "$release"
[[ "$(realpath "$release")" == "$release" ]] || exit 2
tar -xzf "$base/incoming/$revision.tgz" -C "$release"
cd "$release"
for item in .env storage; do
    if [[ -L "$item" ]]; then
        [[ "$(readlink "$item")" == "$shared/$item" ]] || exit 2
    else
        [[ ! -e "$item" ]] || { echo 'Refusing an artifact containing runtime state'; exit 2; }
        ln -s "$shared/$item" "$item"
    fi
done
mkdir -p bootstrap/cache
php tools/deploy/staging-guard.php env
bash -n tools/deploy/switch-release.sh
composer dump-autoload --no-dev --optimize --no-interaction
php tools/deploy/staging-guard.php assert

# Equivalent production preparation, strictly on the verified staging DB.
php artisan migrate --force
php artisan db:seed --class=PermissionsSeeder --force
php tools/deploy/staging-guard.php protect-bootstrap
php artisan db:seed --class=SystemUnitsSeeder --force
php artisan db:seed --class=CashBoxTypeSeeder --force
php tools/deploy/staging-guard.php legal
php artisan permission:cache-reset
php artisan cache:clear
php artisan config:clear
php artisan route:clear
php artisan view:clear
php artisan event:clear
php artisan config:cache
php artisan route:cache
# Hostinger disables PHP symlink/exec; create the configured link in SSH.
if [[ -L public/storage ]]; then
    [[ "$(readlink public/storage)" == "$shared/storage/app/public" ]] || exit 2
else
    [[ ! -e public/storage ]] || exit 2
    ln -s "$shared/storage/app/public" public/storage
fi
php tools/deploy/staging-guard.php assert
printf '%s\n' "$revision" > public/staging-revision.txt
printf 'User-agent: *\nDisallow: /\n' > public/robots.txt

health_check() {
    [[ "$(curl --fail --silent --show-error --max-time 30 https://staging-api.hwnix.com/staging-revision.txt)" == "$revision" ]] &&
        curl --fail --silent --show-error --max-time 30 --retry 3 --retry-delay 5 https://staging-api.hwnix.com/up > /dev/null
}
source "$release/tools/deploy/switch-release.sh"
switch_release
echo "Activated staging revision $revision"
