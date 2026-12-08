<x-filament::section :heading="$summary['title']">
    <dl class="grid gap-x-6 gap-y-3 sm:grid-cols-2">
        @foreach($summary['items'] as $item)
            <div @class(['sm:col-span-2 rounded-lg bg-gray-50 p-4 dark:bg-gray-800' => $item['primary'] ?? false])>
                <dt class="text-sm text-gray-500 dark:text-gray-400">{{ $item['label'] }}</dt>
                <dd @class(['mt-1 font-semibold break-words', 'text-3xl tabular-nums' => $item['primary'] ?? false])>{{ $item['value'] }}</dd>
            </div>
        @endforeach
    </dl>
    <div class="mt-4 border-t border-gray-200 pt-3 dark:border-gray-700">
        <h3 class="font-medium">Cara membaca hasil</h3>
        <ul class="mt-2 list-disc space-y-1 ps-5 text-sm text-gray-600 dark:text-gray-300">
            @foreach($summary['notes'] as $note)
                <li>{{ $note }}</li>
            @endforeach
        </ul>
    </div>
</x-filament::section>
