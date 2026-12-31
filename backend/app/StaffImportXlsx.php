<?php

namespace App;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;
use ZipArchive;

final class StaffImportXlsx
{
    private const FIELDS = ['source_id', 'given_names', 'paternal_surname', 'maternal_surname', 'document_type', 'document_number', 'email', 'birth_date', 'phone', 'positions', 'roles', 'positions_2', 'roles_2'];

    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    /** @return list<array<string, mixed>> */
    public function read(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('El archivo no es un XLSX válido.');
        }
        try {
            $this->checkArchive($zip);
            $workbook = $this->xml($this->entry($zip, 'xl/workbook.xml'));
            $wx = new DOMXPath($workbook);
            $wx->registerNamespace('m', self::NS);
            $sheet = $wx->query('/m:workbook/m:sheets/m:sheet[@name="Funcionarios"]');
            if ($sheet === false || $sheet->length !== 1 || ! ($sheet->item(0) instanceof DOMElement)) {
                throw new InvalidArgumentException('Falta la hoja Funcionarios de la plantilla.');
            }
            $id = $sheet->item(0)->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            if (! preg_match('/\A[A-Za-z0-9_-]+\z/', $id)) {
                throw new InvalidArgumentException('La referencia de la hoja no es válida.');
            }
            $relations = $this->xml($this->entry($zip, 'xl/_rels/workbook.xml.rels'));
            $rx = new DOMXPath($relations);
            $rx->registerNamespace('r', 'http://schemas.openxmlformats.org/package/2006/relationships');
            $links = $rx->query('/r:Relationships/r:Relationship[@Id="'.$id.'"]');
            $link = $links?->item(0);
            if ($links === false || $links->length !== 1 || ! $link instanceof DOMElement || $link->getAttribute('TargetMode') === 'External') {
                throw new InvalidArgumentException('No fue posible localizar la hoja.');
            }
            $target = $link->getAttribute('Target');
            if (! preg_match('#\A/?(?:xl/)?worksheets/[A-Za-z0-9_.-]+\.xml\z#', $target)) {
                throw new InvalidArgumentException('La ruta de la hoja no es válida.');
            }
            $target = ltrim($target, '/');
            $document = $this->xml($this->entry($zip, str_starts_with($target, 'xl/') ? $target : 'xl/'.$target));
            $strings = $this->sharedStrings($zip);
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('m', self::NS);
            if (($xpath->query('//m:f')?->length ?? 0) !== 0) {
                throw new InvalidArgumentException('La planilla no admite fórmulas.');
            }
            $rows = [];
            foreach ($xpath->query('/m:worksheet/m:sheetData/m:row') ?: [] as $row) {
                if (! $row instanceof DOMElement || ! ctype_digit($row->getAttribute('r'))) {
                    throw new InvalidArgumentException('La hoja contiene una fila inválida.');
                }
                $number = (int) $row->getAttribute('r');
                if ($number < 1 || $number > 1000 || isset($rows[$number])) {
                    throw new InvalidArgumentException('La hoja contiene filas duplicadas o fuera de límite.');
                }
                $values = array_fill(0, count(self::FIELDS), '');
                $seen = [];
                foreach ($xpath->query('./m:c', $row) ?: [] as $cell) {
                    if (! $cell instanceof DOMElement || ! preg_match('/\A([A-M])([1-9][0-9]*)\z/', $cell->getAttribute('r'), $match) || (int) $match[2] !== $number) {
                        throw new InvalidArgumentException('La hoja contiene celdas fuera de la plantilla.');
                    }
                    $column = ord($match[1]) - ord('A');
                    if (isset($seen[$column])) {
                        throw new InvalidArgumentException('La hoja contiene celdas duplicadas.');
                    }
                    $seen[$column] = true;
                    $type = $cell->getAttribute('t');
                    if (! in_array($type, ['', 'n', 's', 'str', 'inlineStr'], true)) {
                        throw new InvalidArgumentException('La planilla contiene un tipo de celda no admitido.');
                    }
                    $text = '';
                    if ($type === 'inlineStr') {
                        foreach ($xpath->query('./m:is/m:t|./m:is/m:r/m:t', $cell) ?: [] as $node) {
                            $text .= $node->textContent;
                        }
                    } else {
                        $text = (string) ($xpath->query('./m:v', $cell)?->item(0)?->textContent ?? '');
                        if ($type === 's') {
                            if (! ctype_digit($text) || ! array_key_exists((int) $text, $strings)) {
                                throw new InvalidArgumentException('La planilla contiene texto compartido inválido.');
                            }
                            $text = $strings[(int) $text];
                        }
                    }
                    if (mb_strlen($text) > 1000) {
                        throw new InvalidArgumentException('Una celda supera el tamaño permitido.');
                    }
                    $values[$column] = trim($text);
                }
                if (count(array_filter($values, fn (string $v): bool => $v !== '')) > 0) {
                    $rows[$number] = $values;
                }
            }
            if (($rows[1] ?? null) !== self::FIELDS) {
                throw new InvalidArgumentException('Las columnas no coinciden con la plantilla XLSX.');
            }
            unset($rows[1]);
            ksort($rows);
            $result = [];
            foreach ($rows as $values) {
                if (strtoupper($values[0]) === 'EJEMPLO_NO_IMPORTAR') {
                    continue;
                }
                $record = array_combine(self::FIELDS, $values);
                $record['positions'] = array_values(array_filter([$record['positions'], $record['positions_2']], fn (string $v): bool => $v !== ''));
                $record['roles'] = array_values(array_filter([$record['roles'], $record['roles_2']], fn (string $v): bool => $v !== ''));
                unset($record['positions_2'], $record['roles_2']);
                $result[] = $record;
            }
            if (count($result) < 1 || count($result) > 250) {
                throw new InvalidArgumentException('La planilla debe contener entre 1 y 250 filas reales.');
            }

            return $result;
        } finally {
            $zip->close();
        }
    }

    private function checkArchive(ZipArchive $zip): void
    {
        if ($zip->numFiles < 1 || $zip->numFiles > 100) {
            throw new InvalidArgumentException('La planilla contiene demasiados archivos.');
        }
        $total = 0;
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                throw new InvalidArgumentException('No fue posible leer la planilla.');
            }
            $name = $stat['name'];
            $total += $stat['size'];
            if (isset($names[$name]) || str_contains($name, '..') || str_contains($name, '\\') || str_starts_with($name, '/') || str_starts_with($name, 'xl/externalLinks/') || str_contains(strtolower($name), 'vbaproject') || $stat['size'] > 8 * 1024 * 1024 || $total > 16 * 1024 * 1024) {
                throw new InvalidArgumentException('La planilla contiene elementos no admitidos o demasiado grandes.');
            }
            $names[$name] = true;
        }
    }

    private function entry(ZipArchive $zip, string $name): string
    {
        $value = $zip->getFromName($name);
        if (! is_string($value)) {
            throw new InvalidArgumentException('La planilla está incompleta.');
        }

        return $value;
    }

    private function xml(string $content): DOMDocument
    {
        if (str_contains($content, "\0") || stripos($content, '<!DOCTYPE') !== false || stripos($content, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('La planilla contiene XML no admitido.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;
            if (! $document->loadXML($content, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT)) {
                throw new InvalidArgumentException('La planilla contiene XML inválido.');
            }

            return $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<string> */
    private function sharedStrings(ZipArchive $zip): array
    {
        if ($zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }
        $xpath = new DOMXPath($this->xml($this->entry($zip, 'xl/sharedStrings.xml')));
        $xpath->registerNamespace('m', self::NS);
        $result = [];
        foreach ($xpath->query('/m:sst/m:si') ?: [] as $item) {
            $text = '';
            foreach ($xpath->query('./m:t|./m:r/m:t', $item) ?: [] as $node) {
                $text .= $node->textContent;
            }
            $result[] = $text;
        }

        return $result;
    }
}
