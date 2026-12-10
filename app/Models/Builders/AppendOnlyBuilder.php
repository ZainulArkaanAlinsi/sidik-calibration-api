<?php

namespace App\Models\Builders;

use App\Models\Concerns\AppendOnly;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Builder Eloquent untuk model `AppendOnly`: semua jalur tulis MASSAL
 * (`Model::query()->update()/delete()/upsert()/increment()/touch()/truncate()`,
 * termasuk lewat relasi) melewati penjaga model dulu. Ini padanan di tingkat
 * aplikasi untuk trigger DB, yang tidak ada di TiDB.
 *
 * Yang TIDAK terjaga (tidak bisa dijaga dari sini): `DB::table(...)`,
 * `->toBase()`/`->getQuery()` lalu tulis, SQL mentah, aksi FK berantai.
 * Inilah alasan trigger MySQL dipertahankan sebagai pertahanan berlapis.
 *
 * @template TModel of \Illuminate\Database\Eloquent\Model
 *
 * @extends Builder<TModel>
 */
class AppendOnlyBuilder extends Builder
{
    public function update(array $values)
    {
        $this->jagaUbah($values);

        return parent::update($values);
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        $baris = array_is_list($values) ? ($values[0] ?? []) : $values;
        $this->jagaUbah($this->kolomKeNilai($update ?? array_keys((array) $baris)));

        return parent::upsert($values, $uniqueBy, $update);
    }

    public function touch($column = null)
    {
        $this->jagaUbah($this->kolomKeNilai($column === null ? ['updated_at'] : (array) $column));

        return parent::touch($column);
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        $this->jagaUbah($this->kolomKeNilai([$column, ...array_keys($extra)]));

        return parent::increment($column, $amount, $extra);
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        $this->jagaUbah($this->kolomKeNilai([$column, ...array_keys($extra)]));

        return parent::decrement($column, $amount, $extra);
    }

    public function incrementEach(array $columns, array $extra = [])
    {
        $this->jagaUbah($this->kolomKeNilai([...array_keys($columns), ...array_keys($extra)]));

        return parent::incrementEach($columns, $extra);
    }

    public function decrementEach(array $columns, array $extra = [])
    {
        $this->jagaUbah($this->kolomKeNilai([...array_keys($columns), ...array_keys($extra)]));

        return parent::decrementEach($columns, $extra);
    }

    /** @param array<string, mixed> $values */
    public function updateFrom(array $values)
    {
        $this->jagaUbah($values);

        return $this->toBase()->updateFrom($values);
    }

    public function delete()
    {
        $this->jagaHapus();

        return parent::delete();
    }

    public function forceDelete()
    {
        $this->jagaHapus();

        return parent::forceDelete();
    }

    public function onDelete(Closure $callback)
    {
        $this->jagaHapus();

        return parent::onDelete($callback);
    }

    public function truncate(): never
    {
        throw new LogicException($this->model::class.' append-only: truncate ditolak.');
    }

    /**
     * @param  list<mixed>  $kolom
     * @return array<string, null>
     */
    private function kolomKeNilai(array $kolom): array
    {
        return array_fill_keys(array_filter($kolom, is_string(...)), null);
    }

    /** @param array<string, mixed> $nilai */
    private function jagaUbah(array $nilai): void
    {
        $bersih = [];

        foreach ($nilai as $k => $v) {
            $bersih[str_contains((string) $k, '.') ? substr((string) $k, strrpos((string) $k, '.') + 1) : (string) $k] = $v;
        }

        /** @var AppendOnly $model */
        $model = $this->model;
        $model->tolakUbahMassal($bersih, $this);
    }

    private function jagaHapus(): void
    {
        /** @var AppendOnly $model */
        $model = $this->model;
        $model->tolakHapusMassal();
    }
}
