<?php

use App\Models\Athlete;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'admin',     'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'technical', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'coach',     'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'financial', 'guard_name' => 'web']);

    $this->technical = User::factory()->create();
    $this->technical->assignRole('technical');

    $this->coach = User::factory()->create();
    $this->coach->assignRole('coach');

    $this->event = Event::factory()->create(['status' => 'open']);
});

// ── Index ────────────────────────────────────────────────────────────────────

it('technical staff can list athletes', function () {
    Athlete::factory(3)->create(['event_id' => $this->event->id]);

    $this->actingAs($this->technical)
        ->getJson('/api/athletes')
        ->assertOk()
        ->assertJsonStructure(['success', 'data']);
});

it('coach sees only own athletes', function () {
    Athlete::factory(2)->create(['event_id' => $this->event->id, 'coach_id' => $this->coach->id]);
    Athlete::factory(3)->create(['event_id' => $this->event->id]);

    $response = $this->actingAs($this->coach)
        ->getJson('/api/athletes')
        ->assertOk();

    expect($response['data'])->toHaveCount(2);
});

// ── Store ────────────────────────────────────────────────────────────────────

it('coach can register an athlete', function () {
    $payload = [
        'first_name'  => 'Test',
        'last_name'   => 'Athlete',
        'birth_date'  => '2000-01-01',
        'gender'      => 'M',
        'weight'      => 68.0,
        'club'        => 'Test Club',
        'event_id'    => $this->event->id,
        'nationality' => 'Sénégalais',
    ];

    $this->actingAs($this->coach)
        ->postJson('/api/athletes', $payload)
        ->assertStatus(201)
        ->assertJson(['success' => true]);

    $this->assertDatabaseHas('athletes', [
        'first_name' => 'Test',
        'last_name'  => 'Athlete',
        'coach_id'   => $this->coach->id,
    ]);
});

it('rejects athlete registration with missing required fields', function () {
    $this->actingAs($this->coach)
        ->postJson('/api/athletes', ['first_name' => 'Test'])
        ->assertUnprocessable();
});

// ── Validate ─────────────────────────────────────────────────────────────────

it('technical staff can validate an athlete', function () {
    $athlete = Athlete::factory()->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'pending',
    ]);

    $this->actingAs($this->technical)
        ->postJson("/api/athletes/{$athlete->id}/validate")
        ->assertOk()
        ->assertJson(['success' => true]);

    expect($athlete->fresh()->registration_status)->toBe('validated');
});

it('coach cannot validate athletes', function () {
    $athlete = Athlete::factory()->create(['event_id' => $this->event->id]);

    $this->actingAs($this->coach)
        ->postJson("/api/athletes/{$athlete->id}/validate")
        ->assertForbidden();
});

// ── Delete ───────────────────────────────────────────────────────────────────

it('technical staff can delete an athlete', function () {
    $athlete = Athlete::factory()->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'pending',
    ]);

    $this->actingAs($this->technical)
        ->deleteJson("/api/athletes/{$athlete->id}")
        ->assertOk();

    $this->assertSoftDeleted('athletes', ['id' => $athlete->id]);
});

// ── Security rules ────────────────────────────────────────────────────────────

it('cannot delete a validated athlete', function () {
    $athlete = Athlete::factory()->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'validated',
    ]);

    $this->actingAs($this->technical)
        ->deleteJson("/api/athletes/{$athlete->id}")
        ->assertStatus(422);

    $this->assertDatabaseHas('athletes', ['id' => $athlete->id]);
});

it('bulk delete skips validated athletes silently', function () {
    $validated = Athlete::factory()->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'validated',
    ]);
    $pending = Athlete::factory()->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'pending',
    ]);

    $this->actingAs($this->technical)
        ->postJson('/api/athletes/bulk-delete', ['ids' => [$validated->id, $pending->id]])
        ->assertOk()
        ->assertJsonFragment(['deleted' => 1]);

    $this->assertDatabaseHas('athletes', ['id' => $validated->id]);
    $this->assertSoftDeleted('athletes', ['id' => $pending->id]);
});

