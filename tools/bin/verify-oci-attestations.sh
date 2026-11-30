#!/usr/bin/env bash
set -euo pipefail

# Check each image subject in a BuildKit OCI tar archive or unpacked layout.
fail() {
  echo "[verify-oci-attestations] ERROR: $*" >&2
  exit 1
}

if [[ $# == 1 && "$1" != --dir ]]; then
  archive="$1"
elif [[ $# == 2 && "$1" == --dir ]]; then
  layout="$2"
else
  echo 'Usage: verify-oci-attestations.sh <oci-archive.tar> | --dir <oci-layout-dir>' >&2
  exit 2
fi

work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
if [[ -n "${archive:-}" ]]; then
  layout="$work/layout"
  mkdir "$layout"
  tar -xf "$archive" -C "$layout" || fail 'Unable to extract OCI archive.'
fi

[[ -f "$layout/oci-layout" && -f "$layout/index.json" && -d "$layout/blobs/sha256" ]] ||
  fail 'Invalid OCI layout.'
jq -e '.imageLayoutVersion == "1.0.0"' "$layout/oci-layout" >/dev/null ||
  fail 'Unsupported OCI layout version.'

blob() {
  local digest="$1" path actual
  [[ "$digest" =~ ^sha256:[0-9a-f]{64}$ ]] || fail "Invalid digest $digest."
  path="$layout/blobs/sha256/${digest#sha256:}"
  [[ -f "$path" && ! -L "$path" ]] || fail "Missing blob $digest."
  actual="$(sha256sum <"$path")"
  [[ "${actual%% *}" == "${digest#sha256:}" ]] || fail "Blob digest mismatch for $digest."
  printf '%s\n' "$path"
}

declare -A indexes=()
collect_manifests() {
  local index="$1" entry kind digest child
  jq -ec '.manifests | select(type == "array" and length > 0) | .[]' "$index" >"$work/index-$2" ||
    fail 'Invalid OCI image index.'
  while IFS= read -r entry; do
    kind="$(jq -er '.mediaType' <<<"$entry")"
    case "$kind" in
      application/vnd.oci.image.index.v1+json|application/vnd.docker.distribution.manifest.list.v2+json)
        digest="$(jq -er '.digest' <<<"$entry")"
        child="$(blob "$digest")" || exit 1
        if [[ ! -v 'indexes[$digest]' ]]; then
          indexes[$digest]=1
          collect_manifests "$child" "${digest#sha256:}"
        fi
        ;;
      application/vnd.oci.image.manifest.v1+json|application/vnd.docker.distribution.manifest.v2+json)
        printf '%s\n' "$entry" >>"$work/manifests"
        ;;
      *) fail "Unexpected OCI descriptor type $kind." ;;
    esac
  done <"$work/index-$2"
}

collect_manifests "$layout/index.json" root
jq -s -e 'map(select(.annotations["vnd.docker.reference.type"] != "attestation-manifest") | .digest) | unique | select(length > 0)' \
  "$work/manifests" >"$work/subjects" || fail 'No image subjects in the OCI layout.'
jq -r '.[]' "$work/subjects" >"$work/subject-list"
count=0
while IFS= read -r subject; do
  blob "$subject" >/dev/null
  jq -r --arg subject "$subject" '
    select(.annotations["vnd.docker.reference.type"] == "attestation-manifest"
      and .annotations["vnd.docker.reference.digest"] == $subject)
    | .digest
  ' "$work/manifests" >"$work/attestations"

  declare -A predicates=()
  while IFS= read -r digest; do
    manifest="$(blob "$digest")" || exit 1
    jq -c '.layers[] | select(.annotations["in-toto.io/predicate-type"] == "https://spdx.dev/Document"
      or .annotations["in-toto.io/predicate-type"] == "https://slsa.dev/provenance/v1")' \
      "$manifest" >"$work/layers"
    while IFS= read -r layer; do
      predicate="$(jq -er '.annotations["in-toto.io/predicate-type"]' <<<"$layer")"
      statement="$(blob "$(jq -er '.digest' <<<"$layer")")" || exit 1
      media_type="$(jq -er '.mediaType' <<<"$layer")"
      case "$media_type" in
        application/vnd.in-toto+json) cat "$statement" ;;
        application/vnd.in-toto+json+gzip) gzip -dc "$statement" ;;
        *) fail "Invalid media type $media_type for $predicate." ;;
      esac | jq -e --arg predicate "$predicate" '.predicateType == $predicate and (.predicate | type == "object")' >/dev/null ||
        fail "Invalid $predicate statement for $subject."
      predicates[$predicate]=1
    done <"$work/layers"
  done <"$work/attestations"

  for required in 'https://spdx.dev/Document' 'https://slsa.dev/provenance/v1'; do
    [[ -v 'predicates[$required]' ]] || fail "Subject $subject is missing $required."
  done
  unset predicates
  count=$((count + 1))
done <"$work/subject-list"

echo "[verify-oci-attestations] OK: Verified SPDX SBOM and SLSA v1 provenance for $count subject(s)."
