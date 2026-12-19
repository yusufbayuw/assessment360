# Assessment360

Assessment360 is a white-label employee assessment application. Organization branding is optional and empty by default. Existing configured branding is preserved; administrators can clear the organization name in Settings. To return an upgraded installation to neutral branding, review and clear the organization name, logo, favicon, address, letterhead, signatory, and any organization-specific instructions or templates as appropriate. Set the reviewer username prefix for new accounts if needed; existing usernames and historical documents are not rewritten. Filament serves the Indonesian administration panel at `/admin`, and the separate reviewer portal is at `/`.

## Local setup

Install PHP 8.4, Composer 2, and a Node.js/npm runtime compatible with the lockfile. Use SQLite for local experimentation or a dedicated MySQL/MariaDB database.

1. Run `composer install` and `npm ci`.
2. Copy `.env.example` to `.env` when creating a new local environment. For SQLite, create an empty `database/database.sqlite` if it does not exist. For MySQL or MariaDB, set the connection and point it to a dedicated database.
3. Run `php artisan key:generate` for a fresh environment. Run `php artisan migrate` and `npm run build`.
4. Run `php artisan assessment:admin admin@example.test` and enter a unique password at the hidden prompt.
5. Start `php artisan serve` or point a local web server to `public/`. Open `/admin`, then create a separate SDM user in Pengguna Administrasi for reviewer issuance and recipient mapping.
6. Run `php artisan schedule:work` and `php artisan queue:work database --timeout=200` in separate terminals for automatic period transitions and exports.

Keep the existing application key when connecting to an existing database with encrypted data.

## Synthetic demo

Run `php artisan db:seed --class=AssessmentDemoSeeder` on a **separate, fresh local demo database**. The existing seeder now creates 6 units, 8 hierarchical positions, 36 synthetic employees, 7 reviewer categories, 3 instrument templates (4 versions, including an editable version), 5 scoring templates and 8 periods. All seven question types are represented.

In an interactive local terminal, enter a demo-only password (12-72 bytes) at the hidden prompt. For automated local/test setup, supply `ASSESSMENT_DEMO_PASSWORD` as a process environment variable without putting it in source control. Without a password or interactive terminal, random passwords are generated and a local administrator must set the demo accounts' passwords before using them.

| Role | Login at `/admin` |
|---|---|
| Super Admin | `demo-admin@example.test` |
| SDM | `demo-workflow@example.test` |
| Pemantau | `demo-monitor@example.test` |
| Analis | `demo-analyst@example.test` |

Use the password you chose for the first seed. To test the separate reviewer portal at `/`, log in as SDM or Super Admin, open **Daftar Akun Penilai**, select **DEMO · Pengisian Berjalan**, then open **Kredensial → Lihat/Salin** for an active account. No reviewer passwords are fixed or printed by the seeder.

| Period | UAT scenario |
|---|---|
| DEMO · Persiapan Lengkap | Draft readiness, scheduling, duplicate period |
| DEMO · Persiapan Belum Lengkap | Missing scoring configuration |
| DEMO · Terjadwal | Pending assignments, return to draft before responses |
| DEMO · Pengisian Berjalan | Internal bulk issuance (remaining employees), seven categories, hierarchy and self mapping, participant overrides, draft/pending/completed assignments, expired/revoked/legacy accounts, credential ZIP/reprint, monitoring and corrections |
| DEMO · Siap Diolah | Closed period ready for result processing |
| DEMO · Tinjau Publikasi | Finalized, waiting for approval |
| DEMO · Hasil Terbit | Published results with all five result statuses, individual and unit reports, development plans |
| DEMO · Riwayat Terarsip | Comparable historical results and archived period |

A sample document template and four development plan statuses are included. SDM and Analis also have synthetic failed/expired export records for retry. Create real PDFs/XLSX through Ekspor dan Unduhan; the seeder does not create fake ready files or running jobs. The Processing period state is transient and deliberately not seeded. Import/mapping previews, document downloads, and permission failures are interactive exercises using the seeded data, not pre-executed operations.

The seeder is disabled outside `local`/`testing`. Rerunning a completed dataset leaves all data and passwords unchanged. If the older demo dataset or demo login already exists, the seeder refuses to overwrite it; use a new dedicated demo database. Do not run destructive migration/reset commands against a real database. The default `DatabaseSeeder` remains empty for production.

## Verification and deployment

Run `php artisan test`, `vendor/bin/pint`, and `npm run build`. The test suite defaults to in-memory SQLite and rejects unmarked databases. For deployment requirements and remaining acceptance work, see [Deployment](docs/DEPLOYMENT.md), [Testing](docs/TESTING.md), and [Implementation status](docs/IMPLEMENTATION_STATUS.md). The full product brief is in [PROJECT_SPEC.md](PROJECT_SPEC.md).

### Pertukaran hasil agregat dengan HR

Pada Laporan Penilaian, aksi **Export agregat untuk HR** tersedia hanya bagi akun yang berhak membaca dan memublikasikan hasil. Pilih periode published/archived dengan published_at, lalu konfirmasi kewenangan transfer. Ekspor XLSX versi a360-hr-v1 (maks. 1.000 peserta per periode; seluruh snapshot harus tersedia) memuat organisasi sumber, ID/nama periode, tanggal lokal periode dan publikasi, ID hasil, nomor/nama pegawai dari snapshot, status hasil, skor agregat 0–100 dan comparability_key bila dapat diteruskan. Tanggal akhir adalah tanggal lokal terakhir dalam interval sumber yang eksklusif pada ends_at.

Tidak membaca respons mentah, komentar, akun/identitas penilai, skor kelompok, dimensi atau indikator. Hanya hasil overall valid dengan seluruh kelompok berbobot anonim dan minimum efektif sekurangnya 3 yang diteruskan; valid lokal yang tidak memenuhi pengamanan transfer menjadi withheld tanpa skor/kunci. Status missing, insufficient, suppressed, not_applicable tidak menjadi angka nol. Aturan transfer konservatif tidak mengubah hasil atau aturan publikasi lokal, dan bukan jaminan anonimitas absolut. Berkas privat no-store dan audit hanya mencatat jumlah hasil. Tidak ada koneksi langsung database/API, tanda tangan digital atau autentikasi lintas aplikasi; petugas HR memverifikasi berkas terhadap periode/snapshot sumber secara independen. Jangan membuka/mengubah berkas dengan aplikasi spreadsheet sebelum impor; simpan dan pindahkan melalui kanal berwenang. Validasi kebijakan berbagi data, retensi dan akses sebelum produksi.
