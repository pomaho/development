# amoCRM Account Workspace Architecture

## Purpose

The project is evolving from a simple amoCRM connector into a client workspace for managing, syncing, automating, and analyzing multiple amoCRM accounts. The UI and backend should be organized around the selected amoCRM account and around stable amoCRM domain areas, not around the order in which features were added.

## Workspace Model

Each `AmoAccount` is a separate workspace:

```text
AmoAccount
  -> CRM structure
  -> CRM data
  -> Synchronization
  -> Automation
  -> Analytics
  -> Integrations
  -> Settings
  -> Logs
```

All account-scoped data must remain tied to `amo_account_id`. Services should receive `AmoAccount` explicitly and must not use a global amoCRM account.

## UI Navigation Groups

### Overview

Purpose: health and quick account status.

Pages:

```text
/amo-accounts/{id}/dashboard
/amo-accounts/{id}
```

Content:

- connection status;
- auth status;
- last sync status;
- entity counts;
- recent errors;
- quick actions.

### CRM Data

Purpose: local snapshots of operational amoCRM entities.

Pages:

```text
/amo-accounts/{id}/leads
/amo-accounts/{id}/crm/contacts        future
/amo-accounts/{id}/crm/companies       future
/amo-accounts/{id}/crm/tasks           future
/amo-accounts/{id}/crm/events          future
/amo-accounts/{id}/crm/unsorted        future
```

Entities:

- leads;
- contacts;
- companies;
- tasks;
- events;
- unsorted leads.

### CRM Structure

Purpose: amoCRM configuration and metadata.

Pages:

```text
/amo-accounts/{id}/pipelines
/amo-accounts/{id}/crm-audit/fields
/amo-accounts/{id}/catalogs
/amo-accounts/{id}/users
/amo-accounts/{id}/roles
```

Entities:

- pipelines;
- statuses;
- custom fields;
- catalogs and lists;
- lead loss reasons;
- sources;
- users;
- groups;
- roles and rights.

### Synchronization

Purpose: control data loading and consistency.

Pages:

```text
/amo-accounts/{id}/lead-sync-schedules
/amo-accounts/{id}/events-sync
/amo-accounts/{id}/crm-audit
```

Processes:

- configured lead sync schedules;
- one-time manual loading;
- event sync;
- structure sync;
- webhook event processing;
- sync run history.

Principle: webhooks provide near-real-time updates; scheduler provides consistency; manual sync provides initial loading and recovery.

### Automation

Purpose: actions that mutate amoCRM data.

Pages:

```text
/amo-accounts/{id}/pipelines/create
/amo-accounts/{id}/pipelines/{pipelineId}/clone
/amo-accounts/{id}/pipelines/transfer-leads
/amo-accounts/{id}/responsibility-redistribution
```

Processes:

- create pipelines;
- clone pipelines;
- move leads between pipelines;
- redistribute responsibility;
- future bulk field updates;
- future webhook scenarios.

Automation pages should be visually separated from read-only data pages because they can change client CRM data.

### Analytics

Purpose: reports and dashboards built from local data.

Pages:

```text
/amo-accounts/{id}/task-statistics
/widgets/amo/{publicKey}/task-overdue-dashboard
```

Future reports:

- recruiter performance;
- source performance;
- SLA by stage;
- manager activity;
- duplicate control;
- custom dashboards.

Principle: reports should be built from local database snapshots and projections, not directly from amoCRM API on each page load.

The Anyservice `/widgets/amo/{publicKey}/task-overdue-dashboard-v2` page groups existing sections into five tabs: recruiters, managers, tasks, projects/shifts, and sources/funnel. The `tab` query parameter selects a group; an absent or unknown value opens recruiters. Date submission preserves the selected tab and existing iframe parameters. Excel exports only the selected tab from the API responses already displayed on the page, including its loaded nested breakdowns. The button is disabled until all blocks in the tab have loaded successfully and while a file is being prepared; an export error allows retry without reloading report data. The file name contains the tab ID and displayed date range.

Only visited groups request data (3 initial API requests for recruiters instead of all 10). Responses and in-flight promises remain in an in-memory cache inside the page's persistent Inertia layout, scoped to the widget URL and date range. Inertia 3 remounts page components on browser history navigation, so page-local state alone cannot preserve responses for Back/Forward. Leaving the report, changing the period/account, or reloading resets this cache. Drill-down requests remain uncached and run when their modal opens; switching tabs unmounts the modal. This changes neither report calculations nor server cache invalidation and does not shorten an individual cold SQL calculation.

Overdue-task drill-downs read the task's relation from `raw` for webhook snapshots, or from the `embedded` column for scheduled task sync snapshots. An explicit relation in `raw` takes precedence, including a detached task or one attached to a contact/company; fields from the two sources are never mixed. Only positive IDs with entity type `leads` become deal links. The `amo_task_user_overdue_tasks_v2` cache namespace refreshes only this drill-down format without invalidating the other report blocks.

