# Instructions for Gemini

The project's rules are in CLAUDE.md and apply to every agent. If its text isn't included below, read it before anything else.

@./CLAUDE.md

## For Gemini
- Where CLAUDE.md says `/pr-feedback`, follow `.claude/skills/pr-feedback/SKILL.md`. Use your interactive `question` picker
  tool where it says `AskUserQuestion` (fall back to asking in chat only if no question tool is available), and wait for the answer.
- The refactor's plan is `notes/refactor/refactor-ai.md`. `notes/audit-brief.md` is the map of the code, with the decisions to
  discuss before changing.
- That plan's rule against running the WordPress tests (decision 5) was for while another agent used the dev site. Ask the
  maintainer whether it's free, then run them.
- Refactoring steps don't change behavior. Changes to the interface or to public names are separate PRs.
- Part of the refactor: one place for the rules on which files may be replaced or deleted, and when. They are spread over many
  classes now, and reviews kept finding gaps between them (`notes/tools-page.md`).
