@AGENTS.md

## Claude Code
- Light tasks go to the `runner` subagent (`.claude/agents/runner.md`, on Haiku), read-only searches to Explore. For
  medium work that needs judgment but not Opus, pass `model: "sonnet"` to the Agent tool.
- Memory in the home folder is for what only matters to Claude Code. A rule for every agent goes in AGENTS.md.
