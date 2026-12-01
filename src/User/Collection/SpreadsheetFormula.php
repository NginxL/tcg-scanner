<?php

declare(strict_types=1);

namespace App\User\Collection;

/**
 * Protection against spreadsheet formula injection. A cell that starts with = + - @ tab or carriage return is read as a
 * formula by Excel, LibreOffice and Google Sheets, so the export writes a leading apostrophe in front of it. The import
 * removes exactly that apostrophe again.
 *
 * A text that already starts with apostrophes followed by such a character gets one more, so that export followed by
 * import returns every value unchanged.
 */
final class SpreadsheetFormula
{
    private const string NEEDS_PREFIX = '/^\'*[=+\-@\t\r]/';

    private const string HAS_PREFIX = '/^\'+[=+\-@\t\r]/';

    public static function escape(string $value): string
    {
        return preg_match(self::NEEDS_PREFIX, $value) === 1 ? "'" . $value : $value;
    }

    public static function unescape(string $value): string
    {
        return preg_match(self::HAS_PREFIX, $value) === 1 ? substr($value, 1) : $value;
    }
}
