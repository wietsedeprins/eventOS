<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Http\Controllers;

use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Experience\Models\FaqItem;
use EventOS\Modules\Experience\Models\InfoPage;
use EventOS\Modules\Experience\Support\Presenter;
use EventOS\Modules\Experience\Support\Translations;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Practical visitor information pages and the FAQ. */
final class InfoController extends ExperienceController
{
    public function index(Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('view', $event);

        return response()->json(['data' => [
            'categories' => InfoPage::CATEGORIES,
            'info' => InfoPage::query()->where('event_id', $event->id)->orderBy('sort_order')->orderBy('id')->get()->map(fn (InfoPage $i) => Presenter::info($i))->values(),
            'faq' => FaqItem::query()->where('event_id', $event->id)->orderBy('sort_order')->orderBy('id')->get()->map(fn (FaqItem $f) => Presenter::faq($f))->values(),
        ]]);
    }

    public function storeInfo(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $data = $this->validateInfo($request, $event, true);
        $page = $this->save(new InfoPage(['event_id' => $event->id]), $data, $event, $request, 'experience.info_created');

        return response()->json(['data' => Presenter::info($page)], 201);
    }

    public function updateInfo(Request $request, Organization $organization, Event $event, string $infoPage): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $page = $this->find(InfoPage::class, $event, $infoPage);
        $page = $this->save($page, $this->validateInfo($request, $event, false), $event, $request, 'experience.info_updated');

        return response()->json(['data' => Presenter::info($page)]);
    }

    public function destroyInfo(Request $request, Organization $organization, Event $event, string $infoPage): Response
    {
        Gate::authorize('manageContent', $event);
        $this->remove($this->find(InfoPage::class, $event, $infoPage), $event, $request, 'experience.info_deleted');

        return response()->noContent();
    }

    public function storeFaq(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $item = $this->save(new FaqItem(['event_id' => $event->id]), $this->validateFaq($request, $event, true), $event, $request, 'experience.faq_created');

        return response()->json(['data' => Presenter::faq($item)], 201);
    }

    public function updateFaq(Request $request, Organization $organization, Event $event, string $faq): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $item = $this->find(FaqItem::class, $event, $faq);
        $item = $this->save($item, $this->validateFaq($request, $event, false), $event, $request, 'experience.faq_updated');

        return response()->json(['data' => Presenter::faq($item)]);
    }

    public function destroyFaq(Request $request, Organization $organization, Event $event, string $faq): Response
    {
        Gate::authorize('manageContent', $event);
        $this->remove($this->find(FaqItem::class, $event, $faq), $event, $request, 'experience.faq_deleted');

        return response()->noContent();
    }

    /** Reorder FAQ items or info pages in one go: body {type, order: [uuid, …]}. */
    public function reorder(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageContent', $event);
        $data = $request->validate([
            'type' => ['required', Rule::in(['faq', 'info'])],
            'order' => ['required', 'array', 'max:500'],
            'order.*' => ['uuid', 'distinct'],
        ]);
        $model = $data['type'] === 'faq' ? FaqItem::class : InfoPage::class;
        DB::transaction(function () use ($model, $data, $event, $request): void {
            foreach (array_values($data['order']) as $i => $uuid) {
                $model::query()->where('event_id', $event->id)->where('uuid', $uuid)->update(['sort_order' => ($i + 1) * 10]);
            }
            EventExperience::bump($event);
            $this->audit->record('experience.reordered', $event, ['type' => $data['type']], null, $this->user($request));
        });

        return $this->index($organization, $event);
    }

    /**
     * @template T of InfoPage|FaqItem
     *
     * @param  T  $model
     * @param  array<string, mixed>  $data
     * @return T
     */
    private function save(InfoPage|FaqItem $model, array $data, Event $event, Request $request, string $action): InfoPage|FaqItem
    {
        DB::transaction(function () use ($model, $data, $event, $request, $action): void {
            if (! $model->exists && ! isset($data['sort_order'])) {
                $data['sort_order'] = ((int) $model::query()->where('event_id', $event->id)->max('sort_order')) + 10;
            }
            $model->fill($data)->save();
            EventExperience::bump($event);
            $this->audit->record($action, $model, [], null, $this->user($request));
        });

        return $model;
    }

    private function remove(InfoPage|FaqItem $model, Event $event, Request $request, string $action): void
    {
        DB::transaction(function () use ($model, $event, $request, $action): void {
            $model->delete();
            EventExperience::bump($event);
            $this->audit->record($action, $model, [], null, $this->user($request));
        });
    }

    /** @return array<string, mixed> */
    private function validateInfo(Request $request, Event $event, bool $creating): array
    {
        $settings = $this->settings($event);
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'category' => [$req, Rule::in(InfoPage::CATEGORIES)],
            'title' => [$req, ...Translations::rules($settings, true, 120)],
            'body' => [$req, ...Translations::rules($settings, true, 10000)],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'published' => ['sometimes', 'boolean'],
        ]);

        return self::clean($data, ['title', 'body']);
    }

    /** @return array<string, mixed> */
    private function validateFaq(Request $request, Event $event, bool $creating): array
    {
        $settings = $this->settings($event);
        $req = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'category' => ['sometimes', ...Translations::rules($settings, false, 60)],
            'question' => [$req, ...Translations::rules($settings, true, 300)],
            'answer' => [$req, ...Translations::rules($settings, true, 4000)],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'published' => ['sometimes', 'boolean'],
        ]);

        return self::clean($data, ['category', 'question', 'answer']);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private static function clean(array $data, array $fields): array
    {
        foreach ($fields as $f) {
            if (array_key_exists($f, $data)) {
                $data[$f] = Translations::clean($data[$f]);
            }
        }

        return $data;
    }
}
