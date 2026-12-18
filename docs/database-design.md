# Database design

Status: approved. The Phase 1 and Phase 2 tables exist; the other tables are
added in later phases.

## Conventions

- Tables are defined with Schema API in `avichal.install` and queried through
  the Database API. Each phase adds only the tables it needs (`hook_schema()`
  for new installs, `hook_update_N()` for existing ones).
- Primary key: `id`, type `serial`, unsigned.
- **Moments** (`created`, `started`) are UTC Unix timestamps: `int`, size `big`.
- **Calendar days** (`scheduled_date`) are `varchar(10)` as `YYYY-MM-DD`, in the
  user's own timezone. Schema API has no portable date type.
- **Status values** are `varchar(16)`, backed by PHP enums.
- **JSON** is stored in `text` columns and is only used for data that is always
  read as a whole.
- `created` and `changed` are written as "timestamps" below.
- "NULL" means optional. Every other field is `NOT NULL`.

**Foreign keys:** Drupal's Schema API records foreign keys as documentation
only; MySQL does not enforce them. Services must therefore validate parents and
delete children inside a transaction.

**Ownership:** `uid` is stored only on tables with no owned parent. Every other
row finds its owner by joining up to `avichal_goals.uid`, so ownership exists in
one place and cannot become inconsistent.

## Relationships

```text
users (Drupal core)
 ├── avichal_goals
 │    ├── avichal_milestones
 │    ├── avichal_tasks  (optional milestone)
 │    │    ├── avichal_task_sessions
 │    │    └── avichal_task_reports ── file_managed (Drupal core)
 │    ├── avichal_learning_resources  (optional milestone)
 │    └── avichal_assessments  (optional milestone)
 │         └── avichal_assessment_attempts
 ├── avichal_daily_reviews
 ├── avichal_push_subscriptions
 └── avichal_ai_requests  (approved addition)
```

All relationships are one-to-many.

## Reused from Drupal

| Need | Drupal feature |
|---|---|
| Account, email, login, timezone | `users` / `users_field_data` |
| Minutes available on weekdays and weekends, preferred start time, quiet hours | Fields on the user entity |
| Evidence files | `file_managed`, with the private file system |
| Background jobs | `queue` |

## Tables

### 1. `avichal_goals` (Phase 1)

A long-term goal. Owner: `uid`.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| uid | int unsigned | → `users.uid` |
| title | varchar(255) | |
| description | text, NULL | What success looks like |
| motivation | text, NULL | Why it matters; used for encouragement |
| current_level | varchar(16) | beginner, intermediate, advanced |
| weekly_minutes | int unsigned | Time the user will give this goal |
| start_date | varchar(10) | |
| target_date | varchar(10), NULL | |
| status | varchar(16) | draft, active, paused, completed, archived |
| completed | int big, NULL | |
| created, changed | timestamps | |

Indexes: `(uid, status)`.

### 2. `avichal_milestones` (Phase 1)

An ordered stage of a goal. Owner: through goal.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| goal_id | int unsigned | → `avichal_goals.id` |
| title | varchar(255) | |
| description | text, NULL | |
| success_criteria | text, NULL | How completion is judged |
| start_date, target_date | varchar(10), NULL | Monthly planning uses these |
| weight | int | Display order |
| status | varchar(16) | pending, active, completed, skipped |
| completed | int big, NULL | |
| created, changed | timestamps | |

Indexes: `(goal_id, weight)`.

### 3. `avichal_tasks` (Phase 2)

One piece of work on one day. Daily and weekly plans are queries on this table,
so no separate plan table is needed. Owner: through goal.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| goal_id | int unsigned | → `avichal_goals.id` |
| milestone_id | int unsigned, NULL | → `avichal_milestones.id`; must belong to the same goal |
| title | varchar(255) | |
| instructions | text, NULL | |
| task_type | varchar(16) | learn, practice, review, test, other |
| scheduled_date | varchar(10), NULL | NULL means backlog |
| scheduled_time | varchar(5), NULL | `HH:MM` |
| estimated_minutes | int unsigned | |
| priority | int tiny | 1 high, 2 normal, 3 low |
| evidence_required | int tiny | 0 or 1; added in Phase 4 |
| status | varchar(16) | planned, in_progress, completed, missed, skipped |
| reminder_at | int big, NULL | UTC |
| reminder_sent | int big, NULL | Prevents duplicate reminders |
| postponed_count | int unsigned | Signals repeated difficulty |
| completed | int big, NULL | |
| created, changed | timestamps | |

Indexes: `(goal_id, scheduled_date)`, `(milestone_id)`,
`(status, scheduled_date)` for finding missed tasks,
`(reminder_sent, reminder_at)` for finding due reminders.

`goal_id` is kept beside `milestone_id` because a task may have no milestone.

### 4. `avichal_task_sessions` (Phase 2)

A start check-in and focus session. Pausing ends a session and resuming starts
another, so no pause bookkeeping is needed. Owner: through task → goal.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| task_id | int unsigned | → `avichal_tasks.id` |
| planned_minutes | int unsigned | |
| started | int big | Server time |
| ended | int big, NULL | NULL means running |
| end_reason | varchar(16), NULL | finished, paused, abandoned |

Indexes: `(task_id, started)`, `(ended)` for closing abandoned sessions.

Actual time is calculated from sessions and is not copied to the task.
`TaskService` allows one running session per user.

