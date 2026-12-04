<?php

namespace App\Services;

use App\Models\AirFase;
use DateTimeImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Throwable;

class AirFaseImporter
{
    public function import(UploadedFile $file, int $userId, string $model = AirFase::class): array
    {
        $records = $this->read($file->getPathname(), $model);
        $now = now();
        $inserted = DB::transaction(function () use ($records, $file, $userId, $now, $model) {
            $inserted = 0;
            foreach (array_chunk($records, 100) as $chunk) {
                // Older imports may have more decimal places and a different fingerprint.
                $existing = [];
                if ($model::DECIMALS !== []) {
                    foreach ($model::query()->whereIn('flight_id', array_column($chunk, 'flight_id'))
                        ->get(array_keys($model::COLUMNS)) as $record) {
                        $identity = [];
                        foreach ($model::COLUMNS as $field => $label) {
                            $identity[$field] = in_array($field, $model::DECIMALS, true)
                                ? $this->roundedDecimal($record->$field) : $record->$field;
                        }
                        $existing[$this->fingerprint($identity)] = true;
                    }
                    $chunk = array_filter($chunk, fn ($record) => ! isset($existing[$record['fingerprint']]));
                }
                $rows = array_map(fn ($record) => $record + [
                    'uploaded_by' => $userId,
                    'source_filename' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk);
                $inserted += $model::query()->insertOrIgnore($rows);
            }

            return $inserted;
        });

        if ($inserted > 0) {
            ReportFilterOptions::invalidate($model);
        }
        return ['processed' => count($records), 'inserted' => $inserted, 'duplicates' => count($records) - $inserted];
    }

    public function read(string $path, string $model = AirFase::class): array
    {
        $book = null;
        try {
            $reader = IOFactory::createReader(IOFactory::identify($path, [IOFactory::READER_XLS, IOFactory::READER_XLSX]));
            $info = $reader->listWorksheetInfo($path);
            if (array_sum(array_column($info, 'totalRows')) > 50000
                || max(array_column($info, 'totalColumns')) > 32) {
                $this->fail('Слишком большая таблица: максимум 50 000 строк и 32 колонки.');
            }
            $reader->setReadDataOnly(true)->setReadEmptyCells(false);
            $book = $reader->load($path);
            $records = [];
            foreach ($book->getWorksheetIterator() as $sheet) {
                $mapping = null;
                $group = null;
                $lastColumn = $sheet->getHighestDataColumn();
                foreach ($sheet->getRowIterator() as $row) {
                    if ($mapping === null) {
                        $headers = [];
                        foreach ($row->getCellIterator('A', $lastColumn) as $cell) {
                            $headers[$cell->getColumn()] = $this->text($cell->getValue());
                        }
                        if (! array_filter($headers, fn ($value) => $value !== null)) {
                            continue;
                        }
                        $mapping = [];
                        foreach ($model::COLUMNS as $key => $label) {
                            $column = array_search($label, $headers, true);
                            if ($column === false) {
                                $this->fail("Лист {$sheet->getTitle()}: не найдена колонка «{$label}».");
                            }
                            $mapping[$key] = $column;
                        }
                        continue;
                    }
                    $data = [];
                    foreach ($mapping as $key => $column) {
                        $cell = $sheet->getCell($column.$row->getRowIndex());
                        if (in_array($cell->getDataType(), [DataType::TYPE_FORMULA, DataType::TYPE_ERROR], true)) {
                            $this->fail("Лист {$sheet->getTitle()}, ячейка {$cell->getCoordinate()} («".$model::COLUMNS[$key]."»): вместо формулы или ошибки Excel требуется значение.");
                        }
                        $data[$key] = $this->text($cell->getValue());
                    }
                    if (! array_filter($data, fn ($value) => $value !== null)) {
                        continue;
                    }
                    $firstField = array_key_first($model::COLUMNS);
                    if ($data[$firstField] === $model::COLUMNS[$firstField]) {
                        continue;
                    }
                    if (isset($model::COLUMNS['event_number']) && $data['event_number'] !== null) {
                        $group = array_intersect_key($data, array_flip(['event_number', 'event_text', 'report_event_count']));
                        if (! array_filter(array_slice($data, 3), fn ($value) => $value !== null)) {
                            continue;
                        }
                    } else {
                        $data = array_replace($data, $group ?? []);
                    }
                    $data['flight_date'] = $this->date($data['flight_date'], $book->getExcelCalendar());
                    // Counts describe the export period, not the identity of an individual event.
                    foreach (array_intersect(array_keys($data), ['parameter_value', ...$model::DECIMALS]) as $field) {
                        $data[$field] = in_array($field, $model::DECIMALS, true)
                            ? $this->roundedDecimal($data[$field]) : $this->decimal($data[$field]);
                    }
                    $rules = [];
                    foreach ($model::COLUMNS as $key => $label) {
                        $max = in_array($key, ['event_text', 'parameter'], true) ? 1000
                            : (in_array($key, ['event_number', 'level', 'aircraft_type', 'aircraft_registration', 'flight_number', 'captain_code', 'pilot_personnel_number', 'flight_id'], true) ? 64 : 255);
                        $required = in_array($key, $model::REQUIRED, true);
                        $rules[$key] = [$required ? 'required' : 'nullable', 'string', "max:{$max}"];
                    }
                    $rules['flight_date'] = ['required', 'date_format:Y-m-d'];
                    if (array_key_exists('report_event_count', $data)) {
                        $rules['report_event_count'] = ['nullable', 'integer', 'min:0', 'max:4294967295'];
                    }
                    foreach ($model::DECIMALS as $field) {
                        $rules[$field] = ['nullable', 'numeric', 'between:-9999999999999,9999999999999', 'decimal:0,2'];
                    }
                    $validator = Validator::make($data, $rules);
                    if ($validator->fails()) {
                        $this->fail("Лист {$sheet->getTitle()}, строка {$row->getRowIndex()}: ".$validator->errors()->first());
                    }
                    $data['fingerprint'] = $this->fingerprint($data);
                    $records[] = $data;
                }
            }
            if (! $records) {
                $this->fail('В файле не найдены записи отчёта.');
            }

            return $records;
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            $this->fail('Не удалось прочитать файл. Загрузите корректный отчёт AirFASE в формате XLS или XLSX.');
        } finally {
            $book?->disconnectWorksheets();
        }
    }

    private function text(mixed $value): ?string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? null : $value;
    }

