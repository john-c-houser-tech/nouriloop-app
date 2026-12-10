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
# `open` reads the audit's summary from AUDIT_SUMMARY; it does not run composer,
# so the job that holds the issue token runs no third-party code.

set -euo pipefail

LABEL=security-audit
# Written into the body of every issue this script opens. The label alone is
# not proof: someone could put it on an unrelated issue by hand.
MARKER='<!-- security-audit-tracker -->'
RUN_URL="$GITHUB_SERVER_URL/$GITHUB_REPOSITORY/actions/runs/$GITHUB_RUN_ID"
export GH_REPO="$GITHUB_REPOSITORY"

# Open issues this script created, oldest first, one number per line.
open_issues() {
    MARKER="$MARKER" gh issue list --label "$LABEL" --state open --limit 1000 \
        --json number,body \
        --jq 'map(select((.body // "") | contains(env.MARKER))) | sort_by(.number) | .[].number'
}

case "${1:-}" in
    open)
        summary=${AUDIT_SUMMARY:-}
        headline=$(printf '%s\n' "$summary" | grep -m1 '^Found' || true)
        headline=${headline#Found }
        headline=${headline%.}
        headline=${headline:-composer audit did not pass}

        body=$(mktemp)
        {
            echo "The weekly Security audit failed on \`$GITHUB_REF_NAME\` ($(date -u +%Y-%m-%d))."
            echo
            echo '```'
            printf '%s\n' "${summary:-(no summary was captured)}"
            echo '```'
            echo
            echo "Full list of advisories: $RUN_URL"
            echo
            echo 'Usual fix: `composer update` on a branch from `dev`, check that'
            echo '`composer audit --locked` is clean, then release. This issue closes'
            echo 'itself the next time the audit passes.'
            echo
            echo "$MARKER"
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