`POST /api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/export` assembles an XLSX from a browser snapshot: `{tab, from, to, data}`. `data` contains only the API responses for that tab (3 for recruiters, 1 for managers/tasks, 2 for projects/shifts, 3 for sources/funnel). The server validates the dates, selected group and nested values, checks the enabled widget installation, and calls only the Excel writer. It neither resolves the report calculator nor reads CRM snapshots/cache or stores the submitted data. The stateless API route works in amoCRM iframes without third-party session cookies. Text values are written literally, including a leading `=`, while numeric JSON values stay numeric. The snapshot represents the user's displayed view, not a new authoritative calculation. The legacy GET export remains available for existing links and DEV widgets.

### Integrations

Purpose: installable account features and amoCRM dashboard widgets.

Pages:

```text
/amo-accounts/{id}/integrations
/amo-accounts/{id}/widgets
/amo-accounts/{id}/widgets/{dashboard_widget}/settings
/amo-oauth/external
```

Entities:

- integration modules;
- dashboard widgets;
- OAuth connections;
- public installation flow.

### Settings And Logs

Purpose: account configuration, secrets, public endpoints, and diagnostics.

Pages:

```text
/amo-accounts/{id}/edit
/logs/api
```

Settings:

- account profile;
- auth credentials;
- webhook URL;
- widget public keys;
- report configuration;
- API logs.

## Backend Service Layers

Current `app/Services/Amo` should gradually move toward these domain folders:

```text
app/Services/Amo/
  Client/
    AmoClientFactory.php
    AmoTokenManager.php
    AmoFallbackHttpClient.php

  Accounts/
    AmoAccountProfileService.php

  Structure/
    PipelinesService.php
    CustomFieldsService.php
    CatalogsService.php
    UsersRolesService.php

  Entities/
    LeadsService.php
    ContactsService.php
    CompaniesService.php
    TasksService.php
    EventsService.php

  Sync/
    LeadSyncScheduleRunner.php
    CrmAuditService.php
    TaskStatisticsSyncService.php
    EventSyncService.php

  Webhooks/
    AmoWebhookService.php

  Automation/
    LeadTransferService.php
    ResponsibilityRedistributionService.php
    PipelineCloneService.php

  Analytics/
    TaskStatisticsService.php
    RecruiterReportsService.php
    DashboardCacheService.php
```

This should be done incrementally. Avoid broad namespace moves unless tests are already covering the affected area.

## Data Layers

The application should keep four separate data layers:

```text
1. Structure snapshots
   Pipelines, statuses, fields, catalogs, users, roles.

2. Entity snapshots
   Leads, contacts, companies, tasks, events.

3. Sync state
   Schedules, sync runs, webhook events, cursors, errors.

4. Analytics projections
   Precomputed report rows, dashboard cache versions, aggregate tables.
```

`AmoTaskStatisticsService` versions report caches separately for tasks, leads, and lead-status history. Task reports depend on `tasks`; recruiting and lead reports depend on `leads`; stage funnels and manager pipeline statistics depend on both `leads` and `events`. The lead-status watermark depends only on `events`. Every key also includes the account's global version so a full refresh after structure or settings changes still invalidates all reports.

Lead updates through webhooks and incremental sync compare the stored snapshot with the fetched entity. Each report key includes versions of the columns and custom fields it reads (by configured field ID or field name). Reports filtered by the widget's pipeline use versions scoped to that pipeline; reports with their own fixed pipeline selection conservatively use account-wide field versions. Moving a lead invalidates dependencies in both its old and new pipelines.

| Changed lead data | Reports invalidated |
| --- | --- |
| Service timestamps, price, contacts, unrelated raw data | None of the task/recruiting reports |
| Tag names | Avito cabinet summaries |
| Responsible user | Manager pipeline statistics |
| Rejection reason | Rejection summaries |
| Status | Status-dependent summaries and funnels; recruiter distribution, team/city and project breakdowns stay cached |
| Custom field | Only summaries reading that field, including location drill-downs and configured date fields |

Snapshot comparison, saving and version writes run inside a transaction with a row lock, so concurrent lead updates compare against the last stored state. JSON object-key order is ignored when comparing custom fields (MySQL reorders these keys); value types and value-list order remain significant. Repeated notifications with unchanged report inputs preserve existing cache keys and expiration times. Creating or deleting a lead, explicit lead refreshes, and full structure/settings refreshes retain the broader version reset.

Open-task refreshes invalidate task reports, while standalone lead-status event syncs invalidate history-dependent reports. Cache lifetimes stay at 10 minutes for reports and one day for the history watermark; field-level invalidation adds no freshness delay or database migrations. `AmoReportCacheInvalidationTest` checks cache preservation, while `AmoLeadReportCacheTest` compares the results after webhook/incremental-sync updates against a full recalculation in both date modes.

