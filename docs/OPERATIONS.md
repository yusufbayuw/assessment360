# Operations

## Routine work

- Provision one account per actual reviewer. Deliver credentials only through confidential issuance, reset, confirmed view/copy or panel PDF/XLSX reprint. Treat downloaded credentials as sensitive documents and distribute only to the intended recipient. Preserve the application key securely; never regenerate it on an existing installation. Schedule retention hourly; if an expired copy was purged, a reopened account needs reset before reprinting its password.
- Use monitoring to follow up before a deadline. View and update only the mappings needed for the assignment. A revoked account cannot start a new session or change its answers.
- Use imports to preview and confirm data. Templates come from Impor Excel. The service reads the first sheet with a header row, accepts at most 1,000 data rows and 5 MB compressed, and rejects formula-like input that the reader identifies as a formula. For identifiers with leading zeros, use text cells.
- Request exports in Ekspor dan Unduhan. They are queued and visible only to the requester while access and retention permit. Use XLSX for reports beyond 1,500 rows. PDF files from credential issuance use a separate in-memory download and are not listed with queued reports.
- Schedule checks run every minute. The retention job runs hourly and deletes expired report files and aged drafts from finalized, published, or archived periods using organization settings. Plan retention of archived response ciphertext and audit data with the organization’s records policy.

## Failures

Inspect the scheduler and worker logs for repeated errors. For a late scheduler, run `php artisan schedule:run` from the correct environment. The application checks deadlines while scheduler recovery is pending.

Review queue status and use `php artisan queue:failed` when an export fails. Retry a transient job with an authorized operator once the underlying issue is resolved, or request a replacement export. Permission failures require a current authorized operator. Failed large PDFs can be regenerated as XLSX.

A password reset and access restoration invalidate older credentials and sessions. Extend access from the account action or a same-period batch. If the encrypted copy is missing, an extension preserves the existing password; reset once if it needs to be retrieved. Filter Kredensial by Perlu reset to locate legacy accounts. Internal recipients are searchable by name or employee number; encrypted external names are not searchable.

Use Kelola Penugasan to replace or cancel a pending/draft mapping. The explicit confirmation discards only the unsubmitted draft, and concurrent edits or submission reject a stale correction. A submitted response is deliberately not correctable through a reviewer-linked action. Published snapshots have no in-place edit or republish operation. Use the non-destructive hold/restore/replacement workflow, review-only retention and employee follow-up described in the [Governance SOP](GOVERNANCE_SOP.md). A scheduled/open period with no draft/response/result can be returned to draft after explicit confirmation; this discards untouched mappings, not accounts, and requires remapping. Do not change frozen instruments in place.

## Backups and restore

Back up the database, private branding and employee uploads, and relevant release configuration. Generated reports can be regenerated after recovery when their source inputs remain available. Encrypt backups and separate key material from the backup data. Record which application key and previous keys can decrypt the restored rows.

Restore into a disposable isolated database first. Verify migrations, published checksums, account and assignment counts, queue cleanup, scheduler behavior and decryption using test recovery data. Keep that environment off public networks and disable outgoing communications. Define retention, recovery time and recovery point with the deployment owner before production acceptance.