### 5. `avichal_task_reports` (Phase 4)

What the user did, with evidence. A resubmission adds a row, keeping history.
Owner: through task → goal.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| task_id | int unsigned | → `avichal_tasks.id` |
| summary | text | User's own words |
| difficulty | int tiny, NULL | 1 to 5 |
| evidence_url | varchar(2048), NULL | |
| evidence_fid | int unsigned, NULL | → `file_managed.fid`, private |
| review_status | varchar(16) | none, pending, accepted, needs_work |
| feedback | text, NULL | |
| created | int big | |
| reviewed | int big, NULL | |

Indexes: `(task_id, created)`, `(evidence_fid)` for file access checks.

### 6. `avichal_learning_resources` (Phase 3)

Reference material and the text retrieved from it. Tasks show the resources of
their milestone. Owner: through goal.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| goal_id | int unsigned | → `avichal_goals.id` |
| milestone_id | int unsigned, NULL | → `avichal_milestones.id` |
| title | varchar(255) | |
| source_type | varchar(16) | url, text, search |
| url | varchar(2048), NULL | NULL for pasted text |
| content | text big, NULL | Cleaned text used for explanations and tests |
| explanation | text big, NULL | Saved AI explanation, so it is paid for once |
| status | varchar(16) | pending, ready, failed |
| retrieved | int big, NULL | |
| created | int big | |

Indexes: `(goal_id, milestone_id)`, `(milestone_id)`.

### 7. `avichal_assessments` (Phase 3)

A quiz or practical test. Owner: through goal.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| goal_id | int unsigned | → `avichal_goals.id` |
| milestone_id | int unsigned, NULL | → `avichal_milestones.id` |
| title | varchar(255) | |
| assessment_type | varchar(16) | quiz, practical |
| questions | text big, NULL | JSON: prompt, options, answer, rubric, source resource id |
| pass_score | int tiny unsigned | Percent |
| status | varchar(16) | generating, ready, failed, archived |
| created | int big | |

Indexes: `(goal_id, milestone_id)`, `(milestone_id)`.

Questions are JSON because they are always loaded together. Correct answers and
rubrics must never be sent to the browser before submission.

### 8. `avichal_assessment_attempts` (Phase 3)

One attempt at an assessment. Owner: through assessment → goal.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| assessment_id | int unsigned | → `avichal_assessments.id` |
| answers | text big, NULL | JSON, by question id |
| results | text big, NULL | JSON: score and feedback per question |
| score | int tiny unsigned, NULL | Percent |
| status | varchar(16) | in_progress, grading, graded, failed |
| started | int big | |
| submitted, graded | int big, NULL | |

Indexes: `(assessment_id, started)`.

Pass or fail is calculated from `score` and `pass_score`.

### 9. `avichal_daily_reviews` (Phase 5)

The user's reflection and the coach's reply for a period. Owner: `uid`.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| uid | int unsigned | → `users.uid` |
| period_type | varchar(8) | day, week, month |
| period_start | varchar(10) | First day of the period |
| mood | int tiny, NULL | 1 to 5 |
| went_well, obstacles | text, NULL | |
| coach_message | text, NULL | |
| created, changed | timestamps | |

Indexes: unique `(uid, period_type, period_start)`.

Completion rates, minutes, streaks and achievements are calculated from tasks,
sessions and attempts, not stored here.

### 10. `avichal_push_subscriptions` (Phase 2)

One browser that may receive notifications. Owner: `uid`.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| uid | int unsigned | → `users.uid` |
| endpoint | text | Push service URL; treat as secret |
| endpoint_hash | varchar(64) | SHA-256, because `text` cannot be unique |
| p256dh, auth | varchar(255) | Browser encryption keys |
| created | int big | |
| last_success | int big, NULL | |

Indexes: unique `(endpoint_hash)`, `(uid)`.

### 11. `avichal_ai_requests` (Phase 3)

Approved addition to the original list. It does three jobs no other table covers: showing
progress of a background AI job, holding an AI draft until the user accepts it,
and counting usage for daily limits and cost. Owner: `uid`.

| Field | Type | Notes |
|---|---|---|
| id | serial | PK |
| uid | int unsigned | → `users.uid` |
| purpose | varchar(32) | goal_plan, explain, quiz, grade, progress, recovery |
| subject_id | int unsigned, NULL | Row the request is about; its table follows from `purpose` |
| status | varchar(16) | queued, running, ready, accepted, discarded, failed |
| result | text big, NULL | JSON draft, cleared after acceptance or expiry |
| model | varchar(64), NULL | |
| input_tokens, output_tokens | int unsigned | |
| error_code | varchar(64), NULL | |
| created | int big | |
| finished | int big, NULL | |

Indexes: `(uid, created)` for daily limits, `(status, created)` for clean-up.

Prompts are not stored. Because AI drafts live here, goals and tasks contain
only content the user has accepted.

## Deletion

| Event | Action |
|---|---|
| Goal or task deleted | Delete all children in one transaction, then the evidence files |
| Milestone deleted | Set `milestone_id` to NULL on its tasks, resources and assessments |
| Account deleted | Delete all the user's rows, including when content would be reassigned to Anonymous: coaching data is personal |

## Decisions (2026-12-16)

1. `avichal_ai_requests` is approved as the 11th table.
2. `avichal_daily_reviews` keeps its name. It also holds weekly and monthly
   reviews, separated by `period_type`.
