<?php

use App\Enums\ParticipantSource;
use App\Models\Participant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function makeParticipantsCsv(string $contents): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'raffle');
    file_put_contents($path, $contents);

    return new UploadedFile($path, 'participants.csv', 'text/csv', null, true);
}

/**
 * @param  list<list<mixed>>  $rows
 */
function makeParticipantsXlsx(array $rows): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();

    foreach ($rows as $rowIndex => $row) {
        foreach ($row as $columnIndex => $value) {
            $sheet->setCellValue([$columnIndex + 1, $rowIndex + 1], $value);
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'participants').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'participants.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
}

test('operators can import participants from the employee list format', function () {
    $user = User::factory()->create();

    $csv = makeParticipantsCsv(<<<'CSV'
#,EE Number,EE Name,BU,Account
1,7598,Jane Doe,Operations,Acme Corp
2,756,John Smith,Finance,Globex
3,3,Tiny Tim,HR,Initech
CSV);

    $this->actingAs($user)
        ->post(route('participants.import'), ['file' => $csv])
        ->assertRedirect(route('participants.index'));

    expect(Participant::query()->count())->toBe(3)
        ->and(Participant::query()->where('employee_number', '7598')->first())
        ->full_name->toBe('Jane Doe')
        ->business_unit->toBe('Operations')
        ->account->toBe('Acme Corp')
        ->privacy_agreed->toBeTrue()
        ->source->toBe(ParticipantSource::Import)
        ->and(Participant::query()->where('employee_number', '0756')->first())
        ->full_name->toBe('John Smith')
        ->business_unit->toBe('Finance')
        ->and(Participant::query()->where('employee_number', '0003')->first())
        ->account->toBe('Initech')
        ->and(Participant::query()->eligible()->count())->toBe(3);
});

test('operators can import participants from an xlsx employee list', function () {
    $user = User::factory()->create();

    $file = makeParticipantsXlsx([
        ['#', 'EE Number', 'EE Name', 'BU', 'Account'],
        [1, 7598, 'Jane Doe', 'Operations', 'Acme Corp'],
        [2, 756, 'John Smith', 'Finance', 'Globex'],
    ]);

    $this->actingAs($user)
        ->post(route('participants.import'), ['file' => $file])
        ->assertRedirect(route('participants.index'));

    expect(Participant::query()->count())->toBe(2)
        ->and(Participant::query()->where('employee_number', '7598')->first())
        ->full_name->toBe('Jane Doe')
        ->business_unit->toBe('Operations')
        ->account->toBe('Acme Corp');
});

test('legacy google form csv headers still import', function () {
    $user = User::factory()->create();

    $csv = makeParticipantsCsv(<<<'CSV'
Full Name,ID Number,Privacy Notice
Jane Doe,7598,Agree
John Smith,756,Disagree
CSV);

    $this->actingAs($user)
        ->post(route('participants.import'), ['file' => $csv])
        ->assertRedirect(route('participants.index'));

    expect(Participant::query()->count())->toBe(2)
        ->and(Participant::query()->where('employee_number', '7598')->first())
        ->privacy_agreed->toBeTrue()
        ->and(Participant::query()->where('employee_number', '0756')->first())
        ->privacy_agreed->toBeFalse();
});

test('import works without a privacy column', function () {
    $user = User::factory()->create();

    $csv = makeParticipantsCsv(<<<'CSV'
EE Number,EE Name
88,No Privacy Needed
CSV);

    $this->actingAs($user)
        ->post(route('participants.import'), ['file' => $csv])
        ->assertRedirect(route('participants.index'));

    expect(Participant::query()->first())
        ->employee_number->toBe('0088')
        ->privacy_agreed->toBeTrue()
        ->and(Participant::query()->eligible()->count())->toBe(1);
});

test('reimporting updates existing participants by employee number', function () {
    $user = User::factory()->create();

    Participant::factory()->create([
        'full_name' => 'Old Name',
        'employee_number' => '3145',
        'business_unit' => 'Old BU',
        'account' => 'Old Account',
        'privacy_agreed' => false,
    ]);

    $csv = makeParticipantsCsv(<<<'CSV'
#,EE Number,EE Name,BU,Account
1,3145,Updated Name,New BU,New Account
CSV);

    $this->actingAs($user)
        ->post(route('participants.import'), ['file' => $csv])
        ->assertRedirect(route('participants.index'));

    expect(Participant::query()->count())->toBe(1)
        ->and(Participant::query()->first())
        ->full_name->toBe('Updated Name')
        ->business_unit->toBe('New BU')
        ->account->toBe('New Account')
        ->privacy_agreed->toBeTrue();
});

test('import skips invalid rows', function () {
    $user = User::factory()->create();

    $csv = makeParticipantsCsv(<<<'CSV'
#,EE Number,EE Name,BU,Account
1,89,Valid Person,Ops,Acme
2,1234,,Ops,Acme
3,12345,Broken Person,Ops,Acme
4,55,Mystery Person,Ops,Acme
CSV);

    $this->actingAs($user)
        ->post(route('participants.import'), ['file' => $csv])
        ->assertRedirect(route('participants.index'));

    expect(Participant::query()->count())->toBe(2)
        ->and(Participant::query()->orderBy('employee_number')->pluck('employee_number')->all())
        ->toBe(['0055', '0089']);
});
