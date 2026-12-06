<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use ZipArchive;

/**
 * Abre un Excel subido solo después de comprobar por sus bytes que es un .xlsx de verdad.
 * Un .xlsx es un ZIP: sin revisarlo, uno de 5 MB puede descomprimirse a gigas y tumbar el
 * servidor, y `IOFactory::load` adivina el formato, así que un HTML o un CSV renombrado
 * también se procesaba. Se rechazan los libros con macros. Lección traída de UparHogar
 * (`UploadInspector`).
 */
class SpreadsheetUpload
{
    public const MAX_KB = 5120;

    private const MESSAGE = 'El archivo debe ser un Excel .xlsx sin macros. Si viene de otro programa, ábrelo en Excel y guárdalo como "Libro de Excel (.xlsx)".';

    /**
     * Una planilla normal descomprime a pocos MB y tiene unas decenas de partes: más que esto
     * es una bomba ZIP. Son parámetros para poder probarlos con números pequeños.
     */
    public function __construct(
        private int $maxUnzippedBytes = 80 * 1024 * 1024,
        private int $maxEntries = 3000,
    ) {}

    /** Las reglas de validación del campo; el tipo lo decide `load()`, no el navegador. */
    public static function rules(): array
    {
        return ['required', 'file', 'max:'.self::MAX_KB];
    }

    public function load(UploadedFile $file, string $field = 'file'): Spreadsheet
    {
        $path = $file->getRealPath();

        if ($path === false || ! $this->isSafeXlsx($path)) {
            throw ValidationException::withMessages([$field => self::MESSAGE]);
        }

        return (new XlsxReader)->load($path);
    }

    private function isSafeXlsx(string $path): bool
    {
        $handle = fopen($path, 'rb');
        $signature = $handle === false ? '' : (string) fread($handle, 4);

        if ($handle !== false) {
            fclose($handle);
        }

        if ($signature !== "PK\x03\x04") {
            return false;
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        try {
            if ($zip->numFiles > $this->maxEntries) {
                return false;
            }

            $unzipped = 0;
            $names = [];

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);

                if ($stat === false) {
                    return false;
                }

                $unzipped += $stat['size'];
                $names[] = strtolower($stat['name']);
            }

            if ($unzipped > $this->maxUnzippedBytes) {
                return false;
            }

            $types = strtolower((string) $zip->getFromName('[Content_Types].xml'));

            // .xlsm y sus macros (vbaProject.bin) quedan por fuera aunque se renombren.
            if ($types === '' || str_contains($types, 'macroenabled') || preg_grep('/vbaproject\.bin$/', $names)) {
                return false;
            }

            return in_array('xl/workbook.xml', $names, true);
        } finally {
            $zip->close();
        }
    }
}
