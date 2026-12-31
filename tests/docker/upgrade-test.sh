#!/usr/bin/env bash
#
# Upgrades an install from the last release to a new image, on the same
# volume. Makes sure that the data and the API token of the old release work.
#
#   docker build -t snapsbrew:test --build-arg APP_VERSION=1.2.3 .
#   bash tests/docker/upgrade-test.sh snapsbrew:test 1.2.3
#
# The third argument is the old image. The default is the last stable release.

set -euo pipefail

NEW_IMAGE="${1:?Give the new image, for example snapsbrew:test}"
VERSION="${2:?Give the version of the new image, for example 1.2.3}"
OLD_IMAGE="${3:-ghcr.io/amedina068/snapsbrew:latest}"
TAG="made before the upgrade"

# shellcheck source=tests/docker/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

# Sends a request to the tags of the API with the token of the owner. The
# token goes through stdin, so that it does not show in the process list.
tags_api() {
    printf 'header = "Authorization: Bearer %s"\n' "$TOKEN" |
        docker exec -i "$NAME" curl -sS -K - -H 'Accept: application/json' "$@" "http://localhost:8080/api/v1/tags"
}

tag_count() {
    tags_api | jq --arg tag "$TAG" '[.. | objects | select(.name? == $tag)] | length'
}

# Sends a request to the snaps of the API, as tags_api does.
snaps_api() {
    printf 'header = "Authorization: Bearer %s"\n' "$TOKEN" |
        docker exec -i "$NAME" curl -sS -K - -H 'Accept: application/json' "$@"
}

# The public paths of the text files that the old release stored.
text_paths() {
    docker exec "$NAME" sh -c 'cd /data/storage/app/public && find . -name text.txt' | sed 's|^\.|/storage|'
}

app_key_checksum() {
    docker exec "$NAME" sha256sum /data/.secrets/app_key | cut -d' ' -f1
}

# The old release: make the owner, an API token and a tag.
start "$OLD_IMAGE"
install="$(app_json install --name=Owner --email=owner@example.com --with-token=upgrade-test)"
assert_same "old release: creates the owner" "created" "$(jq -r '.data.status' <<<"$install")"
TOKEN="$(jq -r '.data.token.value' <<<"$install")"
tags_api -X POST --data-urlencode "name=$TAG" >/dev/null
assert_same "old release: the API has the tag" "1" "$(tag_count)"
template="$(snaps_api "http://localhost:8080/api/v1/templates" | jq -r '[.. | objects | .uuid? // empty] | first')"
snap="$(snaps_api -X POST -H 'Content-Type: application/json' -d "{\"template_id\":\"$template\"}" "http://localhost:8080/api/v1/snaps")"
image="$(jq -r '[.. | objects | .media_url? // empty] | first' <<<"$snap" | sed 's|^https\?://[^/]*||')"
assert_same "old release: renders a snap" "200" "$(http_status "$image")"
old_text="$(text_paths)"
old_key="$(app_key_checksum)"

# The upgrade: a new container on the same volume, as install.sh does.
remove_container
start "$NEW_IMAGE"

status="$(app_json status)"
assert_same "new image: shows its version" "$VERSION" "$(jq -r '.data.version' <<<"$status")"
assert_same "new image: ran all the migrations" "0" "$(jq -r '.data.database.pending_migrations' <<<"$status")"
assert_same "new image: the owner exists" "owner@example.com" "$(app_json user:list | jq -r '[.. | objects | .email? // empty] | first')"
assert_same "new image: uses the same app key" "$old_key" "$(app_key_checksum)"
assert_same "new image: the old token reads the old tag" "1" "$(tag_count)"
assert_same "new image: the login page answers" "200" "$(http_status /login)"

assert_same "new image: the image of the old snap opens" "200" "$(http_status "$image")"
docker exec "$NAME" php artisan snaps:delete-public-text --older-than=0
assert_same "new image: no text file stays on the public disk" "" "$(text_paths)"
for path in $old_text; do
    assert_same "new image: the text of an old snap is not public" "404" "$(http_status "$path")"
done
assert_same "new image: the image of the old snap still opens" "200" "$(http_status "$image")"

assert_doctor
finish
