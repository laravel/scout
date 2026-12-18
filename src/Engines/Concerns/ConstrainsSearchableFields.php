<?php

namespace Laravel\Scout\Engines\Concerns;

use Closure;
use Illuminate\Support\Str;
use Laravel\Scout\Builder;

trait ConstrainsSearchableFields
{
    /**
     * Apply the "where" constraints of the search to the query, translating any aliased searchable fields.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  \Laravel\Scout\Builder  $builder
     * @return void
     */
    protected function applySearchableFieldConstraints($query, Builder $builder)
    {
        foreach ($builder->wheres as $where) {
            if ($where['field'] === '__soft_deleted') {
                continue;
            }

            $this->constrainSearchableField(
                $query,
                $builder,
                $where['field'],
                fn ($query, $column) => $query->where($column, $where['operator'], $where['value']),
                negated: in_array($where['operator'], ['!=', '<>'], true),
                positive: fn ($query, $column) => $query->where($column, '=', $where['value']),
            );
        }

        foreach ($builder->whereIns as $field => $values) {
            $this->constrainSearchableField($query, $builder, $field, fn ($query, $column) => $query->whereIn($column, $values));
        }

        foreach ($builder->whereNotIns as $field => $values) {
            $this->constrainSearchableField(
                $query,
                $builder,
                $field,
                fn ($query, $column) => $query->whereNotIn($column, $values),
                negated: true,
                positive: fn ($query, $column) => $query->whereIn($column, $values),
            );
        }
    }

    /**
     * Constrain the query by a field, which may be an alias for a related model's column or a JSON path.
     *
     * A negated constraint on a related column excludes the models with any related row that matches, as engines do for arrays.
     *
     * @param  \Illuminate\Database\Eloquent\Builder  $query
     * @param  \Laravel\Scout\Builder  $builder
     * @param  string  $field
     * @param  \Closure  $constraint
     * @param  bool  $negated
     * @param  \Closure|null  $positive
     * @return void
     */
    protected function constrainSearchableField($query, Builder $builder, string $field, Closure $constraint, bool $negated = false, ?Closure $positive = null)
    {
        $path = method_exists($builder->model, 'searchableFieldAliases')
            ? ($builder->model->searchableFieldAliases()[$field] ?? null)
            : null;

        if ($path === null) {
            $constraint($query, $field);

            return;
        }

        $relation = Str::beforeLast(Str::before($path, '->'), '.');

        if ($relation === Str::before($path, '->') || ! $builder->model->isRelation(Str::before($relation, '.'))) {
            $constraint($query, $path);

            return;
        }

        $column = Str::after($path, $relation.'.');

        if ($negated && $positive) {
            $query->whereDoesntHave($relation, fn ($query) => $positive($query, $query->qualifyColumn($column)));

            return;
        }

        $query->whereHas($relation, fn ($query) => $constraint($query, $query->qualifyColumn($column)));
    }
}
