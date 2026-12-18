# Implementation roadmap

Each phase starts after your approval and ends with a working, tested result.
Every phase also requires: Drupal coding standards pass, automated tests pass,
and one user cannot reach another user's data.

## Phase 1: Foundation, profile, goals and milestones

**Status:** built 2026-12-16, approved 2026-12-17.

**Before starting:** setup steps in `environment-and-setup.md` are done.

**Deliverables**
- `avichal` module with permissions, settings and the ownership check.
- Account creation limited to administrators.
- `avichal_goals` and `avichal_milestones` tables.
- User preferences: timezone, available minutes, preferred start, quiet hours.
- `GoalService`, with pages to create, edit, order, pause, complete and delete.

**Verification**
- A user can manage several goals with ordered milestones on a phone-size screen.
- User B gets 403 on user A's goal and milestone URLs.
- Deleting a goal or an account leaves no orphan rows.
- The module installs and uninstalls cleanly.

**You will revise:** routing, services, Form API, Schema API, permissions.

## Phase 2: Planning, tasks, reminders and focus sessions

**Status:** built 2026-12-16. A real task reminder, sent by cron, arrived in
Chrome on Windows. Approved 2026-12-17.

**Deliverables**
- Task, session and push subscription tables.
- Today page; week and month views.
- Workload check, start and completion check-ins, focus timer.
- Service worker, browser notifications, cron and notification queue.

**Verification**
- Overloaded days show a warning and a realistic suggestion.
- A reminder arrives once, with the tab closed, outside quiet hours.
- "Today" and missed tasks are correct for users in two timezones.
- Refreshing the page does not change the recorded focus time.
- No AI call is made.

**You will learn:** Cron and Queue API, service workers, Push API.

## Phase 3: AI mentor, resources and assessments

**Status:** in progress.

| Step | Work | Status |
|---|---|---|
| 1 | Tables, Learn page, reading web pages and pasted text (no AI) | Built 2026-12-17 |
| 2 | Claude connection, daily limits, error messages. Tested with a fake Claude only | Built 2026-12-17 |
| 3 | Goal breakdown as an editable draft. Tested with a fake Claude only | Built 2026-12-17 |
| 4 | Explanations of resources | Paused, needs a paid API key |
| 5 | Quizzes, practical tests and marking | Paused, needs a paid API key |

**Deliverables**
- `AIService`, the AI queue, usage limits and `avichal_ai_requests`.
- AI goal breakdown, shown as an editable draft.
- Resource retrieval by URL or pasted text, with explanations.
- Quizzes and practical tests created from stored resources, with marking.

**Verification**
- Nothing from AI is saved as a goal or task without acceptance.
- With no API key, Phases 1 and 2 still work and AI pages explain why they are
  unavailable.
- Errors, refusals, cut-off replies and daily limits show a clear message.
- Internal addresses are rejected by the URL retriever.
- Correct answers are absent from the page before submission.
- Automated tests use a fake client, so they cost nothing.

**You will learn:** Claude PHP SDK, structured outputs, grounding answers in
sources.

## Phase 4: Verification, accountability and recovery

Started on 2026-12-17 without AI, because AI costs money. Phase 3 steps 4 and 5
and the AI feedback wait until there is a budget for the API.

| Step | Result | Status |
|---|---|---|
| 1 | Task reports with words, a link or a private file | Built 2026-12-17 |
| 2 | Recovery plans with simple rules: reduce, reschedule or drop | Built 2026-12-17 |

**Deliverables**
- Task reports with text, link or private file evidence.
- Optional AI feedback on evidence.
- Missed-task detection and recovery plans: reduce, reschedule or drop.

**Verification**
- A task that requires evidence cannot be completed without it.
- Evidence files are unavailable to other users and by direct URL.
- A recovery plan fits the available time and applies only after acceptance.
- Messages are reviewed against the tone rules in `architecture.md`.

**You will revise:** file handling and access control.

## Phase 5: Progress, reviews and achievements

**Deliverables**
- Dashboard: completion, focus time, scores and consistency.
- Daily, weekly and monthly reviews with optional coach comments.
- Achievements calculated from real activity.

**Verification**
- Displayed figures match a hand-calculated test data set.
- New users see a helpful empty state.
- Charts have a text equivalent.

**You will learn:** aggregate queries and Drupal cache tags.

## Phase 6: Security, performance and deployment

**Deliverables**
- Security review: access, CSRF, XSS, uploads, URL retrieval, secrets.
- Query and cache review with realistic data volumes.
- Production setup: HTTPS, cron, backups, logs, error display off.
- Deployment and rollback guide.
- Open registration with email verification.

**Verification**
- `composer audit` and Drupal's status report have no unresolved problems.
- Main queries use indexes, confirmed with `EXPLAIN`.
- A backup is restored successfully.
- A clean deployment works from the guide alone.

## Decisions (2026-12-16)

| # | Decision | Result |
|---|---|---|
| 1 | `avichal_ai_requests` table | Added to the design |
| 2 | `avichal_daily_reviews` name | Kept |
| 3 | Who can create accounts | Administrators only until Phase 6, then open registration with email verification |

The two packages in `architecture.md` will be confirmed at the start of Phases 2
and 3.
