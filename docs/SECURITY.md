# Security

Use HTTPS for both interfaces and configure trusted reverse proxies correctly. Run production without debug pages, request-body tracing, Telescope, or debugging toolbar collectors. Disable PHP exception argument capture. Keep web access confined to `public/`.

## Access control

- Filament uses the `web` guard and requires an active administrative role. The reviewer provider has its own session guard and has no registration or impersonation route.
- Laravel CSRF middleware protects session-authenticated writes. Login uses rate limits, generic credential errors, and regenerated sessions. Reviewer usernames use a configurable uppercase prefix and eight random characters; login accepts every valid historical prefix, not just the current setting. The database uniqueness constraint and rate limiting remain in place. Reviewer passwords are hashed, and a credential revision ends sessions on reset or revocation.
- Reviewer routes scope lookup to the authenticated account. Every draft and submission verifies the latest period, account and assignment under locks.
- The role matrix grants recipient administration to active Super Administrators and HR, per the revised administrative access requirement. Analysts and monitors cannot access recipient mapping or credential delivery. Report files remain scoped to their requester. Module flags and policy checks apply to live actions, direct routes, queued generation and downloads.

## Sensitive inputs and files

Encrypt drafts, response bodies, named external recipients, and session payloads. Do not add answer bodies or issued secrets to validation flashes, job payloads, audit entries, or logs. Audit events record the actor, event, subject reference and bounded operational context.

Confidential PDFs are rendered with remote resources, embedded PHP and embedded scripting disabled. Authentication uses one-way hashes. The separately stored credential copy is encrypted with the application key, bound to account ID, version and hash, and recovered only for authorized confirmed POST view or PDF/XLSX reprints of eligible accounts. Old GET print routes redirect to confirmation; no GET request, Livewire payload, ordinary roster export or audit context contains passwords. The credential access page uses no-store, no-referrer, frame denial and a nonce-scoped script; the secret is masked by default, and clipboard copying is explicit. The server audits disclosure, not the subsequent local clipboard action. Reset replaces the encrypted copy atomically; revocation deletes it and hourly retention removes expired/finalized copies. Legacy hash-only accounts require reset. Protect the application key and encrypted backups: anyone with the key and database can recover retained credentials. Credential access permits impersonation and must be restricted to trusted administrators. Serve sensitive responses with private no-store headers.

Master photographs and branding uploads accept bounded raster file types. Only the configured brand assets are exposed publicly. Excel imports use a compressed and expanded size limit, reject macros, external links and formulas, and validate on preview and again on confirmation. Keep the private filesystem outside the document root. Use storage encryption and restrictive access permissions.

Assignment and result modules do not provide a reviewer-to-response lookup. Review privileged database, backup access and cross-report inference before release. See [Privacy model](PRIVACY_MODEL.md).
