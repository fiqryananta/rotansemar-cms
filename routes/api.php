<?php

use App\Http\Controllers\Api\Mobile\V1\AuthController;
use App\Http\Controllers\Api\Mobile\V1\DashboardController;
use App\Http\Controllers\Api\Mobile\V1\FaskesController;
use App\Http\Controllers\Api\Mobile\V1\KegiatanPenyuluhanController;
use App\Http\Controllers\Api\Mobile\V1\KebutuhanController;
use App\Http\Controllers\Api\Mobile\V1\SemarJadwalController;
use App\Http\Controllers\Api\Mobile\V1\SemarPenyuluhanController;
use App\Http\Controllers\Api\Mobile\V1\WilkerController;
use Illuminate\Support\Facades\Route;

Route::prefix('mobile/v1')->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/me', [AuthController::class, 'me']);

        Route::get('/dashboard/summary', [DashboardController::class, 'summary']);

        Route::get('/faskes/list', [FaskesController::class, 'faskesList']);
        Route::get('/faskes/patients', [FaskesController::class, 'patients']);
        Route::get('/faskes/patients/{pasien}', [FaskesController::class, 'show']);
        Route::get('/faskes/medication-pickups', [FaskesController::class, 'medicationPickups']);
        Route::patch('/faskes/medication-pickups/{pickup}/status', [FaskesController::class, 'updateMedicationPickupStatus']);
        Route::get('/faskes/visit-results', [FaskesController::class, 'visitResults']);
        Route::post('/faskes/visit-results', [FaskesController::class, 'storeVisitResult']);

        // Bridging Semar Betul: jadwal pengambilan obat (tab Faskes).
        Route::get('/faskes/semar-jadwal', [SemarJadwalController::class, 'index']);
        Route::get('/faskes/semar-jadwal/faskes', [SemarJadwalController::class, 'faskes']);
        Route::post('/faskes/semar-jadwal', [SemarJadwalController::class, 'store']);
        Route::get('/faskes/semar-jadwal/{jadwal}', [SemarJadwalController::class, 'show'])
            ->whereNumber('jadwal');
        Route::post('/faskes/semar-jadwal/{jadwal}/realisasi', [SemarJadwalController::class, 'realisasi'])
            ->whereNumber('jadwal');

        Route::get('/wilker/patients', [WilkerController::class, 'patients']);
        Route::get('/wilker/semar-patients', [WilkerController::class, 'semarPatients']);
        Route::get('/wilker/semar-visit-candidates', [WilkerController::class, 'semarVisitCandidates']);
        Route::get('/wilker/patients/{pasien}', [WilkerController::class, 'show']);

        // Bridging hasil kunjungan Semar Betul (4 jenis).
        Route::get('/wilker/semar-visits/options', [WilkerController::class, 'semarVisitOptions']);
        Route::get('/wilker/semar-visits', [WilkerController::class, 'semarVisits']);
        Route::post('/wilker/semar-visits', [WilkerController::class, 'storeSemarVisit']);
        Route::get('/wilker/semar-visits/{jenis}/{id}', [WilkerController::class, 'semarVisitDetail'])
            ->whereNumber('id');
        Route::patch('/wilker/semar-visits/{jenis}/{id}', [WilkerController::class, 'updateSemarVisit'])
            ->whereNumber('id');
        Route::delete('/wilker/semar-visits/{jenis}/{id}', [WilkerController::class, 'destroySemarVisit'])
            ->whereNumber('id');
        Route::get('/kegiatan-penyuluhan', [KegiatanPenyuluhanController::class, 'index']);
        Route::get('/kegiatan-penyuluhan/options', [KegiatanPenyuluhanController::class, 'options']);
        Route::get('/kegiatan-penyuluhan/kelurahan', [KegiatanPenyuluhanController::class, 'kelurahan']);
        Route::get('/kegiatan-penyuluhan/pasien', [KegiatanPenyuluhanController::class, 'patients']);
        Route::get('/kegiatan-penyuluhan/{kegiatanPenyuluhan}', [KegiatanPenyuluhanController::class, 'show']);
        Route::post('/kegiatan-penyuluhan', [KegiatanPenyuluhanController::class, 'store']);
        Route::post('/kegiatan-penyuluhan/{kegiatanPenyuluhan}', [KegiatanPenyuluhanController::class, 'update']);
        Route::delete('/kegiatan-penyuluhan/{kegiatanPenyuluhan}', [KegiatanPenyuluhanController::class, 'destroy']);

        // Bridging Semar Betul: list, tambah, ubah, hapus penyuluhan.
        Route::get('/semar/penyuluhan/options', [SemarPenyuluhanController::class, 'options']);
        Route::get('/semar/penyuluhan', [SemarPenyuluhanController::class, 'index']);
        Route::post('/semar/penyuluhan', [SemarPenyuluhanController::class, 'store']);
        Route::post('/semar/penyuluhan/{semarPenyuluhan}', [SemarPenyuluhanController::class, 'update'])
            ->whereNumber('semarPenyuluhan');
        Route::delete('/semar/penyuluhan/{semarPenyuluhan}', [SemarPenyuluhanController::class, 'destroy'])
            ->whereNumber('semarPenyuluhan');

        Route::get('/kebutuhans', [KebutuhanController::class, 'index']);
        Route::get('/kebutuhans/{pasienKebutuhan}', [KebutuhanController::class, 'show']);
        Route::patch('/kebutuhans/{pasienKebutuhan}/verify', [KebutuhanController::class, 'verify']);
        Route::post('/kebutuhans/{pasienKebutuhan}/follow-ups', [KebutuhanController::class, 'addFollowUp']);
        Route::patch('/kebutuhans/{pasienKebutuhan}/mark-done', [KebutuhanController::class, 'markDone']);
    });
});
