<?php

use App\Models\Athlete;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['admin', 'technical', 'financial', 'coach'] as $role) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }

    $this->financial = User::factory()->create();
    $this->financial->assignRole('financial');

    $this->technical = User::factory()->create();
    $this->technical->assignRole('technical');

    $this->event   = Event::factory()->create(['registration_fee' => 5000]);
    $this->athlete = Athlete::factory()->create([
        'event_id'       => $this->event->id,
        'payment_status' => 'unpaid',
    ]);
});

it('financial staff can record a payment', function () {
    $this->actingAs($this->financial)
        ->postJson("/api/financial/athletes/{$this->athlete->id}/payment", [
            'amount'         => 5000,
            'payment_method' => 'cash',
        ])
        ->assertOk()
        ->assertJson(['success' => true]);

    $this->athlete->refresh();
    expect($this->athlete->payment_status)->toBe('temp_validated');
    expect($this->athlete->payment_amount)->toBe(5000.0);
});

it('financial staff can definitively validate a payment', function () {
    $this->athlete->forceFill([
        'payment_status' => 'temp_validated',
        'payment_date' => now(),
        'payment_amount' => 5000,
    ])->save();

    $this->actingAs($this->financial)
        ->postJson("/api/financial/athletes/{$this->athlete->id}/validate")
        ->assertOk()
        ->assertJson(['success' => true]);

    expect($this->athlete->fresh()->payment_status)->toBe('validated');
});

it('generates a receipt for paid athlete', function () {
    $this->athlete->forceFill([
        'payment_status' => 'validated',
        'payment_amount' => 5000,
        'receipt_number' => 'REC-000001',
        'payment_date' => now(),
    ])->save();

    $this->actingAs($this->financial)
        ->get("/api/financial/athletes/{$this->athlete->id}/receipt")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});

it('technical staff cannot record payments', function () {
    $this->actingAs($this->technical)
        ->postJson("/api/financial/athletes/{$this->athlete->id}/payment", ['amount' => 5000])
        ->assertForbidden();
});

it('bulk temp validate works for validated athletes', function () {
    $athletes = Athlete::factory(3)->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'validated',
        'payment_status'      => 'unpaid',
    ]);
    $ids = $athletes->pluck('id')->toArray();

    $this->actingAs($this->financial)
        ->postJson('/api/financial/bulk-temp-validate', ['ids' => $ids])
        ->assertOk()
        ->assertJson(['success' => true]);

    foreach ($ids as $id) {
        expect(Athlete::find($id)->payment_status)->toBe('temp_validated');
    }
});

it('bulk temp validate skips non-validated athletes', function () {
    $pending   = Athlete::factory()->create(['event_id' => $this->event->id, 'registration_status' => 'pending',   'payment_status' => 'unpaid']);
    $validated = Athlete::factory()->create(['event_id' => $this->event->id, 'registration_status' => 'validated', 'payment_status' => 'unpaid']);

    $this->actingAs($this->financial)
        ->postJson('/api/financial/bulk-temp-validate', ['ids' => [$pending->id, $validated->id]])
        ->assertOk()
        ->assertJsonFragment(['updated' => 1]);

    expect($pending->fresh()->payment_status)->toBe('unpaid');
    expect($validated->fresh()->payment_status)->toBe('temp_validated');
});

// ── editPayment ───────────────────────────────────────────────────────────────

it('financial staff can edit a payment amount and status', function () {
    $this->athlete->forceFill([
        'payment_status' => 'temp_validated',
        'payment_date' => now(),
        'payment_amount' => 3000,
    ])->save();

    $this->actingAs($this->financial)
        ->putJson("/api/financial/athletes/{$this->athlete->id}/payment", [
            'amount' => 5000,
            'status' => 'validated',
        ])
        ->assertOk()
        ->assertJson(['success' => true]);

    $this->athlete->refresh();
    expect($this->athlete->payment_amount)->toBe(5000.0);
    expect($this->athlete->payment_status)->toBe('validated');
});

it('edit payment rejects invalid status', function () {
    $this->actingAs($this->financial)
        ->putJson("/api/financial/athletes/{$this->athlete->id}/payment", [
            'amount' => 5000,
            'status' => 'invalid_status',
        ])
        ->assertUnprocessable();
});

// ── tempValidate ──────────────────────────────────────────────────────────────

it('financial staff can grant temporary validation with a future deadline', function () {
    $this->actingAs($this->financial)
        ->postJson("/api/financial/athletes/{$this->athlete->id}/temp-validate", [
            'deadline' => now()->addDays(7)->format('Y-m-d'),
            'notes'    => 'Accord verbal du responsable',
        ])
        ->assertOk()
        ->assertJson(['success' => true]);

    expect($this->athlete->fresh()->payment_status)->toBe('temp_validated');
});

it('temp-validate requires a future deadline', function () {
    $this->actingAs($this->financial)
        ->postJson("/api/financial/athletes/{$this->athlete->id}/temp-validate", [
            'deadline' => now()->subDay()->format('Y-m-d'),
        ])
        ->assertUnprocessable();
});

