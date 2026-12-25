# Assessment workflow

## Prepare

1. Add organizational units, positions, employees, and reviewer categories. Use the Excel templates for bulk data.
2. Open Instrumen Penilaian. Use Kelola Templat to add an instrument template if needed, return to Instrumen Penilaian, choose Buat Versi Instrumen, select the template, and open Penyusun Instrumen. Add dimensions in the structure panel, select a dimension to add indicators, and select an indicator to add questions. Each confirmed edit is saved as a draft; use Lanjutkan Draf for a new version or Susun Instrumen on an existing unfrozen version. Set group weights to Otomatis or Manual, preview the reviewer form, and choose Selesaikan only when the structure and weights are valid. XLSX import is optional for an empty new-version draft. Discard unwanted editing drafts before scheduling. Frozen versions remain read-only; duplicate one to make a new version.
3. Add a scoring policy with category weights and response minimums.
4. Create a draft period using Konfigurasi Dasar: participating units, optional explicitly selected employees, start and deadline, and a default scoring policy. Expand Instrumen Khusus Jabatan dan Kategori only where versions are not already resolved by the template or participant overrides. Interpretation, employee portal, and publication settings remain accessible in their sections; the selected publication policy is displayed even when collapsed. Check Konfigurasi Peserta and Kesiapan Konfigurasi before scheduling.
5. Schedule the period. The system freezes membership, instruments, and scoring configuration.

## Assign and collect

1. In Akun Penilai, choose Terbitkan Akun or Terbitkan Massal (the active period filter is carried into the issuance page). Issue credentials and download the confidential PDF in the same request. Use an internal employee, a named external recipient, or a batch of unidentified external recipients.
2. Map one reviewer to several employees or one employee to several reviewers. Unit, hierarchy, and Excel mapping also present a preview and confirmation. Issuance can include direct assignments to put them in the first letter.
3. Distribute letters individually. In Akun Penilai, choose Kredensial, confirm confidentiality, and view/copy or download PDF or Excel with the existing password when an encrypted copy exists. Old print bookmarks redirect to this confirmed workflow. Older accounts without a copy require reset once; reset ends existing sessions. The optional assessed-employee list is hidden by default; the portal is authoritative.
4. At the scheduled start, reviewers can sign in, save a server-side draft, review it and submit it. Monitor completion and follow up using the separate monitoring page.
5. A deadline extension requires an allowed reason. A closed period can be reopened by extending its deadline before processing results. Per-account or same-period batch access extension does not rotate credentials. Restore a revoked account with a new password and download its credentials.
6. Penugasan yang Sudah Dibuat lets SDM and Super Admin replace or cancel an unsubmitted assignment with a reason and explicit confirmation. A replaced assignment gets a fresh ID; drafts are discarded without being read. Completed submissions remain immutable.
7. Before any existing draft or completed response, use Kembalikan ke Draf to correct a scheduled/open period. Untouched pending mappings and frozen participant snapshots are removed; existing reviewer accounts, credentials and participant plan overrides remain. Previously frozen instrument versions stay immutable. Reschedule and remap before distributing assignments again.

## Close and release

The workflow states are Draft, Scheduled, Open, Closed, Processing, Finalized, Published, and Archived. The scheduler moves periods from Scheduled to Open and from Open to Closed. An overdue scheduled period may close directly. The deadline also applies to every reviewer write.

Use Pengolahan Hasil to process a closed period. Review the completion indicators and applicable privacy rules. Make a separate publication decision with the Setujui Publikasi action. The results panel and related exports show approved snapshots only.

Track any development plan under Tindak Lanjut Pengembangan. Staff choose the activities, dates, training, optional employee coordinator and progress. Administrator Sistem manages the activity types and the three administrative reason lists under Pengaturan Aplikasi. Changes affect new choices, not the historical labels or existing permissions. The workflow does not make employment decisions.

## Optional assessed employee portal (DYN-06)

On the draft period, expand **Portal Pegawai dan Konfirmasi Hasil**. The default
is OFF (including all legacy periods). Enable it to choose view-only, optional
or required receipt confirmation, optional written feedback/clarification and
an optional deadline (1–365 days after publication). The policy freezes on
scheduling and is copied for review when duplicating a period. Required means
SDM monitors receipt; it never blocks publication or changes the score.

Once published, SDM or a global administrator with the
Kelola akun dan konfirmasi hasil pegawai permission can open **Konfirmasi Hasil
Pegawai**, filter by period, create/reset an account, or revoke it. Accounts use
the employee's master-data number and a privately delivered temporary password
(minimum 12 characters); the employee must replace it on first login. This
account works across all enabled published periods, not across other employees,
and is independent of both reviewer and admin credentials. Reset or revocation
invalidates existing employee sessions. Inactive employees cannot access results.

Employees sign in at /pegawai and see their own published snapshot only. The
portal shows combined scores/dimensions and eligible interpretations, never raw
answers, reviewer identities, counts or category-level scores. If a positive-
weight non-self category is attributable or has a frozen minimum below three,
the employee-facing aggregate is withheld rather than weakening privacy.
The admin snapshot is unchanged.

A confirmation is an acknowledgement of receipt, not agreement with the
assessment. It can be submitted once; the employee can optionally include a
response and ask SDM for clarification when the period permits it. SDM can
resolve that request once, without changing the result. Timestamps and actions
are audited; text is encrypted at rest and is not copied into audit events.
Do not include or disclose reviewer identities in feedback or clarification.
When the deadline passes, reading remains available but new confirmation closes.

## Guided Workspace

The dashboard selects the existing operational period by default when available.
Authorized configuration users can additionally select draft periods and review
configuration readiness; drafts do not become eligible for account issuance or
assignment mapping. The next-action block changes with the period status and
permissions. The four-stage indicator describes current assessment context,
not completion of development activities. Held, replaced or superseded results
are not recommended for use. Historical published reports, when available, are
explicitly labelled with their own period rather than treated as current results.

When no period is visible, authorized configuration users get links to the
existing master data, instrument, scoring and period screens, not an additional
wizard. Other roles see only their authorized workspace. In Akun Penilai the
mobile summary prioritizes access, credential state, completion and effective
deadline; use Detail akun for the recipient when authorized. No password,
answer content or recipient identity is added to the existing access boundary.
