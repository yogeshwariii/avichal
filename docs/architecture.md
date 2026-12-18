# Architecture

Status: approved. Phases 1 and 2 and the resources part of Phase 3 are built;
later parts are still plans.

## Principles

- One custom module, `avichal`. The parts share the same data and are released
  together, so splitting them would add work without a benefit.
- The daily routine (plans, tasks, reminders, progress) works with AI disabled.
- AI proposes; the user accepts; a service validates and saves.
- Controllers and forms stay thin. Business rules live in services.

## Module structure

Files are added in the phase that needs them.

```text
web/modules/custom/avichal/
  avichal.info.yml  avichal.install  avichal.routing.yml
  avichal.services.yml  avichal.permissions.yml  avichal.libraries.yml
  config/install/        default settings and user preference fields
  config/schema/
  src/
    Access/              ownership check for routes
    Controller/          pages and small JSON endpoints
    Enum/                status values
    Form/
    Hook/                cron, theme and user-deletion hooks
    Plugin/QueueWorker/
    Service/
  templates/  css/  js/
  tests/src/Unit/  tests/src/Kernel/  tests/src/Functional/
```

## Services

| Service | Responsibility | AI | Phase |
|---|---|---|---|
| GoalService | Goals and milestones: create, update, order, delete | No | 1 |
| UserPreferencesService | A user's today, timezone, free minutes and quiet hours | No | 2 |
| TaskService | Tasks, status changes, focus sessions | No | 2 |
| PlanningService | Day, week and month plans; workload check | No | 2 |
| NotificationService | Push subscriptions, due reminders, sending | No | 2 |
| GoalPlanService | Requesting AI plans for goals and saving what the user accepts | Yes | 3 |
| AIService | The only class that calls Claude: limits, requests, errors, usage | Yes | 3 |
| LearningService | Resources and their text, explanations | Yes | 3 |
| PageFetcher | Downloading public web pages safely, as plain text | No | 3 |
| AssessmentService | Creating tests, marking, scores | Yes | 3 |
| AccountabilityService | Task reports with evidence | Optional | 4 |
| RecoveryService | A smaller plan after missed tasks: suggest, check, apply | No | 4 |
| EvidenceFiles | Keeping and deleting the private files of reports | No | 4 |
| ProgressService | Statistics, streaks, achievements, reviews | Optional | 5 |

Dependencies point one way: feature services may use `AIService`, but
`AIService` never calls a feature service.

### Rules that do not need AI

- **Workload:** compare planned minutes with the user's available minutes. Warn
  above 80%, and suggest less when recent completion is low.
- **Recovery:** offer a smaller plan after three missed tasks in seven days.
  Suggest dropping tasks of low importance, and tasks already moved three times
  unless they are important. Halve tasks over 30 minutes. Place the rest on the
  next seven days, starting tomorrow, where they fit. If nothing fits, keep the
  task without a day. The user can change every choice before accepting.
- **Tone:** supportive but accountable. State what was missed, ask what got in
  the way, offer a smaller next step. No point loss, shaming or reset-to-zero
  messages.

The numbers are starting values and will be configurable.

## Background work

Apache requests are limited to 30 seconds and AI calls can take longer, so slow
work runs in queues started by system cron.

| Queue | Work | Run by |
|---|---|---|
| `avichal_notification` | Send push messages | Drupal cron, every 5 minutes |
| `avichal_ai` | Claude calls | Separate `drush queue:run`, every minute |
| `avichal_resource` | Download learning resources | Drupal cron |

`hook_cron()` finds due reminders, marks missed tasks using each user's
timezone, closes abandoned sessions and removes expired AI drafts.

AI has its own runner because Drupal cron holds a lock: a slow AI call inside it
would delay reminders. Planned crontab:

```cron
*/5 * * * * cd /var/www/html/avichal && vendor/bin/drush cron -q
* * * * * cd /var/www/html/avichal && set -a && . $HOME/.config/avichal/env && set +a && flock -n /tmp/avichal-ai.lock vendor/bin/drush queue:run avichal_ai --time-limit=50 --lease-time=600 -q
```

Consequences: reminders can be up to about 5 minutes late, and an AI request can
wait up to about a minute before it starts. The page shows "Your coach is
preparing this" and checks the status. The Automated Cron module should be
uninstalled, because it depends on site visits.

## Security

- **Permissions:** `use avichal` for members (given to every account on install), `administer avichal` for settings.
  Administration does not include reading users' private goals.
- **Ownership:** every route with an id uses an access check that joins to the
  owner. Services also filter by user, so a missed route check does not leak
  data. Other users' ids return 403.
- **Requests:** Form API tokens for forms, Drupal's CSRF header token for
  JavaScript requests. State never changes on GET.
