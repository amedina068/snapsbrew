#!/usr/bin/env bash
#
# Starts an image on an empty volume and makes sure that the app works.
#
#   docker build -t snapsbrew:test --build-arg APP_VERSION=1.2.3 .
#   bash tests/docker/image-test.sh snapsbrew:test 1.2.3

set -euo pipefail

IMAGE="${1:?Give the image, for example snapsbrew:test}"
VERSION="${2:?Give the version of the image, for example 1.2.3}"

# shellcheck source=tests/docker/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

start "$IMAGE"

status="$(app_json status)"
assert_same "status: shows the version of the image" "$VERSION" "$(jq -r '.data.version' <<<"$status")"
assert_same "status: no migration is pending" "0" "$(jq -r '.data.database.pending_migrations' <<<"$status")"
assert_same "status: there is no owner before the install" "false" "$(jq -r '.data.owner_exists' <<<"$status")"

assert_same "install: creates the owner" "created" "$(app_json install --name=Owner --email=owner@example.com | jq -r '.data.status')"
assert_same "status: the owner exists after the install" "true" "$(app_json status | jq -r '.data.owner_exists')"
assert_same "the login page answers" "200" "$(http_status /login)"

assert_doctor
finish