it('validation fails when weight_category is missing', function () {
    $athlete = Athlete::factory()->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'pending',
        'weight_category'     => null,
    ]);

    $this->actingAs($this->technical)
        ->postJson("/api/athletes/{$athlete->id}/validate")
        ->assertStatus(422);

    expect($athlete->fresh()->registration_status)->toBe('pending');
});

it('coach cannot register athlete for closed event', function () {
    $closed = Event::factory()->create(['status' => 'closed']);

    $this->actingAs($this->coach)
        ->postJson('/api/athletes', [
            'first_name' => 'Test',
            'last_name'  => 'Athlete',
            'birth_date' => '2005-01-01',
            'gender'     => 'M',
            'club'       => 'Club',
            'event_id'   => $closed->id,
        ])
        ->assertStatus(422);
});

// ── Bulk validate ─────────────────────────────────────────────────────────────

it('technical staff can bulk validate athletes', function () {
    $athletes = Athlete::factory(3)->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'pending',
        'weight_category'     => '-68kg',
    ]);
    $ids = $athletes->pluck('id')->toArray();

    $this->actingAs($this->technical)
        ->postJson('/api/athletes/bulk-validate', ['event_id' => $this->event->id, 'ids' => $ids])
        ->assertOk()
        ->assertJson(['success' => true]);

    foreach ($ids as $id) {
        expect(Athlete::find($id)->registration_status)->toBe('validated');
    }
});

it('bulk validate skips athletes without weight_category', function () {
    $withCat    = Athlete::factory()->create(['event_id' => $this->event->id, 'registration_status' => 'pending', 'weight_category' => '-68kg']);
    $withoutCat = Athlete::factory()->create(['event_id' => $this->event->id, 'registration_status' => 'pending', 'weight_category' => null]);

    $this->actingAs($this->technical)
        ->postJson('/api/athletes/bulk-validate', ['event_id' => $this->event->id, 'ids' => [$withCat->id, $withoutCat->id]])
        ->assertOk()
        ->assertJsonFragment(['validated' => 1]);

    expect($withCat->fresh()->registration_status)->toBe('validated');
    expect($withoutCat->fresh()->registration_status)->toBe('pending');
});

it('coach cannot bulk validate athletes', function () {
    $athlete = Athlete::factory()->create(['event_id' => $this->event->id, 'registration_status' => 'pending']);

    $this->actingAs($this->coach)
        ->postJson('/api/athletes/bulk-validate', ['event_id' => $this->event->id, 'ids' => [$athlete->id]])
        ->assertForbidden();
});

it('athlete nationality defaults to Sénégalaise when not provided', function () {
    $payload = [
        'first_name' => 'Seydou',
        'last_name'  => 'Traoré',
        'birth_date' => '2003-05-10',
        'gender'     => 'M',
        'club'       => 'Test Club',
        'event_id'   => $this->event->id,
    ];

    $this->actingAs($this->coach)
        ->postJson('/api/athletes', $payload)
        ->assertStatus(201);

    $this->assertDatabaseHas('athletes', [
        'first_name'  => 'Seydou',
        'nationality' => 'Sénégalaise',
    ]);
});

it('prevents duplicate athlete registration in the same event', function () {
    Athlete::factory()->create([
        'event_id'   => $this->event->id,
        'first_name' => 'Oumar',
        'last_name'  => 'Diallo',
    ]);

    $this->actingAs($this->coach)
        ->postJson('/api/athletes', [
            'first_name' => 'Oumar',
            'last_name'  => 'Diallo',
            'birth_date' => '2003-05-10',
            'gender'     => 'M',
            'club'       => 'Test Club',
            'event_id'   => $this->event->id,
        ])
        ->assertStatus(422);
});

// ── Show ──────────────────────────────────────────────────────────────────────

