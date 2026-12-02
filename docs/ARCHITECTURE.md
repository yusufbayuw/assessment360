# Architecture

Assessment360 is a single Laravel application with a Filament 5 administration panel at `/admin` and a mobile reviewer portal at `/`. The two interfaces use separate session guards and Eloquent providers. There is one configurable organization per installation.

## Application boundaries

| Area | Entry points | Responsibility |
| --- | --- | --- |
| Administration | Filament resources and pages | Master data, system users, configuration, audit, completion monitoring, and publication |
| Reviewer access | HTTP controller and reviewer middleware | Login, revocation, expiration, and reviewer-owned assignments |
| Assessment configuration | `InstrumentVersions`, `PeriodLifecycle` | Instrument validation, frozen participants, version checksums, and timed state transitions |
| Execution | `ReviewerCredentials`, `AssignmentMapping`, `ReviewerSubmissions` | Credential issuance, idempotent mapping, encrypted drafts, and atomic completion |
| Results | `ScoringEngine`, `PrivacyAggregation`, `ResultPublication` | Deterministic scoring, suppression, and immutable published snapshots |
| Operations | `Workbook`, `ReportCatalog`, `ReportDelivery` | Validated Excel previews, private PDF/XLSX jobs, and expiring downloads |
| Follow-up | Filament development plans | Human-owned training, coaching, and development activities |

Laravel policies and the role matrix govern authorized actions. Read and write paths check the corresponding module each time. Role changes take effect when the next request loads the user. Reviewer credential changes additionally invalidate sessions through the account revision.

Database transactions serialize period transitions and reviewer writes. In MySQL/MariaDB, row locks prevent a transition racing with submission. SQLite opens write transactions in IMMEDIATE mode. Revisions prevent stale drafts from another tab overwriting newer ones. Publication computes snapshots and finalizes the period in one transaction. Explicit approval changes visibility after all snapshots exist.

The scheduler checks due periods every minute and runs retention hourly. The database queue builds private exports. Each report job tracks the requester's current access and uses only the report catalog's allowed data.

Dates persist in UTC. Reviewer and Filament displays use the organization timezone, initially Asia/Jakarta. Core interface copy is Indonesian. The locale setting also controls Laravel and Filament translations.
