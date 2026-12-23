<?php

namespace App\Models\Scopes;

use App\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Hides mail-only customers from every Site query, so health checks, deploys, bulk
 * actions, counts and MCP site tools never touch them. Mail code opts in with
 * Site::withMail() / Site::mailOnly(). Raw `DB::table('sites')` queries and
 * `exists:sites,id` rules do not pass here: they need their own `kind` condition.
 */
final class CmsSitesScope implements Scope
{
    /**
     * @param  Builder<Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('kind'), Site::KIND_CMS);
    }
}
