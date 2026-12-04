<div class="space-y-3">
    <p>Kebijakan jawaban kosong: {{ $configuration['missing_policy'] }}</p>
    @foreach ($configuration['categories'] as $category)
        <x-filament::section :heading="$category['name']">
            <p>Bobot: {{ $category['weight'] }}% · Minimum penilai: {{ $category['minimum'] }}</p>
            <p>Versi instrumen: {{ $category['instrument_version_id'] ?? 'Aturan historis per jabatan' }}</p>
        </x-filament::section>
    @endforeach
</div>
