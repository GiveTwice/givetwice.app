# GiveTwice — Project Instructions

## Tech Stack

- **Framework:** Laravel 12, PHP 8.2+
- **Testing:** Pest 3 (describe/it pattern, factories, `$this->artisan()`)
- **Linting:** Laravel Pint (`vendor/bin/pint --dirty`)
- **Static Analysis:** Larastan/PHPStan (`composer analyse`)
- **Queue:** Laravel Horizon (Redis)
- **Monitoring:** Oh Dear, Flare
- **Deploy:** Envoy (`envoy run deploy`) — **human-only, never automated**

## Brand Voice

GiveTwice copy is **warm-hearted with dry wit**. Think Ryan Reynolds meets Robin Williams meets Douglas Adams: self-aware about being a wishlist app, finds humor in mundane gift-giving, but always genuine underneath.

- **Short and casual.** UI copy reads like a friend texting, not a manual.
- **"We" and "you"** — never robotic third-person.
- **NL:** always informal (je/jij), feels natural, not translated.
- **FR:** informal (tu/ton) — same warmth as NL, just in French.

Good: "Works with pretty much any store." / "All filled in! Give it a once-over."
Bad: "The details have been automatically populated." / "Processing complete."

## Conventions

- Follow existing code patterns — check similar files before writing new ones
- Run `vendor/bin/pint --dirty` after every code change
- Run `composer analyse` after every code change
- Run `yarn build` after editing CSS, JS, or Blade templates that affect compiled assets (Tailwind classes, Vite-bundled scripts) — `php artisan view:clear` is not enough
- All tests must pass before creating a PR
- Use Pest describe/it blocks, not PHPUnit classes
- Use factories for test data, not raw DB inserts (unless testing DB-level concerns)
- Invokable controllers, action classes where appropriate

## Page layout: which width a page gets

Pick the layout from what the page is, never by hand per page. Measured at 1440px wide.

| The page is… | Layout | Width |
|---|---|---|
| About the user's own things, and they are logged in | `<x-app-shell>` with sidebar + `<x-app-content>` | ~1077px next to the sidebar |
| A grid of gifts seen by a guest (public list, reservations from the email link) | `<x-app-content>` on its own, no sidebar | full container |
| One action or one message (mute, undo, choose, share, 419, invalid link) | `<x-page-card>` | always 512px (`max-w-lg`) |

- A logged-in page gets a sidebar section, so something in the sidebar is marked active. Add one to `AppShellHelper` when a new area needs it (as done for Reservations).
- Forms inside the wide shell keep a readable width (`max-w-2xl` or `max-w-md`), not the full 1077px.
- `<x-page-card>` has no width prop on purpose. Three card widths (448, 512, 576px) is what this rule replaced.
- Exceptions with their own design: marketing pages, admin, the auth pages (guest layout) and the illustrated 404 and offline pages.

## Production Access (read-only)

```bash
ssh -p 9999 givetwice@srv01.ma.ttias.be
# App root: /home/givetwice/givetwice.app/current/
# Logs: /home/givetwice/givetwice.app/persistent/storage/logs/laravel.log
# Metrics: php artisan ops:metrics (outputs JSON)
```

## AI Ops

This project is operated by an autonomous multi-agent system. State lives in `.ai-ops/` (gitignored).

### State Files

| File | Purpose |
|------|---------|
| `.ai-ops/STATE.md` | Current priorities, dispatch flags, alerts |
| `.ai-ops/BACKLOG.md` | Task queue with priorities (P0-P3) |
| `.ai-ops/METRICS.md` | Production metrics snapshots |
| `.ai-ops/ROADMAP.md` | Quarterly goals (human-maintained) |
| `.ai-ops/CHANGELOG.md` | What shipped and when |
| `.ai-ops/BLOCKED.md` | Issues requiring human intervention |

### Dispatch Protocol

1. CEO proposes a task: writes `## Pending Approval` in STATE.md + sends Pushover notification
2. **Mattias approves** (`./ai-ops/scripts/approve.sh`) or **rejects** (`./ai-ops/scripts/reject.sh "reason"`)
3. Dev agent reads the approved `DISPATCH_DEV` flag, implements the task, creates a PR, sets `QA_NEEDED=true`
4. QA agent reads the flag, reviews the PR, approves or requests changes
5. Mattias merges approved PRs and deploys via `envoy run deploy`

### Safety Rules

- **Never** push directly to main — all changes go through PRs
- **Never** write to production database
- **Never** modify `.env`, credentials, or deployment config
- **Never** deploy — only Mattias deploys
- **Never** send emails to users directly
- **Never** invoke `claude` or spawn sub-agents — each agent runs as its own cron job
- **Max** 500 lines net new code per PR
- **Always** run Pint + PHPStan + tests before creating a PR
- Label PRs with a migration `has-migration`

### Lesson: Agent Containment (2026-03-23)

The CEO agent's first run invoked `claude` directly via Bash, spawning Dev and QA agents inline. This caused a runaway: 22 commits, 2 PRs merged, $1+ burned in one session. Fix: agents must NEVER invoke `claude` — they only set dispatch flags. Containment is enforced at two levels: (1) agent prompt rules, (2) `--allowedTools` in run-agent.sh restricting Bash commands per agent.
