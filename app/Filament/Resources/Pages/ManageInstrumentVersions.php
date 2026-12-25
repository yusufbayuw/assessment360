<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\InstrumentTemplateResource;
use App\Filament\Resources\InstrumentVersionResource;
use App\Filament\Resources\ScoringPolicyResource;
use App\Models\InstrumentBuilderDraft;
use App\Models\InstrumentTemplate;
use App\Models\InstrumentVersion;
use App\Services\Assessment\InstrumentBuilder;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ManageInstrumentVersions extends ManageRecords
{
    protected static string $resource = InstrumentVersionResource::class;

    protected static ?string $title = 'Instrumen Penilaian';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')->label('Buat Versi Instrumen')->icon('heroicon-o-plus')
                ->authorize(fn (): bool => Gate::allows('create', InstrumentVersion::class))
                ->visible(fn (): bool => InstrumentTemplate::query()->exists())
                ->schema([
                    Select::make('instrument_template_id')
                        ->helperText('Pilih template untuk membuat versi baru.')
                        ->hintIcon('heroicon-o-information-circle', 'Template mengelompokkan versi. Mulai Menyusun membuat draf versi baru milik pengguna; versi baru tersimpan setelah penyusunan diselesaikan.')->label('Templat')->searchable()->required()
                        ->exists('instrument_templates', 'id')->options(fn (): array => InstrumentTemplate::orderBy('name')->pluck('name', 'id')->all()),
                ])->modalSubmitActionLabel('Mulai Menyusun')
                ->action(function (array $data): void {
                    $draft = app(InstrumentBuilder::class)->start(Auth::guard('web')->user(), (int) $data['instrument_template_id']);
                    $this->redirect(InstrumentVersionResource::getUrl('builder', ['draft' => $draft->id]));
                }),
            Action::make('resume')->label('Lanjutkan Draf')->color('gray')->icon('heroicon-o-folder-open')
                ->authorize(fn (): bool => Gate::allows('create', InstrumentVersion::class))
                ->schema([
                    Select::make('draft_id')
                        ->helperText('Pilih draf versi baru milik Anda.')
                        ->hintIcon('heroicon-o-information-circle', 'Hanya draf versi baru pengguna saat ini ditampilkan. Membuka draf melanjutkan penyusunan yang tersimpan tanpa membuat versi final tambahan.')->label('Draf versi baru')->searchable()->required()
                        ->options(fn (): array => InstrumentBuilderDraft::where('user_id', Auth::guard('web')->id())
                            ->whereNull('instrument_version_id')->with('instrumentTemplate')->latest('updated_at')->get()
                            ->mapWithKeys(fn (InstrumentBuilderDraft $draft): array => [
                                $draft->id => $draft->instrumentTemplate->name.' · Draf #'.$draft->id.' · '.$draft->updated_at->format('d/m/Y H:i'),
                            ])->all()),
                ])->modalSubmitActionLabel('Buka Draf')
                ->action(function (array $data): void {
                    $draft = app(InstrumentBuilder::class)->get(Auth::guard('web')->user(), (int) $data['draft_id']);
                    $this->redirect(InstrumentVersionResource::getUrl('builder', ['draft' => $draft->id]));
                }),
            Action::make('templates')->label('Kelola Templat')->icon('heroicon-o-rectangle-stack')
                ->color(fn (): string => InstrumentTemplate::query()->exists() ? 'gray' : 'primary')
                ->visible(fn (): bool => InstrumentTemplateResource::canAccess())
                ->url(InstrumentTemplateResource::getUrl()),
            Action::make('scoringPolicies')->label('Template Pembobotan')->color('gray')->icon('heroicon-o-arrow-right')
                ->visible(fn (): bool => ScoringPolicyResource::canAccess() && InstrumentVersion::query()->exists())
                ->url(ScoringPolicyResource::getUrl()),
        ];
    }
}
