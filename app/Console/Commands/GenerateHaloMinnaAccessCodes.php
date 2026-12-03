<?php

namespace App\Console\Commands;

use App\Models\Wbp;
use App\Services\HaloMinnaAccessCodeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class GenerateHaloMinnaAccessCodes extends Command
{
    protected $signature = 'halo-minna:generate-access-codes
                            {--dry-run : Hanya menghitung data tanpa membuat kode akses}';

    protected $description = 'Generate kode akses Halo Minna untuk WBP aktif yang belum terdaftar';

    public function handle(HaloMinnaAccessCodeService $service): int
    {
        $query = Wbp::where('status_wbp', 'AKTIF')
            ->whereNotExists(function ($subquery) {
                $subquery->select(DB::raw(1))
                    ->from('simproin_wbp')
                    ->whereColumn('simproin_wbp.wbp_id', 'wbps.id');
            });

        $total = $query->count();

        $this->info("WBP aktif yang belum terdaftar: {$total}");

        if ($total === 0) {
            $this->info('Tidak ada data yang perlu diproses.');
            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->warn('Dry-run: tidak ada perubahan database.');
            return self::SUCCESS;
        }

        if (!$this->confirm("Buat registrasi dan kode akses untuk {$total} WBP?")) {
            $this->warn('Proses dibatalkan.');
            return self::SUCCESS;
        }

        $berhasil = 0;
        $gagal = 0;

        $query->chunkById(100, function ($wbps) use (
            $service,
            &$berhasil,
            &$gagal
        ) {
            foreach ($wbps as $wbp) {
                try {
                    $registrasi = $service->ensureForWbp($wbp);

                    if ($registrasi && filled($registrasi->kode_akses)) {
                        $berhasil++;
                    } else {
                        $gagal++;
                        $this->error("WBP ID {$wbp->id}: tidak berhasil dibuat.");
                    }
                } catch (Throwable $e) {
                    $gagal++;
                    report($e);

                    $this->error(
                        "WBP ID {$wbp->id}: {$e->getMessage()}"
                    );
                }
            }
        });

        $this->newLine();
        $this->table(
            ['Keterangan', 'Jumlah'],
            [
                ['Berhasil', $berhasil],
                ['Gagal', $gagal],
                ['Target awal', $total],
            ]
        );

        return $gagal > 0 ? self::FAILURE : self::SUCCESS;
    }
}