it('technical staff can view an athlete', function () {
    $athlete = Athlete::factory()->create(['event_id' => $this->event->id]);

    $this->actingAs($this->technical)
        ->getJson("/api/athletes/{$athlete->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $athlete->id);
});

it('coach can view their own athlete', function () {
    $athlete = Athlete::factory()->create([
        'event_id' => $this->event->id,
        'coach_id' => $this->coach->id,
    ]);

    $this->actingAs($this->coach)
        ->getJson("/api/athletes/{$athlete->id}")
        ->assertOk();
});

it('coach cannot view another coach\'s athlete', function () {
    $other = User::factory()->create();
    $other->assignRole('coach');
    $athlete = Athlete::factory()->create([
        'event_id' => $this->event->id,
        'coach_id' => $other->id,
    ]);

    $this->actingAs($this->coach)
        ->getJson("/api/athletes/{$athlete->id}")
        ->assertForbidden();
});

// ── Update ────────────────────────────────────────────────────────────────────

it('technical staff can update an athlete', function () {
    $athlete = Athlete::factory()->create(['event_id' => $this->event->id]);

    $this->actingAs($this->technical)
        ->putJson("/api/athletes/{$athlete->id}", ['club' => 'Nouveau Club TK'])
        ->assertOk()
        ->assertJson(['success' => true]);

    expect($athlete->fresh()->club)->toBe('Nouveau Club TK');
});

it('coach can update their own athlete', function () {
    $athlete = Athlete::factory()->create([
        'event_id'            => $this->event->id,
        'coach_id'            => $this->coach->id,
        'registration_status' => 'pending',
    ]);

    $this->actingAs($this->coach)
        ->putJson("/api/athletes/{$athlete->id}", ['club' => 'Club Modifié'])
        ->assertOk();

    expect($athlete->fresh()->club)->toBe('Club Modifié');
});

it('coach cannot update another coach\'s athlete', function () {
    $other = User::factory()->create();
    $other->assignRole('coach');
    $athlete = Athlete::factory()->create([
        'event_id' => $this->event->id,
        'coach_id' => $other->id,
    ]);

    $this->actingAs($this->coach)
        ->putJson("/api/athletes/{$athlete->id}", ['club' => 'Intrus'])
        ->assertForbidden();
});

// ── Bulk reject ───────────────────────────────────────────────────────────────

it('technical staff can bulk reject athletes', function () {
    $athletes = Athlete::factory(3)->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'pending',
    ]);
    $ids = $athletes->pluck('id')->toArray();

    $this->actingAs($this->technical)
        ->postJson('/api/athletes/bulk-reject', ['ids' => $ids, 'reason' => 'Documents manquants'])
        ->assertOk()
        ->assertJson(['success' => true]);

    foreach ($ids as $id) {
        $a = Athlete::find($id);
        expect($a->registration_status)->toBe('rejected');
        expect($a->rejection_reason)->toBe('Documents manquants');
    }
});

it('bulk reject returns 422 when all athletes are already rejected', function () {
    $athlete = Athlete::factory()->create([
        'event_id'            => $this->event->id,
        'registration_status' => 'rejected',
    ]);

    $this->actingAs($this->technical)
        ->postJson('/api/athletes/bulk-reject', ['ids' => [$athlete->id]])
        ->assertStatus(422);
});

// ── Validate by club ──────────────────────────────────────────────────────────

it('technical staff can validate all athletes from a club', function () {
    Athlete::factory(3)->create([
        'event_id'            => $this->event->id,
        'club'                => 'Club Alpha TK',
        'registration_status' => 'pending',
        'weight_category'     => '-68kg',
    ]);

    $this->actingAs($this->technical)
        ->postJson('/api/athletes/validate-by-club', [
            'club'     => 'Club Alpha TK',
            'event_id' => $this->event->id,
        ])
        ->assertOk()
        ->assertJsonFragment(['validated' => 3]);

    expect(
        Athlete::where('club', 'Club Alpha TK')->where('registration_status', 'validated')->count()
    )->toBe(3);
});

it('validate-by-club skips already validated athletes', function () {
    Athlete::factory(2)->create([
        'event_id'            => $this->event->id,
        'club'                => 'Club Beta TK',
        'registration_status' => 'validated',
    ]);

    $this->actingAs($this->technical)
        ->postJson('/api/athletes/validate-by-club', ['club' => 'Club Beta TK', 'event_id' => $this->event->id])
        ->assertOk()
        ->assertJsonFragment(['validated' => 0]);
});

