#!/usr/bin/env bash
#
# Keeps one open issue, labelled `security-audit`, for as long as the weekly
# Security audit workflow fails. GitHub's own "Run failed" email looks like
# every other CI failure and is easy to clear away with them; an open issue
# stays on the repository until the audit passes again.
#
#   audit-issue.sh open    audit failed: open the issue, or comment on the open one
#   audit-issue.sh close   audit passed: close the open issue, if there is one
#
# Needs GH_TOKEN with `issues: write`, and the GITHUB_* variables Actions sets.

set -euo pipefail

LABEL=security-audit
RUN_URL="$GITHUB_SERVER_URL/$GITHUB_REPOSITORY/actions/runs/$GITHUB_RUN_ID"
export GH_REPO="$GITHUB_REPOSITORY"

# Open issues carrying the label, oldest first, one number per line.
open_issues() {
    gh issue list --label "$LABEL" --state open --json number --jq 'sort_by(.number) | .[].number'
}

case "${1:-}" in
    open)
        summary=$(composer audit --locked --no-interaction --format=summary 2>&1 || true)
        headline=$(printf '%s\n' "$summary" | grep -m1 '^Found' || true)
        headline=${headline#Found }
        headline=${headline%.}
        headline=${headline:-composer audit did not pass}

        body=$(mktemp)
        {
            echo "The weekly Security audit failed on \`$GITHUB_REF_NAME\` ($(date -u +%Y-%m-%d))."
            echo
            echo '```'
            printf '%s\n' "$summary"
            echo '```'
            echo
            echo "Full list of advisories: $RUN_URL"
            echo
            echo 'Usual fix: `composer update` on a branch from `dev`, check that'
            echo '`composer audit --locked` is clean, then release. This issue closes'
            echo 'itself the next time the audit passes.'
        } > "$body"

        gh label create "$LABEL" --color B60205 --force \
            --description 'Weekly composer audit is failing'

        number=$(open_issues | head -n 1)
        if [ -n "$number" ]; then
            gh issue comment "$number" --body-file "$body"
        else
            title="Security audit failing: $headline"
            gh issue create --title "$title" --label "$LABEL" --body-file "$body" \
                --assignee "$GITHUB_REPOSITORY_OWNER" \
                || gh issue create --title "$title" --label "$LABEL" --body-file "$body"
        fi
        ;;
    close)
        for number in $(open_issues); do
            gh issue close "$number" --comment "The Security audit passes again: $RUN_URL"
        done
        ;;
    *)
        echo "usage: $0 open|close" >&2
        exit 2
        ;;
esac
