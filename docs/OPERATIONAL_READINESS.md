# Operational readiness: A and B

Both active SDM and Super Administrator users have the same operational permissions; module gates apply to both. Existing requester-specific report downloads are not broadened.

## A - Credential management

Daftar Akun Penilai displays credential availability (not plaintext), a status filter, internal recipient search, and a direct Kredensial action. Confirm the request to view/copy one account's password or reprint PDF/XLSX for up to 100 accounts in the same period. Missing legacy passwords are identified; they are not silently rotated. Existing print bookmarks redirect to the confirmed workflow. Restore revoked accounts only by issuing a new password; extend active/expired unrevoked access without rotating the password. Both operations support same-period batches and require a reason. No plaintext is sent through Livewire or recorded in logs; the credential view is no-store, masked by default and audited.

## B - Operational corrections

Kelola Penugasan is available even when monitoring is disabled. Replace or cancel unsubmitted assignments under the period/reviewer/assignment locks, with an expected revision and reason. The old ID is removed and any draft discarded without reading it. A replacement gets a new ID and uses the frozen category/instrument rules. A failed correction rolls back atomically. Completed submissions and published results remain immutable; the application intentionally cannot link a final response to a specific reviewer.

Kembalikan ke Draf permits a scheduled/open period before any existing draft, completed response or aggregate result. The explicit confirmation removes untouched pending mappings and frozen participant snapshots, keeps reviewer accounts, encrypted credential copies (subject to retention), mutable participant plans and frozen instrument versions. Reconfigure, reschedule, and remap. Draft periods reject reviewer sessions and submissions.

Internal recipient search only; external recipient names remain encrypted. These changes introduce no new database migration.


## C - Internal bulk issuance (first slice)

From Penerbitan Akun & Surat or the role workspace, choose Penerbitan Akun Internal Massal. Select active recipients from frozen participants, a unit, a position or selected employees. Preview up to 100 new recipients, excluding all existing internal accounts in that period (including revoked or expired accounts). Confirm and download confidential PDF/XLSX. Each transaction revalidates the period, recipient activity, uniqueness and request ID; stale selections fail without rotating existing accounts. Preview again for the next batch. Issuance creates accounts only; existing mapping tools remain available.

## D - Assignment readiness (first slice)

Kesiapan Penugasan compares each positive-weight frozen category's minimum with completed submissions plus unfinished assignments whose accounts are currently usable in a scheduled/open period. An expired/revoked account cannot add to potential completion; a submitted assignment still counts. Distinguish missing active assignments, sufficient assignments awaiting submission, and minimum submitted. These are planning counts, not a guarantee of valid scored responses or a publication gate. SDM and Super Admin can open a preselected mapping action. Monitors can read the counts but cannot map or see credential identities. No response bodies are queried.

## E - Role workspace and reviewer portal (first slice)

The dashboard selects an active operational period by default, or a published period for result-only analysts. Change the workspace period to scope readiness, monitoring and linked actions. All actions respect existing permissions and module gates; analyst statistics use only published results. The selection is local to the workspace and linked pages, not a global session preference. The reviewer portal supports search/status filters, draft-first next assignment, continued progress totals after filtering, next-assignment navigation after submission, and the actual earlier of account expiry and period deadline across dashboard/form/review.

## Simplified follow-up

- Duplikasi Periode uses only a new name and dates. Copy active scope, current default policy reference, active instrument rules and eligible participant overrides to a new draft. Report skipped inactive/out-of-scope entries. Recheck current master data and templates; never copy frozen snapshots, old publication dates, accounts, assignments or answers.
- Penilaian diri otomatis in existing Mapping Penilai selects each participant's own active internal account and frozen self instrument. Preview and confirm, skip existing pairs, report missing accounts/instruments, up to 1,000 new pairs per batch. No new hierarchy rules or automatic issuance. Internal account choices show name and employee number alongside username only for authorized operators.
- Buat Ulang in Ekspor dan Unduhan creates a fresh owner-only export from a failed or expired report. Oversized PDF switches to XLSX. It does not restart a running job, change old files or bypass current permissions.
- Closed periods distinguish incomplete minimum submission from insufficient active assignments. Dashboard links scope account lists and published reports by the existing period filter. Compact, named actions replace repeated large cards and duplicate monitoring widgets; detailed counts and charts remain on Monitoring Pengisian. Self mapping distinguishes missing accounts from inactive accounts, with a direct corrective link for each.

- The existing publication confirmation includes counts of finalized results by overall validity status and scheduled publication time. It reads snapshot status only for publication operators; it does not recalculate scoring or disclose unpublished individual scores. Invalid/missing/suppressed results stay without scores. Existing publication rules still apply.
- The existing export form preselects the authorized document type and period from the workspace. Pending exports older than 15 minutes show a delay warning to their owner, not a failure claim. The System Administrator workspace warns only when queued exports or overdue period transitions indicate a possible worker/scheduler delay (15 and 5 minutes respectively). These are observation-based indicators, not a service heartbeat. No automatic retries or restarts.

Operational screens now default to a currently open period ahead of a scheduled one. Explicit valid period links take precedence, invalid issuance links never silently switch targets, and changing the mapping period clears dependent selections and preview. Existing monitoring filter resets remain in place.