// ── Delete by club ────────────────────────────────────────────────────────────

it('technical staff can delete all athletes from a club', function () {
    Athlete::factory(2)->create([
        'event_id' => $this->event->id,
        'club'     => 'Club Gamma TK',
    ]);

    $this->actingAs($this->technical)
        ->postJson('/api/athletes/delete-by-club', [
            'club'     => 'Club Gamma TK',
            'event_id' => $this->event->id,
        ])
        ->assertOk()
        ->assertJsonFragment(['deleted' => 2]);

    expect(Athlete::where('club', 'Club Gamma TK')->count())->toBe(0);
});

it('previews club validation within one event and excludes missing weights', function () {
    $a = Athlete::factory()->create(['event_id'=>$this->event->id,'club'=>'Alpha','registration_status'=>'pending']);
    $missing = Athlete::factory()->create(['event_id'=>$this->event->id,'club'=>'Alpha','weight_category'=>null]);
    $url='/api/athletes/validate-by-club';
    $this->actingAs($this->technical)->postJson($url,['club'=>'Alpha'])->assertUnprocessable();
    $payload=['club'=>'Alpha','event_id'=>$this->event->id];
    $this->postJson($url,$payload+['preview'=>true])->assertOk();
    expect($a->fresh()->registration_status)->toBe('pending');
    $this->postJson($url,$payload)->assertJsonFragment(['validated'=>1]);
    expect($missing->fresh()->registration_status)->toBe('pending');
});

it('restricts family tracking to a signed link for exactly one registration', function () {
    $a = Athlete::factory()->create(['first_name'=>'UniqueTrackTest']);
    $this->get('/verifier-inscription?q=UniqueTrackTest')->assertOk()->assertDontSee('UniqueTrackTest');
    $this->get('/suivi/'.$a->id)->assertForbidden();
    $this->get($a->trackingUrl())->assertOk()->assertSee('UniqueTrackTest');
});

it('saves the declared weight and matching category until weigh-in', function () {
    $this->event->update(['status'=>'open','registration_deadline'=>now()->addDay()]);
    $row = Athlete::factory()->create(['event_id'=>$this->event->id,'coach_id'=>$this->coach->id,'age_category'=>'Minime','weight'=>24,'weight_category'=>'-25kg']);
    $url='/api/athletes/'.$row->id;
    $this->actingAs($this->coach)->putJson($url,['weight'=>26])->assertOk();
    expect($row->fresh()->weight)->toBe(26.0)->and($row->fresh()->weight_category)->toBe('-27kg');
    $row->forceFill(['weigh_in_status'=>'passed'])->save();
    $this->putJson($url,['weight'=>28])->assertUnprocessable();
});

it('returns all coach athletes across pages with stable totals', function () {
    Athlete::factory(101)->create(['coach_id'=>$this->coach->id,'event_id'=>$this->event->id,'registration_status'=>'pending']);
    $url='/api/athletes?per_page=100&page=';
    $one=$this->actingAs($this->coach)->getJson($url.'1')->assertOk();
    $two=$this->getJson($url.'2')->assertOk();
    expect($one->json('meta.total'))->toBe(101)->and((int)$one->json('meta.registration_counts.pending'))->toBe(101)
        ->and(count(array_unique(array_merge($one->json('data.*.id'), $two->json('data.*.id')))))->toBe(101);
});

it('renders only eligible competitions in the coach registration dashboard', function () {
    $this->event->update(['name'=>'Eligible Coach Fixture','status'=>'open','registration_deadline'=>now()->addDay()]);
    Event::factory()->create(['name'=>'Expired Coach Fixture','status'=>'open','registration_deadline'=>now()->subMinute()]);
    $this->actingAs($this->coach->fresh())->get('/dashboard/coach')->assertOk()
        ->assertSee('Eligible Coach Fixture')->assertDontSee('Expired Coach Fixture')->assertDontSee("api.get('/api/events')", false);
});