    private function decimal(?string $value): ?string
    {
        if ($value !== null && preg_match('/^([+-]?\d+)(?:[.,](\d+))?$/D', $value, $matches)) {
            $integer = ltrim($matches[1], '+');
            $fraction = rtrim($matches[2] ?? '', '0');

            return $integer.($fraction === '' ? '' : '.'.$fraction);
        }

        return $value;
    }

    private function roundedDecimal(?string $value): ?string
    {
        $value = $value === null ? null : str_replace(',', '.', $value);
        if ($value !== null && is_numeric($value) && is_finite((float) $value)) {
            return $this->decimal(number_format(round((float) $value, 2, PHP_ROUND_HALF_UP), 2, '.', ''));
        }

        return $value;
    }

    private function fingerprint(array $data): string
    {
        unset($data['report_event_count']);

        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function date(?string $value, int $calendar): ?string
    {
        if ($value !== null && is_numeric($value) && (float) $value > 0 && (float) $value < 2958466) {
            $previous = Date::getExcelCalendar();
            Date::setExcelCalendar($calendar);
            try {
                return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } finally {
                Date::setExcelCalendar($previous);
            }
        }
        foreach (['Y-m-d', 'd.m.Y', 'd-m-Y', 'd/m/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value ?? '');
            if ($date && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
