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

class InstrumentBuilder
{
    public function start(User $actor, int $templateId, ?int $versionId = null): InstrumentBuilderDraft
    {
        return DB::transaction(function () use ($actor, $templateId, $versionId): InstrumentBuilderDraft {
            if ($versionId !== null) {
                $version = InstrumentVersion::lockForUpdate()->findOrFail($versionId);
                Gate::forUser($actor)->authorize('update', $version);
                abort_unless((int) $version->instrument_template_id === $templateId, 404);

                return InstrumentBuilderDraft::firstOrCreate(['instrument_version_id' => $version->id], [
                    'user_id' => $actor->id,
                    'instrument_template_id' => $templateId,
                    'base_checksum' => PayloadChecksum::of($version->definition),
                    'state' => InstrumentBuilderState::fromDefinition($version->definition, $version->builder_modes),
                ]);
            }

            Gate::forUser($actor)->authorize('create', InstrumentVersion::class);
            InstrumentTemplate::findOrFail($templateId);

            return InstrumentBuilderDraft::create([
                'user_id' => $actor->id,
                'instrument_template_id' => $templateId,
                'state' => InstrumentBuilderState::fromDefinition(),
            ]);
        }, 3);
    }

    public function get(User $actor, int $id): InstrumentBuilderDraft
    {
        $draft = InstrumentBuilderDraft::with(['instrumentVersion', 'instrumentTemplate'])->findOrFail($id);
        $this->authorize($actor, $draft, $draft->instrumentVersion);

        return $draft;
    }

    public function save(User $actor, int $id, int $revision, array $state): InstrumentBuilderDraft
    {
        return DB::transaction(function () use ($actor, $id, $revision, $state): InstrumentBuilderDraft {
            [$draft] = $this->locked($actor, $id, $revision);
            $draft->update([
                'state' => InstrumentBuilderState::normalize($state),
                'revision' => $draft->revision + 1,
            ]);

            return $draft;
        }, 3);
    }

    public function finish(User $actor, int $id, int $revision): InstrumentVersion
    {
        return DB::transaction(function () use ($actor, $id, $revision): InstrumentVersion {
            [$draft, $version] = $this->locked($actor, $id, $revision);
            $definition = InstrumentBuilderState::definition($draft->state);
            InstrumentDefinition::validate($definition);
            $modes = InstrumentBuilderState::modes($draft->state);
            $templateId = (int) $draft->instrument_template_id;
            $draft->delete();
            $versions = app(InstrumentVersions::class);
            $saved = $version === null
                ? $versions->create($actor, $templateId, $definition)
                : $versions->update($actor, $version->id, $definition);
            $saved->forceFill(['builder_modes' => $modes])->save();
            AuditEntry::record('instrument.builder_completed', $saved, $actor);

            return $saved;
        }, 3);
    }

    public function discard(User $actor, int $id, int $revision): void
    {
        DB::transaction(function () use ($actor, $id, $revision): void {
            [$draft, $version] = $this->locked($actor, $id, $revision);
            AuditEntry::record('instrument.builder_discarded', $version ?? $draft, $actor);
            $draft->delete();
        }, 3);
    }

    private function authorize(User $actor, InstrumentBuilderDraft $draft, ?InstrumentVersion $version): void
    {
        if ($version !== null) {
            Gate::forUser($actor)->authorize('update', $version);
        } else {
            Gate::forUser($actor)->authorize('create', InstrumentVersion::class);
            abort_unless((int) $draft->user_id === (int) $actor->id, 403);
        }
    }

    private function locked(User $actor, int $id, int $revision): array
    {
        $hint = InstrumentBuilderDraft::findOrFail($id);
        // Match the period scheduler's version-first lock order.
        $version = $hint->instrument_version_id === null ? null : InstrumentVersion::lockForUpdate()->findOrFail($hint->instrument_version_id);
        $draft = InstrumentBuilderDraft::lockForUpdate()->findOrFail($id);
        $this->authorize($actor, $draft, $version);
        if ($draft->revision !== $revision || ($version !== null && $draft->base_checksum !== PayloadChecksum::of($version->definition))) {
            throw ValidationException::withMessages(['revision' => 'Draf telah berubah di sesi lain. Muat ulang sebelum melanjutkan.']);
        }

        return [$draft, $version];
    }
}
