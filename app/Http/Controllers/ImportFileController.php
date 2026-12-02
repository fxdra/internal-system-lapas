<?php

namespace App\Http\Controllers;

use App\Models\Wbp;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Support\Facades\DB;
use App\Helpers\WbpHelper;
use App\Models\Kamar;
use App\Services\KamarService;
use Illuminate\Support\Facades\Log;
use App\Services\HaloMinnaAccessCodeService;

class ImportFileController extends Controller
{
    public function import(Request $request)
    {
        $request->validate([
            'file_excel'  => 'required|mimes:xls,xlsx,csv|max:10240',
            'import_mode' => 'required|in:append,update'
        ]);

        $file = $request->file('file_excel');

        $spreadsheet = IOFactory::load(
            $file->getPathname()
        );

        $rows = $spreadsheet
            ->getActiveSheet()
            ->toArray();

        $mode = $request->input('import_mode', 'append');

        $start = 1;
        $maxData = 2000;

        $inserted = 0;
        $updated = 0;
        $skipped = 0;
        $notFound = 0;
        $errors = [];

        $notFoundRows = [];

        $excelNoRegs = [];

        try {

            for ($i = $start; $i < count($rows); $i++) {

                if (
                    ($inserted + $updated + $skipped + $notFound)
                    >= $maxData
                ) {
                    break;
                }

                try {

                    $noReg = trim((string) ($rows[$i][1] ?? ''));

                    if ($noReg !== null) {
                        $excelNoRegs[] = $noReg;
                    }

                    // Each row has its own transaction. If SIMPROIN registration
                    // fails, the WBP change for this row is rolled back while
                    // other valid rows can still be imported.
                    $result = DB::transaction(function () use ($rows, $i, $mode) {
                        return $this->importRow($rows[$i], $mode);
                    });

                    switch ($result) {

                        case 'inserted':
                            $inserted++;
                            break;

                        case 'updated':
                            $updated++;
                            break;

                        case 'skipped':
                            $skipped++;
                            break;

                        case 'not_found':
                            $notFound++;

                            $notFoundRows[] = [
                                'row' => $i + 1,
                                'no_reg_instansi' => $noReg,
                                'nama' => trim((string) ($rows[$i][2] ?? '')),
                            ];

                            break;
                    }
                } catch (\Throwable $e) {

                    $errors[] = [
                        'row'   => $i + 1,
                        'error' => $e->getMessage()
                    ];

                    // lanjut ke baris berikutnya
                    continue;
                }
            }

            $excelNoRegs = array_unique($excelNoRegs);

            $missing = collect();

            if ($mode === 'update') {

                $missing = Wbp::select(
                    'id',
                    'no_reg_instansi',
                    'nama',
                    'status_wbp'
                )
                    ->whereNotIn(
                        'no_reg_instansi',
                        $excelNoRegs
                    )
                    ->orderBy('nama')
                    ->get();
            }
        } catch (\Throwable $e) {

            return response()->json([
                'status'  => false,
                'message' => 'Import gagal.',
                'error'   => $e->getMessage()
            ], 500);
        }

        return response()->json([

            'status' => true,

            'message' => 'Import data WBP berhasil.',

            'mode' => strtoupper($mode),

            'inserted' => $inserted,
            'updated' => $updated,
            'skipped' => $skipped,
            'not_found' => $notFound,

            'total_processed' =>
            $inserted
                + $updated
                + $skipped
                + $notFound,

            'error_count' => count($errors),
            'errors' => $errors,

            'not_found_count' => count($notFoundRows),
            'not_found_rows' => $notFoundRows,

            'missing_count' => $missing->count(),

            'missing' => $missing->map(function ($item) {
                return [
                    'id' => $item->id,
                    'no_reg_instansi' => $item->no_reg_instansi,
                    'nama' => $item->nama,
                    'status_wbp' => $item->status_wbp,
                ];
            })->values(),

        ]);
    }

