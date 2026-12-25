# Implementation status

## Current release baseline — 25 December 2026 (WIB)

Main at `009313462e8208a314f6b2c716191a0ef072bc10` (PR #43, SIM-02/03/04):
[CI run 51720132058](https://github.com/yusufbayuw/assessment360/actions/runs/51720132058)
passed SQLite and MariaDB, migration lifecycle, locked build, formatting,
Blade compilation and isolated synthetic Chromium QA.

| PRD roadmap | Delivered scope | Repository status |
| --- | --- | --- |
| REV-01 (#35) | Bounded synthetic capacity and shared-IP login | Merged |
| REV-02 (#36–38) | Non-destructive correction, review-only retention, administrative resolution | Merged; [Governance SOP](GOVERNANCE_SOP.md) |
| REV-03 (#39) | Mobile instrument-builder navigation simplification | Merged |
| REV-04 (#40) | Settings recovery and module impact confirmation | Merged |
| REV-05 (#41) | Accessibility/error recovery, synthetic persona QA and release acceptance checklist | Merged; main CI passed |

Use [Release acceptance](RELEASE_ACCEPTANCE.md) for current technical checks
and open operational gates RC-01 through RC-04. The PR is not deployment
approval. No new business policy, role, module, schema or dependency is part
of REV-05.

## Simplification roadmap

| ID | Scope | Repository status |
| --- | --- | --- |
| SIM-01, SIM-05, SIM-06 (#42) | Period context, development follow-up, documentation | Merged; main CI passed |
| SIM-02 | Single instrument navigation entry; templates and versions retain routes and permissions | Merged; main CI passed |
| SIM-03 | Account workspace with direct period-aware individual and bulk issuance | Merged; main CI passed |
| SIM-04 | Basic and collapsible advanced period settings; visible effective publication policy | Merged; main CI passed |

SIM-02–04 preserve existing schema, modules, permissions, credential boundaries,
validation and period lifecycle. Exact-commit regression and synthetic browser
acceptance are required before merge. RC-01–04 remain open.

## Guided Workspace UX (review candidate)

| ID | Scope |
| --- | --- |
| UX-01 | Period-status guidance, one contextual next action when authorized, grouped quick access |
| UX-02 | Permission-aware first-use setup guide using existing resources; no new setup state |
| UX-03 | Consistent Indonesian labels for assignment configuration and context |
| UX-04 | Compact mobile account summary and authorized read-only details |

No changes to scoring, lifecycle, role policies, anonymity, schema or dependencies.
Exact-commit regression and browser QA are required before merge; RC-01–04 remain open.

## Historical milestone notes

The following notes describe earlier implementation milestones and candidate
branches. Their historical test results and open gates are not current release
evidence; use the baseline and checklist above.


| Milestone | Scope | Status |
| --- | --- | --- |
| 0 | Preserve scaffold and brief, verify runtime, install Boost, establish tests | Implemented |
| 1 | Filament access, roles, policies, master data, settings, audit, admin bootstrap | Implemented |
| 2 | Versioned instruments, period lifecycle, scoring policy | Implemented |
| 3 | Reviewer credentials, recipient separation, mapping, issuance and reprints | Implemented |
| 4 | Reviewer portal, autosave, review and atomic submission | Implemented |
| 5 | Scoring, privacy suppression, monitoring, snapshots and publication | Implemented |
| 6 | Excel imports, private queued exports, PDF reports, development follow-up | Implemented |
| 7 | Regression, security and privacy checks, demo, and deployment documentation | Local checks passed. Staging acceptance open. |

## Verified in the local workspace

- [x] Preserve the Laravel scaffold and the original product brief. Verify PHP 8.4.14, Composer 2.8.4, Laravel 13.45.0, Filament 5.12.4, and Livewire 4.4.10.
- [x] Install Laravel Boost and preserve the repository engineering rules.
- [x] Run PHPUnit with disposable SQLite. The suite passed 31 tests and 240 assertions.
- [x] Migrate, roll back, and reapply all migrations to a separate disposable SQLite file. Verify the scheduler lists period and retention jobs.
- [x] Create and schedule employee assessment configuration from native Filament actions.
- [x] Verify credential separation and session invalidation, assignment mapping, encrypted autosave, review revision, and submission locking.
- [x] Race two independent SQLite processes against one assignment. Verify one completion and one conflict.
- [x] Preview, confirm, retry, and monitor a synthetic batch of 500 assignments.
- [x] Check scoring, privacy thresholds, aggregate inference controls, and explicit publication.
- [x] Verify report access, expiration cleanup and download confidentiality. Execute a database-queue export.
- [x] Verify the renewable synthetic demo and its production guard.
- [x] Run Pint, the Vite build, Composer platform validation, and Composer/npm advisory checks.
- [x] Inspect the reviewer sign-in on desktop and at a 390 px viewport.

## Original production acceptance (historical)

- [ ] Rerun the full suite and the concurrency scenario against an isolated MySQL or MariaDB instance. The local workspace had no isolated server available.
- [ ] Measure representative data sizes, queue throughput, and concurrent reviewer latency in staging.
- [ ] Rehearse backup and restore, confirm the organization's retention rules, and approve the deployment in the target environment.


## Instrument Builder refactor (review branch)

Implemented a dedicated Filament workspace, contextual node editors, automatic code generation, manual/automatic weights, duplicate and reorder actions, autosaved revisioned drafts, completion/discard, reviewer-component preview and XLSX import for empty new-version drafts. Added feature tests for navigation/actions, validation, authorization, scoring preservation, concurrency and synthetic 10-dimension / 30-indicator / 100-question import. Existing version checksums and scoring engine are unchanged. CI on the exact review commit and real browser desktop/mobile acceptance are required before merge; no new test result is asserted here.


## Integrated acceptance candidate

PR #2 and PR #3 are combined on a separate QA branch. A Chromium smoke test runs using a disposable runner-only SQLite database, synthetic HR account and 10-dimension/30-indicator/100-question draft. It checks real browser login, contextual actions, reload, reviewer preview and responsive widths. The browser package is installed only in the runner temporary directory. Test screenshots are synthetic and retained for seven days. No production readiness claim is made until the exact candidate passes CI and staging acceptance.

Browser evidence from CI run 47057875328 showed the question editor opened correctly, with the field visible, but the anchored label selector timed out. The initial editor also exposed all five default Likert options, making it unnecessarily tall. Default Likert and Yes/No option configuration now starts collapsed; the browser test uses a stable field identifier and verifies its associated accessible label, expansion/collapse, default values and persistence. Browser acceptance remains subject to exact-commit CI.

CI run 47242991011 passed contextual creation, collapsed Likert editing, reload, preview and desktop layout. Its failure screenshot showed both dimension 1 and dimension 10 expanded while indicator 3 of dimension 1 was selected. The former unscoped indicator-name locator could resolve before Livewire finished expanding dimension 10. Navigation buttons now expose parent-scoped identities and are disabled during requests; the browser test waits for the selected dimension and exact indicator context and checks both expected and excluded questions on desktop and mobile. Added a Livewire regression for repeated indicator names and explicit scoped layout CSS for spacing/wrapping on the stock Filament panel. Exact-commit acceptance remains required.

CI 47246227228 passed 49 tests / 564 SQLite assertions, 49 tests / 567 MariaDB assertions and the 100-question browser navigation. Manual inspection of its mobile screenshot nevertheless revealed horizontal clipping (515 px builder inside 390 px viewport), because the outer Filament layout clips overflow. The mobile acceptance test now checks bounding rectangles against the viewport, individually checks visible controls, and reloads at the mobile viewport before testing navigation. Constrained only the builder page's grid tracks and child widths to correct the clipping rather than hiding it. Do not use the prior passing run as release evidence for this new revision.

## Option C — per-participant configuration (review branch)

Optional scoring templates (including optional instrument versions), default period configuration, editable participant copies, direct manual configuration and bulk selection by unit/position are implemented on PR #5. Scheduling resolves and freezes each participant's effective configuration and instrument versions; old participants without the new snapshot use the original period-wide configuration. Mapping, reviewer labels and letters, monitoring, exports and result publication use effective participant configuration. Privacy thresholds remain unchanged (non-self minimum 3; self weight zero). Unit descendants are opt-in; new hierarchy recommendations use frozen position parent and same unit, while old periods keep legacy supervisor snapshots. Inactive master deletion requires super admin, checks incoming relational and JSON references, shows only relation counts and retains audit history. Existing supervisor data is retained; legacy import files without new hierarchy columns are supported. Data-bearing migration rollback is deliberately blocked; restore a verified pre-upgrade backup instead. This change is not ready to merge until exact-commit CI, migration compatibility and browser acceptance are complete.

CI 47252047746 on commit 4b563db passed 55 tests on both SQLite (655 assertions) and MariaDB (658 assertions), both clean migration lifecycles, Pint, and the existing Instrument Builder Chromium regression. Added an additional synthetic Chromium acceptance scenario for copying a template, overriding its weights, bypassing templates and reloading independent participant configurations. Latest commit needs its own CI result.

## Reviewer draft recovery

Selecting **Tinjau Jawaban** before autosave could discard valid edits when a required answer was missing. The reviewer portal now reloads those edits from the encrypted draft and shows which required answers are missing. The regression covers recovery, rejection of out-of-range values, and final submission after a successful review.

Staging regressions reproduced redirects to `/merek/logo` when the browser sent no Referer and the previous session URL was the logo. Updated the reviewer redirects and removed session handling from the branding GETs. Added Chromium scenarios for invalid and successful reviewer login and for review before autosave. Chromium execution is pending in an approved runner, followed by independent browser results-privacy acceptance and MariaDB 11.4 verification.


## DYN-01 — Reviewer relationship policy (review candidate)

Native configuration in category defaults, templates and participant overrides; frozen structural matching; minimum/target/maximum; relationship exception with administrator authorization and audit; common validation for manual, bulk, import and correction; readiness displays target and maximum without changing scoring thresholds. Legacy imports and snapshots retain previous behavior. Exact-commit CI and review required before merge.

## DYN-02 — Dynamic administration roles (review candidate)

The existing role matrix links to a native custom-role management page. User administration supports choosing a custom role and optional unit/subunit scope. Built-in roles are unchanged; scoped read-only access covers monitoring, readiness and published analytics/exports, while global operations are denied. Result read, process, publish and export are independently authorized. Regression tests cover role actions, reserved authority, unit snapshot access, direct routes, scoped export and queue/download revocation. Mandatory maker/checker and scoped writes are intentionally not implemented. Exact-commit CI and acceptance are required before merge.

### DYN-03 — Publication Approval Policy

Per-period draft configuration, maker/checker identity, approval and clarification/resubmission use native period and result actions. Existing direct-mode periods remain usable. Tests cover default, authority, frozen policy, separate actors, missing processor fail-closed, immutable results, clarification and audit; browser QA exercises maker and checker review on desktop/mobile using synthetic fixtures. Exact-commit CI and acceptance remain required before merge.

### DYN-04 — Result Interpretation Policy

At baseline 66537e6, ReportCatalog emitted a neutral individual summary and fixed self gap; PublishedAnalytics enforced a fixed three-person unit minimum. Native draft-period configuration adds optional bands, inclusive target, choice of self comparator and a stricter unit minimum. Scheduled/published periods cannot alter the policy; authorized draft edits are audited. Published individual report and its export share the policy; unit recap UI/chart/export share the same threshold. Regression checks cover band boundaries, invalid settings, native edit, authorization, freeze, duplicate, score/checksum invariance, unavailable score handling and unit suppression. Existing spreadsheet headers, scoring/privacy rules and historical reports are preserved. Browser QA uses existing synthetic period and published-report fixtures. Exact-commit CI and acceptance remain required before merge.
