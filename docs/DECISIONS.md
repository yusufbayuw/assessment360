# Architecture decisions

## Existing application stack

Preserve the Laravel scaffold. The first inspection found Laravel 13.45.0, Filament 5.12.4, Livewire 4.4.10, PHP 8.4.14 and Composer 2.8.4. Laravel Boost is a development dependency. Use native Filament resource authorization with Laravel policies and a small role matrix. The baseline does not need Filament Shield.

## Administrative identity

The `web` guard reads administrative users. A database user needs an active, recognized administrative role to enter the Filament panel. An operator creates super administrators in a trusted terminal. The panel manages delegated roles without a promotion path to super administrator.

## Retention of master records

Disable obsolete master records. Foreign keys keep historical references valid. Historical period membership will store labels and categorization from the time the configuration is frozen.

## Time

Persist UTC and use Asia/Jakarta as the initial display timezone. Enforce deadlines on the server independently of scheduler timing.

## Frozen inputs

Scheduling validates the scoring policy, participant scope and rule coverage. It freezes versioned JSON instruments with checksums, membership labels, and scoring rules. Hierarchy and labels can change in master data without changing the scheduled cohort.

## Credential issuance and response separation

Active Super Administrators have the same reviewer account and assignment management permissions as HR, including recipient identity, issuance, reset, confidential letters and roster export. This explicit access-policy change does not grant individual response lookup, waive module gates or allow downloading another operator's private export.

A dedicated reviewer guard authenticates period-specific accounts. Passwords are generated and hashed during issuance. Dompdf streams the confidential letter from memory with local assets only. An optional bounded XLSX credential download is built in memory using inline text cells, with no temporary files or queued export records. Authorized confirmed panel reprints can recover an active password from a separate authenticated-encrypted copy. GET reprint links redirect to the confirmed POST workflow; password access also supports an audited masked view/copy page and a confidential XLSX reprint. The copy is replaced on reset, deleted on revoke, and purged when expired. Delivery is audited without the secret. The list of assessed employees is hidden by default and configurable. Issuance and batch reset use unique idempotency tokens. Batch operations are limited to 100 accounts in one period and recheck account permissions; a batch reset and document rendering are atomic.

The draft is encrypted and attached to its assignment. A single transaction inserts an encrypted response into its cohort, marks the assignment complete, and removes the draft. The submitted row uses a random UUID and contains neither a reviewer nor an assignment key. Row locks and revisions prevent concurrent changes or duplicate submission.

## Result release

Apply privacy checks before writing immutable snapshots. Only administrators with publication permission can approve a finalized period. Unit recaps only summarize already published, comparable employee scores. Missing weighted categories suppress the overall score, and the reporting UI exposes no adjustable cohort filters.

## Operational file boundaries

OpenSpout reads and writes bounded XLSX data. Master and mapping imports preview before writes and revalidate in their authorized transaction. PDF and XLSX reports use queued export records whose permissions are checked at request, generation and download. The credential-letter path stays separate from the report queue. The noncredential reviewer roster is restricted to actors authorized to administer recipients, and contains account metadata and assignment counts only, never responses, scores or passwords.

## Release verification

Each autosave increments the assignment revision and clears the review marker. Final submission requires the currently reviewed revision. Regression tests exercise the native administration actions and two independent SQLite processes submitting the same assignment. The test bootstrap refuses databases outside the disposable test configuration.

When review finds missing required answers, save the draft under the existing assignment lock if every supplied answer passes draft validation. Advance the revision and clear the review marker in the same transaction. Return the validation errors after the transaction commits. Reload answers from the encrypted draft and keep answer values out of session flash data.

Reviewer HTML validation uses named routes for the login, assignment, and review pages and flashes only errors. JSON validation uses Laravel's 422 response. With `no-referrer`, Laravel's previous URL can come from the last session-backed GET, including an image. Public logo and favicon GETs skip session startup and its dependent error sharing and XSRF cookie handling so image requests cannot replace the previous page or consume flashed errors.


## Instrument builder workspace

Use a dedicated resource page with contextual native Filament actions. Store incomplete working trees and an optimistic revision in a separate builder draft table, not in the valid version definition. The official definition is changed only on completion, inside a transaction with the same version-first lock ordering used by period scheduling. Scheduling rejects a referenced version with an open edit draft. Existing valid definitions and checksums remain unchanged until an authorized completion. Existing groups without builder metadata use manual mode; new groups use automatic basis-point distribution. Builder metadata remains outside the scored definition. New version numbers are assigned only when finishing. An edit draft is shared by authorized configuration operators, whereas an unpublished new-version draft belongs to its creator. XLSX import only populates an empty new-version draft after preview and confirmation; it cannot overwrite an existing version.


During integration review, version allocation and draft-existence checks use locking reads after acquiring the parent row lock, avoiding stale consistent-read snapshots on MariaDB. Duplicating a completed version copies its builder-mode metadata in the same transaction without changing its scored definition.

## Reviewer username prefix

The global reviewer username prefix is configured by Super Administrators (1–7 ASCII alphanumeric characters, default RV). Each issuance uses one prefix snapshot and eight CSPRNG characters; credential reset never renames an account. Login validates the full compatible format independently of the current prefix. Settings audit records the old and new prefix. The additive migration retains existing usernames; rollback is blocked if a non-RV prefix or account exists.

## Optional organization branding

New installations use the application name with no organization name. The existing non-null string field stores an empty string for unconfigured branding; portal subtitles omit it and document headings fall back to the application name. Existing persisted branding is not reset automatically because the old default is indistinguishable from a deliberately configured organization. Administrators can clear or replace branding in Settings without altering historical records or reviewer credentials.


## DYN-01 — Reviewer relationship and assignment quota

