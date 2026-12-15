#!/bin/sh
# Install the extension from an archive into a dockerised CiviCRM TEST site
# and run the end-to-end test (tests/e2e/sg-e2e.php).
#
# Usage: [REINSTALL=1] sh sg-e2e.sh <docker compose folder> <archive.tar.gz>
#   e.g. sh sg-e2e.sh /opt/civicrm-test ~/sendgrid_events.tar.gz
#
# REINSTALL=1 uninstalls the extension first (drops its table and the stored
# events) so that schema changes are applied.
#
# The extension is copied into the running container only: it is gone when
# the container is recreated.
set -eu

DIR=${1:?compose folder}
ARCHIVE=${2:?archive}
# Absolute path: the script changes folder below.
ARCHIVE=$(cd "$(dirname "$ARCHIVE")" && pwd)/$(basename "$ARCHIVE")
EXT=/var/www/civicrm/web/sites/default/files/civicrm/ext
WEBROOT=/var/www/civicrm/web

cd "$DIR"
C=$(docker compose ps -q web)
[ -n "$C" ] || { echo "No running web container in $DIR"; exit 1; }
NAME=$(docker inspect -f '{{.Name}}' "$C")
echo "Container: $NAME"
case "$NAME" in
  *prd*|*prod*) echo "Refusing to run on a production container"; exit 1 ;;
esac

CV="php -d error_reporting=8191 /var/www/civicrm/vendor/bin/cv"
cv() {
  docker exec -u www-data -w "$WEBROOT" "$C" $CV "$@"
}

if [ "${REINSTALL:-0}" = "1" ]; then
  echo "== Uninstall"
  cv dis sendgrid_events || true
  cv ext:uninstall sendgrid_events || true
fi

echo "== Copy extension"
docker exec "$C" rm -rf "$EXT/sendgrid_events"
docker exec "$C" mkdir -p "$EXT/sendgrid_events"
docker cp "$ARCHIVE" "$C:/tmp/sendgrid_events.tar.gz"
docker exec "$C" tar -xzf /tmp/sendgrid_events.tar.gz -C "$EXT/sendgrid_events"
docker exec "$C" rm -f /tmp/sendgrid_events.tar.gz
docker exec "$C" chown -R www-data:www-data "$EXT/sendgrid_events"

echo "== Enable"
cv en sendgrid_events
cv flush

echo "== End-to-end test"
cv scr "$EXT/sendgrid_events/tests/e2e/sg-e2e.php"
