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

        $mode = $request->input('import_mode');

        $file = $request->file('file_excel');

        try {
            $spreadsheet = IOFactory::load($file->getPathname());
            $rows = $spreadsheet->getActiveSheet()->toArray();
        } catch (\Throwable $e) {
            Log::error('IMPORT WBP: Gagal membaca file Excel', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => false,
                'message' => 'File Excel tidak dapat dibaca. Pastikan format dan isi file valid.',
            ], 422);
        }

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

        // Header yang wajib tersedia untuk semua mode.
        $requiredHeaders = [
            'no_induk',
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
            'klasifikasi_wbp',
            'masa_1_3',
            'masa_1_2',
            'masa_2_3',
            'foto_wbp',
        ];

        // APPEND masih membutuhkan data operasional dan remisi.
        if ($mode === 'append') {
            $requiredHeaders = array_merge($requiredHeaders, [
                'status_wbp',
                'total_bulan_remisi',
                'total_hari_remisi',
                'kamar_id',
            ]);
        }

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

        $start = 1;
        $maxData = 2000;

        $inserted = 0;
        $updated = 0;
        $skipped = 0;
        $notFound = 0;
        $errors = [];
        $notFoundRows = [];

        $excelNoInduks = [];
        $noIndukCounts = [];

        // Hitung kemunculan no_induk dalam file.
        for ($i = $start; $i < count($rows) && $i < $start + $maxData; $i++) {
            $noInduk = trim((string) $this->getColumnValue(
                $rows[$i],
                $headerMap,
                'no_induk'
            ));

            if ($noInduk !== '') {
                $noIndukCounts[$noInduk] = ($noIndukCounts[$noInduk] ?? 0) + 1;
            }
        }

        $processedRows = 0;

        try {
            for ($i = $start; $i < count($rows); $i++) {

                $row = $rows[$i];

                // Lewati baris kosong.
                if (empty(array_filter($row, function ($value) {
                    return $value !== null && trim((string) $value) !== '';
                }))) {
                    continue;
                }

                if ($processedRows >= $maxData) {
                    break;
                }

                $processedRows++;

                $noInduk = trim((string) $this->getColumnValue(
                    $row,
                    $headerMap,
                    'no_induk'
                ));

                if ($noInduk !== '') {
                    $excelNoInduks[] = $noInduk;
                }

                // Tolak semua baris yang memiliki no_induk duplikat.
                if ($noInduk !== '' && ($noIndukCounts[$noInduk] ?? 0) > 1) {
                    $errors[] = [
                        'row' => $i + 1,
                        'error' => "No Induk duplikat dalam file Excel: {$noInduk}.",
                    ];

                    continue;
                }

                try {
                    $result = DB::transaction(function () use ($row, $mode, $headerMap) {
                        return $this->importRow($row, $mode, $headerMap);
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
                                'no_induk' => $noInduk,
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

            $excelNoInduks = array_values(array_unique($excelNoInduks));

            $missing = collect();

            if ($mode === 'update') {
                $missing = Wbp::select(
                    'id',
                    'no_induk',
                    'nama',
                    'status_wbp'
                )
                    ->whereNotNull('no_induk')
                    ->where('no_induk', '!=', '')
                    ->whereNotIn('no_induk', $excelNoInduks)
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
                    'no_induk' => $item->no_induk,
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
            if (!isset($headerMap[$header])) {
                return null;
            }

            return $val(
                $this->getColumnValue($row, $headerMap, $header)
            );
        };

        Log::info('IMPORT WBP ROW', [
            'mode' => $mode,
            'no_induk' => $column('no_induk'),
            'status' => 'processing',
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
        $no_induk = $column('no_induk');
        $no_reg = $column('no_reg_instansi');
        $asal_upt = $column('asal_upt');

        if (!$no_induk) {
            throw new \Exception('No Induk wajib diisi.');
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

        // KLASIFIKASI
        $klasifikasi_wbp = $column('klasifikasi_wbp');

        // MASA PIDANA
        $masa_1_3 = $parseDate($column('masa_1_3'));
        $masa_1_2 = $parseDate($column('masa_1_2'));
        $masa_2_3 = $parseDate($column('masa_2_3'));

        // FOTO WBP
        $foto_wbp = $column('foto_wbp');

        // UPDATE DATA WBP
        if ($mode === 'update') {

            if (!$no_induk) {
                throw new \Exception('No Induk wajib diisi untuk Update Data WBP.');
            }

            $existing = Wbp::where('no_induk', $no_induk)->first();

            if (!$existing) {
                return 'not_found';
            }

            $updateData = [

                // IDENTITAS
                'no_reg_instansi' => $no_reg,
                'asal_upt' => $asal_upt,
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

                // KLASIFIKASI
                'klasifikasi_wbp' => $klasifikasi_wbp,

                // MASA PIDANA
                'masa_1_3' => $masa_1_3,
                'masa_1_2' => $masa_1_2,
                'masa_2_3' => $masa_2_3,

                // FOTO
                'foto_wbp' => $foto_wbp,
            ];

            $existing->update($updateData);

            Log::info('IMPORT WBP UPDATED', [
                'no_induk' => $no_induk,
                'wbp_id' => $existing->id,
            ]);

            return 'updated';
        }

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

        $lokasi_blok = $kamarData['lokasi_blok'];
        $lokasi_sel = $kamarData['lokasi_sel'];
        $status_kamar = $kamarData['status_kamar'];

        // STATUS WBP
        $status_wbp = $this->resolveInitialStatus($column('status_wbp'));

        // REMISI
        $total_bulan_remisi = $column('total_bulan_remisi');
        $total_hari_remisi = $column('total_hari_remisi');

        // DATA YANG DIIMPORT
        // Digunakan untuk APPEND dan UPDATE

        $masterData = [

            // IDENTITAS
            'no_induk' => $no_induk,
            'no_reg_instansi' => $no_reg,
            'asal_upt' => $asal_upt,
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
                'no_induk',
                $no_induk
            )->first();

            if ($existing) {
                app(HaloMinnaAccessCodeService::class)->ensureForWbp($existing);

                return 'skipped';
            }

            $wbp = Wbp::create($masterData);

            app(HaloMinnaAccessCodeService::class)->ensureForWbp($wbp);

            Log::info('IMPORT WBP INSERTED', [
                'no_induk' => $no_induk,
                'wbp_id' => $wbp->id,
            ]);

            return 'inserted';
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

        $isBlokB = $kodeBlok === 'B';

        $statusKamar = $isBlokB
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

        $mode = $request->input('import_mode');

        $file = $request->file('file_excel');

        $spreadsheet = IOFactory::load($file->getPathname());
        $rows = $spreadsheet->getActiveSheet()->toArray();

        if (empty($rows)) {
            return response()->json([
                'status' => false,
                'message' => 'File Excel tidak memiliki data.'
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

        // HEADER WAJIB
        $requiredHeaders = [
            'no_induk',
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
            'klasifikasi_wbp',
            'masa_1_3',
            'masa_1_2',
            'masa_2_3',
            'foto_wbp',
        ];

        // APPEND masih membutuhkan data kamar dan remisi.
        if ($mode === 'append') {
            $requiredHeaders = array_merge($requiredHeaders, [
                'status_wbp',
                'total_bulan_remisi',
                'total_hari_remisi',
                'kamar_id',
            ]);
        }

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

        // HELPER NILAI
        $val = function ($value) {
            if ($value === null) {
                return null;
            }

            $value = trim((string) $value);

            if ($value === '' || strtolower($value) === 'null') {
                return null;
            }

            return $value;
        };

        // HITUNG DUPLIKASI NO INDUK
        $noIndukCounts = [];

        for ($i = 1; $i < count($rows); $i++) {
            $row = $rows[$i];

            if (empty(array_filter($row, function ($value) {
                return $value !== null && trim((string) $value) !== '';
            }))) {
                continue;
            }

            $noInduk = $val(
                $this->getColumnValue($row, $headerMap, 'no_induk')
            );

            if ($noInduk !== null) {
                $noIndukCounts[$noInduk] = ($noIndukCounts[$noInduk] ?? 0) + 1;
            }
        }

        // COUNTER
        $total = 0;
        $insert = 0;
        $update = 0;
        $skip = 0;
        $notFound = 0;
        $invalid = 0;

        $notFoundRows = [];
        $invalidRows = [];

        // PROSES PREVIEW
        for ($i = 1; $i < count($rows); $i++) {

            $row = $rows[$i];
            $rowNumber = $i + 1;

            if (empty(array_filter($row, function ($value) {
                return $value !== null && trim((string) $value) !== '';
            }))) {
                continue;
            }

            $total++;

            $noInduk = $val(
                $this->getColumnValue($row, $headerMap, 'no_induk')
            );

            $nama = $val(
                $this->getColumnValue($row, $headerMap, 'nama')
            );

            $kamarIdValue = null;

            try {

                // VALIDASI NO INDUK
                if (!$noInduk) {
                    throw new \Exception('No Induk wajib diisi.');
                }

                // VALIDASI NAMA
                if (!$nama) {
                    throw new \Exception('Nama WBP wajib diisi.');
                }

                // VALIDASI DUPLIKASI
                if (($noIndukCounts[$noInduk] ?? 0) > 1) {
                    throw new \Exception(
                        "No Induk duplikat dalam file Excel: {$noInduk}."
                    );
                }

                // VALIDASI KAMAR HANYA UNTUK APPEND
                if ($mode === 'append') {

                    $kamarIdValue = $val(
                        $this->getColumnValue($row, $headerMap, 'kamar_id')
                    );

                    if (!$kamarIdValue) {
                        throw new \Exception('kamar_id wajib diisi.');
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

                    $statusKamarExcel = isset($headerMap['status_kamar'])
                        ? $val($this->getColumnValue(
                            $row,
                            $headerMap,
                            'status_kamar'
                        ))
                        : null;

                    $this->resolveKamarData(
                        (int) $kamarIdValue,
                        $statusKamarExcel
                    );
                }

                // CEK KEBERADAAN BERDASARKAN NO INDUK
                $exists = Wbp::where('no_induk', $noInduk)->exists();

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
                            'no_induk' => $noInduk,
                            'nama' => $nama,
                        ];
                    }
                }
            } catch (\Throwable $e) {

                $invalid++;

                $invalidRows[] = [
                    'row' => $rowNumber,
                    'no_induk' => $noInduk,
                    'nama' => $nama,
                    'kamar_id' => $kamarIdValue,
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
