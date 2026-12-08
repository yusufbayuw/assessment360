@props(['hint', 'detail', 'id' => null, 'label' => 'field'])
<div class="assessment-field-guidance" @if($id) id="{{ $id }}" @endif>
    <span class="assessment-field-hint">{{ $hint }}</span>
    <details class="assessment-field-detail">
        <summary title="{{ $detail }}" aria-label="Detail aturan: {{ $label }}">
            <svg aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="9"/><path d="M12 11v5m0-8h.01"/></svg>
            <span>Detail</span>
        </summary>
        <div class="assessment-field-detail-text">{{ $detail }}</div>
    </details>
</div>
