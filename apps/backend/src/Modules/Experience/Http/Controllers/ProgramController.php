<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Actions\NotifyProgramChange;
use EventOS\Modules\Experience\Models\Artist;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Models\Performance;
use EventOS\Modules\Experience\Models\Stage;
use EventOS\Modules\Experience\Support\ExperienceImage;
use EventOS\Modules\Experience\Support\Presenter;
use EventOS\Modules\Experience\Support\Translations;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Line-up: stages, artists and performances. Every change raises the content version. */
final class ProgramController extends ExperienceController
{
    public function __construct(AuditLogger $audit, private readonly NotifyProgramChange $notify)
    {
        parent::__construct($audit);
    }

    // --- Overview -----------------------------------------------------------------

    public function index(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('view', $event);
        $stages = Stage::query()->where('event_id', $event->id)->orderBy('sort_order')->orderBy('id')->get();
        $artists = Artist::query()->where('event_id', $event->id)->orderBy('name')->get();
        $performances = Performance::query()->where('event_id', $event->id)->orderBy('starts_at')->get();
        $stageUuids = $stages->pluck('uuid', 'id');
        $artistUuids = $artists->pluck('uuid', 'id');

        return response()->json(['data' => [
            'event' => Presenter::event($event),
            'stages' => $stages->map(fn (Stage $s) => Presenter::stage($s))->values(),
            'artists' => $artists->map(fn (Artist $a) => Presenter::artist($a))->values(),
            'performances' => $performances->map(fn (Performance $p) => Presenter::performance($p, $artistUuids[$p->artist_id], $stageUuids[$p->stage_id]))->values(),
        ]]);
    }

    // --- Stages -------------------------------------------------------------------

    public function storeStage(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $data = $this->validateStage($request, $event, true);
        $stage = DB::transaction(function () use ($data, $event, $request) {
            $stage = Stage::query()->create(['event_id' => $event->id] + $data);
            $this->changed($event, 'experience.stage_created', $stage, $request);

            return $stage;
        });

        return response()->json(['data' => Presenter::stage($stage)], 201);
    }

    public function updateStage(Request $request, Organization $organization, Event $event, string $stage): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $model = $this->find(Stage::class, $event, $stage);
        $data = $this->validateStage($request, $event, false);
        DB::transaction(function () use ($model, $data, $event, $request): void {
            $model->update($data);
            $this->changed($event, 'experience.stage_updated', $model, $request);
        });

