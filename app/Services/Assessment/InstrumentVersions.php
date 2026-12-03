<?php

namespace App\Services\Assessment;

use App\Models\AuditEntry;
use App\Models\InstrumentBuilderDraft;
use App\Models\InstrumentTemplate;
use App\Models\InstrumentVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class InstrumentVersions
{
    public function create(User $actor, int $templateId, array $definition): InstrumentVersion
    {
        Gate::forUser($actor)->authorize('create', InstrumentVersion::class);

        return DB::transaction(function () use ($actor, $templateId, $definition): InstrumentVersion {
            $template = InstrumentTemplate::lockForUpdate()->findOrFail($templateId);
            $latest = $template->versions()->orderByDesc('version')->lockForUpdate()->first();
            $version = $template->versions()->create([
                'version' => ((int) $latest?->version) + 1,
                'definition' => $definition,
            ]);
            AuditEntry::record('instrument.version_created', $version, $actor);

            return $version;
        }, 3);
    }

    public function update(User $actor, int $id, array $definition): InstrumentVersion
    {
        return DB::transaction(function () use ($actor, $id, $definition): InstrumentVersion {
            $version = InstrumentVersion::lockForUpdate()->findOrFail($id);
            Gate::forUser($actor)->authorize('update', $version);
            if (InstrumentBuilderDraft::where('instrument_version_id', $id)->lockForUpdate()->first() !== null) {
                throw ValidationException::withMessages(['definition' => 'Selesaikan perubahan melalui Penyusun Instrumen.']);
            }
            $version->update(['definition' => $definition]);
            AuditEntry::record('instrument.version_updated', $version, $actor);

            return $version;
        }, 3);
    }

    public function duplicate(User $actor, InstrumentVersion $source, ?int $templateId = null): InstrumentVersion
    {
        Gate::forUser($actor)->authorize('view', $source);

        return DB::transaction(function () use ($actor, $source, $templateId): InstrumentVersion {
            $copy = $this->create($actor, $templateId ?? $source->instrument_template_id, $source->definition);
            $copy->forceFill(['builder_modes' => $source->builder_modes])->save();

            return $copy;
        }, 3);
    }
}
