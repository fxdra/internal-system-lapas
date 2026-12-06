<?php

namespace App\Http\Controllers;

use App\Models\Wbp;
use App\Models\Kamar;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Support\Facades\DB;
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

        if (empty($rows)) {
            return response()->json([
                'status' => false,
                'message' => 'File Excel tidak memiliki data.',
            ], 422);
        }

        try {
            $headerMap = $this->buildHeaderMap($rows[0]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        $requiredHeaders = [
            'no_reg_instansi',
            'nama',
            'negara',
            'agama',
            'jenis_kejahatan',
            'tempat_lahir',
            'tgl_lahir',
            'nik',
            'pasal',
            'putusan',
            'putusan_bulan',
            'tgl_masuk_lapas',
            'subsider_bulan',
            'subsider_tahun',
            'subsider_hari',
            'denda_subsider',
            'ekspirasi',
            'status_wbp',
            'klasifikasi_wbp',
            'masa_1_3',
            'masa_1_2',
            'masa_2_3',
            'total_bulan_remisi',
            'total_hari_remisi',
            'foto_wbp',
            'kamar_id',
        ];

        $missingHeaders = array_values(array_filter(
            $requiredHeaders,
            fn($header) => !isset($headerMap[$header])
        ));

        if (!empty($missingHeaders)) {
            return response()->json([
                'status' => false,
                'message' => 'Header Excel tidak lengkap.',
                'missing_headers' => $missingHeaders,
            ], 422);
        }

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

        // Kumpulkan seluruh nomor registrasi dari file Excel.
        // Termasuk baris yang nantinya gagal validasi.
        for ($i = 1; $i < count($rows); $i++) {
            $noReg = trim((string) $this->getColumnValue(
                $rows[$i],
                $headerMap,
                'no_reg_instansi'
            ));

            if ($noReg !== '') {
                $excelNoRegs[] = $noReg;
            }
        }

        $excelNoRegs = array_unique($excelNoRegs);

        $processedRows = 0;

        try {
            for ($i = 1; $i < count($rows); $i++) {

                $row = $rows[$i];

                // Lewati baris kosong
                if (empty(array_filter($row, function ($value) {
                    return $value !== null && trim((string) $value) !== '';
                }))) {
                    continue;
                }

                // Maksimal 2.000 baris data, termasuk yang invalid
                if ($processedRows >= $maxData) {
                    break;
                }

                $processedRows++;

                try {
                    $noReg = trim((string) $this->getColumnValue(
                        $row,
                        $headerMap,
                        'no_reg_instansi'
                    ));

                    // Setiap baris diproses dalam transaksi tersendiri.
                    $result = DB::transaction(function () use ($row, $mode, $headerMap) {
                        return $this->importRow(
                            $row,
                            $mode,
                            $headerMap
                        );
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
                                'nama' => trim((string) $this->getColumnValue(
                                    $row,
                                    $headerMap,
                                    'nama'
                                )),
                            ];
                            break;
                    }
                } catch (\Throwable $e) {
                    $errors[] = [
                        'row' => $i + 1,
                        'error' => $e->getMessage(),
                    ];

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

            'total_processed' => $processedRows,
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

    private function importRow(array $row, string $mode, array $headerMap): string
    {

        // HELPER NILAI
        $val = function ($v) {
            if ($v === null) {
                return null;
            }

            $v = trim((string) $v);

            if ($v === '' || strtolower($v) === 'null') {
                return null;
            }

            return $v === '' ? null : $v;
        };

        $column = function (string $header) use ($row, $headerMap, $val) {
            return $val(
                $this->getColumnValue($row, $headerMap, $header)
            );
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
        $no_reg = $column('no_reg_instansi');

        if (!$no_reg) {
            throw new \Exception('No Registrasi Instansi wajib diisi.');
        }

        $nama = $column('nama');

        if (!$nama) {
            throw new \Exception(
                "Nama WBP wajib diisi."
            );
        }

        $negara = $column('negara');
        $agama = $column('agama');
        $jenis_kejahatan = $column('jenis_kejahatan');

        // DATA KLINIK
        $tempat_lahir = $column('tempat_lahir');
        $tgl_lahir = $parseDate($column('tgl_lahir'));
        $nik = $column('nik');
        $tgl_masuk_lapas = $parseDate($column('tgl_masuk_lapas'));


        // PERKARA
        $pasal = $column('pasal');
        $putusan = $column('putusan');
        $putusan_bulan = $column('putusan_bulan');

        if (
            $putusan_bulan !== null &&
            !ctype_digit((string) $putusan_bulan)
        ) {
            throw new \Exception(
                "Putusan (bulan) harus berupa angka. Nilai: {$putusan_bulan}."
            );
        }

        // SUBSIDER
        $subsider_bulan = $column('subsider_bulan');
        $subsider_tahun = $column('subsider_tahun');
        $subsider_hari = $column('subsider_hari');

        // DENDA SUBSIDER
        $denda_subsider = $column('denda_subsider');

        if ($denda_subsider !== null) {
            $denda_subsider = str_ireplace(
                ['Rp.', 'Rp'],
                '',
                $denda_subsider
            );

            $denda_subsider = trim($denda_subsider);

            $denda_subsider = str_replace(
                ',',
                '',
                $denda_subsider
            );

            if (!is_numeric($denda_subsider)) {
                throw new \Exception(
                    "Denda subsider harus berupa nominal angka. Nilai: {$denda_subsider}"
                );
            }

            $denda_subsider = (int) $denda_subsider;
        }

        // EKSPIRASI
        $ekspirasi = $parseDate(
            $column('ekspirasi')
        );

        // LOKASI DAN KAMAR
        $kamarIdValue = $column('kamar_id');

        if (
            !$kamarIdValue ||
            !ctype_digit($kamarIdValue) ||
            (int) $kamarIdValue <= 0
        ) {
            throw new \Exception(
                'kamar_id wajib diisi dengan ID kamar berupa angka bulat yang valid.'
            );
        }

        $statusKamarExcel = $column('status_kamar');

        $kamarData = $this->resolveKamarData(
            (int) $kamarIdValue,
            $statusKamarExcel
        );

        $kamar = $kamarData['kamar'];

        $lokasi_blok = $kamarData['lokasi_blok'];
        $lokasi_sel = $kamarData['lokasi_sel'];
        $status_kamar = $kamarData['status_kamar'];

        // STATUS WBP
        $status_wbp = $this->resolveInitialStatus(
            $column('status_wbp')
        );

        $klasifikasi_wbp = $column('klasifikasi_wbp');

        // MASA PIDANA
        $masa_1_3 = $parseDate(
            $column('masa_1_3')
        );

        $masa_1_2 = $parseDate(
            $column('masa_1_2')
        );

        $masa_2_3 = $parseDate(
            $column('masa_2_3')
        );

        // REMISI
        $total_bulan_remisi = $column('total_bulan_remisi');
        $total_hari_remisi = $column('total_hari_remisi');

        // FOTO WBP
        $foto_wbp = $column('foto_wbp');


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
            'kamar_id' => (int) $kamarIdValue,
            'lokasi_blok' => $lokasi_blok,
            'lokasi_sel' => $lokasi_sel,
            'status_kamar' => $status_kamar,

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

    private function resolveKamarData(
        int $kamarId,
        ?string $statusKamarExcel
    ): array {
        $kamar = Kamar::query()->find($kamarId);

        if (!$kamar) {
            throw new \Exception(
                "Kamar dengan ID {$kamarId} tidak ditemukan."
            );
        }

        $kodeBlok = strtoupper(
            trim((string) $kamar->kode_blok)
        );

        $nomorKamar = null;

        if ($kodeBlok === 'B') {
            if (!preg_match(
                '/^KAMAR\s+(\d+)$/i',
                trim((string) $kamar->lokasi_sel),
                $matches
            )) {
                throw new \Exception(
                    "Format lokasi sel kamar Blok B tidak valid. ID kamar: {$kamarId}"
                );
            }

            $nomorKamar = (int) $matches[1];
        }

        $isBlokBKamar1Sampai12 =
            $kodeBlok === 'B' &&
            $nomorKamar !== null &&
            $nomorKamar >= 1 &&
            $nomorKamar <= 12;

        $statusKamar = $isBlokBKamar1Sampai12
            ? 'Tertutup'
            : ($statusKamarExcel ?: 'Terbuka');

        if (!in_array(
            $statusKamar,
            ['Terbuka', 'Tertutup'],
            true
        )) {
            throw new \Exception(
                "Status kamar tidak valid: {$statusKamar}"
            );
        }

        return [
            'kamar' => $kamar,
            'lokasi_blok' => $kamar->lokasi_blok,
            'lokasi_sel' => $kamar->lokasi_sel,
            'status_kamar' => $statusKamar,
        ];
    }

    public function preview(Request $request)
    {
        $request->validate([
            'file_excel'  => 'required|mimes:xls,xlsx,csv|max:5120',
            'import_mode' => 'required|in:append,update'
        ]);

        $file = $request->file('file_excel');

        $spreadsheet = IOFactory::load(
            $file->getPathname()
        );

        $rows = $spreadsheet
            ->getActiveSheet()
            ->toArray();

        if (empty($rows)) {
            return response()->json([
                'status' => false,
                'message' => 'File Excel tidak memiliki data.'
            ], 422);
        }

        // HEADER
        try {
            $headerMap = $this->buildHeaderMap($rows[0]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        // HEADER WAJIB
        $requiredHeaders = [
            'no_reg_instansi',
            'nama',
            'negara',
            'agama',
            'jenis_kejahatan',
            'tempat_lahir',
            'tgl_lahir',
            'nik',
            'pasal',
            'putusan',
            'putusan_bulan',
            'tgl_masuk_lapas',
            'subsider_bulan',
            'subsider_tahun',
            'subsider_hari',
            'denda_subsider',
            'ekspirasi',
            'status_wbp',
            'klasifikasi_wbp',
            'masa_1_3',
            'masa_1_2',
            'masa_2_3',
            'total_bulan_remisi',
            'total_hari_remisi',
            'foto_wbp',
            'kamar_id',
        ];

        $missingHeaders = [];

        foreach ($requiredHeaders as $header) {
            if (!isset($headerMap[$header])) {
                $missingHeaders[] = $header;
            }
        }

        if (!empty($missingHeaders)) {
            return response()->json([
                'status' => false,
                'message' => 'Header Excel tidak lengkap.',
                'missing_headers' => $missingHeaders,
            ], 422);
        }

        $mode = $request->input('import_mode');

        // HELPER NILAI
        $val = function ($value) {
            if ($value === null) {
                return null;
            }

            $value = trim((string) $value);

            if (
                $value === '' ||
                strtolower($value) === 'null'
            ) {
                return null;
            }

            return $value;
        };

        // COUNTER
        $start = 1;

        $total    = 0;
        $insert   = 0;
        $update   = 0;
        $skip     = 0;
        $notFound = 0;
        $invalid  = 0;

        $notFoundRows = [];
        $invalidRows = [];

        // PROSES PREVIEW
        for ($i = $start; $i < count($rows); $i++) {

            $row = $rows[$i];
            $rowNumber = $i + 1;

            // Lewati baris yang benar-benar kosong
            if (empty(array_filter($row, function ($value) {
                return $value !== null && trim((string) $value) !== '';
            }))) {
                continue;
            }

            $total++;

            $noReg = $val(
                $row[$headerMap['no_reg_instansi']] ?? null
            );

            $nama = isset($headerMap['nama'])
                ? $val($row[$headerMap['nama']] ?? null)
                : null;

            try {

                // VALIDASI NOMOR REGISTRASI
                if (!$noReg) {
                    throw new \Exception(
                        'No Registrasi Instansi wajib diisi.'
                    );
                }

                // VALIDASI KAMAR_ID
                $kamarIdValue = $val(
                    $row[$headerMap['kamar_id']] ?? null
                );

                if (!$kamarIdValue) {
                    throw new \Exception(
                        'kamar_id wajib diisi.'
                    );
                }

                if (
                    !is_numeric($kamarIdValue) ||
                    (float) $kamarIdValue <= 0 ||
                    (float) $kamarIdValue != (int) $kamarIdValue
                ) {
                    throw new \Exception(
                        "kamar_id harus berupa angka bulat yang valid. Nilai: {$kamarIdValue}"
                    );
                }

                $kamarId = (int) $kamarIdValue;

                // VALIDASI KAMAR DAN STATUS KAMAR
                $statusKamarExcel = isset($headerMap['status_kamar'])
                    ? $val($this->getColumnValue(
                        $row,
                        $headerMap,
                        'status_kamar'
                    ))
                    : null;

                $this->resolveKamarData(
                    $kamarId,
                    $statusKamarExcel
                );

                // CEK KEBERADAAN WBP
                $exists = Wbp::where(
                    'no_reg_instansi',
                    $noReg
                )->exists();

                if ($mode === 'append') {

                    if ($exists) {
                        $skip++;
                    } else {
                        $insert++;
                    }
                } elseif ($mode === 'update') {

                    if ($exists) {
                        $update++;
                    } else {
                        $notFound++;

                        $notFoundRows[] = [
                            'row' => $rowNumber,
                            'no_reg_instansi' => $noReg,
                            'nama' => $nama,
                        ];
                    }
                }
            } catch (\Throwable $e) {

                $invalid++;

                $invalidRows[] = [
                    'row' => $rowNumber,
                    'no_reg_instansi' => $noReg,
                    'nama' => $nama,
                    'kamar_id' => $row[$headerMap['kamar_id']] ?? null,
                    'error' => $e->getMessage(),
                ];
            }
        }

        return response()->json([

            'status' => true,
            'mode' => strtoupper($mode),

            'total' => $total,

            'insert' => $insert,
            'update' => $update,
            'skip' => $skip,
            'not_found' => $notFound,

            'invalid' => $invalid,

            'not_found_rows' => $notFoundRows,
            'invalid_rows' => $invalidRows,

        ]);
    }

    private function resolveInitialStatus($value): string
    {
        $status = strtoupper(
            trim((string) ($value ?? ''))
        );

        $valid = [
            'AKTIF',
            'BON',
            'SAKIT',
            'PINDAH UPT',
            'PULANG',
            'MENINGGAL',
        ];

        return in_array($status, $valid, true)
            ? $status
            : 'AKTIF';
    }

    private function buildHeaderMap(array $headerRow): array
    {
        $headers = array_map(function ($header) {
            return strtolower(trim((string) $header));
        }, $headerRow);

        // Tolak header kosong
        if (in_array('', $headers, true)) {
            throw new \Exception('Terdapat nama kolom Excel yang kosong.');
        }

        // Tolak header duplikat
        if (count($headers) !== count(array_unique($headers))) {
            throw new \Exception('Terdapat nama kolom Excel yang duplikat.');
        }

        return array_flip($headers);
    }

    private function getColumnValue(
        array $row,
        array $headerMap,
        string $header
    ) {
        if (!isset($headerMap[$header])) {
            return null;
        }

        return $row[$headerMap[$header]] ?? null;
    }
}
