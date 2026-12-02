# Assessment360 engineering guidance

- Preserve the requirements in PROJECT_SPEC.md. Record implementation gaps in docs/IMPLEMENTATION_STATUS.md and design decisions in docs/DECISIONS.md.
- Keep the Laravel application a modular monolith. Use Indonesian UI and English identifiers. Store timestamps in UTC and present them in the configured display timezone.
- Run tests with a disposable database. Never run destructive migrations against a shared or production database. Use synthetic fixtures and keep real personnel data and secrets out of the repository.
- Use the web guard for Filament and the reviewer guard for the reviewer portal. Require server-side permission and module checks for reads, writes and downloads.
- Keep credentials, identity, assignment tracking, response bodies and published results in separate data structures. Never add administrative response lookup, reviewer impersonation, or plaintext credential storage.
- Keep publication immutable and suppress results that could identify a reviewer. Review all new report cuts for differencing.
- Run relevant tests, migrations on a disposable database, and Pint before each milestone commit. Keep commits local unless the user explicitly requests a push.
