<?php

namespace App\Filament\Resources\Equipment\Pages;

use App\Filament\Concerns\HakTulisPanel;
use App\Filament\Resources\Equipment\EquipmentResource;
use App\Models\Equipment;
use App\Models\User;
use App\Services\Pelanggan\PenerbitKodeAkses;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditEquipment extends EditRecord
{
    protected static string $resource = EquipmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Kode akses lacak satu alat (4 Des 2026). Jalur yang sama dengan API
            // (`PenerbitKodeAkses`): satu kode aktif, audit tanpa hash. Aksi tulis
            // kustom → wajib `HakTulisPanel` (super admin di panel baca saja).
            Action::make('buatKodeAkses')
                ->label('Buat kode akses')
                ->icon('heroicon-o-key')
                ->visible(fn (Equipment $record): bool => HakTulisPanel::boleh() && $record->customer_id !== null)
                ->requiresConfirmation()
                ->modalDescription('Kode lama (kalau ada) langsung dicabut. Kode baru hanya ditampilkan sekali.')
                ->action(function (Equipment $record): void {
                    $hasil = app(PenerbitKodeAkses::class)->terbitkan($record, User::yangLogin() ?? abort(403));

                    Notification::make()
                        ->success()
                        ->title('Kode akses: '.$hasil['kode'])
                        ->body('Salin dan berikan ke pelanggan sekarang. Kode ini tidak bisa ditampilkan lagi.')
                        ->persistent()
                        ->send();
                }),
            Action::make('cabutKodeAkses')
                ->label('Cabut kode akses')
                ->icon('heroicon-o-no-symbol')
                ->color('danger')
                ->visible(fn (Equipment $record): bool => HakTulisPanel::boleh()
                    && app(PenerbitKodeAkses::class)->aktif($record) !== null)
                ->requiresConfirmation()
                ->action(function (Equipment $record): void {
                    app(PenerbitKodeAkses::class)->cabut($record, User::yangLogin() ?? abort(403));

                    Notification::make()->success()->title('Kode akses dicabut.')->send();
                }),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
