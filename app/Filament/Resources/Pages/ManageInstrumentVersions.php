<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\InstrumentVersionResource;
use App\Models\InstrumentVersion;
use App\Services\Assessment\InstrumentVersions;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;

class ManageInstrumentVersions extends ManageRecords
{
    protected static string $resource = InstrumentVersionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->modalWidth(Width::SixExtraLarge)
                ->using(fn (array $data): InstrumentVersion => app(InstrumentVersions::class)->create(Auth::guard('web')->user(), (int) $data['instrument_template_id'], $data['definition'])),
        ];
    }
}
