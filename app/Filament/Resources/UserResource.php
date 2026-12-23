<?php

namespace App\Filament\Resources;

use App\Enums\AdminRole;
use App\Filament\Resources\Pages\ManageUsers;
use App\Models\AuditEntry;
use App\Models\CustomAdminRole;
use App\Models\OrganizationalUnit;
use App\Models\User;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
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
            TextInput::make('name')
                ->helperText('Nama pengguna administrasi.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, maksimal 255 karakter. Dipakai untuk identitas pengguna di panel dan catatan aktivitas; berbeda dari akun penilai.')->label('Nama')->required()->maxLength(255),
            TextInput::make('email')
                ->helperText('Email unik untuk masuk ke panel admin.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib, format email valid, maksimal 255 karakter dan unik. Digunakan untuk autentikasi administrasi, bukan username portal penilai.')->label('Email')->email()->required()->maxLength(255)->unique(ignoreRecord: true),
            TextInput::make('password')
                ->helperText('Minimal 12 karakter; kosongkan saat edit jika tidak diubah.')
                ->hintIcon('heroicon-o-information-circle', 'Wajib saat membuat pengguna, maksimal 72 karakter. Saat edit, kolom kosong mempertahankan password lama; mengisi password baru mengganti kredensial login pengguna administrasi tersebut.')->label('Kata Sandi Baru')->password()->autocomplete('new-password')
                ->required(fn (string $operation): bool => $operation === 'create')->maxLength(72)
                ->rule(Password::min(12))->dehydrated(fn (?string $state): bool => filled($state))
                ->afterStateHydrated(fn (TextInput $component) => $component->state(null)),
            Select::make('custom_admin_role_id')->label('Peran khusus')->placeholder('Gunakan peran bawaan')
                ->options(fn (?User $record): array => CustomAdminRole::query()
                    ->where(fn (Builder $query) => $query->where('active', true)->orWhere('id', $record?->custom_admin_role_id))
                    ->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()->live()->disabled(fn (?User $record): bool => $record?->role === AdminRole::SuperAdministrator)
                ->helperText('Peran khusus menggantikan seluruh izin peran bawaan. Peran nonaktif menolak akses.'),
            Select::make('role')
                ->helperText('Pilih peran sesuai tugas dan kebutuhan akses.')
                ->hintIcon('heroicon-o-information-circle', 'SDM mengelola konfigurasi, akun, mapping dan publikasi. Pemantau melihat monitoring; Analis membaca hasil. Administrator Sistem dibuat melalui terminal tepercaya dan perannya tidak dapat diganti di form ini.')->label('Peran')->options(fn (?User $record): array => collect(AdminRole::cases())
                ->reject(fn (AdminRole $role): bool => $role === AdminRole::SuperAdministrator && $record?->role !== $role)
                ->mapWithKeys(fn (AdminRole $role): array => [$role->value => $role->label()])->all())
                ->disabled(fn (?User $record): bool => $record?->role === AdminRole::SuperAdministrator)
                ->visible(fn (Get $get): bool => blank($get('custom_admin_role_id')))->required(),
            Select::make('scope_unit_id')->label('Cakupan unit')->placeholder('Seluruh organisasi')
                ->options(fn (): array => OrganizationalUnit::orderBy('name')->pluck('name', 'id')->all())
                ->searchable()->live()->exists('organizational_units', 'id')->disabled(fn (?User $record): bool => $record?->role === AdminRole::SuperAdministrator)
                ->helperText('Jika dibatasi, hanya monitoring, kesiapan, hasil terpublikasi dan ekspor terkait yang diizinkan. Data memakai unit snapshot peserta.'),
            Toggle::make('scope_include_subunits')->label('Sertakan subunit')
                ->visible(fn (Get $get): bool => filled($get('scope_unit_id')))
                ->disabled(fn (?User $record): bool => $record?->role === AdminRole::SuperAdministrator)
                ->helperText('Mengikuti hierarki unit saat akses diperiksa.')->default(false),
            Toggle::make('active')
                ->helperText('Nonaktifkan untuk menghentikan akses administrasi.')
                ->hintIcon('heroicon-o-information-circle', 'Pengguna nonaktif tidak boleh mengakses panel. Data dan riwayat aktivitasnya tidak dihapus. Administrator Sistem tidak dapat dinonaktifkan melalui form ini.')->label('Aktif')->default(true)->disabled(fn (?User $record): bool => $record?->role === AdminRole::SuperAdministrator),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->stackedOnMobile()->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['customAdminRole', 'scopeUnit']))->columns([
            TextColumn::make('name')->label('Nama')->searchable()->sortable(),
            TextColumn::make('email')->label('Email')->searchable()->sortable(),
            TextColumn::make('role')->label('Peran')->badge()->state(fn (User $record): string => $record->roleLabel()),
            TextColumn::make('scopeUnit.name')->label('Cakupan')->placeholder('Seluruh organisasi')
                ->formatStateUsing(fn (string $state, User $record): string => $state.($record->scope_include_subunits ? ' + subunit' : ''))->wrap(),
            IconColumn::make('active')->label('Aktif')->boolean()->sortable(),
        ])->filters([
            SelectFilter::make('role')->label('Peran')->options(fn (): array => [
                ...collect(AdminRole::cases())->mapWithKeys(fn (AdminRole $role): array => [$role->value => $role->label()])->all(),
                ...CustomAdminRole::orderBy('name')->get()->mapWithKeys(fn (CustomAdminRole $role): array => ['custom:'.$role->id => $role->name])->all(),
            ])->query(fn (Builder $query, array $data): Builder => $query->when(filled($data['value'] ?? null), fn (Builder $users): Builder => str_starts_with($data['value'], 'custom:')
                    ? $users->where('custom_admin_role_id', (int) substr($data['value'], 7))
                    : $users->whereNull('custom_admin_role_id')->where('role', $data['value']))),
            TernaryFilter::make('active')->modifyFormFieldUsing(fn ($field) => $field->helperText('Saring pengguna aktif atau nonaktif.')->hintIcon('heroicon-o-information-circle', 'Hanya membatasi daftar pengguna. Tidak mengaktifkan atau menonaktifkan akun.'))->label('Aktif'),
        ])->recordActions([
            EditAction::make()->databaseTransaction()->after(fn (User $record) => AuditEntry::record('user.updated', $record, Auth::guard('web')->user(), ['role' => $record->roleLabel(), 'scope_unit_id' => $record->scope_unit_id, 'include_subunits' => $record->scope_include_subunits])),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageUsers::route('/')];
    }
}
