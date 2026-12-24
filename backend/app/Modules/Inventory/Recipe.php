<?php

namespace App\Modules\Inventory;

use App\Core\Tenant\TenantModel;

/** Recipe version (docs/m11-spec.md §b). Written through RecipeService with the query builder; this model is the audit entity. */
class Recipe extends TenantModel
{
    protected $guarded = [];
}
