<?php
$file = dirname(__DIR__) . '/site/language/en-GB/en-GB.com_flexicontent.ini';
$strings = parse_ini_file($file, false, INI_SCANNER_RAW);
$key = 'FLEXI_CSV_EXPORT_ZERO_FIELDS_CONFIGURED_FOR_CSV_EXPORT';
if (!preg_match('/fields.*CSV/i', $strings[$key] ?? '')) {
    throw new RuntimeException('Expected the site CSV configuration warning in English');
}
