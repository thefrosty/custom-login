#!/usr/bin/env bash

# Bring WordPress.org's trunk up to date with the build, in small commits, before the deploy action runs.
#
# WordPress.org takes about 20 seconds to process a commit with 25 changes, but over an hour for one with 2,000, and
# the deploy then fails with "E175012: Connection timed out" (6.1.0, 6.2.0, 6.2.1 and 6.3.0). The deploy action sends
# everything in one commit, and every change twice: once in trunk and once in its copy, tags/<version>.
#
# With trunk already up to date the action has little left to send: readme.txt, the main plugin file, and a tag that
# is a copy of trunk. Those two files are left for it on purpose: until trunk's readme.txt has the new "Stable tag",
# WordPress.org keeps serving the previous version, so a deploy that stops halfway changes nothing for users. Run it
# again to carry on from where it stopped.
#
# Environment: SVN_URL, BUILD_DIR, SLUG, VERSION, SVN_USERNAME, SVN_PASSWORD (not needed for a dry run),
# DRY_RUN (true: only show what would be committed), BATCH_SIZE (changes per commit), ATTEMPTS and RETRY_WAIT (seconds).

set -euo pipefail

: "${SVN_URL:?}" "${BUILD_DIR:?}" "${SLUG:?}" "${VERSION:?}"
DRY_RUN="${DRY_RUN:-false}"
BATCH_SIZE="${BATCH_SIZE:-100}"
ATTEMPTS="${ATTEMPTS:-5}"
RETRY_WAIT="${RETRY_WAIT:-60}"

build="$(cd "$BUILD_DIR" && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

if [ "$DRY_RUN" != true ] && { [ -z "${SVN_USERNAME:-}" ] || [ -z "${SVN_PASSWORD:-}" ]; }; then
  echo "::error::SVN_USERNAME and SVN_PASSWORD are required"
  exit 1
fi

# Check out trunk, copy the build over it, and list what changed: $work/deleted and $work/changed, one path per line.
# Always from a new checkout, because a commit that timed out may still have reached WordPress.org.
stage() {
  rm -rf "$work/trunk"
  svn checkout --quiet --non-interactive "$SVN_URL/trunk" "$work/trunk" || return 1
  cd "$work/trunk" || return 1
  rsync -rc --delete --exclude=.svn --exclude=/readme.txt --exclude="/$SLUG.php" "$build/" ./ || return 1
  svn add --force --quiet . || return 1

  # A trailing @ keeps svn from reading an @ in a file name as a revision.
  svn status | sed -n 's/^!......  *//p' | sed 's/$/@/' > "$work/missing" || return 1
  if [ -s "$work/missing" ]; then
    svn rm --quiet --targets "$work/missing" || return 1
  fi

  svn status > "$work/status" || return 1
  # Deleting a folder deletes what's in it, so list only the topmost deleted paths.
  sed -n 's/^D......  *//p' "$work/status" | LC_ALL=C sort \
    | awk '{ n = split($0, part, "/"); path = ""; for (i = 1; i < n; i++) { path = path part[i]; if (path in seen) next; path = path "/" } seen[$0] = 1; print $0 "@" }' \
    > "$work/deleted" || return 1
  # Sorted, so a new folder is committed before (or with) the files in it.
  sed -n 's/^[AMR]......  *//p; s/^ M.....  *//p' "$work/status" | LC_ALL=C sort | sed 's/$/@/' > "$work/changed"
}

commit() {
  # The password goes in on stdin, so it's never in the process list.
  printf '%s' "$SVN_PASSWORD" | svn commit --quiet --no-auth-cache --non-interactive \
    --username "$SVN_USERNAME" --password-from-stdin "$@"
}

commit_batches() {
  local kind file done=0 total
  total=$(($(wc -l < "$work/deleted") + $(wc -l < "$work/changed")))
  rm -f "$work"/batch.*
  split -l "$BATCH_SIZE" -a 4 "$work/changed" "$work/batch.1-changed."
  # Last, so trunk never lacks a file that its other files still use.
  split -l "$BATCH_SIZE" -a 4 "$work/deleted" "$work/batch.2-deleted."

  for file in "$work"/batch.*; do
    [ -s "$file" ] || continue
    kind=(--depth empty) # Only the paths listed, not everything in a new folder.
    case "$file" in *2-deleted*) kind=() ;; esac
    commit "${kind[@]}" --targets "$file" -m "Prepare version $VERSION from GitHub" || return 1
    done=$((done + $(wc -l < "$file")))
    echo "$(date -u +%H:%M:%S) Committed $done of $total changes."
  done
}

tags="$(svn ls --non-interactive "$SVN_URL/tags")"
if grep -qxF "$VERSION/" <<< "$tags"; then
  echo "Version $VERSION is already on WordPress.org: trunk is left as it is."
  [ "$DRY_RUN" = true ] || exit 0
fi

for ((attempt = 1; attempt <= ATTEMPTS; attempt++)); do
  if stage; then
    echo "Changes to trunk: $(wc -l < "$work/changed") added or updated, $(wc -l < "$work/deleted") deleted."
    if [ "$DRY_RUN" = true ]; then
      cat "$work/status"
      echo "Dry run: nothing committed."
      exit 0
    fi
    if [ ! -s "$work/changed" ] && [ ! -s "$work/deleted" ]; then
      echo "trunk is up to date."
      exit 0
    fi
    if commit_batches; then
      echo "trunk is up to date."
      exit 0
    fi
  fi
  if ((attempt < ATTEMPTS)); then
    echo "::warning::Attempt $attempt of $ATTEMPTS stopped. Trying what's left in $RETRY_WAIT seconds."
    sleep "$RETRY_WAIT"
  fi
done

echo "::error::trunk could not be brought up to date. WordPress.org still serves the previous version: run this job again."
exit 1
