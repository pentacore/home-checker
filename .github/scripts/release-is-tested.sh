#!/usr/bin/env bash
# Is the code of a release commit already tested? Prints `tested=true` (for $GITHUB_OUTPUT) only when all of this holds:
#
#   - the commit has one parent, and differs from it in CHANGELOG.md and nothing else
#   - `ci` passed on that parent, in a run from a push to main
#
# Anything else, also an error or no answer from the API, prints `tested=false`, so that the tests run. The reason goes to
# stderr. The commit and its parent must be in the checkout, and `gh` needs a token with Actions: read.
#
# Usage: release-is-tested.sh <owner/repository> [commit]
set -uo pipefail

repository=${1:?usage: release-is-tested.sh <owner/repository> [commit]}
commit=${2:-HEAD}

answer() {
    echo "$2" >&2
    echo "tested=$1"
    exit 0
}

parent=$(git show --no-patch --format=%P "$commit^{commit}") || answer false "$commit is not here."
[[ $parent =~ ^[0-9a-f]{40}$ ]] || answer false "$commit does not have exactly one parent."

changed=$(git diff --name-only --no-renames "$parent" "$commit") || answer false "$commit could not be compared with its parent."
[[ $changed == CHANGELOG.md ]] || answer false "$commit changes something else than CHANGELOG.md."

passed=$(gh api "repos/$repository/actions/workflows/ci.yml/runs?head_sha=$parent&branch=main&event=push&status=success" --jq "
    [.workflow_runs[] | select(
        .head_sha == \"$parent\" and .head_branch == \"main\" and .event == \"push\" and .conclusion == \"success\"
    )] | length") || answer false "The runs of ci on $parent could not be read."
[[ $passed =~ ^[1-9][0-9]*$ ]] || answer false "ci has not passed on $parent in a push to main."

answer true "$commit adds only the changelog to $parent, which ci passed on."
