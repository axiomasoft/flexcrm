#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 3 ]]; then
  echo "Usage: fetch-verified-artifact.sh <artifact-name> <target-arch> <output-path>" >&2
  exit 2
fi

artifact_name="$1"
raw_arch="$2"
output_path="$3"
lock_file="${FLEXCRM_ARTIFACTS_LOCK:-/build/docker/artifacts.lock}"

case "$raw_arch" in
  amd64|linux/amd64) target_arch="linux/amd64" ;;
  arm64|linux/arm64) target_arch="linux/arm64" ;;
  *)
    echo "Unsupported target architecture: ${raw_arch}" >&2
    exit 1
    ;;
esac

if [[ ! -f "$lock_file" ]]; then
  echo "Missing artifacts lock file: ${lock_file}" >&2
  exit 1
fi

locked_url="$(jq -er --arg n "$artifact_name" --arg a "$target_arch" '.artifacts[$n][$a].url' "$lock_file")"
expected_sha256="$(jq -er --arg n "$artifact_name" --arg a "$target_arch" '.artifacts[$n][$a].sha256' "$lock_file")"

if [[ "$locked_url" != https://* ]]; then
  echo "Refusing non-HTTPS artifact URL for ${artifact_name} (${target_arch}): ${locked_url}" >&2
  exit 1
fi

test "${#expected_sha256}" -eq 64
case "$expected_sha256" in
  *[!0-9a-f]*)
    echo "Invalid SHA-256 format for ${artifact_name} (${target_arch})" >&2
    exit 1
    ;;
esac

mkdir -p "$(dirname "$output_path")"
tmp_output="${output_path}.download.$$"
trap 'rm -f -- "$tmp_output"' EXIT

curl --fail --show-error --silent --location --retry 3 \
  --proto '=https' --proto-redir '=https' --tlsv1.3 \
  --output "$tmp_output" "$locked_url"

printf '%s  %s\n' "$expected_sha256" "$tmp_output" | sha256sum --strict --check -
mv -f "$tmp_output" "$output_path"
trap - EXIT
