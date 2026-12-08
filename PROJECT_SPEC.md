
Build a production-oriented application named Assessment360.

You are responsible for architecture, implementation, testing,
security, documentation, and operational readiness.

Do not stop at planning. Implement the application incrementally.

# 1. PROJECT IDENTITY

Repository: assessment360
Application: 360 Degree Employee Assessment System
Initial organization: Yayasan Taruna Bakti

Build a reusable white-label employee assessment system
for schools, universities, foundations, and organizations.

# 2. TECHNOLOGY STACK

- Laravel 13
- Filament 5 Native
- Livewire 4
- PHP 8.4 or compatible
- Tailwind CSS
- MySQL/MariaDB
- SQLite for automated testing
- Laravel Scheduler
- Laravel Queue
- Laravel Policies
- Filament Shield, only if compatible
- PHPUnit
- Laravel Pint

Verify actual environment and dependency compatibility
before installation.

Prefer stable, compatible dependencies.

If the workspace is empty, initialize the project.
If a Laravel project already exists, preserve it.

Use Indonesian language for the user interface.
Use English for source code and database naming.
Use Asia/Jakarta as the default display timezone.

Prefer Filament native components.
Avoid unnecessary third-party dependencies.
Use modular monolith architecture.

# 3. CORE BUSINESS REQUIREMENTS

Build an end-to-end 360-degree employee assessment system.

The main concept is Blind User Assessment.

HR generates random temporary reviewer accounts.
These accounts are distributed through confidential letters.

Reviewers may include:

- Atasan
- Rekan Sejawat
- Bawahan
- Siswa
- Orang Tua
- Penilaian Diri
- Pihak Eksternal
- Other configurable categories

One reviewer account can assess multiple employees.
One employee can be assessed by multiple reviewers.

Reviewer categories belong to individual assignments,
not permanently to reviewer accounts.

Employees being assessed do not necessarily
have application login accounts.

# 4. APPLICATION INTERFACES

Create separate interfaces:

A. Administration Panel: /admin

Use Filament native for HR and administrators.

B. Reviewer Portal: /

Create a simple mobile-friendly assessment portal.

Use separate authentication guards and providers.

Reviewer accounts must never access administrative resources.

# 5. ADMINISTRATIVE MODULES

Implement the following modules:

MASTER DATA
- Unit Organisasi
- Jabatan
- Pegawai
- Kategori Penilai

PERSIAPAN PENILAIAN
- Periode Penilaian
- Instrumen Penilaian
- Kebijakan Pembobotan

PELAKSANAAN
- Akun Penilai
- Mapping Penilai
- Surat Penugasan
- Monitoring Pengisian

HASIL DAN EVALUASI
- Pengolahan Hasil
- Analytics
- Laporan Penilaian
- Tindak Lanjut Pengembangan

SISTEM
- Pengguna
- Roles and Permissions
- Template Dokumen
- Audit Log
- Pengaturan Aplikasi

All modules must have proper server-side authorization.

# 6. MASTER DATA

Organizational units:
- Code
- Name
- Parent unit
- Unit type
- Active status

Positions:
- Code
- Name
- Category
- Level
- Active status

Employees:
- Employee number
- Full name
- Organizational unit
- Position
- Direct supervisor
- Employment status
- Optional photograph
- Active status

Support Excel import and export, preview, validation,
search, sorting, filters, and bulk actions.

Preserve historical assessment records when
master data changes.

# 7. DYNAMIC ASSESSMENT INSTRUMENTS

Create a dynamic instrument builder.

Hierarchy:

Instrument Template
  Instrument Version
    Dimension
      Indicator
        Question

Support question types:

- Likert scale
- Numeric rating
- Single choice
- Multiple choice
- Short text
- Long text
- Yes/No

Question configuration:

- Label
- Description
- Help text
- Required status
- Answer options
- Score
- Weight
- Display order
- Not applicable option
- Active status

Support instrument duplication, preview, versioning,
and assignment by position and reviewer category.

Never hardcode questions or scoring weights.

Freeze instrument versions when a period becomes active.

# 8. ASSESSMENT PERIODS

Each period supports:

- Name
- Description
- Year
- Start datetime
- End datetime
- Participating units
- Participating employees
- Instruments
- Reviewer categories
- Scoring policies
- Minimum response requirements
- Publication settings

Lifecycle:

DRAFT
SCHEDULED
OPEN
CLOSED
PROCESSING
FINALIZED
PUBLISHED
ARCHIVED

Implement validated state transitions.

