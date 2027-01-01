<?php

declare(strict_types=1);

namespace Modules\Assistant\Profiles;

use Modules\Assistant\Exceptions\NotReady;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Throwable;
use ZipArchive;

/** One sheet: the titles of its columns, and its rows. */
final readonly class Table
{
    private const MAX_COLUMNS = 80;

    /** A small file can unpack to one that fills the memory. */
    private const MAX_UNPACKED = 80 * 1024 * 1024;

    /** The titles are not always in the first row. */
    private const TITLES_WITHIN = 15;

    /**
     * @param  list<string>  $titles
     * @param  array<int, list<string>>  $rows  number of the row in the file => its cells
     * @param  string  $text  all of it, for a sheet that is a form and not a table
     */
    private function __construct(public array $titles, public array $rows, public string $text, public bool $isCut) {}

    /**
     * @return list<self>
     *
     * @throws NotReady when it can't be read
     */
    public static function read(string $path, string $name, int $maxRows): array
    {
        try {
            self::assertSize($path);
            $reader = IOFactory::createReaderForFile($path, [IOFactory::READER_XLSX, IOFactory::READER_XLS, IOFactory::READER_ODS, IOFactory::READER_CSV]);
            if ($reader instanceof Csv) {
                $reader->setInputEncoding(Csv::guessEncoding($path, 'CP1256'));
            }
            $reader->setReadEmptyCells(false)->setReadFilter(new class($maxRows + self::TITLES_WITHIN + 1) implements IReadFilter
            {
                public function __construct(private readonly int $rows) {}

                public function readCell($columnAddress, $row, $worksheetName = ''): bool
                {
                    return $row <= $this->rows;
                }
            });
            $sheets = $reader->load($path)->getAllSheets();
        } catch (NotReady $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw new NotReady(__('assistant_profile.unreadable', ['file' => $name]));
        }

        $tables = [];
        foreach ($sheets as $sheet) {
            $rows = [];
            foreach ($sheet->getRowIterator() as $row) {
                $cells = [];
                foreach ($row->getCellIterator() as $cell) {
                    if (count($cells) === self::MAX_COLUMNS) {
                        break;
                    }
                    $cells[] = self::value($cell);
                }
                if (array_filter($cells, fn (string $value) => $value !== '') !== []) {
                    $rows[$row->getRowIndex()] = $cells;
                }
            }
            if ($rows !== []) {
                $tables[] = self::from($rows, $maxRows);
            }
        }

        return $tables;
    }

    /** @param  array<int, list<string>>  $rows */
    private static function from(array $rows, int $maxRows): self
    {
        $text = implode("\n", array_map(fn (array $cells) => implode(' : ', array_filter($cells, fn (string $value) => $value !== '')), $rows));
        $head = collect($rows)->take(self::TITLES_WITHIN)->map(fn (array $cells) => count(Columns::match($cells)))->filter(fn (int $known) => $known > 1);
        // A form has its titles below each other: no row of it has two.
        if ($head->isEmpty()) {
            return new self([], [], $text, false);
        }

        $at = $head->sortDesc()->keys()->first();
        $below = array_filter($rows, fn (int $number) => $number > $at, ARRAY_FILTER_USE_KEY);

        return new self($rows[$at], array_slice($below, 0, $maxRows, true), $text, count($below) > $maxRows);
    }

    private static function value(Cell $cell): string
    {
        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
        if (is_numeric($value) && ! is_string($value)) {
            if (Date::isDateTime($cell, $value)) {
                return Date::excelToDateTimeObject($value)->format('Y-m-d');
            }

            // An identity number must not become 1.0E+9.
            return is_float($value) && floor($value) === $value && abs($value) < 1e15 ? sprintf('%.0f', $value) : (string) $value;
        }

        return is_bool($value) ? ($value ? '1' : '0') : Values::tidy((string) $value);
    }

    private static function assertSize(string $path): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return;
        }
        $size = 0;
        for ($at = 0; $at < $zip->numFiles; $at++) {
            $size += $zip->statIndex($at)['size'];
        }
        $zip->close();

        throw_if($size > self::MAX_UNPACKED, new NotReady(__('assistant_profile.too_big')));
    }
}
