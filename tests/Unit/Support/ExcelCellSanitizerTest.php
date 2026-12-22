<?php

namespace Tests\Unit\Support;

use App\Support\ExcelCellSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExcelCellSanitizerTest extends TestCase
{
    public function test_a_plain_string_is_returned_unchanged(): void
    {
        $this->assertSame('Peanuts', ExcelCellSanitizer::escapeFormula('Peanuts'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function triggerCharacterProvider(): array
    {
        return [
            'equals' => ['=HYPERLINK("http://evil.example","x")'],
            'plus' => ['+1+1'],
            'minus' => ['-1+1'],
            'at' => ['@SUM(1,1)'],
            'tab' => ["\tmalicious"],
            'carriage return' => ["\rmalicious"],
        ];
    }

    #[DataProvider('triggerCharacterProvider')]
    public function test_each_trigger_character_gets_a_leading_single_quote(string $value): void
    {
        $this->assertSame("'".$value, ExcelCellSanitizer::escapeFormula($value));
    }

    public function test_null_is_returned_unchanged(): void
    {
        $this->assertNull(ExcelCellSanitizer::escapeFormula(null));
    }

    public function test_empty_string_is_returned_unchanged(): void
    {
        $this->assertSame('', ExcelCellSanitizer::escapeFormula(''));
    }
}
