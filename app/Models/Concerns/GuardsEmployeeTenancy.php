<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Model-layer tenant isolation for per-employee stores (ADR-0012 §4.2/§10,
 * extended to every agents-DB table by ADR-0024 §18/§19): any read/update/
 * delete built without an `employee_id` constraint throws at execution time,
 * before SQL reaches the database. Reach these tables through the AiEmployee
 * relations — they supply the constraint. Inserts via save() are exempt (a
 * new row carries its own employee_id).
 */
trait GuardsEmployeeTenancy
{
    protected static function bootGuardsEmployeeTenancy(): void
    {
        static::addGlobalScope('tenant-guard', function (Builder $builder): void {
            $builder->getQuery()->beforeQuery(function (QueryBuilder $query): void {
                if (! static::hasEmployeeConstraint($query)) {
                    throw new \RuntimeException(
                        static::class.' queried without an employee_id scope. Reach the '
                        .'central KB through the AiEmployee relation (ADR-0012 tenant isolation).'
                    );
                }
            });
        });
    }

    /** Does the query (or a nested group) constrain on employee_id? */
    protected static function hasEmployeeConstraint(QueryBuilder $query): bool
    {
        foreach ($query->wheres as $where) {
            $column = $where['column'] ?? null;
            if (is_string($column) && str_ends_with($column, 'employee_id')) {
                return true;
            }
            if (($where['type'] ?? null) === 'Nested'
                && ($where['query'] ?? null) instanceof QueryBuilder
                && static::hasEmployeeConstraint($where['query'])) {
                return true;
            }
        }

        return false;
    }
}