    private function importRow(array $row, string $mode): string
    {

        // HELPER NILAI
        $val = function ($v) {
            if ($v === null) {
                return null;
            }

            $v = trim((string) $v);

            return $v === '' ? null : $v;
        };

        Log::info('IMPORT WBP ROW', [
            'row' => $row,
        ]);

        // HELPER TANGGAL
        $parseDate = function ($value) {

            if (
                $value === null ||
                trim((string) $value) === ''
            ) {
                return null;
            }

            try {

                // Tanggal dari Excel dalam bentuk serial number
                if (is_numeric($value)) {

                    return \PhpOffice\PhpSpreadsheet\Shared\Date
                        ::excelToDateTimeObject($value)
                        ->format('Y-m-d');
                }

                // Tanggal dalam bentuk string
                $ts = strtotime($value);

                if ($ts === false) {
                    throw new \Exception();
                }

                return date('Y-m-d', $ts);
            } catch (\Exception $e) {

                throw new \Exception(
                    "Format tanggal tidak valid: {$value}"
                );
            }
        };

        // IDENTITAS
        $no_reg = $val(
            $row[1] ?? null
        );

        if (!$no_reg) {
            throw new \Exception(
                "No Registrasi Instansi wajib diisi."
            );
        }

        $nama = $val(
            $row[2] ?? null
        );

        if (!$nama) {
            throw new \Exception(
                "Nama WBP wajib diisi."
            );
        }

        $negara = $val(
            $row[3] ?? null
        );

        $agama = $val(
            $row[4] ?? null
        );

        $jenis_kejahatan = $val(
            $row[5] ?? null
        );

        // DATA KLINIK
        $tempat_lahir = $val(
            $row[6] ?? null
        );

        $tgl_lahir = $parseDate(
            $row[7] ?? null
        );

        $nik = $val(
            $row[8] ?? null
        );

        // Tanggal masuk lapas termasuk data klinik
        $tgl_masuk_lapas = $parseDate(
            $row[12] ?? null
        );

        // PERKARA
        $pasal = $val(
            $row[9] ?? null
        );

        $putusan = $val(
            $row[10] ?? null
        );

        $putusan_bulan = $val(
            $row[11] ?? null
        );

        if (
            $putusan_bulan !== null &&
            !ctype_digit((string) $putusan_bulan)
        ) {
            throw new \Exception(
                "Putusan (bulan) harus berupa angka. Nilai: {$putusan_bulan}."
            );
        }

        // SUBSIDER
        $subsider_bulan = $val(
            $row[13] ?? null
        );

        $subsider_tahun = $val(
            $row[14] ?? null
        );

        $subsider_hari = $val(
            $row[15] ?? null
        );


        // DENDA SUBSIDER
        $denda_subsider = $val(
            $row[16] ?? null
        );

        if ($denda_subsider !== null) {

            $denda_subsider = str_replace(
                ['Rp.', 'Rp', 'rp.', 'rp'],
                '',
                $denda_subsider
            );

            $denda_subsider = trim(
                $denda_subsider
            );

            $denda_subsider = str_replace(
                ',',
                '',
                $denda_subsider
            );

            if (!is_numeric($denda_subsider)) {
                throw new \Exception(
                    "Denda subsider harus berupa nominal angka. Nilai: {$row[16]}"
                );
            }

            $denda_subsider = (int) $denda_subsider;
        }

        // EKSPIRASI
        $ekspirasi = $parseDate(
            $row[17] ?? null
        );

        // LOKASI WBP
        $lokasi_blok = $val(
            $row[18] ?? null
        );

        $lokasi_sel = $val(
            $row[19] ?? null
        );

        // STATUS WBP
        $status_wbp = $this->resolveInitialStatus(
            $row
        );

        $klasifikasi_wbp = $val(
            $row[22] ?? null
        );

        // MASA PIDANA
        $masa_1_3 = $parseDate(
            $row[23] ?? null
        );

        $masa_1_2 = $parseDate(
            $row[24] ?? null
        );

        $masa_2_3 = $parseDate(
            $row[25] ?? null
        );

        // REMISI
        $total_bulan_remisi = $val(
            $row[26] ?? null
        );

        $total_hari_remisi = $val(
            $row[27] ?? null
        );


        // FOTO WBP
        $foto_wbp = $val(
            $row[28] ?? null
        );



        // DATA YANG DIIMPORT
        // Digunakan untuk APPEND dan UPDATE

        $masterData = [

            // IDENTITAS
            'nama' => $nama,
            'negara' => $negara,
            'agama' => $agama,
            'jenis_kejahatan' => $jenis_kejahatan,

            // DATA KLINIK
            'tempat_lahir' => $tempat_lahir,
            'tgl_lahir' => $tgl_lahir,
            'nik' => $nik,
            'tgl_masuk_lapas' => $tgl_masuk_lapas,

            // PERKARA
            'pasal' => $pasal,
            'putusan' => $putusan,
            'putusan_bulan' => $putusan_bulan,

            // PIDANA TAMBAHAN / SUBSIDER
            'subsider_bulan' => $subsider_bulan,
            'subsider_tahun' => $subsider_tahun,
            'subsider_hari' => $subsider_hari,
            'denda_subsider' => $denda_subsider,

            // EKSPIRASI
            'ekspirasi' => $ekspirasi,

            // LOKASI
            'lokasi_blok' => $lokasi_blok,
            'lokasi_sel' => $lokasi_sel,

            // STATUS WBP
            'status_wbp' => $status_wbp,
            'klasifikasi_wbp' => $klasifikasi_wbp,

            // MASA PIDANA
            'masa_1_3' => $masa_1_3,
            'masa_1_2' => $masa_1_2,
            'masa_2_3' => $masa_2_3,

            // REMISI
            'total_bulan_remisi' => $total_bulan_remisi,
            'total_hari_remisi' => $total_hari_remisi,

            // FOTO WBP
            'foto_wbp' => $foto_wbp,
        ];

        // APPEND
        if ($mode === 'append') {

            $existing = Wbp::where(
                'no_reg_instansi',
                $no_reg
            )->first();

            if ($existing) {
                // Tetap lengkapi kode akses jika WBP aktif belum memilikinya.
                app(HaloMinnaAccessCodeService::class)->ensureForWbp($existing);

                return 'skipped';
            }

            $wbp = Wbp::create(
                array_merge(
                    [
                        'no_reg_instansi' => $no_reg,
                    ],
                    $masterData
                )
            );

            app(HaloMinnaAccessCodeService::class)->ensureForWbp($wbp);

            return 'inserted';
        }

        // UPDATE
        if ($mode === 'update') {

            $existing = Wbp::where(
                'no_reg_instansi',
                $no_reg
            )->first();

            if (!$existing) {
                return 'not_found';
            }

            $existing->update(
                $masterData
            );

            $existing->refresh();

            app(HaloMinnaAccessCodeService::class)->ensureForWbp($existing);

            return 'updated';
        }

        // MODE IMPORT TIDAK VALID
        throw new \InvalidArgumentException(
            "Mode import tidak valid: {$mode}"
        );
    }

