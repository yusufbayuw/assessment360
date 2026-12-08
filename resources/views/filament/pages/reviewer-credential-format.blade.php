<div class="grid gap-1 min-w-0">
    <label class="grid gap-2">
        <span class="text-sm font-medium">Format Unduhan Rahasia</span>
        <x-filament::input.wrapper>
            <x-filament::input.select aria-describedby="credential-format-help" name="format" required>
                <option value="pdf">PDF — Surat Penugasan</option>
                <option value="xlsx">Excel (XLSX) — Daftar Kredensial</option>
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </label>
    <x-field-guidance hint="PDF berupa surat, XLSX berupa daftar kredensial." detail="Dokumen dapat memuat kata sandi aktif dan wajib dirahasiakan. PDF dapat memakai templat, sedangkan Excel memuat daftar kredensial. Format tidak memengaruhi akun, penugasan atau skor." id="credential-format-help" label="Format Unduhan Rahasia" />
</div>
