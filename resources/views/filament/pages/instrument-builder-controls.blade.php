<div class="assessment-builder-controls flex flex-wrap gap-2">
    <x-filament::button size="xs" color="gray" wire:click="mountAction('editNode', { level: '{{ $level }}', dimension: {{ $d }}, indicator: {{ $i }}, index: {{ $index }} })" wire:loading.attr="disabled" icon="heroicon-o-pencil">Edit</x-filament::button>
    <x-filament::button size="xs" color="gray" wire:click="duplicateNode('{{ $level }}', {{ $d }}, {{ $i }}, {{ $index }})" wire:loading.attr="disabled" icon="heroicon-o-document-duplicate">Duplikat</x-filament::button>
    @if ($index > 0)
        <x-filament::button size="xs" color="gray" wire:click="moveNode('{{ $level }}', {{ $d }}, {{ $i }}, {{ $index }}, -1)" wire:loading.attr="disabled" icon="heroicon-o-arrow-up">Naik</x-filament::button>
    @endif
    @if ($index + 1 < $size)
        <x-filament::button size="xs" color="gray" wire:click="moveNode('{{ $level }}', {{ $d }}, {{ $i }}, {{ $index }}, 1)" wire:loading.attr="disabled" icon="heroicon-o-arrow-down">Turun</x-filament::button>
    @endif
    <x-filament::button size="xs" color="danger" wire:click="mountAction('deleteNode', { level: '{{ $level }}', dimension: {{ $d }}, indicator: {{ $i }}, index: {{ $index }} })" wire:loading.attr="disabled" icon="heroicon-o-trash">Hapus</x-filament::button>
</div>
