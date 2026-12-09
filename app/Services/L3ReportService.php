<?php

namespace App\Services;

use App\Models\Import;
use App\Models\ImportData;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class L3ReportService
{
    private const TABLE_NAME = 'laporan model l3';

    private const MONTH_TOLERANCE = 1;

    private const ISBAT = 'Isbat';

    /**
     * @return array{imports: int, processed: int, updated: int, duplicates: int, isbat: int, skipped: int}
     */
    public function reprocessUser(int $userId, bool $dryRun = false): array
    {
        $imports = Import::query()
            ->where('user_id', $userId)
            ->where('table_name', self::TABLE_NAME)
            ->whereIn('status', ['success', 'appended'])
            ->get()
            ->sort(function (Import $a, Import $b): int {
                return [
                    $this->fileMonthOrder($a),
                    $a->created_at?->getTimestamp() ?? 0,
                    $a->id,
                ] <=> [
                    $this->fileMonthOrder($b),
                    $b->created_at?->getTimestamp() ?? 0,
                    $b->id,
                ];
            })
            ->values();

        $seenKeys = [];
        $isbat = $this->buildIsbatMap($userId);
        $stats = [
            'imports' => 0,
            'processed' => 0,
            'updated' => 0,
            'duplicates' => 0,
            'isbat' => 0,
            'skipped' => 0,
        ];

        foreach ($imports as $import) {
            $fileDate = Import::parseFileDate($import->file_name);

            if ($fileDate === null) {
                $stats['skipped']++;

                continue;
            }

            $rows = $import->importData()->orderBy('row_number')->get();

            if ($rows->isEmpty() || ! $this->hasTanggalAkad($rows)) {
                $stats['skipped']++;

                continue;
            }

            $stats['imports']++;
            $refDate = Carbon::createFromDate($fileDate['year'], $fileDate['month'], 1)->startOfDay();
            $refEnd = $refDate->copy()->endOfMonth();
            $windowStart = $refDate->copy()->subMonthsNoOverflow(self::MONTH_TOLERANCE)->startOfMonth();
            $windowEnd = $refDate->copy()->addMonthsNoOverflow(self::MONTH_TOLERANCE)->endOfMonth();
            $prevTanggalCetak = $refDate->toDateString();
            $now = now()->toDateTimeString();
            $currentKeys = [];

            foreach ($rows as $row) {
                $data = $this->rowData($row);

                if (! array_key_exists('Tanggal Akad', $data)) {
                    continue;
                }

                $statusRusak = $this->isRusak($data);
                $tanggalAkad = $data['Tanggal Akad'];
                $akadDate = $this->normalizeDate($tanggalAkad);
                $isbatInfo = $statusRusak
                    ? null
                    : $this->isbatInfo($data, $akadDate, $isbat['perforasi'], $isbat['events']);
                $akadState = $this->akadState($akadDate, $refDate, $refEnd, $windowEnd);
                $eventKey = $this->eventKey($data, $akadDate);

                $newData = $data;
                $duplicate = false;

                if ($statusRusak) {
                    $newData['Tanggal Cetak'] = $prevTanggalCetak;
                    $newData['Keterangan'] = 'Rusak';
                } elseif ($isbatInfo !== null) {
                    $newData['Tanggal Cetak'] = $isbatInfo['tanggal'];
                    $newData['Keterangan'] = self::ISBAT;

                    if ($isbatInfo['desa'] !== '') {
                        $newData['Desa'] = $isbatInfo['desa'];
                    }

                    $stats['isbat']++;
                } else {
                    $duplicate = $this->isDuplicate(
                        $eventKey,
                        $akadDate,
                        $windowStart,
                        $windowEnd,
                        $seenKeys,
                    );

                    if ($akadState === 'sesuai' || $akadState === 'maju') {
                        $newData['Tanggal Cetak'] = $tanggalAkad;

                        if ($akadState === 'sesuai') {
                            $prevTanggalCetak = $tanggalAkad;
                        }
                    } else {
                        $newData['Tanggal Cetak'] = $prevTanggalCetak;
                    }

                    $newData['Keterangan'] = $duplicate ? 'Duplikat' : 'Bukan Duplikat';
                }

                if (! $statusRusak && $isbatInfo === null && $eventKey !== null) {
                    $currentKeys[$eventKey] = true;
                }

                $stats['processed']++;

                if ($duplicate) {
                    $stats['duplicates']++;
                }

                if ($data != $newData) {
                    $stats['updated']++;

                    if (! $dryRun) {
                        $row->update([
                            'row_data' => $newData,
                            'updated_at' => $now,
                        ]);
                    }
                }
            }

            foreach ($currentKeys as $key => $_) {
                $seenKeys[$key] = true;
            }
        }

        return $stats;
    }

    private function fileMonthOrder(Import $import): int
    {
        $fileDate = Import::parseFileDate($import->file_name);

        if ($fileDate === null) {
            return PHP_INT_MAX;
        }

        return ($fileDate['year'] * 12) + $fileDate['month'];
    }

    /**
     * @param  Collection<int, ImportData>  $rows
     */
    private function hasTanggalAkad($rows): bool
    {
        foreach ($rows as $row) {
            if (array_key_exists('Tanggal Akad', $this->rowData($row))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function rowData(ImportData $row): array
    {
        $data = $row->row_data;

        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isRusak(array $data): bool
    {
        return mb_strtoupper(trim((string) ($data['Status'] ?? ''))) === 'RUSAK';
    }

    private function akadState(?Carbon $date, Carbon $refDate, Carbon $refEnd, Carbon $windowEnd): string
    {
        if ($date === null) {
            return 'invalid';
        }

        if ($date->year === $refDate->year && $date->month === $refDate->month) {
            return 'sesuai';
        }

        if ($date->greaterThan($windowEnd)) {
            return 'invalid';
        }

        return $date->greaterThan($refEnd) ? 'maju' : 'lampau';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function eventKey(array $data, ?Carbon $date): ?string
    {
        $name = $this->normalizeName((string) ($data['Nama Catin'] ?? ''));

        if ($name === '' || $date === null) {
            return null;
        }

        return $name.'|'.$date->toDateString();
    }

    /**
     * Peta data isbat per user dari laporan peristiwa nikah.
     * Kunci: nomor perforasi (suami/istri) dan event (nama pasangan + tanggal nikah).
     *
     * @return array{perforasi: array<string, array{tanggal: string, desa: string}>, events: array<string, array{tanggal: string, desa: string}>}
     */
    private function buildIsbatMap(int $userId): array
    {
        $perforasi = [];
        $events = [];

        $imports = Import::query()
            ->where('user_id', $userId)
            ->where('table_name', 'laporan peristiwa nikah')
            ->whereIn('status', ['success', 'appended'])
            ->orderBy('id')
            ->get();

        foreach ($imports as $import) {
            foreach ($import->importData()->orderBy('row_number')->cursor() as $row) {
                $data = $this->rowData($row);
                $isbatDate = $this->normalizeIsbatDate($data['Tanggal Isbat'] ?? null);

                if ($isbatDate === null) {
                    continue;
                }

                $info = [
                    'tanggal' => $isbatDate->format('d-m-Y'),
                    'desa' => trim((string) ($data['Kelurahan'] ?? '')),
                ];

                foreach (['No Porforasi Suami', 'No Porforasi Istri', 'Nomor Perforasi', 'Nomor Porporasi'] as $field) {
                    $nomor = $this->normalizeNomor($data[$field] ?? '');

                    if ($nomor !== '') {
                        $perforasi[$nomor] = $info;
                    }
                }

                $eventKey = $this->isbatEventKey($data);

                if ($eventKey !== null) {
                    $events[$eventKey] = $info;
                }
            }
        }

        return ['perforasi' => $perforasi, 'events' => $events];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, array{tanggal: string, desa: string}>  $perforasi
     * @param  array<string, array{tanggal: string, desa: string}>  $events
     * @return array{tanggal: string, desa: string}|null
     */
    private function isbatInfo(array $data, ?Carbon $akadDate, array $perforasi, array $events): ?array
    {
        $nomor = $this->normalizeNomor($data['Nomor Perforasi'] ?? '');

        if ($nomor !== '' && isset($perforasi[$nomor])) {
            return $perforasi[$nomor];
        }

        if ($akadDate !== null) {
            $name = $this->normalizeName((string) ($data['Nama Catin'] ?? ''));

            if ($name !== '') {
                $key = $name.'|'.$akadDate->toDateString();

                if (isset($events[$key])) {
                    return $events[$key];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function isbatEventKey(array $data): ?string
    {
        $suami = $this->normalizeName((string) ($data['Nama Suami'] ?? ''));
        $istri = $this->normalizeName((string) ($data['Nama Istri'] ?? ''));
        $date = $this->normalizeDate($data['Tanggal Nikah'] ?? null);

        if ($suami === '' || $istri === '' || $date === null) {
            return null;
        }

        return $suami.' - '.$istri.'|'.$date->toDateString();
    }

    private function normalizeIsbatDate(mixed $value): ?Carbon
    {
        if ($value === null) {
            return null;
        }

        $raw = trim((string) $value);

        if ($raw === '' || mb_strtolower($raw) === 'null') {
            return null;
        }

        return $this->normalizeDate($value);
    }

    private function normalizeNomor(mixed $value): string
    {
        $nomor = trim((string) $value);
        $nomor = preg_replace('/^JT\s*/i', '', $nomor) ?? $nomor;
        $nomor = preg_replace('/\s*-\s*\d+$/', '', $nomor) ?? $nomor;
        $nomor = trim($nomor);

        if ($nomor !== '' && is_numeric($nomor)) {
            $nomor = (string) (int) (float) $nomor;
        }

        return $nomor;
    }

    private function normalizeName(string $value): string
    {
        $value = mb_strtoupper(trim($value));
        $value = preg_replace('/[^\p{L}\p{N}\s-]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s*-\s*/u', ' - ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    private function normalizeDate(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->startOfDay();
        }

        if (is_int($value) || is_float($value)) {
            return $this->excelSerialToDate((float) $value);
        }

        $raw = trim((string) $value);

        if ($raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            $date = $this->excelSerialToDate((float) $raw);

            if ($date !== null) {
                return $date;
            }
        }

        foreach (['d-m-Y', 'd/m/Y', 'Y-m-d', 'd.m.Y'] as $format) {
            if (Carbon::canBeCreatedFromFormat($raw, $format)) {
                return Carbon::createFromFormat('!'.$format, $raw)->startOfDay();
            }
        }

        try {
            return Carbon::parse($raw)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function excelSerialToDate(float $serial): ?Carbon
    {
        if ($serial < 1 || $serial >= 60000) {
            return null;
        }

        return Carbon::createFromDate(1899, 12, 30)->addDays((int) $serial)->startOfDay();
    }

    /**
     * @param  array<string, bool>  $seenKeys
     */
    private function isDuplicate(
        ?string $eventKey,
        ?Carbon $akadDate,
        Carbon $windowStart,
        Carbon $windowEnd,
        array $seenKeys,
    ): bool {
        if ($eventKey === null || $akadDate === null) {
            return true;
        }

        if (isset($seenKeys[$eventKey])) {
            return true;
        }

        return $akadDate->lessThan($windowStart) || $akadDate->greaterThan($windowEnd);
    }
}
