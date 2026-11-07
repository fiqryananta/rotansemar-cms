<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class KegiatanPenyuluhan extends Model
{
    protected $fillable = [
        'kecamatan_id',
        'kelurahan_id',
        'pasien_id',
        'nama_kegiatan',
        'tanggal_kegiatan',
        'jabatan',
        'materi',
        'media_penyuluhan',
        'uraian_kegiatan',
        'lokasi_kegiatan',
        'koordinat_lokasi',
        'sasaran',
        'lingkup',
        'jumlah_sasaran',
        'foto_kegiatan',
    ];

    protected $casts = [
        'tanggal_kegiatan' => 'date',
        'jumlah_sasaran' => 'integer',
        'foto_kegiatan' => 'array',
    ];

    public function kecamatan(): BelongsTo
    {
        return $this->belongsTo(Kecamatan::class);
    }

    public function kelurahan(): BelongsTo
    {
        return $this->belongsTo(Kelurahan::class);
    }

    public function pasien(): BelongsTo
    {
        return $this->belongsTo(Pasien::class);
    }
}