The manager pipeline overview keeps its closed-deal cohort (created in the selected period, current status 142/143, current responsible user/team). Two additional columns use unique historical stage attainment, ordered by event time, event ID and before/after side within the same pipeline. Qualification → SS counts deals reaching SS or scheduling after recorded qualification, divided by deals with recorded qualification. SS → scheduling divides deals that reached scheduling by the union of actual SS visits and scheduling (a permitted direct route). A bypass means scheduling without an earlier recorded SS; incomplete history is not proof of the actual route. Events before 2026-08-01 are excluded as before; the current stage is the latest observation, independent of service timestamps. Repeated visits count once, zero denominators show an undefined percentage, and missing stage definitions mark the metric unavailable. Existing overall conversion and actual stage columns retain their original meaning.

Both metrics and their drill-down membership are cached in `amo_manager_pipeline_stats_v3`, using the existing lead/event invalidation and 10-minute TTL. Overview-leads accepts `conversion=qualified_to_ss|ss_to_schedule` and the corresponding `_bypass` variants; details reuse cached membership without another history scan. Team and date filters still apply. Excel adds the same two count/base/percentage columns with bypass annotations to its first sheet. `ManagerPipelineConversionsTest` covers direct and regular routes, chronological revisits, partial history, cohort boundaries, cached details and export parity. This change needs no migrations, dependencies or global cache clear.

The manager pipeline page also shows the source task report's completed/overdue user metrics, regrouped by current amoCRM groups for the same team tabs. A task belongs to the task assignee's team, independent of the deal owner or pipeline; the period filters task creation time, as in the source report. Original active-user selection and RP row exclusions are preserved. `managerPipelineTaskStatistics` reuses `statistics()` and its 10-minute task cache for every team; changing membership or names only filters/regroups cached user rows and does not rescan tasks. Lead/event updates keep this cache, task updates refresh it through the existing task version. The six report blocks load independently and retain the page's team/date request cache.

The manager widget exposes `task-statistics` and `user-overdue-tasks` under its own installation key. Details validate the user against the selected account/team's visible task rows, reuse the existing user-overdue cache and raw/embedded deal links, and return `{data: ...}`. Switching team or period unmounts the popup, preventing stale responses from reopening it. Excel appends a team-filtered “Просроченные задачи” sheet using the same cached metrics; existing sheets keep their layout. `ManagerPipelineTasksTest` covers source parity, RP members across teams, account/team isolation, cache reuse, membership changes, detail links and Excel parity. The shared overdue detail query bounds completed tasks by creation period in SQL and uses the existing completed/date index, avoiding full user-history scans; its response, calculation and cache keys stay unchanged. No migrations or global cache clear are required.

The current `crm_entity_snapshots` table is acceptable for MVP and flexible sync workflows. If entity volume grows, split high-volume entities into dedicated tables:

```text
crm_leads
crm_contacts
crm_companies
crm_tasks
crm_events
```

## Module Direction

Future account features should be packaged as modules with a consistent contract:

```php
interface AmoAccountModule
{
    public function code(): string;
    public function name(): string;
    public function navigation(): array;
    public function routes(): array;
    public function widgets(): array;
    public function requiredScopes(): array;
}
```

Candidate modules:

- `CrmStructureModule`;
- `LeadSyncModule`;
- `TaskAnalyticsModule`;
- `RecruitingAnalyticsModule`;
- `PipelineAutomationModule`;
- `WebhookMonitorModule`;
- `DashboardWidgetsModule`.

Each module should own its routes, menu entries, permission requirements, sync jobs, widgets, and configuration schema.

## Implementation Slices

### Stage 1: Navigation Grouping

Goal: group existing account pages by domain in the sidebar without moving routes.

Validation:

- affected React layout builds;
- existing route links remain valid;
- UI tests/static assertions cover new labels.

### Stage 2: Account Overview Cleanup

Goal: make account show/dashboard pages surface sync health, webhook URL, and quick actions in the new categories.

Validation:

- feature tests for account page props;
- React build.

### Stage 3: Sync Center

Goal: consolidate lead schedules, event sync, CRM audit, and webhook event visibility into a sync-focused section.

Validation:

- sync schedule tests;
- webhook tests;
- route tests for admin/viewer access.

### Stage 4: Analytics Section

Goal: separate task/recruiting/dashboard reports from raw CRM data and automation actions.

Validation:

- report endpoint tests;
- widget iframe tests;
- React build.

### Stage 5: Service Namespace Refactor

Goal: move services into domain folders with minimal behavior changes.

Validation:

- full unit suite for amo services;
- targeted feature tests for controllers using moved services.

### Stage 6: Module Contract

Goal: introduce a module registry for navigation, routes, widgets, and feature metadata.

Validation:

- module registry tests;
- navigation tests;
- no route regressions.

## Guardrails

- Do not move routes and services in the same step unless unavoidable.
- Do not change amoCRM API behavior while doing UI grouping.
- Keep account-scoped data tied to `amo_account_id`.
- Keep secrets out of UI, logs, and frontend payloads.
- Keep webhook handling asynchronous.
- Keep scheduler-based sync as a consistency layer even after webhook support.
