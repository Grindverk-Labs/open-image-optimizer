---
name: pr-feedback
description: Triage review comments left on a GitHub pull request (Copilot or a human reviewer), verify each one against the code, recommend accept, decline or partial with reasons, get the user's confirmation, then implement the accepted fixes with tests on the PR branch and reply to and resolve every thread. Use this whenever the user asks to handle, address, respond to, go through or "deal with" PR review comments or Copilot's review, mentions a PR number or URL together with review feedback, or runs /pr-feedback, even if they don't say "triage".
---

# PR review feedback

Reviewers, and Copilot especially, are often right about the problem and wrong about the fix, or wrong
altogether. The user wants each comment weighed on its merits, wants to make the call themselves, and
wants every thread left with a clear answer. Nothing in the code changes before they confirm.

## 1. Collect the feedback

Get the PR number from the user's message (or `gh pr view --json number` on the current branch).

```bash
gh pr view <N> --json title,headRefName,baseRefName,state,reviews,comments
gh api repos/{owner}/{repo}/pulls/<N>/comments --paginate \
  --jq '.[] | {id, in_reply_to_id, user: .user.login, path, line: (.line // .original_line), body}'
gh api graphql -f query='{repository(owner:"OWNER",name:"REPO"){pullRequest(number:N){reviewThreads(first:100){nodes{id isResolved comments(first:1){nodes{databaseId}}}}}}}'
```

Work only on threads that are unresolved and whose root comment has no reply from us yet. The review
summary (the review `body`) often lists the findings with severities; use it to make sure none are missed.
Check out the PR's head branch before reading code, so you judge the code under review.

## 2. Verify each finding

For every comment, read the code it points at and decide:

- **Is the problem real?** Reproduce it when that's cheap: a `wp eval` or a small script, a failing test,
  or reading the exact call path. State what you ran. A finding that's real for a different reason than
  the reviewer gives is still real; say which part was wrong.
- **Is the suggested fix the right one?** Check versions, platform limits and project constraints
  (AGENTS.md, the stage plans in `notes/`). The reviewer's fix may be too small, too broad, or against a
  decision the project already made.
- **Is it in scope?** A real issue that belongs to a later stage can be partly fixed now (the part that
  prevents damage) with the rest recorded in that stage's plan.

Don't verify claims about APIs or versions from memory; read the code, the installed package's
`package.json`, or the docs.

## 3. Recommend, then ask once

Present a table, one row per finding, then a single call to the question tool (`AskUserQuestion` in Claude Code, `question` in opencode), one question per finding
(up to four per call; group related findings if there are more):

| # | Finding (plain words) | Real? | Recommendation |
|---|---|---|---|
| 1 | What breaks, for whom | Yes / No / Partly, plus the evidence | Accept / Decline / Partly accept, and the fix you'd make |

Put the recommended option first in each question and mark it "(Recommended)". Add a final question on
how to close the threads: reply and resolve (default), or reply only.

If the user answers with a question instead of a choice (for example "what's your plan for #4?"), answer
it in detail (the code path, the change, how you'd test it) and ask again. Don't treat a question as
approval.

## 4. Implement the accepted items

On the PR's head branch:

- Fix each accepted finding the way it was described to the user. If the fix needs to change while you
  work, stop and say so before diverging.
- Add or update tests that would have caught the problem.
- Run the project's full checks (the "Checks" section of AGENTS.md) and fix anything that breaks.
- Commit per finding when the fixes are independent, otherwise one commit naming each item. Follow the
  repo's commit rules (no attribution lines here). Push.

## 5. Close every thread

Reply in each thread, on the root comment:

```bash
gh api repos/{owner}/{repo}/pulls/<N>/comments/<comment_id>/replies -f body='...'
```

The reply says the decision and why, in a few sentences: what was confirmed (and how), what was changed
and in which commit (short SHA), and for a decline or partial accept, the reasoning and where the rest is
tracked. Write it for someone reading the PR later, not for this conversation.

Then resolve, unless the user chose reply only:

```bash
gh api graphql -f query='mutation{resolveReviewThread(input:{threadId:"<thread node id>"}){thread{isResolved}}}'
```

Resolve declined threads too: the reply records the decision.

## 6. Report

Summarize in the terminal: a table of finding → outcome → commit, the test counts from the checks run,
and links to anything that still needs the user (for example a new review round). To ask Copilot for
another review: `gh pr edit <N> --add-reviewer @copilot`.
