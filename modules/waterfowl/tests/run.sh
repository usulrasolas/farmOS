#!/bin/bash
# Runs the checks of the waterfowl module and its theme in Docker.
#
# Usage: modules/waterfowl/tests/run.sh [code|kernel|browser]...
#
# Without a part it runs all of them. GitHub runs each part by itself, see
# .github/workflows/waterfowl.yml. Everything this starts is removed at the end.
#
# With STOCK=1 in front it tests the two modules on farmOS as it is published,
# in the folder where farmOS looks for added modules, without the fixes to
# farmOS in this repository.
set -euo pipefail

root=$(cd "$(dirname "$0")/../../.." && pwd)
image=farmos/farmos:4.x-dev
name=waterfowl-tests-$$
if [ "${STOCK:-}" = 1 ]; then
  modules=/opt/drupal/web/modules/custom
  mounts=(-v "$root/modules/waterfowl:$modules/waterfowl:ro" -v "$root/modules/duckduckos:$modules/duckduckos:ro")
else
  modules=/opt/drupal/web/profiles/farm/modules
  mounts=(-v "$root/modules:$modules:ro")
fi
parts=("$@")
[ ${#parts[@]} -gt 0 ] || parts=(code kernel browser)

cleanup() {
  docker rm -fv "$name-www" "$name-db" "$name-selenium" > /dev/null 2>&1 || true
  docker network rm "$name" > /dev/null 2>&1 || true
}
trap cleanup EXIT

docker network create "$name" > /dev/null
docker run -d --name "$name-www" --network "$name" --network-alias www "${mounts[@]}" "$image" > /dev/null

# Run a command in the site's folder as the user of the web server, because the
# browser tests make files that the web server has to change.
in_site() {
  docker exec -u www-data -w /opt/drupal "$name-www" "$@"
}

start_database() {
  docker inspect "$name-db" > /dev/null 2>&1 && return
  docker run -d --name "$name-db" --network "$name" --network-alias db --tmpfs /var/lib/postgresql/data \
    -e POSTGRES_USER=farm -e POSTGRES_PASSWORD=farm -e POSTGRES_DB=farm \
    postgres:17 -c max_connections=300 -c fsync=off > /dev/null
  # The server restarts once while it is set up, so ask over the network.
  until docker exec "$name-db" pg_isready -q -h "$name-db" -U farm; do sleep 1; done
  # Tests that run at the same time would all try to add it.
  docker exec "$name-db" psql -q -U farm -c 'CREATE EXTENSION IF NOT EXISTS pg_trgm'
  docker exec "$name-www" sh -c 'mkdir -p web/sites/simpletest/browser_output && chown -R www-data web/sites'
}

for part in "${parts[@]}"; do
  echo "== $part"
  case $part in
    code)
      in_site vendor/bin/phpcs "$modules/waterfowl" "$modules/duckduckos"
      in_site vendor/bin/phpstan analyze --memory-limit 2G --no-progress "$modules/waterfowl" "$modules/duckduckos"
      in_site vendor/bin/rector process --dry-run --no-progress-bar "$modules/waterfowl" "$modules/duckduckos"
      ;;
    kernel)
      start_database
      in_site vendor/bin/paratest -p 4 "$modules/waterfowl/tests/src/Unit"
      in_site vendor/bin/paratest -p 4 "$modules/waterfowl/tests/src/Kernel"
      in_site vendor/bin/paratest -p 4 "$modules/duckduckos/tests/src"
      ;;
    browser)
      start_database
      docker run -d --name "$name-selenium" --network "$name" --network-alias selenium --shm-size 2g \
        -e SE_NODE_MAX_SESSIONS=4 -e SE_NODE_OVERRIDE_MAX_SESSIONS=true selenium/standalone-chrome > /dev/null
      until docker exec "$name-selenium" curl -sf http://localhost:4444/status | grep -q '"ready": true'; do sleep 1; done
      in_site vendor/bin/paratest -p 4 "$modules/waterfowl/tests/src/Functional"
      in_site vendor/bin/paratest -p 4 "$modules/waterfowl/tests/src/FunctionalJavascript"
      ;;
    *)
      echo "Unknown part: $part" >&2
      exit 1
      ;;
  esac
done
