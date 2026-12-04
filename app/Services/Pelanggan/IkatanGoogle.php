<?php

namespace App\Services\Pelanggan;

use App\Models\AuditLog;
use App\Models\User;

/**
 * Melepas ikatan akun pelanggan dengan akun Google (`users.firebase_uid`) oleh
 * admin lab — satu pintu untuk API (`DELETE /pelanggan-akun/{user}/ikatan-google`)
 * dan aksi panel.
 *
 * Pelepasan OTOMATIS (atur-ulang sandi, akun dinonaktifkan/dianonimkan, anggota
 * dinonaktifkan) TIDAK lewat sini: di sana `firebase_uid` ikut dikosongkan di
 * `save()` yang sama, jadi `Diaudit` sudah mencatatnya di baris perubahan itu.
 */
class IkatanGoogle
{
    /** @return bool `true` bila ada ikatan yang dilepas, `false` bila memang tidak terikat. */
    public function lepas(User $akun, User $oleh, string $alasan): bool
    {
        $uidLama = $akun->firebase_uid;

        if ($uidLama === null) {
            return false;
        }

        // `tanpaAudit` + satu baris audit eksplisit: baris `Diaudit` biasa tidak
        // membawa alasan, dan dua baris untuk satu aksi membingungkan pembaca jejak.
        User::tanpaAudit(fn () => $akun->forceFill(['firebase_uid' => null])->save());

        AuditLog::create([
            'organization_id' => $akun->organization_id,
            'entity_type' => $akun->getTable(),
            'entity_id' => $akun->getKey(),
            'action' => AuditLog::ACTION_DIUBAH,
            'old_data' => ['firebase_uid' => $uidLama],
            'new_data' => ['firebase_uid' => null, 'alasan' => $alasan, 'peran_pelaku' => $oleh->role],
            'changed_by' => $oleh->getKey(),
            'note' => AuditLog::catatan('Ikatan Google dilepas oleh '.$oleh->role.' lab. Alasan: '.$alasan),
        ]);

        return true;
    }
}