    public function preview(Request $request)
    {
        $request->validate([
            'file_excel'  => 'required|mimes:xls,xlsx,csv|max:10240',
            'import_mode' => 'required|in:append,update'
        ]);

        $file = $request->file('file_excel');

        $spreadsheet = IOFactory::load(
            $file->getPathname()
        );

        $rows = $spreadsheet
            ->getActiveSheet()
            ->toArray();

        $mode = $request->input('import_mode');

        // Header ada di index 0, data mulai dari index 1
        $start = 1;

        $total    = 0;
        $insert   = 0;
        $update   = 0;
        $skip     = 0;
        $notFound = 0;
        $invalid  = 0;

        // Detail No. Registrasi yang tidak ditemukan
        $notFoundRows = [];

        for ($i = $start; $i < count($rows); $i++) {

            // Hitung seluruh baris data Excel
            $total++;

            try {

                $noReg = trim((string) ($rows[$i][1] ?? ''));
                $nama = trim((string) ($rows[$i][2] ?? ''));

                if ($noReg === '') {
                    $invalid++;
                    continue;
                }

                $exists = Wbp::where(
                    'no_reg_instansi',
                    $noReg
                )->exists();

                if ($mode === 'append') {

                    if ($exists) {

                        $skip++;

                        $result = 'skip';
                    } else {

                        $insert++;

                        $result = 'insert';
                    }
                } elseif ($mode === 'update') {

                    if ($exists) {

                        $update++;

                        $result = 'update';
                    } else {

                        $notFound++;

                        $result = 'not_found';

                        $notFoundRows[] = [
                            'row' => $i + 1,
                            'no_reg_instansi' => $noReg,
                            'nama' => $nama,
                        ];
                    }
                }
            } catch (\Throwable $e) {

                $invalid++;
            }
        }

        return response()->json([

            'status'  => true,
            'mode'    => strtoupper($mode),

            'total'   => $total,

            'insert'  => $insert,
            'update'  => $update,
            'skip'    => $skip,
            'not_found' => $notFound,

            'invalid' => $invalid,

            'not_found_rows' => $notFoundRows,
        ]);
    }

    private function resolveInitialStatus(array $row): string
    {
        $status = trim(
            (string) ($row[21] ?? '')
        );

        // Excel menggunakan string "null"
        // untuk nilai kosong
        if (
            $status === '' ||
            strtolower($status) === 'null'
        ) {
            return 'AKTIF';
        }

        $status = strtoupper($status);

        $valid = [
            'AKTIF',
            'BON',
            'SAKIT',
            'PINDAH UPT',
            'PULANG',
            'MENINGGAL',
        ];

        return in_array(
            $status,
            $valid,
            true
        )
            ? $status
            : 'AKTIF';
    }
}
