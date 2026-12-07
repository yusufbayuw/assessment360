# Privacy model

Assessment360 provides operational pseudonymity. The privacy guarantee concerns supported application interfaces. A person with privileged database, application host, cryptographic key, or backup access can bypass those interfaces and may correlate records.

## Surfaces

- Authorized Super Administrators and HR see recipient mapping for account issuance and follow-up. Credentials and recipient metadata use separate tables. Neither role has a supported administrative interface for retrieving individual submitted responses. Credential rotation, recoverable encrypted credential copies and recipient access require trusted operators. Authorized SDM and Super Administrators can reprint existing active passwords; they must never use credentials to impersonate reviewers or inspect their drafts. This expands the trust placed in those roles and does not guarantee anonymity from a malicious credential administrator.
- Completion monitoring shows pseudonymous assignments and progress. It reads the tracking table and uses the same data for monitoring exports.
- A reviewer sees only their own active assignments and drafts. Submission removes the draft and keeps the encrypted response in the fixed employee/category/version cohort. The response row contains neither an assignment key nor a reviewer key or ordinary timestamp.
- Administrative result views, charts, and exports use the published snapshots. They offer no inspection of an individual response or reviewer score. Free text is encrypted and omitted from dashboards, exports, and administrative reports.
- Self-assessment is explicitly attributable and may carry weight. A non-self category may be explicitly nonanonymous and release a single score if its response minimum is met. Such a score can disclose the individual assessment; label it clearly before submission and in published results, charts and exports. No new reviewer-to-answer lookup or raw-answer export is provided.

## Suppression and release

Anonymous categories default to a threshold of three distinct eligible reviewers. A policy may explicitly select a threshold from 2 to 1000; a threshold of two substantially increases inference risk and is warned about in configuration and the portal. Nonanonymous categories may use a minimum of one. The effective threshold is the greater of minimum responses and anonymity threshold; both submitted and complete scored responses must meet it. Self-assessment is always nonanonymous with minimum one. All category weights, including self, sum to 100%. A completed assignment contributes only once, and a reviewer can score a participant under one category. For external batches, HR must give each account to a distinct person. The service cannot verify that externally distributed credentials reached distinct people.

All metrics within a released category use the same set of complete scored submissions. An unavailable weighted category suppresses the overall numeric score and self gap. Unit recaps summarize only already-released and comparable individual scores from frozen units with three or more eligible employees. If any participant score in that unit is unavailable, its numeric recap is suppressed.

Master category defaults are copied when a category is selected; stored template and participant overrides do not inherit later edits. Legacy snapshots retain the original three-reviewer floor and self weight zero. The application releases one snapshot per participant and period. It exposes no arbitrary score filters, threshold changes after opening, or alternate slices of the same scores. Period recaps show counts of result statuses. Historical comparisons require the same frozen comparability checksum.

## Residual risks

Database logs, transaction order, backup differences, and timing across small cohorts can enable linkage. Collusion or an assessor disclosing their own answers can also make a cohort easier to interpret. Restrict and audit database, storage, backup, scheduler, and application key access. Keep backups encrypted and segregated. Have HR review participation and the risk of overlapping cohorts before approving publication.
