#!/usr/bin/env bash
# Promote only the archive produced by this run's successful smoke job; never build.
set -euo pipefail
if [[ "${GITHUB_EVENT_NAME:-}" != push || "${GITHUB_REF:-}" != refs/heads/main || \
      "${GITHUB_REPOSITORY:-}" != rauzadaj/cultivaTrace ]]; then
  echo 'Publication is restricted to the upstream main push workflow.' >&2
  exit 1
fi
: "${GITHUB_SHA:?}" "${GITHUB_ACTOR:?}" "${GHCR_TOKEN:?}" "${TESTED_ARTIFACT_ID:?}"
[[ "$GITHUB_SHA" =~ ^[0-9a-f]{40}$ ]]
[[ "$TESTED_ARTIFACT_ID" =~ ^[0-9]+$ ]]
cd "${1:?Usage: publish-tested-image.sh ARTIFACT_DIRECTORY}"
sha256sum --check --strict production-image.tar.gz.sha256
[[ "$(cat source-sha.txt)" == "$GITHUB_SHA" ]]
tested_id="$(cat image-id.txt)"
[[ "$tested_id" =~ ^sha256:[0-9a-f]{64}$ ]]
docker image load --input production-image.tar.gz
[[ "$(docker image inspect --format '{{.Id}}' cultivatrace:ci)" == "$tested_id" ]]

repository="ghcr.io/${GITHUB_REPOSITORY,,}"
tag="$repository:sha-$GITHUB_SHA"
docker image tag "$tested_id" "$tag"
trap 'docker logout ghcr.io >/dev/null 2>&1 || true' EXIT
printf '%s' "$GHCR_TOKEN" | docker login ghcr.io --username "$GITHUB_ACTOR" --password-stdin
unset GHCR_TOKEN
docker image push "$tag" | tee push.log
# The manifest digest identifies the registry object, unlike the image config ID.
digest="$(sed -nE 's/^.*digest: (sha256:[0-9a-f]{64}).*/\1/p' push.log)"
[[ "$digest" =~ ^sha256:[0-9a-f]{64}$ ]]
reference="$repository@$digest"
docker image pull "$reference"
[[ "$(docker image inspect --format '{{.Id}}' "$reference")" == "$tested_id" ]]
archive_sha="$(sha256sum production-image.tar.gz | cut -d' ' -f1)"
jq -n --arg sourceSha "$GITHUB_SHA" --arg imageId "$tested_id" \
  --arg image "$reference" --arg tag "$tag" --arg manifestDigest "$digest" \
  --arg archiveSha256 "$archive_sha" --arg artifactId "$TESTED_ARTIFACT_ID" \
  --arg runUrl "${GITHUB_SERVER_URL:-https://github.com}/$GITHUB_REPOSITORY/actions/runs/${GITHUB_RUN_ID:?}" \
  '{sourceSha: $sourceSha, imageId: $imageId, image: $image, tag: $tag,
    manifestDigest: $manifestDigest, archiveSha256: $archiveSha256,
    testedArtifactId: $artifactId, workflowRun: $runUrl}' > release.json
printf 'Verified release image: %s\n' "$reference"
