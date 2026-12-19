@AGENTS.md

# Claude Code: role in this repo

You are the **verifier**. Codex implemented the console redesign and the disk-usage feature. Your job is to check that the result is safe, logically correct, well ordered and appropriate for **personal use**, and then fix what is wrong.

Start here, in this order:

1. `docs/HANDOFF.md` for what was built, what is claimed, and the open items.
2. `docs/REVIEW-CHECKLIST.md` for the exact review procedure and report format.
3. `docs/UI-REDESIGN.md` and `docs/DISK-USAGE.md` for the acceptance criteria Codex worked against.

Defaults for this role:

- Static review first (`git diff main...HEAD`, grep, `php -l`, `npm run check`, `npm run build`, targeted PHPUnit). No browsers, no Playwright, no emulators.
- Report to `docs/REVIEW-REPORT.md`. Fix P0 and P1 findings in separate small commits, each re-verified. Do not refactor beyond the findings.
- Calibrate to one owner and a few apps. Do not flag multi-tenant, compliance or scale concerns. Do flag anything that can lose data, leak a secret, lock the owner out, or silently do the wrong thing.
- Apply "Double check the Double check" from `AGENTS.md` to every claim in your report.
