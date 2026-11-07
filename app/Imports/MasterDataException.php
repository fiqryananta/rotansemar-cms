<?php

namespace App\Imports;

use RuntimeException;

/**
 * Nama master data di file import tidak ditemukan (atau relasinya tidak cocok).
 *
 * Dilempar dari PasienImport supaya barisnya dilewati dengan pesan berbahasa
 * Indonesia yang menyebut kolom mana yang salah, bukan pesan SQL.
 */
class MasterDataException extends RuntimeException
{
}
