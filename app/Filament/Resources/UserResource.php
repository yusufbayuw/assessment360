<?php

namespace App\Filament\Resources;

use App\Enums\AdminRole;
use App\Filament\Resources\Pages\ManageUsers;
use App\Models\AuditEntry;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $modelLabel = 'Pengguna Administrasi';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    protected static ?int $navigationSort = 530;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Nama')->required()->maxLength(255),
            TextInput::make('email')->label('Email')->email()->required()->maxLength(255)->unique(ignoreRecord: true),
            TextInput::make('password')->label('Kata Sandi Baru')->password()->autocomplete('new-password')
                ->required(fn (string $operation): bool => $operation === 'create')->maxLength(72)
                ->rule(Password::min(12))->dehydrated(fn (?string $state): bool => filled($state))
                ->afterStateHydrated(fn (TextInput $component) => $component->state(null)),
            Select::make('role')->label('Peran')->options(fn (?User $record): array => collect(AdminRole::cases())
                ->reject(fn (AdminRole $role): bool => $role === AdminRole::SuperAdministrator && $record?->role !== $role)
                ->mapWithKeys(fn (AdminRole $role): array => [$role->value => $role->label()])->all())
                ->disabled(fn (?User $record): bool => $record?->role === AdminRole::SuperAdministrator)->required(),
            Toggle::make('active')->label('Aktif')->default(true)->disabled(fn (?User $record): bool => $record?->role === AdminRole::SuperAdministrator),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->label('Nama')->searchable()->sortable(),
            TextColumn::make('email')->label('Email')->searchable()->sortable(),
            TextColumn::make('role')->label('Peran')->badge()->sortable()->formatStateUsing(fn (AdminRole $state): string => $state->label()),
            IconColumn::make('active')->label('Aktif')->boolean()->sortable(),
        ])->filters([
            SelectFilter::make('role')->label('Peran')->options(collect(AdminRole::cases())->mapWithKeys(fn (AdminRole $role): array => [$role->value => $role->label()])->all()),
            TernaryFilter::make('active')->label('Aktif'),
        ])->recordActions([
            EditAction::make()->databaseTransaction()->after(fn (User $record) => AuditEntry::record('user.updated', $record, Auth::guard('web')->user())),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageUsers::route('/')];
    }
}
