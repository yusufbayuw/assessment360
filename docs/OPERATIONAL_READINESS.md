# Operational readiness: A and B

Both active SDM and Super Administrator users have the same operational permissions; module gates apply to both. Existing requester-specific report downloads are not broadened.

## A - Credential management

Daftar Akun Penilai displays credential availability (not plaintext), a status filter, internal recipient search, and a direct Kredensial action. Confirm the request to view/copy one account's password or reprint PDF/XLSX for up to 100 accounts in the same period. Missing legacy passwords are identified; they are not silently rotated. Existing print bookmarks redirect to the confirmed workflow. Restore revoked accounts only by issuing a new password; extend active/expired unrevoked access without rotating the password. Both operations support same-period batches and require a reason. No plaintext is sent through Livewire or recorded in logs; the credential view is no-store, masked by default and audited.

## B - Operational corrections

Kelola Penugasan is available even when monitoring is disabled. Replace or cancel unsubmitted assignments under the period/reviewer/assignment locks, with an expected revision and reason. The old ID is removed and any draft discarded without reading it. A replacement gets a new ID and uses the frozen category/instrument rules. A failed correction rolls back atomically. Completed submissions and published results remain immutable; the application intentionally cannot link a final response to a specific reviewer.

Kembalikan ke Draf permits a scheduled/open period before any existing draft, completed response or aggregate result. The explicit confirmation removes untouched pending mappings and frozen participant snapshots, keeps reviewer accounts, encrypted credential copies (subject to retention), mutable participant plans and frozen instrument versions. Reconfigure, reschedule, and remap. Draft periods reject reviewer sessions and submissions.

Internal recipient search only; external recipient names remain encrypted. Stage C (bulk internal issuance/automatic mapping) and D (preflight adequacy and service health) are separate follow-ups. This change introduces no new database migration.
