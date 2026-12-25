# REV-05 — Final quality and release acceptance

Basis: Assessment360 PRD v1.0, G-09 (accessibility and persona acceptance)
and G-10 (current documentation and release controls). The release candidate
is the exact reviewed PR commit; this document is a checklist, not an approval
record. All technical acceptance uses disposable synthetic records only.

REV-05 was merged as PR #41. Main commit
`3aaee849af0fe4201ed298a1e0810127a2bf17aa` passed
[CI run 51686888767](https://github.com/yusufbayuw/assessment360/actions/runs/51686888767)
on 25 December 2026 (WIB), including SQLite, MariaDB, migrations, locked build,
Blade compilation, formatting and synthetic Chromium QA. This records the
REV-05 baseline, not acceptance of a later candidate or operational sign-off.
The four owner/operator gates below remain open.

## Technical acceptance

| Persona | Representative synthetic UAT | Evidence |
| --- | --- | --- |
| Administrator Sistem | Settings, white label, module impact, stale write recovery, roles | Browser instrument QA; settings/role feature tests |
| SDM / maker | Configure and freeze instrument/policies, map and issue, process, submit for approval, provision employee, resolve clarification | Browser instrument/scoring QA; workflow, governance and portal tests |
| Checker | Review with distinct identity, return/approve, hold/restore/replace while keeping original snapshots | Browser scoring QA; approval and governance feature tests |
| Analis | Released aggregate, individual report and permitted export, denied operational access | Browser instrument QA; privacy and export tests |
| Pemantau | Completion/readiness without unpermitted results or credential identity | Browser instrument QA; monitoring and access tests |
| Peran khusus, scoped | Own permitted unit result, denial of export and global routes | Browser instrument QA; scoped authorization tests |
| Penilai internal/eksternal | Issuance, login, draft, validation recovery, review and submit, access/deadline guards | Shared reviewer portal browser QA; assignment/credential tests for both recipient types |
| Pegawai dinilai | Separate account, password setup, own published result only, acknowledgement/clarification, SDM resolution | Browser instrument QA; EmployeePortalTest |

The development-plan coordinator is a master-data reference, not a separate
login or grant. The checker is an authorized existing administrator, not a new
role. Verify both before considering any additional portal or role.

- [ ] Exact candidate CI green: SQLite/PHP 8.4/Node 22 and MariaDB 11.4/PHP
  8.4; locked build, Pint, compiled Blade, complete PHPUnit suite, disposable
  migration lifecycle and Chromium QA.
- [ ] Verify the REV-05 browser assertions and screenshot evidence: representative
  screens at 1440, 720 and 320 CSS pixels, a single main landmark, Indonesian
  page language and names on sampled focusable controls in Chromium's
  accessibility tree. Existing 1440/390 role navigation, builder,
  dark-mode and scoring/portal flows remain in the same suite.
- [ ] Keyboard skip link reaches portal main content without a mouse.
  Invalid reviewer/employee login and employee password/clarification
  show the existing error alert associated with the invalid control.
  Failed employee clarification retains checked choices for the retry only;
  no acknowledgement is created until successful validation, and passwords
  remain blank on re-render. Verify successful retry and SDM resolution.
- [ ] Review previous REV-01 synthetic capacity evidence and current CI
  regression against the approved 500 participants, 4–6 reviewers each,
  100 scored questions, 10 administrators on a shared IP. See
  [Operational readiness](OPERATIONAL_READINESS.md). This is not a production SLA.
- [ ] Review exact diff and PR against latest main, confirm no new dependency,
  migration, authorization/scoring change or production connection. Record
  commit SHA, CI run, QA artifacts, reviewer and known limitations in the PR.

Accessibility scope: these automated checks and synthetic walkthroughs
are not WCAG conformance certification or a substitute for actual assistive
technology. 720 px is a reflow proxy, not actual 200% browser zoom. Existing
responsive, contrast and dark-mode checks are representative, not a complete
all-page audit of every organization palette, focus sequence or interaction.

## Release gates requiring the owner / deployment operator

| Gate | Acceptance evidence required | Owner |
| --- | --- | --- |
| RC-01 | Real SDM, reviewer, employee and permitted admin/analyst/monitor UAT using approved staging data; sign off rules, anonymity, correction and retention SOP, reports and acknowledgement. Manually test keyboard focus order/visible focus, dialogs, error announcements with a screen reader, 200% zoom and intended branding/light/dark contrast. | Business owner & accessibility/UAT participant |
| RC-02 | Approved staging configuration: TLS, secure encrypted sessions, shared cache, private storage, least privilege, application-key continuity, no debug, correct module/policy defaults; verify negative access paths. | Deployment operator |
| RC-03 | Rehearse restore of database, private files and required keys into disposable staging; verify checksums/decryption, scheduler transitions, worker throughput and authorized private export. Record rollback procedure and observed restore time. | Deployment operator |
| RC-04 | Test representative workload on target staging infrastructure, including realistic password hashing/reverse proxy, latency/error rate, queue backlog and resource use; agree acceptance thresholds, RTO/RPO, maintenance window and rollback triggers. | Business owner & deployment operator |

Record each gate with the release SHA/environment, date, owner, evidence link,
pass/fail and any explicitly accepted residual risk. Do not record synthetic
CI as real user sign-off. All four gates are open until the responsible
owners accept their evidence. A green PR is eligible for review/merge, not
automatic production deployment. Follow [Deployment](DEPLOYMENT.md),
[Operations](OPERATIONS.md) and [Governance SOP](GOVERNANCE_SOP.md); no
production action is authorized by this checklist.
