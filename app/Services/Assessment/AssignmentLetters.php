<?php

namespace App\Services\Assessment;

use App\Models\ApplicationSetting;
use App\Models\DocumentTemplate;
use App\Models\ReviewerAccount;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AssignmentLetters
{
    public const int ZIP_MAX_ACCOUNTS = 25;

    public const array PLACEHOLDERS = [
        'organization', 'application', 'document_number', 'recipient', 'username', 'application_url',
        'period', 'deadline', 'employees', 'instructions', 'confidentiality', 'signatory',
    ];

    public function __construct(private PdfRenderer $pdf) {}

    public function render(#[\SensitiveParameter] array $entries, ?DocumentTemplate $template): string
    {
        $settings = ApplicationSetting::current();
        $logo = $this->logo($settings);
        $letters = [];
        foreach ($entries as $entry) {
            /** @var ReviewerAccount $account */
            $account = $entry['account']->loadMissing(['recipient.employee', 'period']);
            if ($settings->letter_show_assessed_employees) {
                $account->loadMissing('assignments.participant');
            }
            $period = $account->period;
            $deadline = $account->expires_at?->lessThan($period->ends_at) ? $account->expires_at : $period->ends_at;
            $employees = $settings->letter_show_assessed_employees
                ? $account->assignments->map(fn ($assignment): string => $assignment->participant->identity_snapshot['name'].' — '.$assignment->participant->scoringConfiguration($period)['categories'][$assignment->reviewer_category_id]['name'])->all()
                : [];
            $values = [
                'organization' => $settings->organization_name,
                'application' => $settings->application_name,
                'document_number' => "{$settings->document_prefix}/{$period->year}/{$account->id}",
                'recipient' => $account->recipient?->displayName() ?? 'Penilai',
                'username' => $account->username,
                'application_url' => rtrim(config('app.url'), '/').'/',
                'period' => $period->name,
                'deadline' => $deadline->timezone($settings->timezone)->format('d/m/Y H:i T'),
                'employees' => $employees === [] ? 'Daftar pegawai yang dinilai tersedia di portal penilai.' : implode(', ', $employees),
                'instructions' => $settings->instructions ?? 'Masuk ke portal menggunakan kredensial yang diberikan. Pilih pegawai yang akan dinilai pada halaman penugasan, isi instrumen, lalu tinjau dan kirim penilaian sebelum tenggat.',
                'confidentiality' => $settings->confidentiality_notice ?? 'Surat ini bersifat rahasia. Simpan kredensial dan jangan bagikan dengan siapa pun.',
                'signatory' => $settings->signatory ?? 'Bagian Sumber Daya Manusia',
            ];

            $letters[] = [
                ...$values,
                'employee_list' => $employees,
                'show_employees' => $settings->letter_show_assessed_employees,
                'credential_note' => $entry['credential_note'] ?? null,
                'password' => $entry['password'] ?? null,
                'body' => $template === null ? null : preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn (array $match): string => $values[$match[1]] ?? $match[0], $template->body),
            ];
        }

        return $this->pdf->render('documents.assignment-letter', ['settings' => $settings, 'letters' => $letters, 'logo' => $logo]);
    }

    /** A separate PDF per active recipient, with no temporary credential files. */
    public function renderZip(#[\SensitiveParameter] array $entries): string
    {
        if (count($entries) < 2 || count($entries) > self::ZIP_MAX_ACCOUNTS) {
            throw ValidationException::withMessages(['format' => 'Pilih 2–25 akun untuk surat individual ZIP.']);
        }
        foreach ($entries as $entry) {
            if (! isset($entry['password'])) {
                throw ValidationException::withMessages(['format' => 'Seluruh akun dalam ZIP harus memiliki kredensial aktif. Periksa akses atau reset akun yang memerlukan kredensial.']);
            }
        }
        $files = [];
        $bytes = 0;
        foreach ($entries as $entry) {
            $account = $entry['account']->loadMissing(['recipient.employee']);
            $recipient = Str::limit(Str::slug($account->recipient?->displayName() ?? 'Penilai'), 64, '');
            $username = Str::limit(Str::slug($account->username), 40, '');
            $name = ($recipient ?: 'penilai').'-'.$username.'-'.$account->id.'.pdf';
            $pdf = $this->render([$entry], null);
            $bytes += strlen($pdf);
            if ($bytes > 32 * 1024 * 1024) {
                throw ValidationException::withMessages(['format' => 'Ukuran surat terlalu besar. Pilih lebih sedikit akun untuk ZIP.']);
            }
            $files[$name] = $pdf;
        }

        return ConfidentialZip::encode($files);
    }

    private function logo(ApplicationSetting $settings): ?string
    {
        $path = $settings->logo_path;
        if (! is_string($path) || ! preg_match('~^branding/[a-z0-9_-]+\.(png|jpe?g|webp)$~iD', $path)) {
            return null;
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($path) || $disk->size($path) > 1048576) {
            return null;
        }
        $mime = $disk->mimeType($path);

        return in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)
            ? 'data:'.$mime.';base64,'.base64_encode($disk->get($path))
            : null;
    }
}