Automatically open and close periods using Laravel Scheduler.

Also enforce time restrictions during every
relevant server-side request.

Support authorized extensions and reopening with audit logs.

# 9. BLIND REVIEWER ACCOUNTS

Create a separate ReviewerAccount model.

Generate cryptographically secure random usernames
and random passwords.

Example username:

RV-7K9M4X2P

Super Administrators may configure a global username prefix of 1–7 ASCII letters or digits. The default is RV. Normalize to uppercase; retain eight cryptographically random characters. A prefix change applies only to new issuance and is audited. Existing usernames remain unchanged and valid for login and resets.

Never derive usernames from employee names,
employee numbers, or sequential database identifiers.

Reviewer accounts must be temporary and period-specific.

Support:

- Individual account generation
- Bulk account generation
- Password reset
- Account expiration
- Revocation
- Session invalidation
- Assignment letter generation

Store passwords using secure hashing.

Never persist plaintext passwords.

Display generated passwords during issuance, reset, and an explicitly confirmed confidential reprint by an authorized recipient administrator. A separate authenticated-encrypted copy is bound to account ID, credential version and authentication hash. Never decrypt during ordinary page rendering.

Never expose passwords through logs, audit records,
ordinary exports, or debugging tools.

No public reviewer registration.

One account represents one actual reviewer.

# 10. REVIEWER RECIPIENT MAPPING

Separate identity mapping from authentication credentials.

Support three recipient types:

- Internal employee
- External named recipient
- External unidentified recipient

External reviewers must not require employee records.

Allow HR to generate external reviewer accounts
in batches without collecting unnecessary personal data.

Only authorized Super Administrators and HR personnel may access recipient mappings, issue or reset credentials, and manage assignment letters. Analyst and monitor roles cannot access these operations. No administrative role gains access to individual submitted responses.

# 11. ASSESSMENT ASSIGNMENTS

Implement many-to-many relationships between
reviewer accounts and employees being assessed.

Each assignment contains:

- Assessment period
- Reviewer account
- Employee being assessed
- Reviewer category
- Frozen instrument version
- Completion status

Example:

Reviewer RV-7K9M4X2P:
- Assess Diaz as supervisor
- Assess Puji as peer
- Assess Employee C as supervisor

Support mapping from both directions:

A. Select employee and assign multiple reviewers.
B. Select reviewer and assign multiple employees.
C. Generate reviewers for selected employees.
D. Import assignments from Excel.
E. Bulk mapping by organizational unit.
F. Mapping based on organizational hierarchy.
G. Generate external reviewer accounts in batches.

Provide mapping preview before confirmation.

Prevent duplicate assignments.

Make bulk operations transactional and idempotent.

Prevent unintended self-assessment.

Prioritize operational simplicity for HR.

# 12. DYNAMIC DOCUMENT GENERATOR

Create configurable document templates.

Generate confidential assignment letters in PDF.

Include:

- Organization letterhead
- Document number
- Recipient
- Reviewer username
- Initial password
- Application URL
- Assessment period
- Submission deadline
- Optional list of assessed employees (default hidden; portal is authoritative)
- Instructions
- Confidentiality notice
- Signature block

Support configurable document placeholders.

Generate password-containing documents during issuance, explicit reset or confirmed confidential reprint of a usable account in a scheduled or open period.

Never persist plaintext passwords or permanently
store password-containing documents.

Securely stream confidential documents.

Legacy GET reprint links redirect to the confirmed CSRF-protected POST workflow. Authorized operators can view/copy masked credentials or download PDF/XLSX, with disclosure audited per account. Legacy hash-only accounts require reset to enable credential reprinting. Revocation deletes the encrypted copy and retention purges expired copies.

# 13. REVIEWER PORTAL

After login, reviewers see:

- Assessment period
- Deadline
- List of assigned employees
- Reviewer category per assignment
- Completion progress
- Assessment instructions

Assignment statuses:

- Belum Diisi
- Draft
- Selesai

Reviewer workflow:

1. Login using random credentials.
2. Select assigned employee.
3. Complete dynamic assessment form.
4. Automatically save draft.
5. Resume incomplete assessment.
6. Review answers.
7. Confirm final submission.
8. Receive submission confirmation.

Implement server-side autosave.

Do not store sensitive answers in localStorage.

Enforce assignment authorization.

Reject submissions outside permitted periods.

Prevent duplicate submissions.

Lock submitted answers.

Use database transactions and concurrency protection.

# 14. PRIVACY ARCHITECTURE

Privacy is a mandatory architectural requirement.