        return response()->json(['data' => Presenter::stage($model)]);
    }

    public function destroyStage(Request $request, Organization $organization, Event $event, string $stage): Response
    {
        Gate::authorize('manageContent', $event);
        $model = $this->find(Stage::class, $event, $stage);
        if (Performance::query()->where('stage_id', $model->id)->exists()) {
            throw new DomainRuleViolation('stage_has_performances', 'Een podium met optredens kan niet verwijderd worden; verplaats of verwijder eerst de optredens.');
        }
        DB::transaction(function () use ($model, $event, $request): void {
            $model->delete();
            $this->changed($event, 'experience.stage_deleted', $model, $request);
        });

        return response()->noContent();
    }

    // --- Artists ------------------------------------------------------------------

    public function storeArtist(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $data = $this->validateArtist($request, $event, true);
        $artist = DB::transaction(function () use ($data, $event, $request) {
            $artist = Artist::query()->create(['event_id' => $event->id] + $data);
            $this->changed($event, 'experience.artist_created', $artist, $request);

            return $artist;
        });

        return response()->json(['data' => Presenter::artist($artist)], 201);
    }

    public function updateArtist(Request $request, Organization $organization, Event $event, string $artist): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $model = $this->find(Artist::class, $event, $artist);
        $data = $this->validateArtist($request, $event, false);
        DB::transaction(function () use ($model, $data, $event, $request): void {
            $model->update($data);
            $this->changed($event, 'experience.artist_updated', $model, $request);
        });

        return response()->json(['data' => Presenter::artist($model)]);
    }

    public function uploadArtistImage(Request $request, Organization $organization, Event $event, string $artist): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $model = $this->find(Artist::class, $event, $artist);
        $request->validate(['image' => ['required', 'file', 'max:6144']]);
        $path = ExperienceImage::store($event, $request->file('image'), 'artist', 1024);
        $previous = $model->image_path;
        DB::transaction(function () use ($model, $path, $event, $request): void {
            $model->update(['image_path' => $path]);
            $this->changed($event, 'experience.artist_image_updated', $model, $request);
        });
        ExperienceImage::delete($previous);

        return response()->json(['data' => Presenter::artist($model)]);
    }

    public function deleteArtistImage(Request $request, Organization $organization, Event $event, string $artist): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $model = $this->find(Artist::class, $event, $artist);
        $previous = $model->image_path;
        DB::transaction(function () use ($model, $event, $request): void {
            $model->update(['image_path' => null]);
            $this->changed($event, 'experience.artist_image_removed', $model, $request);
        });
        ExperienceImage::delete($previous);

        return response()->json(['data' => Presenter::artist($model)]);
    }

    public function destroyArtist(Request $request, Organization $organization, Event $event, string $artist): Response
    {
        Gate::authorize('manageContent', $event);
        $model = $this->find(Artist::class, $event, $artist);
        if (Performance::query()->where('artist_id', $model->id)->exists()) {
            throw new DomainRuleViolation('artist_has_performances', 'Een artiest met optredens kan niet verwijderd worden; verwijder eerst de optredens of zet de artiest offline.');
        }
        DB::transaction(function () use ($model, $event, $request): void {
            $model->delete();
            $this->changed($event, 'experience.artist_deleted', $model, $request);
        });
        ExperienceImage::delete($model->image_path);

        return response()->noContent();
    }

    // --- Performances ---------------------------------------------------------------

    public function storePerformance(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $data = $this->validatePerformance($request, $event, null);
        $performance = DB::transaction(function () use ($data, $event, $request) {
            $performance = Performance::query()->create(['event_id' => $event->id, 'status' => Performance::SCHEDULED] + $data);
            $this->changed($event, 'experience.performance_created', $performance, $request);

            return $performance;
        });

        return response()->json(['data' => $this->presentPerformance($performance)], 201);
    }

    public function updatePerformance(Request $request, Organization $organization, Event $event, string $performance): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $model = $this->find(Performance::class, $event, $performance);
        $data = $this->validatePerformance($request, $event, $model);
        $notify = $request->boolean('notify_favorites');

        $relevant = DB::transaction(function () use ($model, $data, $event, $request, $notify) {
            $model->fill($data);
            $relevant = $model->isDirty(['starts_at', 'ends_at', 'stage_id', 'status']);
            if ($relevant) {
                $model->changed_at = now();
            }
            $model->save();
            $this->changed($event, 'experience.performance_updated', $model, $request, ['notify_favorites' => $notify && $relevant]);

            return $relevant;
        });

        // After the commit: a refused push (hourly limit) must not undo the program change.
        $push = null;
        $pushError = null;
        if ($notify && $relevant) {
            try {
                $push = Presenter::push(($this->notify)($event, $model->refresh(), $this->user($request)));
            } catch (DomainRuleViolation $e) {
                $pushError = ['code' => $e->errorCode, 'message' => $e->getMessage()];
            }
        }

        return response()->json(['data' => $this->presentPerformance($model) + ['push' => $push, 'push_error' => $pushError]]);
    }

    public function destroyPerformance(Request $request, Organization $organization, Event $event, string $performance): Response
    {
        Gate::authorize('manageContent', $event);
        $model = $this->find(Performance::class, $event, $performance);
        DB::transaction(function () use ($model, $event, $request): void {
            $model->delete();
            $this->changed($event, 'experience.performance_deleted', $model, $request);
        });

        return response()->noContent();
    }

    // --- Helpers --------------------------------------------------------------------

    /** @param array<string, mixed> $extra */
    private function changed(Event $event, string $action, Model $subject, Request $request, array $extra = []): void
    {
        EventExperience::bump($event);
        $this->audit->record($action, $subject, $extra, null, $this->user($request));
    }

    /** @return array<string, mixed> */
    private function presentPerformance(Performance $p): array
    {
        return Presenter::performance($p, (string) Artist::query()->whereKey($p->artist_id)->value('uuid'), (string) Stage::query()->whereKey($p->stage_id)->value('uuid'));
    }

    /** @return array<string, mixed> */
    private function validateStage(Request $request, Event $event, bool $creating): array
    {
        $settings = $this->settings($event);
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'name' => [$req, ...Translations::rules($settings, true, 60)],
            'description' => ['sometimes', ...Translations::rules($settings, false, 500)],
            'color' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ]);

        return $this->cleanTranslations($data, ['name', 'description']);
    }

    /** @return array<string, mixed> */
    private function validateArtist(Request $request, Event $event, bool $creating): array
    {
        $settings = $this->settings($event);
        $data = $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:120'],
            'bio' => ['sometimes', ...Translations::rules($settings, false, 4000)],
            'genre' => ['sometimes', 'nullable', 'string', 'max:80'],
            'country' => ['sometimes', 'nullable', 'string', 'size:2', 'alpha'],
            'links' => ['sometimes', 'nullable', 'array:website,instagram,spotify,youtube,soundcloud,tiktok'],
            'links.*' => ['nullable', 'url:https', 'max:255'],
            'published' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }
        if (isset($data['country'])) {
            $data['country'] = strtoupper($data['country']);
        }
        if (array_key_exists('links', $data)) {
            $data['links'] = array_filter($data['links'] ?? [], fn ($v) => $v !== null && $v !== '') ?: null;
        }

        return $this->cleanTranslations($data, ['bio']);
    }

    /** @return array<string, mixed> */
    private function validatePerformance(Request $request, Event $event, ?Performance $existing): array
    {
        $settings = $this->settings($event);
        $req = $existing === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'artist' => [$req, 'uuid'],
            'stage' => [$req, 'uuid'],
            'starts_at' => [$req, 'date'],
            'ends_at' => [$req, 'date'],
            'title' => ['sometimes', ...Translations::rules($settings, false, 80)],
            'description' => ['sometimes', ...Translations::rules($settings, false, 1000)],
            'status' => ['sometimes', Rule::in([Performance::SCHEDULED, Performance::CANCELLED])],
            'notify_favorites' => ['sometimes', 'boolean'],
        ]);
        unset($data['notify_favorites']);

        if (isset($data['artist'])) {
            $data['artist_id'] = $this->find(Artist::class, $event, $data['artist'])->id;
        }
        if (isset($data['stage'])) {
            $data['stage_id'] = $this->find(Stage::class, $event, $data['stage'])->id;
        }
        unset($data['artist'], $data['stage']);

        foreach (['starts_at', 'ends_at'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Carbon::parse($data[$field])->utc()->startOfMinute();
            }
        }
        $starts = $data['starts_at'] ?? $existing?->starts_at;
        $ends = $data['ends_at'] ?? $existing?->ends_at;
        $stageId = $data['stage_id'] ?? $existing?->stage_id;
        $status = $data['status'] ?? $existing?->status ?? Performance::SCHEDULED;

        if ($ends <= $starts) {
            $this->fail('ends_at', 'Het einde moet na het begin liggen.');
        }
        if ($starts->diffInHours($ends) > 24) {
            $this->fail('ends_at', 'Een optreden duurt maximaal 24 uur.');
        }
        if ($starts < $event->starts_at->copy()->subDay() || $ends > $event->ends_at->copy()->addDay()) {
            $this->fail('starts_at', 'Het optreden moet binnen de periode van het evenement vallen.');
        }
        if ($status === Performance::SCHEDULED) {
            $overlap = Performance::query()->where('event_id', $event->id)->where('stage_id', $stageId)
                ->where('status', Performance::SCHEDULED)->where('starts_at', '<', $ends)->where('ends_at', '>', $starts)
                ->when($existing !== null, fn ($q) => $q->whereKeyNot($existing->id))->exists();
            if ($overlap) {
                throw new DomainRuleViolation('stage_overlap', 'Op dit podium is er op dat moment al een ander optreden gepland.', 409);
            }
        }

        return $this->cleanTranslations($data, ['title', 'description']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function cleanTranslations(array $data, array $fields): array
    {
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = Translations::clean($data[$field]);
            }
        }

        return $data;
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
