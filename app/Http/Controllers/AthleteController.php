<?php

namespace App\Http\Controllers;

use App\Mail\AthleteRejectedMail;
use App\Mail\AthleteValidatedMail;
use App\Models\Athlete;
use App\Models\Event;
use App\Models\FinancialLog;
use App\Models\User;
use App\Services\WeightCategoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;

class AthleteController extends Controller
{
    public function __construct(private WeightCategoryService $categories) {}

    // ── List ──────────────────────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user->isTechnical() || $user->isCoach() || $user->isFinancial(), 403);

        $query = Athlete::with(['coach', 'event'])
            // Coaches only see their own athletes
            ->when($user->isCoach() && ! $user->isTechnical(), fn ($q) => $q->where('coach_id', $user->id))
            ->when($request->event_id,            fn ($q) => $q->where('event_id', $request->event_id))
            ->when($request->registration_status, fn ($q) => $q->where('registration_status', $request->registration_status))
            ->when($request->payment_status,       fn ($q) => $q->where('payment_status', $request->payment_status))
            ->when($request->club,                 fn ($q) => $q->where('club', $request->club))
            ->when($request->age_category,         fn ($q) => $q->where('age_category', $request->age_category))
            ->when($request->gender,               fn ($q) => $q->where('gender', $request->gender))
            ->when($request->weight_category,      fn ($q) => $q->where('weight_category', $request->weight_category))
            ->when($request->search, function ($q) use ($request) {
                $q->where(function ($sub) use ($request) {
                    $sub->where('first_name', 'like', "%{$request->search}%")
                        ->orWhere('last_name',  'like', "%{$request->search}%")
                        ->orWhere('club',       'like', "%{$request->search}%")
                        ->orWhere('license_number', 'like', "%{$request->search}%");
                });
            });

        $counts = null;
        if ($user->isCoach() && ! $user->isTechnical()) {
            $counts = Athlete::where('coach_id', $user->id)->groupBy('registration_status')
                ->selectRaw('registration_status, COUNT(*) as n')->pluck('n', 'registration_status');
        }
        $perPage  = min((int) ($request->per_page ?? 30), 100);
        $athletes = $query->orderBy('last_name')->orderBy('id')->paginate($perPage);

        if ($user->isFinancial()) {
            $athletes->getCollection()->each->append('has_recorded_payment');
        }

