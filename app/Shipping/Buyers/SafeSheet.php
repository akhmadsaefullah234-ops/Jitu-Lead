<?php

namespace App\Shipping\Buyers;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * A small .xlsx writer (openspout) for exports of personal data: every text cell that a spreadsheet could read as a
 * formula (starting with = + - @, a tab or a carriage return) gets a leading apostrophe, so a buyer's name such as
 * "=HYPERLINK(...)" stays text. Numbers stay numbers. The file is a temporary file the caller sends and deletes.
 */
final class SafeSheet
{
    private Writer $writer;

    private bool $first = true;

    public readonly string $path;

    public function __construct()
    {
        $this->path = tempnam(sys_get_temp_dir(), 'jitu-xlsx-');
        $this->writer = new Writer;
        $this->writer->openToFile($this->path);
    }

    /** Starts a sheet (the first call names the workbook's first sheet) with its header row. */
    public function sheet(string $name, array $header): self
    {
        $sheet = $this->first ? $this->writer->getCurrentSheet() : $this->writer->addNewSheetAndMakeItCurrent();
        $this->first = false;
        $sheet->setName(mb_substr(str_replace(['/', '\\', '?', '*', '[', ']', ':'], '-', $name), 0, 31));

        return $this->row($header);
    }

    public function row(array $values): self
    {
        $this->writer->addRow(Row::fromValues(array_map([self::class, 'safe'], array_values($values))));

        return $this;
    }

    public function close(): string
    {
        $this->writer->close();

        return $this->path;
    }

    public static function safe(mixed $value): mixed
    {
        if ($value === null) {
            return '';
        }

        if (is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }

        $value = (string) $value;

        // A phone number (+62...) is only digits: no formula can hide in it, and an apostrophe would spoil it.
        if (preg_match('/^\+\d[\d ]*$/', $value) === 1) {
            return $value;
        }

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
