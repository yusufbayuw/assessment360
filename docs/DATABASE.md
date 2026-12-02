# Database

Production uses MySQL or MariaDB with InnoDB and utf8mb4. Local and automated test setups can use SQLite. Migrations are the canonical schema.

| Table | Contents |
| --- | --- |
| `users` | Administrative principals, roles, status, and hashed credentials |
| `organizational_units`, `positions`, `employees`, `reviewer_categories` | Active and inactive master data with unique business keys |
| `application_settings`, `document_templates`, `audit_entries` | Organization branding and rules, letter templates, and redacted audit events |
| `instrument_templates`, `instrument_versions` | Template identity, sequence number, ordered instrument tree, and frozen checksum |
| `scoring_policies`, `assessment_periods` | Editable policy definition, frozen scoring configuration, UTC schedule, and publication metadata |
| `period_employees`, `period_instrument_rules` | Frozen employee labels and a position/category to version map |
| `reviewer_accounts`, `reviewer_recipients`, `reviewer_issuances` | Random login, separate identity mapping, reset revision, and issuance idempotency |
| `assessment_assignments` | Reviewer, participant, period, category, version, progress, and concurrency revision |
| `assessment_drafts` | Encrypted, assignment-keyed drafts |
| `assessment_responses` | Encrypted submissions with random UUIDs and employee/category/version keys |
| `aggregate_results` | One immutable scoring snapshot per participant and period |
| `report_exports`, `development_plans` | Private file metadata and manually maintained longitudinal development plans |

A reviewer can have multiple assignments, and a participant can have multiple reviewers. There is one assignment per reviewer and participant in a period. Composite foreign keys prevent cross-period assignment of accounts or participants. One internal employee may have only one reviewer account per period. External reviewers may have no identity record beyond an unidentified recipient type.

Unit, job title, employee number, supervisor, and display name are copied to period membership. Policy categories keep their names, codes, thresholds and weights when frozen. Updating master records keeps the historical references intact.

Result checksums use canonical JSON. Arrays representing display order retain that order, while object keys are sorted for hashing. Draft and response ciphertext depends on `APP_KEY`. Backups and restores need the corresponding key and previous keys after rotation.
