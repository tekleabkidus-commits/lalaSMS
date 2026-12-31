<?php

namespace App\Sending;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/** Reads phone numbers out of pasted text or an Excel, CSV or text file. */
final class Numbers
{
    public const LIMIT = 200000;

    /** @var array<string,true> */
    private array $found = [];

    public int $duplicates = 0;

    public int $invalid = 0;

    /** @var list<string> */
    public array $examples = [];

    public static function normalize(string $input): ?string
    {
        $plain = preg_replace('/[\s().-]+/u', '', trim($input));
        // Ethiopian mobiles in any common form. Excel drops the leading zero.
        if (preg_match('/^(?:\+?251|00251|0)?([79]\d{8})$/D', $plain, $m)) {
            return '+251'.$m[1];
        }
        if (! preg_match('/^(\+|00)\d{8,15}$/D', $plain)) {
            return null;
        }
        try {
            return Text::phone(preg_replace('/^00/', '+', $plain));
        } catch (ValidationException) {
            return null;
        }
    }

    public static function network(string $phone): string
    {
        return match (substr($phone, 0, 5)) {
            '+2519' => 'ethio',
            '+2517' => 'safaricom',
            default => 'other',
        };
    }

    /** @return list<string> */
    public function all(): array
    {
        return array_map(strval(...), array_keys($this->found));
    }

    public function summary(): array
    {
        $networks = ['ethio' => 0, 'safaricom' => 0, 'other' => 0];
        foreach ($this->found as $phone => $_) {
            $networks[self::network((string) $phone)]++;
        }

        return ['valid' => count($this->found), 'duplicates' => $this->duplicates, 'invalid' => $this->invalid, 'examples' => $this->examples] + $networks;
    }

    public function text(string $text): self
    {
        foreach (preg_split('/[\r\n,;|\t]+/u', $text) as $piece) {
            if (trim($piece) === '') {
                continue;
            }
            // "0911 22 33 44" is one number. "0911223344 0922334455" is two.
            if ($phone = self::normalize($piece)) {
                $this->add($phone);

                continue;
            }
            foreach (preg_split('/\s+/u', trim($piece)) as $word) {
                ($phone = self::normalize($word)) ? $this->add($phone) : $this->reject($word);
            }
        }

        return $this;
    }

    public function file(UploadedFile $file): self
    {
        $type = strtolower($file->getClientOriginalExtension());
        if ($type === 'txt') {
            return $this->text(file_get_contents($file->path()));
        }
        if ($type === 'xlsx') {
            $this->guard($file->path());
        }
        $reader = $type === 'xlsx' ? new XlsxReader : new CsvReader;
        try {
            $reader->open($file->path());
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $n => $row) {
                    $this->row($row->toArray(), $n === 1);
                }
                break;
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'This file could not be read. Save it as Excel (.xlsx) or CSV and try again.']);
        } finally {
            $reader->close();
        }

        return $this;
    }

    /** One number per row, in whichever column it is. */
    private function row(array $cells, bool $header): void
    {
        $filled = null;
        foreach ($cells as $cell) {
            $value = is_float($cell) ? sprintf('%.0f', $cell) : (is_scalar($cell) ? trim((string) $cell) : '');
            if ($value === '') {
                continue;
            }
            if ($phone = self::normalize($value)) {
                $this->add($phone);

                return;
            }
            $filled ??= $value;
        }
        if ($filled !== null && ! $header) {
            $this->reject($filled);
        }
    }

    private function add(string $phone): void
    {
        if (isset($this->found[$phone])) {
            $this->duplicates++;

            return;
        }
        if (count($this->found) >= self::LIMIT) {
            throw ValidationException::withMessages(['numbers' => 'Use up to '.number_format(self::LIMIT).' numbers at a time.']);
        }
        $this->found[$phone] = true;
    }

    private function reject(string $value): void
    {
        $this->invalid++;
        if (count($this->examples) < 5) {
            $this->examples[] = mb_substr(mb_scrub($value), 0, 40);
        }
    }

    /** Refuse spreadsheets that unpack to an unreasonable size. */
    private function guard(string $path): void
    {
        $zip = new \ZipArchive;
        $ok = $zip->open($path) === true;
        $bytes = 0;
        for ($i = 0; $ok && $i < $zip->numFiles; $i++) {
            $bytes += $zip->statIndex($i)['size'];
        }
        if (! $ok || $bytes > 150_000_000 || $zip->numFiles > 1000) {
            throw ValidationException::withMessages(['file' => 'This Excel file could not be read. Save it as CSV and try again.']);
        }
        // The Excel library gets stuck on a number format made of many open brackets (GHSA-2fvc-2hc6-3v92). Excel itself stops at 255 characters.
        $styles = (string) $zip->getFromName('xl/styles.xml', 20_000_000);
        $zip->close();
        if (preg_match('/formatCode\s*=\s*("[^"]{1000}|\'[^\']{1000})/i', $styles)) {
            throw ValidationException::withMessages(['file' => 'This Excel file could not be read. Save it as CSV and try again.']);
        }
    }
}
