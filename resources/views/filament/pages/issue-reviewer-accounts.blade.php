<x-filament-panels::page>
    <x-filament::section heading="Surat Penugasan Rahasia" description="Terbitkan atau atur ulang kredensial melalui unduhan PDF yang aman.">
        @if($errors->any())
            <ul class="mb-4 list-inside list-disc text-danger-600 dark:text-danger-400" role="alert">
                @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        @endif

        @if($account)
            <form method="post" action="{{ route('admin.letters.reset', $account) }}" class="assessment-admin-form">
                @csrf
                <p>Atur ulang kata sandi <strong>{{ $account->username }}</strong>. Sesi yang masih aktif akan berakhir dan surat baru akan diunduh.</p>
                <x-filament::button type="submit" color="danger" icon="heroicon-o-arrow-path">Atur Ulang dan Unduh Surat</x-filament::button>
            </form>
        @elseif($period)
            <form method="get" class="assessment-period-picker">
                <label class="grid gap-1">
                    <span class="text-sm font-medium">Periode Penilaian</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select name="period">
                            @foreach($periods as $option)
                                <option value="{{ $option->id }}" @selected($option->is($period))>{{ $option->name }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <x-filament::button type="submit" color="gray">Pilih Periode</x-filament::button>
            </form>
            <form method="post" action="{{ route('admin.letters.issue') }}" class="assessment-admin-form"
                x-data="{ planned: [], category: '', confirmed: false, selectedCategory: '' }"
                x-on:change="confirmed = false; planned = []"
                x-on:submit="if (!confirmed && $refs.targets?.selectedOptions.length) { $event.preventDefault(); planned = Array.from($refs.targets.selectedOptions, option => option.text); category = $refs.category.selectedOptions[0].text; confirmed = true; }">
                @csrf
                <input type="hidden" name="period_id" value="{{ $period->id }}">
                <input type="hidden" name="request_id" value="{{ $requestId }}">
                <div class="grid gap-4 md:grid-cols-2">
                    <label class="grid gap-1">
                        <span class="text-sm font-medium">Jenis Penerima</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select name="type" required>
                                @foreach(array_reverse($types) as $type)
                                    <option value="{{ $type->value }}">{{ $type->label() }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                    <label class="grid gap-1">
                        <span class="text-sm font-medium">Jumlah Akun (maksimal 100 untuk penerima tanpa nama)</span>
                        <x-filament::input.wrapper><x-filament::input name="quantity" type="number" min="1" max="100" value="1" required /></x-filament::input.wrapper>
                    </label>
                    <label class="grid gap-1">
                        <span class="text-sm font-medium">Pegawai Penerima (untuk internal)</span>
                        <x-filament::input.wrapper>
                            <x-filament::input.select name="employee_id">
                                <option value="">Pilih pegawai</option>
                                @foreach($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->full_name }} · {{ $employee->employee_number }}</option>@endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    </label>
                    <label class="grid gap-1">
                        <span class="text-sm font-medium">Nama Penerima (untuk eksternal bernama)</span>
                        <x-filament::input.wrapper><x-filament::input name="recipient_name" maxlength="200" autocomplete="off" /></x-filament::input.wrapper>
                    </label>
                    <label class="grid gap-1">
                        <span class="text-sm font-medium">Batas Akses Khusus (Opsional)</span>
                        <x-filament::input.wrapper><x-filament::input name="expires_at" type="datetime-local" /></x-filament::input.wrapper>
                    </label>
                </div>
                @if($canMap)
                    <fieldset class="grid gap-3 rounded-lg border border-gray-200 p-4 dark:border-gray-700">
                        <legend class="px-1 text-sm font-medium">Penugasan Langsung (Opsional)</legend>
                        <label class="grid gap-1">
                            <span class="text-sm font-medium">Kategori Penilai</span>
                            <x-filament::input.wrapper>
                                <x-filament::input.select name="category_id" x-ref="category" x-model="selectedCategory" x-on:change="if ($refs.targets) Array.from($refs.targets.options).forEach(option => option.selected = false)">
                                    <option value="">Pilih kategori</option>
                                    @foreach($period->frozenCategories() as $id => $category)<option value="{{ $id }}">{{ $category['name'] }}</option>@endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </label>
                        <label class="grid gap-1">
                            <span class="text-sm font-medium">Pegawai yang Dinilai</span>
                            <span class="text-sm text-gray-500">Pilih kategori terlebih dahulu. Hanya peserta yang memiliki kategori tersebut dapat dipilih.</span>
                            <x-filament::input.wrapper>
                            <x-filament::input.select name="participant_ids[]" x-ref="targets" multiple size="5">
                                @foreach($period->participants()->get() as $participant)
                                    <option value="{{ $participant->id }}"
                                        data-categories="{{ implode(',', array_keys($participant->scoringConfiguration($period)['categories'])) }}"
                                        x-bind:disabled="!selectedCategory || !$el.dataset.categories.split(',').includes(selectedCategory)">{{ $participant->identity_snapshot['name'] }} · {{ $participant->identity_snapshot['unit'] }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                        </label>
                    </fieldset>
                @endif
                <label class="grid gap-1">
                    <span class="text-sm font-medium">Templat Dokumen</span>
                    <x-filament::input.wrapper>
                        <x-filament::input.select name="template_id">
                            <option value="">Bawaan</option>
                            @foreach($templates as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </label>
                <p class="text-sm text-gray-600 dark:text-gray-400">Kata sandi hanya muncul pada surat yang diunduh saat penerbitan. Bagikan surat secara rahasia.</p>
                <div x-show="confirmed" x-cloak class="rounded-lg border border-gray-200 p-4 dark:border-gray-700" aria-live="polite">
                    <p class="font-semibold">Pratinjau Penugasan untuk Setiap Akun Baru</p>
                    <p class="mt-1 text-sm" x-text="category"></p>
                    <ul class="mt-2 list-inside list-disc text-sm">
                        <template x-for="employee in planned"><li x-text="employee"></li></template>
                    </ul>
                </div>
                <div><x-filament::button type="submit" icon="heroicon-o-document-arrow-down" x-text="confirmed ? 'Konfirmasi dan Unduh Surat Rahasia' : 'Terbitkan dan Unduh Surat Rahasia'">Terbitkan dan Unduh Surat Rahasia</x-filament::button></div>
            </form>
        @else
            <p>Jadwalkan periode sebelum menerbitkan akun penilai.</p>
        @endif
    </x-filament::section>
</x-filament-panels::page>