Implement operational pseudonymity.
Do not claim absolute anonymity.

Separate:

- Reviewer identity
- Authentication credentials
- Assignment and completion tracking
- Individual responses
- Aggregated assessment results

HR can monitor who has completed assessments.

HR must not see raw individual anonymous answers or a reviewer-to-answer lookup. A configured minimum of one can release a category score derived from one reviewer, with a clear warning.

No administrative role, including Super Administrator,
should receive a reviewer-to-answer lookup interface.

Do not implement reviewer impersonation.

Do not export individual anonymous responses.

Use configurable minimum response thresholds.

Default minimum is three distinct valid reviewers. A single configurable minimum (1–1000) determines score release for both anonymous and nonanonymous categories. Anonymous mode conceals identities in results, not the possibility of inference. A minimum of one is allowed with an explicit warning that the resulting score may be the score of a single reviewer; a minimum of two also increases inference risk. Defaults can be overridden in templates and participant plans and are frozen at scheduling. Self-assessment is attributable, with minimum one and configurable weight. All weights sum to 100%.

Suppress results below the configured minimum. Preserve the greater of the legacy minimum and threshold when interpreting or editing old configurations; never rewrite frozen snapshots or published results. Retain the prior implicit three-reviewer floor for old policies without explicit anonymity settings.

Do not provide reviewer-to-answer lookup, raw-response exports, or misleading assurances of anonymity in small groups. Prevent avoidable identity inference through filters and overlapping reports.

Protect sensitive free-text responses.

Apply confidentiality rules consistently to
dashboards, reports, exports, and APIs.

Document residual database administrator
and backup-access privacy risks.

# 15. SCORING ENGINE

Build a dedicated assessment scoring domain service.

Support:

- Question weights
- Indicator weights
- Dimension weights
- Reviewer category weights
- Configurable rating scales
- Normalized scores
- Reverse scoring
- Not applicable answers
- Missing response policies
- Minimum response thresholds

Not applicable answers must not become zero scores.

Do not silently redistribute missing category weights.

Validate all applicable weight totals.

Scoring must be deterministic, versioned,
auditable, and reproducible.

Create immutable published aggregate result snapshots.

Never silently overwrite published results.

# 16. MONITORING

Create Filament native widgets.

Show:

- Total participating employees
- Total reviewer accounts
- Total assignments
- Completed assignments
- Incomplete assignments
- Completion percentage
- Completion by unit
- Completion by reviewer category
- Remaining assessment time
- Insufficient response counts

Allow authorized HR personnel to follow up
incomplete assignments without exposing answers.

Support completion monitoring exports.

# 17. RESULTS AND ANALYTICS

Implement:

- Individual aggregate assessment reports
- Overall scores
- Dimension scores
- Indicator scores
- Reviewer category comparison
- Radar charts
- Bar charts
- Self-assessment gap analysis
- Competency strengths
- Development priorities
- Historical comparisons
- Organizational unit summaries

Respect minimum response privacy requirements.

Only compare historical scores when comparable.

Distinguish missing, insufficient, suppressed,
not applicable, and valid results.

Require explicit approval before result publication.

# 18. REPORTING

Support authorized PDF and Excel exports.

Reports:

- Individual aggregate results
- Organizational unit recap
- Period recap
- Completion monitoring
- Assessment instrument
- Assignment administration
- Aggregate assessment results

Use private storage and authorized downloads.

Use queued processing for large exports.

Implement generated-file expiration and cleanup.

# 19. DEVELOPMENT FOLLOW-UP

Support:

- Individual development plans
- Training recommendations
- Follow-up activities
- Completion targets
- Follow-up status
- Historical development records

Do not automatically make salary, promotion,
disciplinary, or termination decisions.

# 20. WHITE-LABEL SETTINGS

Support configurable:

- Organization name
- Application name
- Logo
- Favicon
- Primary color
- Letterhead
- Organization address
- Assessment instructions
- Confidentiality notice
- Document numbering
- Signatory
- Locale
- Timezone
- Data retention
- Module toggles

Disabled modules must be inaccessible through
navigation, direct URLs, actions, and exports.

# 21. ENGINEERING AND SECURITY

Implement:

- Laravel Policies
- Role-based access control
- Separate authentication guards
- CSRF protection
- Login rate limiting
- Secure password hashing
- Session regeneration
- Secure cookies
- Server-side validation
- IDOR prevention
- Safe file uploads
- Private document storage
- Database constraints
- Appropriate indexes
- Transactional operations
- Concurrency protection
- Sensitive data redaction
- Audit logging