- **Output:** Twig auto-escaping. AI and retrieved text are untrusted and are
  filtered before display.
- **Files:** private storage, a list of allowed extensions, access checked
  against the task owner.
- **URL retrieval:** only `http` and `https`; private and internal addresses
  blocked, including after redirects; size and time limits. `PageFetcher`
  connects to the exact address it checked, and uses IPv4 only.
- **Caching:** personal pages vary by user and use per-goal cache tags.

## Claude integration (Phase 3)

Flow: service creates an `avichal_ai_requests` row → queue → `AIService` calls
Claude → validated result is saved as a draft → user accepts → service saves it.

Each kind of work is a class that implements `AiJobInterface` and has the service
tag `avichal.ai_job`. It builds the prompt and checks the answer, so `AIService`
knows nothing about goals, resources or tests. The AI mentor is off until an
administrator turns it on.

- **Response format:** structured outputs, so PHP receives a known shape.
  Services still check business rules such as dates, minutes and ownership.
- **Model:** a setting, not hardcoded. Proposed default `claude-opus-5-5`.
  Current prices: <https://platform.claude.com/docs/en/about-claude/pricing>.
- **Cost control:** daily limit per user, output limit per request, saved
  explanations, multiple-choice marking in PHP. Claude marks only written and
  practical answers.
- **Declined requests:** the beta option `fallbacks: "default"` lets another
  Claude model try when a safety check declines a harmless request.
- **Failures:** check the stop reason, including refusals and cut-off output.
  The SDK retries temporary errors. After that the request is marked failed and
  the user can retry or continue manually.
- **Privacy:** send only the goal, task and learning text required. Never send
  name, email or uid.
- **Untrusted content:** retrieved pages and user answers are passed as data,
  separate from instructions. Claude gets no tools that can change data.

### API key

The key is stored in `~/.config/avichal/env` (mode 600). The crontab line loads
it, and `AIService` reads it from the environment variable `ANTHROPIC_API_KEY`.
Only the queue worker calls Claude, so the web server never needs the key. It is
never stored in exportable configuration, Git or the database.

### Learning-resource retrieval

Claude does not search the internet unless a search tool is explicitly enabled
in the request. Retrieval is therefore a separate step in `LearningService`:

1. **First version:** the user gives a URL or pastes text. Drupal's HTTP client
   downloads the page and stores clean text.
2. **Later, if needed:** a search provider behind the same interface. Claude's
   own web search tool is one option and has an extra charge.

Tests are generated only from stored text, and each question records its source.
A normal database lookup by goal and milestone is enough; no vector database is
needed.

## Browser notifications (Phase 2)

1. The user presses "Enable reminders". Permission is never requested on load.
2. A service worker registers the browser, and the subscription is saved.
3. Cron queues due reminders. A reminder that falls in quiet hours, or is more
   than two hours late, is dropped. The form warns about quiet hours.
4. The worker sends the message. Expired subscriptions (404 or 410) are deleted.

Only the known push services of Chrome, Edge, Firefox and Safari are accepted, so
a user cannot make the server call other addresses. The signing (VAPID) keys are
in `settings.php`.

Messages contain only a short title and a link. On iPhone and iPad, web push
works only after the site is added to the Home Screen. Reminders also appear on
the Today page for anyone without push.

## Frontend

- Core theme Olivero, with module Twig templates, one CSS library and small
  JavaScript behaviours. No custom theme or build tools in Version 1.
- Olivero is deprecated in core but works throughout Drupal 11. Before moving to
  Drupal 12, switch to the contributed `drupal/olivero` project.
- Main pages: **Today** (home), Goals, Plan, Learn, Progress.
- Mobile first, keyboard usable, visible focus, WCAG AA contrast. Colour is never
  the only signal.
- Core actions work without JavaScript. Focus time is measured by the server;
  JavaScript only displays the timer.
- English text goes through Drupal's translation functions.

## Technology choices

Drupal, PHP, MySQL, Twig, CSS and JavaScript cover the whole product. Two
packages are needed, and both are installed.

| | `minishlink/web-push` (Phase 2) | `anthropic-ai/sdk` (Phase 3) |
|---|---|---|
| Why needed | Push messages must be signed and encrypted | Official PHP client for Claude |
| Why the current stack is not enough | Drupal core has no web push, and writing encryption by hand is unsafe | Drupal's HTTP client could work, but retries, errors and structured outputs would be our code |
| What to learn | Service workers, Push API, VAPID keys | Creating a client, messages, structured outputs |
| Simpler alternative | Notifications only while a tab is open, which misses most reminders | Direct REST calls with Drupal's HTTP client |
| Recommendation | Use it | Use it |

Redis, React, Next.js, FastAPI and a vector database are not needed.
