#!/usr/bin/env bash
# Merge one pull request into main the safe way, one merge at a time (docs/PARALLEL_WORKFLOW.md).
#
#   scripts/merge-pr.sh <PR> [--no-wait-deploy]
#
# Merging main deploys it, so this is run only for a pull request the owner said to merge. It:
#   1. takes the merge lock: two sessions on this computer never merge at the same moment (the second waits its turn);
#   2. brings the branch up to date with main when main moved (GitHub's «Update branch»: a merge of main into it);
#   3. waits for CI on that head, and stops on a failure (a conflict, a red test) with the reason;
#   4. merges only that head, and only while main is still the base CI tested (else back to 2);
#   5. lets the lock go and follows Main Gate and Deploy Main, unless --no-wait-deploy.
# Nothing is forced and no check is skipped: the merge is refused by GitHub if the head moved.
set -euo pipefail

PR="${1:?usage: scripts/merge-pr.sh <PR> [--no-wait-deploy]}"
WAIT_DEPLOY=1
[[ "${2:-}" == "--no-wait-deploy" ]] && WAIT_DEPLOY=0
REPO="$(gh repo view --json nameWithOwner --jq .nameWithOwner)"
LOCK="${ALOPERA_MERGE_LOCK:-$HOME/.alopera-gym/merge.lock}"
POLL=20

say() { printf '%s  %s\n' "$(date +%H:%M:%S)" "$*"; }
die() { say "✗ $*"; exit 1; }

# ── 1. the lock: a directory (atomic on every system), with the pid and pull request that hold it ──
mkdir -p "$(dirname "$LOCK")"
release() { [[ -f "$LOCK/owner" ]] && [[ "$(cut -d' ' -f1 "$LOCK/owner" 2>/dev/null)" == "$$" ]] && rm -rf "$LOCK"; return 0; }
trap release EXIT
while ! mkdir "$LOCK" 2>/dev/null; do
    holder="$(cat "$LOCK/owner" 2>/dev/null || true)"
    pid="${holder%% *}"
    if [[ -n "$pid" ]] && ! kill -0 "$pid" 2>/dev/null; then
        say "the lock of a stopped merge ($holder) is cleared"
        rm -rf "$LOCK"
        continue
    fi
    say "waiting: another merge is running ($holder)"
    sleep "$POLL"
done
echo "$$ #$PR $(date -u +%FT%TZ)" > "$LOCK/owner"
say "merge lock taken for #$PR"

pr_field() { gh pr view "$PR" --json "$1" --jq ".$1"; }
main_sha() { gh api "repos/$REPO/git/ref/heads/main" --jq .object.sha; }
behind() { gh api "repos/$REPO/compare/main...$1" --jq .behind_by; }

[[ "$(pr_field state)" == "OPEN" ]] || die "#$PR is not open"
[[ "$(pr_field baseRefName)" == "main" ]] || die "#$PR is not for main"
[[ "$(pr_field isDraft)" == "false" ]] || die "#$PR is a draft"

for round in 1 2 3 4 5 6; do
    head="$(pr_field headRefOid)"

    # ── 2. up to date with main ──
    if (( $(behind "$head") > 0 )); then
        say "main moved: updating #$PR from main"
        gh api -X PUT "repos/$REPO/pulls/$PR/update-branch" -f expected_head_sha="$head" >/dev/null 2>&1 \
            || die "#$PR cannot be updated from main by itself (a conflict?): merge main into it by hand, then run again"
        for _ in $(seq 1 30); do
            sleep 5
            [[ "$(pr_field headRefOid)" != "$head" ]] && break
        done
        head="$(pr_field headRefOid)"
        say "#$PR is at ${head:0:7}; CI starts again"
    fi

    # ── 3. CI on this head ──
    say "waiting for CI on ${head:0:7}"
    while :; do
        sleep "$POLL"
        [[ "$(pr_field headRefOid)" == "$head" ]] || { say "the branch moved while CI ran: starting over"; continue 2; }
        buckets="$(gh pr checks "$PR" --json bucket --jq '[.[].bucket] | join(" ")' 2>/dev/null || true)"
        [[ -z "$buckets" ]] && continue
        [[ " $buckets " == *" pending "* ]] && continue
        break
    done
    if [[ " $buckets " == *" fail "* || " $buckets " == *" cancel "* ]]; then
        if (( $(behind "$head") > 0 )); then
            say "CI did not pass because main moved meanwhile: starting over"
            continue
        fi
        gh pr checks "$PR" 2>&1 | sed 's/^/    /'
        die "CI failed on #$PR: not merged"
    fi

    # ── 4. merge this head, while main is still what CI tested ──
    if (( $(behind "$head") > 0 )); then
        say "main moved after CI: starting over"
        continue
    fi
    gh pr merge "$PR" --merge --match-head-commit "$head" >/dev/null || die "GitHub refused the merge of #$PR"
    merged="$(gh pr view "$PR" --json mergeCommit --jq .mergeCommit.oid)"
    say "✓ #$PR merged as ${merged:0:7}"
    release

    # ── 5. the deploy ──
    (( WAIT_DEPLOY )) || exit 0
    say "following Main Gate and Deploy Main"
    for _ in $(seq 1 90); do
        sleep "$POLL"
        runs="$(gh run list --commit "$merged" --json workflowName,status,conclusion --jq '.[] | "\(.workflowName)|\(.status)|\(.conclusion)"')"
        if grep -q "^Main Gate|completed|failure" <<<"$runs"; then die "Main Gate refused ${merged:0:7}: not deployed"; fi
        if grep -q "^Deploy Main|completed|" <<<"$runs"; then
            grep -q "^Deploy Main|completed|success" <<<"$runs" && { say "✓ deployed ${merged:0:7}"; exit 0; }
            die "Deploy Main failed for ${merged:0:7}: gh run list --commit $merged"
        fi
    done
    die "no deploy result for ${merged:0:7} after 30 minutes: gh run list --commit $merged"
done
die "main kept moving: #$PR not merged after 6 rounds"