it('temp-validate requires a deadline', function () {
    $this->actingAs($this->financial)
        ->postJson("/api/financial/athletes/{$this->athlete->id}/temp-validate", [])
        ->assertUnprocessable();
});

// ── paymentDetails ────────────────────────────────────────────────────────────

it('financial staff can retrieve payment details', function () {
    $this->athlete->forceFill([
        'payment_status' => 'temp_validated',
        'payment_date' => now(),
        'payment_amount' => 5000,
        'receipt_number' => 'REC-000001',
    ])->save();

    $this->actingAs($this->financial)
        ->getJson("/api/financial/athletes/{$this->athlete->id}/payment")
        ->assertOk()
        ->assertJsonStructure([
            'data' => ['id', 'full_name', 'payment_status', 'payment_amount', 'receipt_number'],
        ])
        ->assertJsonPath('data.payment_status', 'temp_validated');
});

it('technical staff cannot view payment details', function () {
    $this->actingAs($this->technical)
        ->getJson("/api/financial/athletes/{$this->athlete->id}/payment")
        ->assertForbidden();
});

// ── bulk definitive validate ──────────────────────────────────────────────────

it('bulk definitive validate works', function () {
    $athletes = Athlete::factory(2)->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'validated',
        'payment_status'      => 'temp_validated',
        'payment_date' => now(),
        'payment_amount' => 5000,
    ]);

    $this->actingAs($this->financial)
        ->postJson('/api/financial/bulk-validate', ['ids' => $athletes->pluck('id')->toArray()])
        ->assertOk()
        ->assertJson(['success' => true]);

    foreach ($athletes as $a) {
        expect($a->fresh()->payment_status)->toBe('validated');
    }
});

it('skips unpaid records and logs each confirmed payment once on retry', function () {
    $paid = Athlete::factory()->create(['registration_status'=>'validated', 'payment_status'=>'paid', 'payment_amount'=>5000, 'payment_date'=>now(), 'event_id'=>$this->event->id]);
    $unpaid = Athlete::factory()->create(['registration_status'=>'validated', 'payment_status'=>'unpaid', 'event_id'=>$this->event->id]);
    foreach ([1, 0] as $expected) {
        $this->actingAs($this->financial)->postJson('/api/financial/bulk-validate', ['ids'=>[$paid->id, $unpaid->id]])->assertOk()->assertJsonFragment(['updated'=>$expected]);
    }
    expect($unpaid->fresh()->payment_status)->toBe('unpaid');
    expect(\App\Models\FinancialLog::where('athlete_id', $paid->id)->where('action', 'definitive_validated')->count())->toBe(1);
});

it('requires a reason for a waiver and records zero without collecting money', function () {
    $url = "/api/financial/athletes/{$this->athlete->id}/payment";
    $data = ['payment_method' => 'dispense', 'amount' => 0];
    $this->actingAs($this->financial)->postJson($url, $data)->assertUnprocessable();
    $this->postJson($url, $data + ['notes' => 'Invitation de la ligue'])->assertOk();
    $this->postJson("/api/financial/athletes/{$this->athlete->id}/validate")->assertOk();
    expect($this->athlete->fresh()->payment_amount)->toBe(0.0);
});

it('selects identical athletes for CSV, PDF and Excel when filtering payment', function () {
    $paid = Athlete::factory()->create(['payment_status'=>'paid','event_id'=>$this->event->id]);
    Athlete::factory()->create(['payment_status'=>'unpaid','event_id'=>$this->event->id]);
    $filter = '?event_id='.$this->event->id.'&payment_status=paid';
    $this->actingAs($this->technical);
    $csv = $this->get('/exports/athletes/csv'.$filter)->assertOk()->streamedContent();
    $lines = preg_split('/\r?\n/', trim($csv));
    expect(count($lines))->toBe(2)->and((int) str_getcsv($lines[1], ';')[0])->toBe($paid->id);
    $xlsx = $this->get('/exports/athletes/xlsx'.$filter)->assertOk()->baseResponse->getFile()->getPathname();
    try {
        $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($xlsx)->getActiveSheet();
        expect($sheet->getHighestDataRow())->toBe(2)->and((int)$sheet->getCell('A2')->getValue())->toBe($paid->id);
    } finally { unlink($xlsx); }
    \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('loadView')->once()->withArgs(fn ($view, $data) =>
        $view === 'exports.athletes-pdf' && $data['athletes']->modelKeys() === [$paid->id]
    )->andReturnSelf();
    \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('setPaper')->once()->andReturnSelf();
    \Barryvdh\DomPDF\Facade\Pdf::shouldReceive('download')->once()->andReturn(response('PDF'));
    $this->get('/exports/athletes/pdf'.$filter)->assertOk();
});

it('refuses a receipt after administrative prevalidation alone', function () {
    $url = '/api/financial/athletes/'.$this->athlete->id;
    $this->actingAs($this->financial)->postJson($url.'/temp-validate', ['deadline'=>now()->addDay()->toDateString()])->assertOk();
    $this->get($url.'/receipt')->assertUnprocessable();
    expect($this->athlete->fresh()->receipt_number)->toBeNull();
});
