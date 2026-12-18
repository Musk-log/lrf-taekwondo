<?php
use App\Exports\AthletesExport;
use App\Models\Athlete;
use PhpOffice\PhpSpreadsheet\IOFactory;
uses(\Illuminate\Foundation\Testing\RefreshDatabase::class);
it('keeps the selected club, workbook layout and literal user text', function () {
    Athlete::factory()->create(['first_name' => '=Example', 'club' => 'Selected']);
    Athlete::factory()->create(['club' => 'Other']);
    $path = tempnam(sys_get_temp_dir(), 'test-xlsx-');
    try {
        (new AthletesExport(['club' => 'Selected']))->write($path);
        $sheet = IOFactory::load($path)->getActiveSheet();
        expect($sheet->getTitle())->toBe('Athlètes')
            ->and($sheet->getHighestDataColumn())->toBe('S')
            ->and($sheet->getHighestDataRow())->toBe(2)
            ->and($sheet->getCell('B2')->getValue())->toBe('=Example')
            ->and($sheet->getCell('B2')->getDataType())->toBe('s');
    } finally {
        unlink($path);
    }
});