Never commit secrets, real employee information,
database dumps, or confidential documents.

Never send employee information or assessment
responses to external AI services.

# 22. TESTING

Create comprehensive automated tests for:

- Authentication guard separation
- Authorization
- Reviewer account generation
- Expiration and revocation
- Assignment isolation
- Duplicate prevention
- Bulk mapping
- Instrument versioning
- Assessment lifecycle
- Time restrictions
- Autosave
- Final submission
- Concurrent submission
- Answer immutability
- Weighted scoring
- Not applicable answers
- Missing categories
- Privacy thresholds
- Aggregate inference prevention
- Report authorization
- Export confidentiality
- Publication immutability
- Module toggles

Use synthetic data only.

Test SQLite and MySQL/MariaDB when an isolated
test database is available.

Never execute destructive migrations on
production or non-disposable databases.

# 23. DEMO DATA

Create development-only synthetic demo data.

Example organizational units:

- TK
- SD
- SMP
- SMA
- Universitas
- Kantor Yayasan

Include employees, positions, reviewers,
instruments, assignments, draft responses,
submitted assessments, and aggregate results.

Do not seed known passwords or synthetic
assessment responses into production.

# 24. DOCUMENTATION

Create and maintain:

AGENTS.md
PROJECT_SPEC.md
README.md
docs/ARCHITECTURE.md
docs/DATABASE.md
docs/PRIVACY_MODEL.md
docs/SECURITY.md
docs/SCORING_ENGINE.md
docs/ASSESSMENT_WORKFLOW.md
docs/TESTING.md
docs/DEPLOYMENT.md
docs/OPERATIONS.md
docs/IMPLEMENTATION_STATUS.md
docs/DECISIONS.md

Preserve these requirements in PROJECT_SPEC.md.

Create AGENTS.md as permanent engineering guidance
for future Codex sessions.

Document PHP extensions, web server configuration,
database configuration, scheduler, queue workers,
Supervisor/systemd, backup, restore, and deployment.

# 25. IMPLEMENTATION ROADMAP

Phase 0: Foundation
- Environment inspection
- Project initialization
- Dependency verification
- Architecture
- Testing baseline
- Documentation

Phase 1: Administrative Foundation
- Authentication
- Authorization
- Master data
- Application settings

Phase 2: Assessment Configuration
- Dynamic instrument builder
- Instrument versioning
- Assessment periods
- Scoring policies

Phase 3: Blind User
- Reviewer accounts
- Separate authentication
- Recipient mapping
- Assignment management
- Bulk generation
- Confidential letters

Phase 4: Assessment Execution
- Reviewer portal
- Dynamic assessment forms
- Draft autosave
- Final submission

Phase 5: Results
- Scoring engine
- Privacy suppression
- Monitoring
- Aggregate snapshots
- Analytics
- Publication

Phase 6: Operational Enhancements
- Advanced imports
- Reports
- Exports
- Development plans

Phase 7: Quality and Release
- Security audit
- Privacy audit
- Regression testing
- Performance testing
- Deployment documentation
- Operational acceptance

# 26. EXECUTION INSTRUCTIONS

Start by inspecting the current workspace.

Create PROJECT_SPEC.md and AGENTS.md.

Initialize the Laravel project if necessary.

Verify dependency compatibility.

Create a detailed implementation checklist.

Complete Phase 0 and Phase 1 first.

Then implement a working end-to-end vertical slice:

1. Create an employee.
2. Create an assessment instrument.
3. Create an assessment period.
4. Generate a random reviewer account.
5. Assign the reviewer to an employee.
6. Login through the reviewer portal.
7. Save draft answers.
8. Submit final answers.
9. Monitor completion without exposing answers.
10. Process privacy-safe aggregate results.

Continue through the remaining phases incrementally.

After every milestone:

- Run relevant automated tests.
- Run Laravel Pint.
- Verify migrations.
- Review authorization.
- Review privacy and security.
- Update implementation status.
- Record architectural decisions.
- Create a meaningful local Git commit.

Do not stop after generating documentation.

Do not introduce unnecessary complexity.

Do not push to a remote repository.
Do not deploy to production.
Do not modify unrelated projects.
Do not modify global system configuration.
Do not bypass sandbox or approval requirements.

Resolve verified defects before proceeding.

If blocked, document the blocker and continue
with safe independent work.

Do not claim tests passed unless actually executed.

Do not claim production readiness without evidence.

BEGIN IMPLEMENTATION NOW.
