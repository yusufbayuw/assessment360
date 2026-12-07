# Privacy model

Assessment360 provides operational pseudonymity. The privacy guarantee concerns supported application interfaces. A person with privileged database, application host, cryptographic key, or backup access can bypass those interfaces and may correlate records.

## Surfaces

- Authorized Super Administrators and HR see recipient mapping for account issuance and follow-up. Credentials and recipient metadata use separate tables. Neither role has a supported administrative interface for retrieving individual submitted responses. Credential rotation and recipient access require trusted operators; never use reset credentials to impersonate reviewers.
- Completion monitoring shows pseudonymous assignments and progress. It reads the tracking table and uses the same data for monitoring exports.
- A reviewer sees only their own active assignments and drafts. Submission removes the draft and keeps the encrypted response in the fixed employee/category/version cohort. The response row contains neither an assignment key nor a reviewer key or ordinary timestamp.
- Administrative result views, charts, and exports use the published snapshots. They offer no inspection of an individual response or reviewer score. Free text is encrypted and omitted from dashboards, exports, and administrative reports.
- A self-assessment is explicitly attributable. A single supervisor response remains suppressed. Publish with clear language about these differences.

## Suppression and release

Each non-self category needs at least three distinct eligible reviewers. Policy may raise that minimum. A completed assignment contributes only once, and a reviewer can score a participant under one category. For external batches, HR must give each account to a distinct person. The service cannot verify that externally distributed credentials reached distinct people.

All metrics within a released category use the same set of complete scored submissions. An unavailable weighted category suppresses the overall numeric score and self gap. Unit recaps summarize only already-released and comparable individual scores from frozen units with three or more eligible employees. If any participant score in that unit is unavailable, its numeric recap is suppressed.

The application releases one snapshot per participant and period. It exposes no arbitrary score filters, threshold changes after opening, or alternate slices of the same scores. Period recaps show counts of result statuses. Historical comparisons require the same frozen comparability checksum.

## Residual risks

Database logs, transaction order, backup differences, and timing across small cohorts can enable linkage. Collusion or an assessor disclosing their own answers can also make a cohort easier to interpret. Restrict and audit database, storage, backup, scheduler, and application key access. Keep backups encrypted and segregated. Have HR review participation and the risk of overlapping cohorts before approving publication.
