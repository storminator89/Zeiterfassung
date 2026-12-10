<?php

// Check the UTF-8 text that the spreadsheet will actually receive.
function csv_safe_text($value): string {
    $value = mb_scrub((string)($value ?? ''), 'UTF-8');
    return preg_match('/^[\s]*[=+@\-]|^[\t\r\n]/u', $value) ? "'" . $value : $value;
}
