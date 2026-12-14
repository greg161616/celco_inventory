<?php

declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;

require_once dirname(__DIR__) . '/vendor/autoload.php';

function read_catalog_upload(array $file, array $columns, array $required = [], array $headingAliases = []): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
        !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        throw new DomainException('Choose an XLSX workbook under 2 MB and upload it again.');
    }
    if (strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
        throw new DomainException('Choose an Excel .xlsx workbook.');
    }
    return read_catalog_workbook($file['tmp_name'], $columns, $required, $headingAliases);
}

/** Inspect ZIP contents before the spreadsheet reader decompresses XML and shared strings. */
function validate_catalog_workbook_archive(string $path): array
{
    if (!is_file($path) || filesize($path) > 2 * 1024 * 1024) {
        throw new DomainException('The workbook must be under 2 MB.');
    }
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::RDONLY) !== true) {
        throw new DomainException('The uploaded file is not a readable XLSX workbook.');
    }
    try {
        if ($zip->numFiles > 200 || $zip->locateName('xl/workbook.xml') === false) {
            throw new DomainException('Use a simple XLSX workbook containing one worksheet.');
        }
        $size = 0;
        $seen = [];
        $numbers = [];
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $entry = $zip->statIndex($index);
            $name = strtolower($entry['name']);
            $size += $entry['size'];
            if ($size > 8 * 1024 * 1024 || isset($seen[$name]) || str_contains($name, '..') ||
                str_contains($name, '\\') || str_starts_with($name, '/') ||
                preg_match('~(^|/)(externallinks|embeddings|vbaproject\.bin|activex)(/|$)~', $name)) {
                throw new DomainException('Use a workbook under 8 MB expanded, without macros or embedded content.');
            }
            $seen[$name] = true;
            if (preg_match('~^xl/worksheets/[^/]+\.xml$~', $name)) {
                $xml = $zip->getFromIndex($index);
                if ($xml === false || stripos($xml, '<!DOCTYPE') !== false) {
                    throw new DomainException('The worksheet XML is invalid.');
                }
                $reader = XMLReader::XML($xml, null, LIBXML_NONET);
                if (!$reader) {
                    throw new DomainException('The worksheet XML is invalid.');
                }
                $coordinate = null;
                $cells = 0;
                while ($reader->read()) {
                    if ($reader->nodeType !== XMLReader::ELEMENT) {
                        continue;
                    }
                    if ($reader->localName === 'c') {
                        if (++$cells > 12500) {
                            throw new DomainException('The worksheet contains too many cells.');
                        }
                        $coordinate = in_array($reader->getAttribute('t'), [null,'n'], true) ? $reader->getAttribute('r') : null;
                    } elseif ($reader->localName === 'v' && $coordinate !== null) {
                        // PHP's numeric-cell reader can round large exact decimals to its float precision.
                        $numbers[$coordinate] = trim($reader->readString());
                        $coordinate = null;
                    }
                }
                $reader->close();
            }
            if (str_ends_with($name, '.rels')) {
                $xml = $zip->getFromIndex($index);
                if ($xml === false || stripos($xml, '<!DOCTYPE') !== false) {
                    throw new DomainException('Invalid workbook relationships.');
                }
                $doc = new DOMDocument();
                if (!@$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype !== null) {
                    throw new DomainException('Invalid workbook relationships.');
                }
                foreach ($doc->getElementsByTagNameNS('*', 'Relationship') as $relationship) {
                    $target = trim($relationship->getAttribute('Target'));
                    if (strcasecmp($relationship->getAttribute('TargetMode'), 'External') === 0 ||
                        preg_match('~^(?:[a-z][a-z0-9+.-]*:|//|\\\\)~i', $target)) {
                        throw new DomainException('Remove external workbook links before importing.');
                    }
                }
            }
        }
        return $numbers;
    } finally {
        $zip->close();
    }
}

/** Read local, trusted paths or HTTP upload temp files validated by read_catalog_upload(). */
function read_catalog_workbook(string $path, array $columns, array $required = [], array $headingAliases = []): array
{
    $numbers = validate_catalog_workbook_archive($path);
    $reader = new Xlsx();
    $reader->setReadDataOnly(true);
    $reader->setReadEmptyCells(false);
    try {
        $info = $reader->listWorksheetInfo($path);
        if (count($info) !== 1 || $info[0]['totalRows'] > 501 || $info[0]['totalColumns'] > count($columns)) {
            throw new DomainException('Use one worksheet, up to 500 data rows and only the listed columns.');
        }
        $workbook = $reader->load($path);
    } catch (DomainException $error) {
        throw $error;
    } catch (Throwable $error) {
        throw new DomainException('The XLSX workbook could not be opened.', 0, $error);
    }
    try {
        $sheet = $workbook->getSheet(0);
        $normalize = static fn (string $s): string => mb_strtolower(trim($s));
        $aliases = $headingAliases;
        foreach ($columns as $key => $label) {
            $aliases[$normalize($label)] = $key;
            $aliases[$normalize($key)] = $key;
        }
        $mapping = [];
        $result = [];
        $lastRow = $sheet->getHighestDataRow();
        $width = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        if ($lastRow > 501 || $width > count($columns)) {
            throw new DomainException('The worksheet exceeds the supported row or column limit.');
        }
        for ($line = 1; $line <= $lastRow; ++$line) {
            $row = [];
            for ($col = 1; $col <= $width; ++$col) {
                $coordinate = Coordinate::stringFromColumnIndex($col) . $line;
                $cell = $sheet->getCell($coordinate);
                if (in_array($cell->getDataType(), [DataType::TYPE_FORMULA, DataType::TYPE_ERROR], true)) {
                    throw new DomainException("Cell {$coordinate} contains a formula or spreadsheet error. Paste values before importing.");
                }
                $raw = $cell->getValue();
                if ($raw !== null && $cell->getDataType() === DataType::TYPE_NUMERIC) {
                    if (!array_key_exists($coordinate, $numbers)) {
                        throw new DomainException("Format cell {$coordinate} as text to preserve its exact value.");
                    }
                    $raw = $numbers[$coordinate];
                }
                $value = trim($raw instanceof RichText ? $raw->getPlainText() : (string) $raw);
                if (mb_strlen($value) > 6000 || str_contains($value, "\0")) {
                    throw new DomainException("Cell {$coordinate} contains invalid or excessively long text.");
                }
                if ($line === 1) {
                    $key = $aliases[$normalize($value)] ?? null;
                    if ($key === null || in_array($key, $mapping, true)) {
                        throw new DomainException("Column {$coordinate} needs a unique, recognized heading.");
                    }
                    $mapping[$col] = $key;
                } else {
                    $row[$mapping[$col]] = $value;
                }
            }
            if ($line === 1 && array_diff($required, $mapping)) {
                throw new DomainException('The workbook is missing required columns: ' . implode(', ', array_diff($required, $mapping)) . '.');
            }
            if ($line !== 1 && array_filter($row, static fn ($v) => $v !== '')) {
                $result[$line] = $row;
            }
        }
        if (!$result) {
            throw new DomainException('The worksheet contains no data rows.');
        }
        return $result;
    } finally {
        $workbook->disconnectWorksheets();
    }
}
