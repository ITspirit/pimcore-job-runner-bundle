#!/usr/bin/env bash
# Verifies a release tag (ADR-0024):
#
#   tools/verify-release-tag.sh [--historical] <tag> <allowed_signers> <revoked_keys> [<branch>]
#
# - the tag is an annotated tag "v<version>", and <version> is the version of the Studio plugin
#   (assets/studio/package.json at the tag),
# - it carries an SSH signature that is valid for a signer of <allowed_signers> (namespace "git")
#   whose key is not in <revoked_keys>,
# - the tagged commit is on <branch> (default: origin/main).
#
# Two uses, which differ in the time a signer's key must be valid at (valid-after / valid-before in
# allowed_signers):
# - releasing (default): now. A new release needs a key that is authorised today.
# - --historical: when the tag was made (its tagger date). For checking a release that was
#   published earlier, after its key was retired with valid-before. The date is the signer's own
#   statement - evidence from elsewhere (the GitHub release and its attestation, which are dated by
#   GitHub and a public log) says when the release really existed; see SECURITY.md.
# A revoked key is refused in both, whatever the dates: nobody knows since when it was in other hands.
#
# The release workflow runs the copy of this script and of the two key files from the protected
# default branch - never the ones of the tag it checks. Run in the repository (cwd). Uses
# ssh-keygen directly, so no git configuration decides about the result.
set -euo pipefail

HISTORICAL=0
if [ "${1:-}" = "--historical" ]; then HISTORICAL=1; shift; fi
TAG="${1:?tag}"; ALLOWED="${2:?allowed_signers file}"; REVOKED="${3:?revoked_keys file}"; BRANCH="${4:-origin/main}"
fail() { echo "Release tag $TAG refused: $*" >&2; exit 1; }

[[ "$TAG" =~ ^v[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]] || fail "not a version tag (v1.2.3)"
[ "$(git cat-file -t "refs/tags/$TAG" 2>/dev/null)" = "tag" ] || fail "not an annotated tag"
[ -s "$ALLOWED" ] || fail "no allowed signers ($ALLOWED)"
[ -f "$REVOKED" ] || fail "no list of revoked keys ($REVOKED)"

WORK="$(mktemp -d)"; trap 'rm -rf "$WORK"' EXIT
git cat-file tag "refs/tags/$TAG" > "$WORK/tag"
grep -q '^-----BEGIN SSH SIGNATURE-----$' "$WORK/tag" || fail "not signed with an SSH key"
# what was signed is everything before the signature
sed '/^-----BEGIN SSH SIGNATURE-----$/,$d' "$WORK/tag" > "$WORK/payload"
sed -n '/^-----BEGIN SSH SIGNATURE-----$/,/^-----END SSH SIGNATURE-----$/p' "$WORK/tag" > "$WORK/signature"

# the keys that are no longer trusted, without comments and empty lines (ssh-keygen wants keys only)
grep -Ev '^[[:space:]]*(#|$)' "$REVOKED" > "$WORK/revoked" || true
grep -Ev '^[[:space:]]*(#|$)' "$ALLOWED" > "$WORK/allowed" || true

TIME=()
AT="now"
if [ "$HISTORICAL" = 1 ]; then
  TAGGED="$(sed -n 's/^tagger .* \([0-9][0-9]*\) [+-][0-9]\{4\}$/\1/p' "$WORK/payload" | head -n 1)"
  [ -n "$TAGGED" ] || fail "the tag has no date"
  AT="$(date -u -d "@$TAGGED" +%Y%m%d%H%M%S)"
  TIME=(-O "verify-time=$AT")
  AT="$(date -u -d "@$TAGGED" +%Y-%m-%dT%H:%M:%SZ), the date of the tag"
fi
# dates in allowed_signers and verify-time are read in the same zone
PRINCIPAL="$(TZ=UTC ssh-keygen -Y find-principals -f "$WORK/allowed" -s "$WORK/signature" "${TIME[@]}" 2>/dev/null | head -n 1 || true)"
[ -n "$PRINCIPAL" ] || fail "the signing key belongs to no signer allowed at $AT"
REVOCATION=()
[ -s "$WORK/revoked" ] && REVOCATION=(-r "$WORK/revoked")
TZ=UTC ssh-keygen -Y verify -f "$WORK/allowed" -I "$PRINCIPAL" -n git -s "$WORK/signature" "${TIME[@]}" "${REVOCATION[@]}" < "$WORK/payload" >/dev/null 2>"$WORK/error" \
  || fail "signature not valid for $PRINCIPAL at $AT, or its key is revoked: $(tr '\n' ' ' < "$WORK/error")"

COMMIT="$(git rev-parse "refs/tags/$TAG^{commit}")"
git merge-base --is-ancestor "$COMMIT" "$BRANCH" || fail "commit $COMMIT is not on $BRANCH"
VERSION="$(git show "$COMMIT:assets/studio/package.json" | sed -n 's/^ *"version": *"\([^"]*\)".*/\1/p' | head -n 1)"
[ "v$VERSION" = "$TAG" ] || fail "assets/studio/package.json has version \"$VERSION\""

echo "Release tag $TAG: signed by $PRINCIPAL (key valid at $AT), commit $COMMIT on $BRANCH, version $VERSION"
