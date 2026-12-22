<?php

namespace App\Support;

/**
 * Neutralizes formula-injection payloads before a free-text value reaches PhpSpreadsheet,
 * so an `.xlsx` cell starting with `=`, `+`, `-`, `@`, a tab, or a carriage return is never
 * interpreted as a live spreadsheet formula when opened in Excel.
 */
class ExcelCellSanitizer
{
    /**
     * @var list<string>
     */
    private const TRIGGER_CHARS = ['=', '+', '-', '@', "\t", "\r"];

    public static function escapeFormula(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return in_array($value[0], self::TRIGGER_CHARS, true) ? "'".$value : $value;
    }
}