Store optional relationship/default target/maximum in category master, copy to template or participant override, and freeze alongside existing scoring configuration at scheduling. Null means unrestricted non-self mapping as before; never infer restrictions from category names or mutate in-flight data. Same-unit, same-position and hierarchy options use frozen participant structure; a direct supervisor outside scope may be selected only when cross-unit is allowed and the supervisor identity is frozen on the assessed participant. Target is advisory, minimum continues to govern scoring, maximum counts all assignments including completed and revoked accounts until an unsubmitted assignment is cancelled. Existing period-level locking serializes confirmation and correction; identical pairs are idempotent. Only active System Administrators may use an explicitly allowed relationship exception with a nonempty reason, audited without answers. The exception cannot bypass self rules, maximum, credential/state checks or duplicate constraints. Both mapping and XLSX routes share this domain validation. New relationship policies are part of the existing comparability key. Rollback to a binary that does not enforce configured policies is unsafe; the additive migration refuses data-bearing downgrade.

## DYN-02 — Administration role and unit scope

Retain the four immutable legacy roles and introduce optional named roles with explicit catalog permissions (no system/audit delegation). Result processing, publication approval, viewing and report export have independent grants; legacy role grants remain equivalent. This is permission separation, not a mandatory two-person approval (DYN-03). Scope belongs to each administrative user: null means entire organization, or an assigned unit with optional descendants using the current organizational hierarchy, including historical/inactive units. Participant access matches the immutable period employee unit, never the employee's current unit. Scoped users may only monitor/read readiness, view published results and export authorized scoped reports; organization-wide master/operations, credential management, publication, development and settings are denied even if granted in the role. Scope limits the period choices, labels, counts, tables, charts, history and report records. Existing aggregate privacy suppression stays unchanged. Export parameters capture the exact allowed unit IDs on the server; request, worker and download enforce current permissions and identical scope, including hierarchy changes. Legacy global files remain usable only by globally authorized actors. Audit role/assignment changes. Restrict hard deletion of units referenced by user scopes; deactivate custom roles instead of deleting. The additive migration refuses rollback after scope or custom role configuration.

### DYN-03 — Kebijakan persetujuan publikasi per periode

New periods (including duplicates) default to maker-checker. Existing periods are backfilled to direct approval without inventing a historical processor identity. Only the system administrator can switch a draft to direct approval (audited); scheduling locks the mode until a permitted return to draft. The existing global publication grant is required for review; maker-checker also prohibits the original processor and most recent resubmitter from publication, including system administrators. The processor identity and time are captured atomically with finalization. An eligible checker can return a finalized period for clarification with a mandatory reason; an authorized processor can resubmit a clarification, never recalculate or alter an immutable snapshot. Substantive scoring corrections require a new period. The existing finalized status, earliest publication date, aggregate privacy and audit log remain authoritative. No new approval module or notification service.

### DYN-04 — Result Interpretation Policy

Interpretation is optional configuration on the existing draft period, using existing configuration permissions and audit. New and legacy periods without a policy retain neutral 0–100 scores, no automatic label/target, existing self-vs-overall gap and unit minimum three. Named bands have unique inclusive lower bounds from 0, spanning the full range (up to 100); the optional target is inclusive and not an employment decision. Values are frozen by the existing draft-only period lifecycle and copied when duplicating a period for review. Reports derive labels, target and self comparison from immutable released scores and the immutable period policy, without changing score, result statuses, snapshot checksum or numerical history comparability. The non-self comparator uses the configured positive category weights renormalized, only when the overall score, self and all positive non-self scores have been released. It never reads responses; unavailable scores are not zero. The gap may be disabled. Organizational recap minimum can only be increased above the existing privacy floor of three; all scores must still be valid and comparable, and frozen unit/access scope remains unchanged. Individual UI/PDF/XLSX share interpretation; aggregate-period spreadsheet columns and recap status counts remain backwards compatible. No new score filtering or ranking. Additive migration keeps old rows null, and refuses rollback once a policy is stored.

### DYN-05 — Development and administrative master data

The four previously fixed option lists (development activities, period changes,
assignment corrections, reviewer access changes) are configured in existing
Pengaturan Aplikasi by Administrator Sistem. Defaults reproduce the legacy codes
and labels; each list requires at least one unique code and label. Subsequent
operations validate the currently configured group on the server. Audit events
retain both the selected code and label; older events retain their original code.
Renaming or removing an option does not change previous audit records.

Development plans remain manually managed for published/archived participants.
Activity labels are captured from the catalogue at save; existing plans retain
the historical label for types already used, including retired choices, without
allowing additional retired-type activities. A plan may nominate an active
employee as coordinator (optional, from existing employee master); the saved
name is retained until the owner changes. This field grants no access or role,
and the existing employee deletion guard protects its reference. No changes to
status transitions, scoring, anonymity, publication, assignment guards or
free-text clarification/exception reasons. See AdministrativeMasterDataTest
for settings, validation, operational audit and plan compatibility coverage.

### REV-05 — Accessible validation recovery

The shared portal error summary keeps its existing alert semantics and gains
a stable ID. Failed reviewer/employee login, password setup and employee
acknowledgement fields reference that error when applicable. Existing
field guidance remains associated; passwords are never re-populated. The
employee receipt and clarification choices survive a failed validation retry
using explicitly allowlisted flashed boolean input scoped to the same result; there is no draft acknowledgement or new store
and no confirmation is saved until the existing service accepts the request.
Response text and credentials are never flashed by this redirect. No changes to policy, authorization,
anonymity, scoring, or status transitions. Extend the existing browser suite,
rather than introduce another QA framework. See [Release acceptance](RELEASE_ACCEPTANCE.md)
for coverage boundaries and separately owned operational gates.
