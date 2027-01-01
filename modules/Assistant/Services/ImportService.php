<?php

declare(strict_types=1);

namespace Modules\Assistant\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Assistant\Exceptions\NotReady;
use Modules\Assistant\Models\Import;
use Modules\Assistant\Models\Turn;
use Modules\Assistant\Profiles\Columns;
use Modules\Assistant\Profiles\Questions;
use Modules\Assistant\Profiles\Table;
use Modules\Assistant\Profiles\Values;
use ZipArchive;

/**
 * Files that came with a message, up to the data of each employee in them. Tables are read here. The text of
 * anything else comes from the assistant service, which has no access to our data.
 */
class ImportService
{
    public const KINDS = [
        'xlsx' => 'table', 'xls' => 'table', 'ods' => 'table', 'csv' => 'table',
        'pdf' => 'pdf', 'docx' => 'docx', 'txt' => 'text',
        'jpg' => 'image', 'jpeg' => 'image', 'png' => 'image', 'webp' => 'image',
    ];

    /** More titles than this are not one table of employees. */
    private const MAX_ASKED_TITLES = 30;

    /** @param  list<UploadedFile>  $uploads */
    public function keep(Turn $turn, array $uploads): Import
    {
        $this->forgetOld();
        $import = Import::query()->create([
            'company_id' => $turn->company_id, 'user_id' => $turn->user_id, 'conversation_id' => $turn->conversation_id,
            'turn_id' => $turn->id, 'files' => [],
        ]);
        $files = $notes = [];
        $keep = function (string $name, string $content) use (&$files, &$notes, $import): void {
            $kind = self::KINDS[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
            if ($kind === null || count($files) === config('assistant.import.max_files')) {
                $notes[] = __($kind === null ? 'assistant_profile.unknown_kind' : 'assistant_profile.too_many_files', ['file' => $name]);

                return;
            }
            $file = ['id' => (string) Str::uuid(), 'name' => $name, 'kind' => $kind];
            Storage::disk('local')->put(self::path($import, $file['id']), $content);
            $files[] = $file;
        };

        foreach ($uploads as $upload) {
            strtolower($upload->getClientOriginalExtension()) === 'zip'
                ? $this->unpack($upload, $keep, $notes)
                : $keep(mb_substr($upload->getClientOriginalName(), -120), $upload->getContent());
        }
        $import->update(['files' => $files, 'content' => ['notes' => $notes]]);

        return $import;
    }

    public function of(Turn $turn): ?Import
    {
        return Import::query()->where('turn_id', $turn->id)->first();
    }

    public function content(Import $import, string $fileId): string
    {
        $file = Arr::first($import->files, fn (array $file) => $file['id'] === $fileId);
        abort_if($file === null, 404);

        return Storage::disk('local')->get(self::path($import, $fileId)) ?? abort(404);
    }

    /**
     * @param  array<string, string>  $texts  id of a file => the text in it
     * @return list<array<string, mixed>> what the model has to answer before finish()
     */
    public function questions(Import $import, array $texts): array
    {
        $content = [...$import->content, 'tables' => [], 'documents' => []];
        $asks = [];

        foreach ($import->files as $file) {
            if ($file['kind'] !== 'table') {
                $text = Values::tidyLines(mb_substr($texts[$file['id']] ?? '', 0, 200_000));
                if (mb_strlen($text) < 15) {
                    $content['notes'][] = __('assistant_profile.unreadable', ['file' => $file['name']]);
                } else {
                    $content['documents'][] = ['name' => $file['name'], 'text' => $text];
                    if ($file['kind'] === 'image') {
                        $content['notes'][] = __('assistant_profile.from_picture');
                    }
                }

                continue;
            }
            try {
                $tables = Table::read(Storage::disk('local')->path(self::path($import, $file['id'])), $file['name'], config('assistant.import.max_employees'));
            } catch (NotReady $e) {
                $content['notes'][] = $e->getMessage();

                continue;
            }
            foreach ($tables as $table) {
                if ($table->titles === []) {
                    $content['documents'][] = ['name' => $file['name'], 'text' => $table->text];

                    continue;
                }
                if ($table->isCut) {
                    $content['notes'][] = __('assistant_profile.cut_rows', ['file' => $file['name'], 'count' => config('assistant.import.max_employees')]);
                }
                $matched = Columns::match($table->titles);
                $unknown = array_diff_key(array_filter($table->titles, fn (?string $title) => ! Columns::isIgnored((string) $title)), $matched);
                $at = count($content['tables']);
                if ($unknown !== [] && count($unknown) <= self::MAX_ASKED_TITLES) {
                    $asks[] = Questions::aboutTitles("table.{$at}", $unknown, array_values($matched), array_values($table->rows));
                }
                $content['tables'][] = ['file' => $file['name'], 'titles' => $table->titles, 'matched' => $matched, 'rows' => $table->rows];
            }
        }

        $documents = Questions::aboutDocuments($content['documents']);
        if ($documents['isCut']) {
            $content['notes'][] = __('assistant_profile.cut_text');
        }
        $import->update(['content' => $content]);

        return [...$asks, ...$documents['asks']];
    }

    /**
     * @param  array<string, mixed>  $answers  id of a question => what the model answered
     * @param  bool  $isCut  there was more in the files than the model could write down
     */
    public function finish(Import $import, array $answers, bool $isCut): void
    {
        $content = $import->content;
        if ($isCut) {
            $content['notes'][] = __('assistant_profile.cut_text');
        }
        $people = [];

        foreach ($content['tables'] ?? [] as $at => $table) {
            $matched = $table['matched'];
            foreach ((array) ($answers["table.{$at}"] ?? []) as $column => $field) {
                $position = (int) substr((string) $column, 1);
                if (isset($table['titles'][$position]) && in_array($field, Columns::fields(), true) && ! in_array($field, $matched, true)) {
                    $matched[$position] = $field;
                }
            }
            $left = array_filter(array_diff_key($table['titles'], $matched));
            if ($left !== []) {
                $content['notes'][] = __('assistant_profile.unused_columns', ['columns' => implode('، ', $left)]);
            }
            foreach ($table['rows'] as $number => $cells) {
                $person = $this->person($table['titles'], $matched, $cells);
                if ($person !== []) {
                    $people[] = ['source' => __('assistant_profile.row', ['row' => $number]), 'data' => $person, 'said' => implode("\n", $cells)];
                }
            }
        }

        if (($content['documents'] ?? []) !== []) {
            $text = implode("\n", array_column($content['documents'], 'text'));
            $given = array_values(array_filter($answers, fn (mixed $answer, string $id) => is_array($answer) && str_starts_with($id, 'document.'), ARRAY_FILTER_USE_BOTH));
            ['data' => $data, 'notes' => $notes] = Questions::together($given, $text);
            array_push($content['notes'], ...$notes);
            if ($data !== []) {
                $people[] = ['source' => implode('، ', array_slice(array_column($content['documents'], 'name'), 0, 3)), 'data' => $data, 'said' => $text, 'isDocument' => true];
            }
        }

        $import->update(['content' => ['people' => $people, 'notes' => array_values(array_unique($content['notes']))]]);
        Storage::disk('local')->deleteDirectory("assistant-imports/{$import->id}");
    }

    public function forget(Import $import): void
    {
        $import->update(['content' => null]);
        Storage::disk('local')->deleteDirectory("assistant-imports/{$import->id}");
    }

    /**
     * @param  list<string>  $titles
     * @param  array<int, string>  $matched
     * @param  list<string>  $cells
     * @return array<string, mixed>
     */
    private function person(array $titles, array $matched, array $cells): array
    {
        $flat = [];
        foreach ($matched as $at => $field) {
            $value = $cells[$at] ?? '';
            if (Values::isEmpty($value)) {
                continue;
            }
            // "مدة العقد (شهر)" says what the 12 below it is.
            if (in_array($field, ['contract.contract_duration', 'contract.notice_period', 'contract.probation_period'], true)) {
                $value = implode(' ', array_filter(Values::length($value, $titles[$at]) ?? [$value]));
            }
            $flat[$field] = $value;
        }
        $parts = Arr::only($flat, Columns::NAME_PARTS);
        if ($parts !== [] && ! isset($flat['personal.name'])) {
            $flat['personal.name'] = implode(' ', array_filter(array_map(fn (string $part) => $parts[$part] ?? '', Columns::NAME_PARTS)));
        }

        $person = [];
        foreach (Arr::except($flat, Columns::NAME_PARTS) as $field => $value) {
            [$section, $name] = explode('.', $field);
            in_array($section, Questions::lists(), true) ? $person[$section][0][$name] = $value : $person[$section][$name] = $value;
        }

        return $person;
    }

    /** @param  list<string>  $notes */
    private function unpack(UploadedFile $upload, callable $keep, array &$notes): void
    {
        $zip = new ZipArchive;
        if ($zip->open($upload->getRealPath(), ZipArchive::RDONLY) !== true) {
            $notes[] = __('assistant_profile.unreadable', ['file' => $upload->getClientOriginalName()]);

            return;
        }
        $left = config('assistant.import.max_kilobytes') * 1024;
        for ($at = 0; $at < min($zip->numFiles, 200); $at++) {
            $entry = $zip->statIndex($at);
            $name = basename($entry['name']);
            if (str_ends_with($entry['name'], '/') || str_starts_with($name, '.') || str_contains($entry['name'], '__MACOSX')) {
                continue;
            }
            // The size in the archive is only what it says of itself, so reading stops there too.
            $content = $entry['size'] > $left ? false : $zip->getFromIndex($at, $left + 1);
            if ($content === false || strlen($content) > $left) {
                $notes[] = __('assistant_profile.too_big_file', ['file' => $name]);

                continue;
            }
            $left -= strlen($content);
            $keep(mb_substr(mb_check_encoding($name, 'UTF-8') ? $name : "file-{$at}.".pathinfo($name, PATHINFO_EXTENSION), -120), $content);
        }
        $zip->close();
    }

    private function forgetOld(): void
    {
        Import::query()->withoutTenancy()->whereNotNull('content')->where('created_at', '<', now()->subDay())->limit(50)->get()
            ->each(fn (Import $import) => $this->forget($import));
    }

    private static function path(Import $import, string $fileId): string
    {
        return "assistant-imports/{$import->id}/{$fileId}";
    }
}
