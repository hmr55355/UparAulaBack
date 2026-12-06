<?php

namespace Tests\Feature;

use App\Services\SpreadsheetUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use ZipArchive;

/**
 * Los Excel que se importan (estudiantes y notas) pasan por `SpreadsheetUpload`:
 * se abren solo si sus bytes son un .xlsx de verdad, sin macros y sin inflarse.
 */
class SpreadsheetUploadTest extends TestCase
{
    private function xlsxPath(): string
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([['Apellidos', 'Nombres'], ['Gómez', 'Ana']]);
        $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    private function upload(string $path): UploadedFile
    {
        return new UploadedFile($path, 'estudiantes.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function assertRejected(SpreadsheetUpload $inspector, string $path): void
    {
        try {
            $inspector->load($this->upload($path));
            $this->fail('El archivo debía rechazarse.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('.xlsx', $exception->errors()['file'][0]);
        }
    }

    public function test_a_real_xlsx_is_opened(): void
    {
        $sheet = (new SpreadsheetUpload)->load($this->upload($this->xlsxPath()))->getActiveSheet();

        $this->assertSame('Gómez', $sheet->getCell('A2')->getValue());
    }

    public function test_a_csv_renamed_as_xlsx_is_rejected(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, "Apellidos,Nombres\nGómez,Ana\n");

        $this->assertRejected(new SpreadsheetUpload, $path);
    }

    public function test_an_html_page_renamed_as_xlsx_is_rejected(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'html');
        file_put_contents($path, '<table><tr><td>Apellidos</td><td>Nombres</td></tr></table>');

        $this->assertRejected(new SpreadsheetUpload, $path);
    }

    public function test_a_workbook_with_macros_is_rejected(): void
    {
        $path = $this->xlsxPath();
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/vbaProject.bin', 'macro');
        $zip->close();

        $this->assertRejected(new SpreadsheetUpload, $path);
    }

    public function test_a_file_that_inflates_too_much_is_rejected(): void
    {
        // Con un límite pequeño, una planilla normal ya cuenta como bomba ZIP.
        $this->assertRejected(new SpreadsheetUpload(maxUnzippedBytes: 1024), $this->xlsxPath());
    }

    public function test_a_zip_that_is_not_a_workbook_is_rejected(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('notas.txt', 'hola');
        $zip->close();

        $this->assertRejected(new SpreadsheetUpload, $path);
    }
}