        return response()->json([
            'success' => true,
            'data'    => $athletes->items(),
            'meta'    => [
                'total'        => $athletes->total(),
                'registration_counts' => $counts,
                'current_page' => $athletes->currentPage(),
                'last_page'    => $athletes->lastPage(),
            ],
        ]);
    }

    // ── Show single ───────────────────────────────────────────────────────────

    public function show(Athlete $athlete): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical() || Auth::id() === $athlete->coach_id, 403);

        return response()->json([
            'success' => true,
            'data'    => $athlete->load(['coach', 'event', 'validator']),
        ]);
    }

    // ── Create ────────────────────────────────────────────────────────────────

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'first_name'      => ['required', 'string', 'max:100'],
            'last_name'       => ['required', 'string', 'max:100'],
            'birth_date'      => ['required', 'date', 'before:today'],
            'birth_place'     => ['nullable', 'string', 'max:100'],
            'gender'          => ['required', Rule::in(['M', 'F'])],
            'age_category'    => ['nullable', Rule::in($this->categories->getAgeCategoryNames())],
            'weight_category' => ['nullable', 'string'],
            'weight'          => ['nullable', 'numeric', 'min:10', 'max:200'],
            'nationality'     => ['nullable', 'string', 'max:100'],
            'club'            => ['required', 'string', 'max:100'],
            'license_number'  => ['nullable', 'string', 'max:50'],
            'event_id'        => ['required', 'exists:events,id'],
            'coach_id'        => ['nullable', 'exists:users,id'],
        ]);

        $data['created_by'] = Auth::id();

        $user = Auth::user();

        // Block coaches when registrations are closed
        if (! $user->isTechnical()) {
            $event = Event::find($data['event_id']);
            abort_unless($event && $event->isRegistrationOpen(), 422, 'Les inscriptions pour cet événement sont fermées.');
            // Force coach_id to current user — non-technical users cannot assign to another coach
            $data['coach_id'] = $user->id;
        } elseif (! isset($data['coach_id'])) {
            $data['coach_id'] = null;
        }

        // Prevent duplicate registration (same name + same event)
        $duplicate = Athlete::where('event_id', $data['event_id'])
            ->whereRaw('LOWER(first_name) = ?', [strtolower($data['first_name'])])
            ->whereRaw('LOWER(last_name) = ?', [strtolower($data['last_name'])])
            ->exists();
        if ($duplicate) {
            return response()->json([
                'success' => false,
                'message' => 'Cet athlète est déjà inscrit à cette compétition.',
            ], 422);
        }

        // Respecter le défaut DB : nationality NOT NULL DEFAULT 'Sénégalaise'
        if (empty($data['nationality'])) {
            unset($data['nationality']);
        }

        $computedAge = $this->categories->getAgeCategoryFromAge(\Carbon\Carbon::parse($data['birth_date'])->age);
        abort_unless($computedAge, 422, 'Âge hors catégorie.');
        if (in_array($computedAge, ['Benjamin', 'Minime'], true) || empty($data['age_category'])) {
            $data['age_category'] = $computedAge;
        }
        abort_if(in_array($data['age_category'], ['Benjamin', 'Minime'], true) && $data['age_category'] !== $computedAge, 422, 'Catégorie d’âge incorrecte.');

        // Auto-compute weight_category if weight provided but category missing
        if (empty($data['weight_category']) && ! empty($data['weight']) && ! empty($data['age_category'])) {
            $data['weight_category'] = $this->categories->getWeightCategoryFromWeight(
                (float) $data['weight'], $data['age_category'], $data['gender']
            );
        }

        if (isset($data['weight_category']) || isset($data['weight'])) {
            abort_unless(in_array($data['weight_category'] ?? null, $this->categories->getWeightCategories($data['age_category'], $data['gender']), true), 422, 'Catégorie de poids incorrecte.');
        }

        $athlete = Athlete::create($data);

        return response()->json([
            'success' => true,
            'message' => 'Athlète ajouté avec succès.',
            'data'    => $athlete->load(['coach', 'event']),
        ], 201);
    }

    // ── Update ────────────────────────────────────────────────────────────────

    public function changeCategory(Request $request, Athlete $athlete): JsonResponse
    {
        abort_unless(Auth::id() === $athlete->coach_id || Auth::user()->isTechnical(), 403);
        DB::transaction(function () use ($request, $athlete) {
            $event = Event::lockForUpdate()->findOrFail($athlete->event_id);
            $row = Athlete::lockForUpdate()->findOrFail($athlete->id);
            abort_unless($event->isRegistrationOpen() && ! $event->draws()->exists() && ! $row->weigh_in_status, 422, 'Les corrections sont closes.');
            $data = $request->validate(['weight_category' => ['required', Rule::in($this->categories->getWeightCategories($row->age_category, $row->gender))]]);
            $row->update($data + ['last_modified_by' => Auth::id()]);
        });
        return response()->json(['success' => true, 'message' => 'Catégorie mise à jour.']);
    }

    public function update(Request $request, Athlete $athlete): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical() || Auth::id() === $athlete->coach_id, 403);

        // Block coaches when registrations are closed
        if (! Auth::user()->isTechnical()) {
            $event = $athlete->event;
            abort_unless($event && $event->isRegistrationOpen(), 422, 'Les inscriptions pour cet événement sont fermées.');
        }

        $data = $request->validate([
            'first_name'      => ['sometimes', 'string', 'max:100'],
            'last_name'       => ['sometimes', 'string', 'max:100'],
            'birth_date'      => ['sometimes', 'date'],
            'birth_place'     => ['nullable', 'string'],
            'gender'          => ['sometimes', Rule::in(['M', 'F'])],
            'age_category'    => ['sometimes', Rule::in($this->categories->getAgeCategoryNames())],
            'weight' => ['sometimes', 'nullable', 'numeric', 'between:10,200'],
            'weight_category' => ['sometimes', 'string'],
            'club'            => ['sometimes', 'string', 'max:100'],
            'license_number'  => ['nullable', 'string', 'max:50'],
        ]);

        if (array_intersect(['weight', 'birth_date', 'age_category', 'gender', 'weight_category'], array_keys($data))) {
            $age = $data['age_category'] ?? $athlete->age_category;
            if (isset($data['birth_date']) || isset($data['age_category'])) {
                $actual = $this->categories->getAgeCategoryFromAge(\Carbon\Carbon::parse($data['birth_date'] ?? $athlete->birth_date)->age);
                abort_unless($actual, 422, 'Âge hors catégorie.');
                if (in_array($actual, ['Benjamin', 'Minime'], true) || in_array($age, ['Benjamin', 'Minime'], true)) {
                    abort_if(isset($data['age_category']) && $data['age_category'] !== $actual, 422, 'Catégorie d’âge incorrecte.');
                    $data['age_category'] = $age = $actual;
                }
            }
            if (isset($data['weight']) && (float) $data['weight'] !== $athlete->weight) {
                abort_if($athlete->weigh_in_status || $athlete->event->draws()->exists(), 422, 'Poids verrouillé après pesée ou tirage.');
                $category = $age ? $this->categories->getWeightCategoryFromWeight((float) $data['weight'], $age, $data['gender'] ?? $athlete->gender) : null;
                abort_if(! $category || (isset($data['weight_category']) && $data['weight_category'] !== $category), 422, 'Poids incompatible avec la catégorie.');
                $data['weight_category'] = $category;
            }
            if (array_key_exists('weight', $data) && $data['weight'] === null && $athlete->weight !== null) {
                abort(422, 'Indiquez le poids déclaré.');
            }
            $weight = $data['weight_category'] ?? $athlete->weight_category;
            if ($weight !== null) {
                abort_unless(in_array($weight, $this->categories->getWeightCategories($age, $data['gender'] ?? $athlete->gender), true), 422, 'Catégorie de poids incorrecte.');
            }
        }
        if (! Auth::user()->isTechnical() && array_intersect(['weight_category', 'age_category', 'gender', 'birth_date'], array_keys($data))) {
            abort_if($athlete->weigh_in_status || $athlete->event->draws()->exists(), 422, 'Les corrections sont closes.');
        }
        $data['last_modified_by'] = Auth::id();
        $athlete->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Athlète mis à jour.',
            'data'    => $athlete->fresh(['coach', 'event']),
        ]);
    }

    // ── Delete ────────────────────────────────────────────────────────────────

    public function destroy(Athlete $athlete): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical(), 403);

        if ($athlete->registration_status === 'validated') {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de supprimer un athlète validé. Rejetez-le d\'abord.',
            ], 422);
        }

        $athlete->delete();
        return response()->json(['success' => true, 'message' => 'Athlète supprimé.']);
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical(), 403);
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']])['ids'];

        $athletes  = Athlete::whereIn('id', $ids)->get();
        $validated = $athletes->where('registration_status', 'validated')->count();
        $deletable = $athletes->where('registration_status', '!=', 'validated');

        if ($validated > 0 && $deletable->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => "Impossible de supprimer : {$validated} athlète(s) validé(s) sélectionné(s). Rejetez-les d'abord.",
            ], 422);
        }

        $deleted = Athlete::whereIn('id', $deletable->pluck('id')->all())->delete();

        $message = "{$deleted} athlète(s) supprimé(s).";
        if ($validated > 0) {
            $message .= " {$validated} athlète(s) validé(s) ignoré(s) (rejetez-les d'abord).";
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'deleted' => $deleted,
        ]);
    }

    // ── Validate / Reject ─────────────────────────────────────────────────────

    public function validate(Request $request, Athlete $athlete): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical(), 403);

        if (empty($athlete->weight_category)) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de valider : catégorie de poids manquante.',
            ], 422);
        }

        DB::transaction(function () use ($athlete) {
            $athlete->forceFill([
                'registration_status' => 'validated',
                'validated_by'        => Auth::id(),
                'validated_at'        => now(),
                'rejection_reason'    => null,
            ])->save();
        });

        $athlete->load(['coach', 'event']);
        if ($athlete->coach?->email) {
            try {
                Mail::to($athlete->coach->email)->queue(new AthleteValidatedMail($athlete));
            } catch (\Throwable) {}
        }

        return response()->json(['success' => true, 'message' => 'Athlète validé.', 'data' => $athlete->fresh()]);
    }

    public function bulkValidate(Request $request): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical(), 403);
        return $this->validateGroup($request, false);
    }

    public function validateByClub(Request $request): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical(), 403);
        return $this->validateGroup($request, true);
    }

    private function validateGroup(Request $request, bool $byClub): JsonResponse
    {
        $selection = $byClub ? ['club' => ['required', 'string', 'max:150']]
            : ['ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer', 'distinct']];
        $data = $request->validate($selection + [
            'event_id' => ['required', 'exists:events,id'],
            'preview' => ['sometimes', 'boolean'],
        ]);
        return DB::transaction(function () use ($data, $byClub) {
            $query = Athlete::where('event_id', $data['event_id']);
            if ($byClub) {
                $query->where('club', $data['club']);
            } else {
                $query->whereIn('id', $data['ids']);
            }
            $rows = $query->orderBy('id')->lockForUpdate()->get(['id', 'registration_status', 'weight_category']);
            $pending = $rows->where('registration_status', 'pending');
            $eligible = $pending->filter(fn ($row) => filled($row->weight_category));
            $count = $eligible->count();
            $missing = $pending->count() - $count;
            $other = ($byClub ? $rows->count() : count($data['ids'])) - $pending->count();
            $summary = "$count admissible(s), $missing poids à confirmer, $other hors sélection ou déjà traité(s).";
            if ($data['preview'] ?? false) {
                return response()->json(['success' => true, 'message' => $summary]);
            }
            Athlete::whereKey($eligible->pluck('id'))->update([
                'registration_status' => 'validated', 'validated_by' => Auth::id(),
                'validated_at' => now(), 'rejection_reason' => null,
            ]);
            return response()->json(['success' => true, 'validated' => $count, 'message' => "$count inscription(s) validée(s). $missing poids à confirmer."]);
        });
    }

    public function destroyByClub(Request $request): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical(), 403);

        $data = $request->validate([
            'club'     => ['required', 'string', 'max:150'],
            'event_id' => ['nullable', 'exists:events,id'],
        ]);

        $query = Athlete::where('club', $data['club'])
            ->when($data['event_id'] ?? null, fn ($q) => $q->where('event_id', $data['event_id']));

        $count = $query->count();
        $query->delete();

        return response()->json(['success' => true, 'message' => "{$count} athlète(s) du club supprimé(s).", 'deleted' => $count]);
    }

    public function reject(Request $request, Athlete $athlete): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical(), 403);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        DB::transaction(function () use ($athlete, $data) {
            $athlete->forceFill([
                'registration_status' => 'rejected',
                'rejection_reason'    => $data['reason'] ?? null,
                'validated_by'        => Auth::id(),
                'validated_at'        => now(),
            ])->save();
        });

        $athlete->load(['coach', 'event']);
        if ($athlete->coach?->email) {
            try {
                Mail::to($athlete->coach->email)->queue(new AthleteRejectedMail($athlete));
            } catch (\Throwable) {}
        }

        return response()->json(['success' => true, 'message' => 'Athlète rejeté.']);
    }

    public function bulkReject(Request $request): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical(), 403);
        $data = $request->validate([
            'ids'    => ['required', 'array', 'min:1'],
            'ids.*'  => ['integer'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $athletes = Athlete::whereIn('id', $data['ids'])
            ->where('registration_status', '!=', 'rejected')
            ->get();

        if ($athletes->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Aucun athlète à rejeter dans la sélection.',
            ], 422);
        }

        foreach ($athletes as $athlete) {
            $athlete->forceFill([
                'registration_status' => 'rejected',
                'rejection_reason'    => $data['reason'] ?? null,
                'validated_by'        => Auth::id(),
                'validated_at'        => now(),
            ])->save();

            $athlete->load(['coach', 'event']);
            if ($athlete->coach?->email) {
                try {
                    Mail::to($athlete->coach->email)->queue(new AthleteRejectedMail($athlete));
                } catch (\Throwable) {}
            }
        }

        return response()->json([
            'success'  => true,
            'message'  => "{$athletes->count()} athlète(s) rejeté(s).",
            'rejected' => $athletes->count(),
        ]);
    }

    // ── Categories by event ───────────────────────────────────────────────────

    public function categoriesByEvent(Request $request): JsonResponse
    {
        abort_unless(Auth::user()->isTechnical(), 403);

        $eventId = $request->validate(['event_id' => ['required', 'exists:events,id']])['event_id'];

        $event     = Event::findOrFail($eventId);
        $eventType = $event->type;

        $categories = Athlete::where('event_id', $eventId)
            ->validated()
            ->whereNotNull('weight_category')
            ->selectRaw('age_category, gender, weight_category, COUNT(*) as count')
            ->groupBy('age_category', 'gender', 'weight_category')
            ->orderBy('age_category')
            ->get()
            ->map(fn ($row) => [
                'key'             => "{$row->age_category}|{$row->gender}|{$row->weight_category}",
                'label'           => "{$row->age_category} " . ($row->gender === 'M' ? '♂' : '♀') . " {$row->weight_category}",
                'age_category'    => $row->age_category,
                'gender'          => $row->gender,
                'weight_category' => $row->weight_category,
                'count'           => $row->count,
            ]);

        return response()->json(['success' => true, 'data' => $categories]);
    }

    // ── Weight categories dropdown ────────────────────────────────────────────

    public function weightCategories(Request $request): JsonResponse
    {
        $data = $request->validate([
            'age_category' => ['required', 'string'],
            'gender'       => ['required', Rule::in(['M', 'F'])],
        ]);

        $cats = $this->categories->getWeightCategories($data['age_category'], $data['gender']);

        return response()->json(['success' => true, 'data' => $cats]);
    }
}