Defer optional ZIP distribution, reminders, full health instrumentation and advanced analytics until there is an operational need. Prefer no new menu, role, config or data model. No new migration.


## Usability refinement

The existing participant configuration screen and scheduling confirmation show a four-step read-only readiness checklist. It uses the same domain validation as scheduling, stops at the first blocker, and never freezes an instrument or creates a participant snapshot. Scheduling still revalidates inside its transaction. Contextual help explains template defaults, participant overrides, weight, valid response minimums and instrument fallback.

Published individual results and period analytics now include a compact interpretation summary and contextual PDF export links. The individual and period/aggregate PDF exports reuse the same summary without changing the XLSX schema or score engine. Relative highest/lowest dimensions are not performance grades; no low-scoring dimension is singled out when scores tie. Missing or suppressed scores are not zero, and completeness is not attainment. No new role, setting, menu, migration, or privacy slice.


## Focused operator refinements

The existing confirmed batch reprint supports a ZIP of individual PDF letters for 2–25 accounts from the same period when all credentials are available and active. Filenames contain recipient names and usernames plus unique IDs for local distribution. The archive is sensitive, unencrypted, generated in memory (32 MiB aggregate PDF limit), not retained by the app, and must not be shared wholesale. No password rotation or message sending occurs. Larger sets use smaller selected batches, or the existing combined PDF/XLSX. The existing Excel format and individual reprint remain unchanged.

Monitoring now links authorized operators to the existing reviewer account list filtered by the chosen active period and unfinished assignments. One row per reviewer shows total and unfinished counts, recipient where authorized, and access status. Monitor-only users retain the pseudonymous monitoring view. No automatic reminder or identity disclosure is added.

The individual summary emphasizes the aggregate score, moves existing charts directly below the summary, and groups indicators by frozen dimension code without recalculating scores or changing privacy rules.


## Contextual field guidance

Application-defined administration fields, nested builder fields, action forms, and table filters use native Filament short helper text and an information-icon tooltip. The explanations distinguish master defaults, per-participant overrides, frozen snapshots, operational actions, and read-only filters. Keep these explanations alongside their actual field definitions and review them whenever domain rules change. Existing dynamic validation hints and privacy warnings remain authoritative.

Custom forms use the shared field-guidance Blade component: a visible short hint and a hover title / keyboard- and touch-expandable detail. Reviewer question guidance is based on the rendered answer type and permitted choices, not hidden weights, reverse-scoring rules or raw option scores. Guidance has no effect on validation, authorization, scoring, database schema or workflow transitions.

## Native Filament consolidation

The administration workspace uses the official Dashboard page, page-local native filters, Stat schema components, and native actions. Existing query-string period links remain supported; dashboard filters are not persisted in a shared session. Read-only summaries and confirmation dialogs use native infolist entries, sections and callouts. Their data sources, access rules and frozen snapshots are unchanged.

Individual and mass reviewer issuance use native form schemas and searchable inputs. A validated form dispatches only the non-credential request parameters to a normal CSRF-protected HTTP POST at the existing credential endpoint. No generated password or confidential document enters Livewire state or download serialization. The controller continues to enforce authorization, validation, transactions, request idempotency and confidential response headers. The reviewer's standalone credential-view CSP and masking remain unchanged.

The instrument builder retains its specialist two-pane JSON tree and revision checks. Standard empty states, notices, collapsible help and actions use Filament; the actual reviewer simulation remains shared with the portal. This intentionally avoids replacing the existing editor with nested repeaters or introducing a second editor.


## REV-01 — Bounded synthetic capacity

The initial owner-approved synthetic profile is 500 assessed employees, four to six reviewer responses per person, 100 scored questions and ten administrators on one IP. This is a staging/UAT workload, not a throughput guarantee or production SLA.

- **G-01:** Native Filament counted successful administrator sign-ins toward a five-request IP budget. On the baseline, five of ten valid accounts succeeded and five were throttled in one minute. The targeted login change preserves the native credential/session flow and limits failed credential checks, per-account requests and total IP requests independently. Genuine browser sign-ins and negative-path tests exercise these limits. The approved profile does not imply unlimited valid logins or protection against a distributed attack.
- **G-04:** The existing synchronous atomic finalization is retained unless representative measurements demonstrate otherwise. The synthetic regression seeds 500 frozen participants, two privacy-gated categories, 3,000 encrypted responses and 300,000 numeric answers, verifies all 500 scores, maker-checker publication, aggregate XLSX generation and rollback of earlier snapshots on a mismatched instrument. Existing mapping/submission and queue-worker tests cover those entry points separately. The same fixture checks 36 distinct employee login/logout requests from one IP; existing reviewer QA covers 36 distinct reviewer sessions.
- The volume test prints actual elapsed finalization and XLSX time, size and PHP peak allocated memory for the test runner. No machine-dependent hard time assertion or new paid service is introduced. VM02 SQLite observations: baseline finalization 1.873 s / XLSX 0.133 s; candidate finalization 1.967 s / XLSX 0.125 s, 83 MiB PHP peak (fixture included). These timings are service-level samples, not browser p95, production concurrency, or SLA. The existing MariaDB CI job runs the same regression. Longer peak, real bcrypt cost, representative host/reverse-proxy latency, and deployment/restore acceptance remain UAT responsibilities.
