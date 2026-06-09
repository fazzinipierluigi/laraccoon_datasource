<?php
/**
 * @author Pierluigi Fazzini <fazzinipierluigi@gmail.com>
 */

namespace Fazzinipierluigi\LaraccoonDatasource;

use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EloquentSource
{
    private $filtered_dataset;
    private int $total = 0;
    private ?array $groups = null;

    /**
     * Process a Raccoon Tables server-side request and prepare the dataset.
     *
     * @param  QueryBuilder|EloquentBuilder  $data_set       Base query (filters applied on top)
     * @param  Request                        $request        Incoming HTTP request
     * @param  array|null                     $field_map      Maps client field index → DB column(s): ['clientIdx' => 'db_col'] or ['clientIdx' => ['col1','col2']]
     * @param  array|null                     $search_fields  Field indexes searched during globalSearch
     * @param  array|null                     $aggregations   ['fieldIndex' => 'sum|avg|min|max|count'] for group agValues
     */
    public function apply($data_set, $request, ?array $field_map = null, ?array $search_fields = null, ?array $aggregations = null): void
    {
        if (!($data_set instanceof QueryBuilder || $data_set instanceof EloquentBuilder))
            throw new \InvalidArgumentException('data_set must be an instance of Illuminate\Database\Query\Builder or Illuminate\Database\Eloquent\Builder');

        if (!($request instanceof Request))
            throw new \InvalidArgumentException('request must be an instance of Illuminate\Http\Request');

        $this->filtered_dataset = clone $data_set;

        $params = $this->parseRequest($request);

        if (!empty($params['filters']))
            $this->applyFilters($params['filters'], $field_map);

        if (!empty($params['globalSearch']) && !empty($search_fields))
            $this->applyGlobalSearch($params['globalSearch'], $search_fields, $field_map);

        // Count total after filters/search, before sort and pagination
        $this->total = $this->filtered_dataset->count();

        if (!empty($params['sort']))
            $this->applySort($params['sort'], $field_map);

        if (!empty($params['rowGroups']))
            $this->applyGroups($params['rowGroups'], $field_map, $aggregations);

        $start = max(0, (int)($params['start'] ?? 0));
        $limit = (int)($params['limit'] ?? 0);

        if ($limit <= 0)
            $this->filtered_dataset->take(0);
        else
            $this->filtered_dataset->skip($start)->take($limit);
    }

    /**
     * Return the underlying query builder after all processing.
     *
     * @return QueryBuilder|EloquentBuilder
     */
    public function getData()
    {
        return $this->filtered_dataset;
    }

    /**
     * Return the response as a PHP array: {data, total, groups?}
     *
     * @param  callable|null  $output  Optional callback ($row): array — transform each row
     * @return array
     */
    public function getArray(?callable $output = null): array
    {
        if ($output !== null) {
            $data = [];
            foreach ($this->filtered_dataset->get() as $row) {
                $mapped = $output($row);
                if (!is_array($mapped))
                    throw new \RuntimeException('The output callback must return an array');
                if (!empty($mapped)) {
                    if ($this->isMultiArray($mapped))
                        $data = array_merge($data, $mapped);
                    else
                        $data[] = $mapped;
                }
            }
        } else {
            $data = $this->filtered_dataset->get()->map(function ($item) {
                return method_exists($item, 'toArray') ? $item->toArray() : (array)$item;
            })->toArray();
        }

        $response = [
            'data'  => $data,
            'total' => $this->total,
        ];

        if ($this->groups !== null)
            $response['groups'] = $this->groups;

        return $response;
    }

    /**
     * Return the response as a JSON HTTP response.
     *
     * @param  callable|null  $output
     * @return \Illuminate\Http\JsonResponse
     */
    public function getResponse(?callable $output = null): \Illuminate\Http\JsonResponse
    {
        return response()->json($this->getArray($output));
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function parseRequest(Request $request): array
    {
        $all = $request->all();

        return [
            'start'        => (int)($all['start'] ?? 0),
            'limit'        => isset($all['limit']) ? (int)$all['limit'] : 0,
            'sort'         => $this->decodeArrayParam($all['sort'] ?? null),
            'filters'      => $this->decodeArrayParam($all['filters'] ?? null),
            'rowGroups'    => $this->decodeArrayParam($all['rowGroups'] ?? null),
            // GET uses 'search', POST uses 'globalSearch'
            'globalSearch' => trim((string)($all['globalSearch'] ?? $all['search'] ?? '')),
        ];
    }

    private function decodeArrayParam(mixed $value): ?array
    {
        if (is_null($value))  return null;
        if (is_array($value)) return $value;
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : null;
        }
        return null;
    }

    private function applyFilters(array $filters, ?array $field_map): void
    {
        foreach ($filters as $filter) {
            if (!isset($filter['index'], $filter['sign'])) continue;

            $col   = $this->resolveField($filter['index'], $field_map);
            $sign  = $filter['sign'];
            $value = $filter['value'] ?? null;

            $this->applyFilterToQuery($this->filtered_dataset, $col, $sign, $value, 'where');
        }
    }

    private function applyGlobalSearch(string $search, array $search_fields, ?array $field_map): void
    {
        $this->filtered_dataset->where(function ($query) use ($search, $search_fields, $field_map) {
            $first = true;
            foreach ($search_fields as $index) {
                $col  = $this->resolveField($index, $field_map);
                $cols = is_array($col) ? $col : [$col];
                foreach ($cols as $c) {
                    $clause = $first ? 'where' : 'orWhere';
                    $query->{$clause}($c, 'LIKE', '%' . $search . '%');
                    $first = false;
                }
            }
        });
    }

    private function applySort(array $sort, ?array $field_map): void
    {
        foreach ($sort as $item) {
            if (!isset($item['index'])) continue;

            $dir = strtoupper($item['dir'] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC';
            $col = $this->resolveField($item['index'], $field_map);

            foreach ((is_array($col) ? $col : [$col]) as $c) {
                $this->filtered_dataset->orderBy($c, $dir);
            }
        }
    }

    private function applyGroups(array $row_groups, ?array $field_map, ?array $aggregations): void
    {
        $group_query = clone $this->filtered_dataset;
        $select      = [];
        $aliases     = []; // position → alias

        foreach ($row_groups as $pos => $index) {
            $col   = $this->resolveField($index, $field_map);
            $dbcol = is_array($col) ? $col[0] : $col;
            $alias = 'rg_' . $pos;

            $select[]        = $dbcol . ' AS ' . $alias;
            $aliases[$pos]   = $alias;

            $group_query->groupBy($dbcol);
        }

        $select[] = DB::raw('COUNT(*) AS rg_amount');

        $agg_aliases = [];
        if (!empty($aggregations)) {
            foreach ($aggregations as $agg_index => $agg_fn) {
                $agg_fn = strtoupper($agg_fn);
                if (!in_array($agg_fn, ['SUM', 'AVG', 'MIN', 'MAX', 'COUNT'])) continue;

                $agg_col = $this->resolveField($agg_index, $field_map);
                if (is_array($agg_col)) $agg_col = $agg_col[0];

                $agg_alias             = 'agg_' . preg_replace('/[^a-z0-9]/i', '_', $agg_index);
                $select[]              = DB::raw("{$agg_fn}({$agg_col}) AS {$agg_alias}");
                $agg_aliases[$agg_index] = $agg_alias;
            }
        }

        $group_query->select($select);

        $this->groups = [];
        foreach ($group_query->get() as $row) {
            $row   = (array)$row;
            $parts = [];
            foreach ($aliases as $pos => $alias) {
                $parts[] = (string)($row[$alias] ?? '');
            }
            $key   = implode('/', $parts);
            $entry = ['amount' => (int)($row['rg_amount'] ?? 0)];

            if (!empty($agg_aliases)) {
                $ag_values = [];
                foreach ($agg_aliases as $agg_index => $agg_alias) {
                    $ag_values[$agg_index] = $row[$agg_alias] ?? null;
                }
                $entry['agValues'] = $ag_values;
            }

            $this->groups[$key] = $entry;
        }
    }

    /**
     * Resolve a client field index to one or more DB column names.
     */
    private function resolveField(string $index, ?array $field_map): string|array
    {
        if (!empty($field_map[$index]))
            return $field_map[$index];

        return $index;
    }

    /**
     * Apply a single filter operator to a query builder.
     *
     * @param  QueryBuilder|EloquentBuilder  $query
     * @param  string|array                  $field   DB column(s)
     * @param  string                        $sign    Raccoon filter operator
     * @param  mixed                         $value
     * @param  string                        $clause  'where' or 'orWhere'
     */
    private function applyFilterToQuery($query, string|array $field, string $sign, mixed $value, string $clause): void
    {
        $cols = is_array($field) ? $field : [$field];

        // Multi-column field: OR across all mapped columns within a single filter condition
        if (count($cols) > 1) {
            $query->{$clause}(function ($sub) use ($cols, $sign, $value) {
                $first = true;
                foreach ($cols as $col) {
                    $c = $first ? 'where' : 'orWhere';
                    $this->applyFilterToQuery($sub, $col, $sign, $value, $c);
                    $first = false;
                }
            });
            return;
        }

        $col       = $cols[0];
        $rawClause = ($clause === 'orWhere') ? 'orWhereRaw' : 'whereRaw';

        switch ($sign) {
            case '=': // contains (case-insensitive)
                $query->{$clause}($col, 'LIKE', '%' . $value . '%');
                break;

            case '!=': // not contains
                $query->{$clause}($col, 'NOT LIKE', '%' . $value . '%');
                break;

            case '==': // equals exact
                $query->{$clause}($col, '=', $value);
                break;

            case '!==': // not equals
                $query->{$clause}($col, '!=', $value);
                break;

            case '>':
                $query->{$clause}($col, '>', $value);
                break;

            case '<':
                $query->{$clause}($col, '<', $value);
                break;

            case 'a_': // starts with
                $query->{$clause}($col, 'LIKE', $value . '%');
                break;

            case '_a': // ends with
                $query->{$clause}($col, 'LIKE', '%' . $value);
                break;

            case 'regex':
                // MySQL/MariaDB REGEXP — case-insensitive by default for most collations
                $query->{$rawClause}($col . ' REGEXP ?', [$value]);
                break;

            case 'empty':
                $query->{$clause}(function ($sub) use ($col) {
                    $sub->whereNull($col)->orWhere($col, '=', '');
                });
                break;

            case '!empty':
                $query->{$clause}(function ($sub) use ($col) {
                    $sub->whereNotNull($col)->where($col, '!=', '');
                });
                break;

            case '+': // numeric >= 0
                $query->{$clause}($col, '>=', 0);
                break;

            case '-': // numeric < 0
                $query->{$clause}($col, '<', 0);
                break;

            case 'in':
                if (is_array($value)) {
                    $inClause = ($clause === 'orWhere') ? 'orWhereIn' : 'whereIn';
                    $query->{$inClause}($col, $value);
                }
                break;

            case 'T': // boolean true
                $query->{$clause}($col, '=', true);
                break;

            case 'F': // boolean false — also match NULL
                $query->{$clause}(function ($sub) use ($col) {
                    $sub->where($col, '=', false)->orWhereNull($col);
                });
                break;
        }
    }

    private function isMultiArray(array $a): bool
    {
        $rv = array_filter($a, 'is_array');
        return count($rv) > 0 && count($a) === count($rv);
    }
}
