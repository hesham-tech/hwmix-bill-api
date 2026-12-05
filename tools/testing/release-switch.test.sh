#!/usr/bin/env bash
set -euo pipefail
if ! declare -F switch_release > /dev/null; then
    source "$(dirname "$0")/../deploy/switch-release.sh"
fi
fixture_parent="$(realpath "${TMPDIR:-/tmp}")"
base="$(mktemp -d "$fixture_parent/hwnix-release-fixture.XXXXXXXX")"
owned_fixture="$(realpath "$base")"
cleanup() {
    [[ "$(realpath "$base")" == "$owned_fixture" && "$(dirname "$owned_fixture")" == "$fixture_parent" ]] || return 2
    [[ "$(basename "$owned_fixture")" == hwnix-release-fixture.* ]] || return 2
    rm -rf -- "$owned_fixture"
}
trap cleanup EXIT
mkdir -p "$base/releases/old" "$base/releases/new"
ln -s "$base/releases/old" "$base/current"
release="$base/releases/new"
health_check() { return 1; }
if switch_release; then echo 'Unexpected health success'; exit 1; fi
[[ "$(readlink "$base/current")" == "$base/releases/old" ]]
echo 'PASS failed health restores previous code'
health_check() { return 0; }
switch_release
[[ "$(readlink "$base/current")" == "$release" ]]
[[ "$(readlink "$base/previous")" == "$base/releases/old" ]]
echo 'PASS healthy activation retains previous release'
if switch_release; then echo 'Unexpected active-release mutation'; exit 1; fi
echo 'PASS active revision is immutable'
release="$fixture_parent"
if switch_release; then echo 'Unexpected foreign path acceptance'; exit 1; fi
echo 'PASS foreign path rejected'
