<?php

declare(strict_types=1);

namespace EventOS\Modules\Catalog\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Catalog\Http\Resources\ProductCategoryResource;
use EventOS\Modules\Catalog\Models\ProductCategory;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class ProductCategoryController
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Organization $organization, Event $event): AnonymousResourceCollection
    {
        Gate::authorize('viewCatalog', $event);

        return ProductCategoryResource::collection(
            ProductCategory::query()->withCount('products')->where('event_id', $event->id)->orderBy('sort_order')->orderBy('name')->get()
        );
    }

    public function store(Request $request, Organization $organization, Event $event): JsonResponse
    {
        Gate::authorize('manageCatalog', $event);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('product_categories')->where('event_id', $event->id)],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $category = ProductCategory::query()->create(['event_id' => $event->id] + array_filter($data, fn ($v) => $v !== null));
        $this->audit->record('product_category.created', $category, ['name' => $category->name], null, $this->user($request));

        return response()->json(['data' => ProductCategoryResource::make($category)], 201);
    }

    public function update(Request $request, Organization $organization, Event $event, string $category): ProductCategoryResource
    {
        Gate::authorize('manageCatalog', $event);
        $model = self::find($event, $category);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80', Rule::unique('product_categories')->where('event_id', $event->id)->ignore($model->id)],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $model->update($data);
        $this->audit->record('product_category.updated', $model, $data, null, $this->user($request));

        return ProductCategoryResource::make($model);
    }

    public function destroy(Request $request, Organization $organization, Event $event, string $category): Response
    {
        Gate::authorize('manageCatalog', $event);
        $model = self::find($event, $category);
        if ($model->products()->exists()) {
            throw new DomainRuleViolation('category_not_empty', 'Een categorie met producten kan niet verwijderd worden; deactiveer ze of verplaats eerst de producten.');
        }

        $model->delete();
        $this->audit->record('product_category.deleted', $model, ['name' => $model->name], null, $this->user($request));

        return response()->noContent();
    }

    public static function find(Event $event, string $uuid): ProductCategory
    {
        return ProductCategory::query()->where('event_id', $event->id)->where('uuid', $uuid)->firstOrFail();
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
