#!/usr/bin/env bash
set -euo pipefail
tag="v${1:?Version fehlt}"
commit=$(git rev-parse HEAD)
repo=${GITHUB_REPOSITORY:?}
dist=$(cd build && pwd)
files=(BedrockVoiceChat.phar SHA256SUMS)
(cd "$dist" && sha256sum --check SHA256SUMS)

if ! git ls-remote --exit-code --refs origin "refs/tags/$tag" >/dev/null; then
    gh api -X POST "repos/$repo/git/refs" -f ref="refs/tags/$tag" -f sha="$commit" --silent
fi
git fetch --no-tags origin "refs/tags/$tag"
if [[ $(git rev-parse 'FETCH_HEAD^{commit}') != "$commit" ]]; then
    echo "Tag $tag gehört zu einem anderen Commit." >&2
    exit 1
fi
if ! gh release view "$tag" --repo "$repo" --json id >/dev/null 2>&1; then
    gh release create "$tag" --repo "$repo" --verify-tag --draft \
        --title "Bedrock Voice Chat ${tag#v}" --notes-file "$dist/release-notes.md"
fi
release=$(gh release view "$tag" --repo "$repo" --json isDraft,databaseId,assets)
dir=$(mktemp -d)
trap 'rm -rf -- "$dir"' EXIT
for name in "${files[@]}"; do
    if jq -e --arg name "$name" '.assets | any(.name == $name)' <<<"$release" >/dev/null; then
        gh release download "$tag" --repo "$repo" --pattern "$name" --dir "$dir"
        cmp "$dist/$name" "$dir/$name"
    elif [[ $(jq -r .isDraft <<<"$release") == true ]]; then
        gh release upload "$tag" "$dist/$name" --repo "$repo"
        gh release download "$tag" --repo "$repo" --pattern "$name" --dir "$dir"
        cmp "$dist/$name" "$dir/$name"
    else
        echo "Veröffentlichtem Release fehlt $name." >&2
        exit 1
    fi
done
if [[ $(jq -r .isDraft <<<"$release") == true ]]; then
    id=$(jq -r .databaseId <<<"$release")
    gh api -X PATCH "repos/$repo/releases/$id" -F draft=false -f make_latest=legacy --silent
fi
