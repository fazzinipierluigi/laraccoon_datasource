<?php
/**
 * @author Pierluigi Fazzini <fazzinipierluigi@gmail.com>
 */

namespace Fazzinipierluigi\LaraccoonDatasource;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use InvalidArgumentException;

class EloquentSource
{
    /** Every operator understood by Raccoon Tables. */
    public const SIGNS = ['=', '!=', '==', '!==', '>', '<', 'a_', '_a', 'regex', 'empty', '!empty', '+', '-', 'in', 'T', 'F'];

    /** Operators that ignore the filter value. */
    private const VALUELESS_SIGNS = ['empty', '!empty', '+', '-', 'T', 'F'];

    private const AGGREGATES = ['SUM', 'AVG', 'MIN', 'MAX', 'COUNT'];

    /** Escape character used in every LIKE: portable across MySQL, PostgreSQL, SQLite and SQL Server. */
    private const LIKE_ESCAPE = '!';

    private $filtered_dataset;
    private int $total = 0;
    private ?array $groups = null;

    /** @var array<string, array{columns: string[], filter: ?callable, signs: ?string[]}> */
    private array $fields = [];

    private int $max_limit = 500;
    private int $max_regex_length = 128;
    private array $disabled_signs = [];
    private ?string $stable_key = null;

    // -------------------------------------------------------------------------
    // Configuration
    // -------------------------------------------------------------------------

    /** Maximum number of rows returned per page (the client `limit` is clamped to it). Default 500. */
    public function maxLimit(int $max): static
    {
        if ($max < 1)
            throw new InvalidArgumentException('maxLimit must be at least 1');
        $this->max_limit = $max;
        return $this;
    }

    /** Maximum length of a `regex` filter value. Default 128. */
    public function maxRegexLength(int $max): static
    {
        if ($max < 1)
            throw new InvalidArgumentException('maxRegexLength must be at least 1');
        $this->max_regex_length = $max;
        return $this;
    }

    /** Disable operators for every field, e.g. ['regex']. A request using them gets a 422. */
    public function disableSigns(array $signs): static
    {
        $this->disabled_signs = array_values(array_intersect(self::SIGNS, $signs));
        return $this;
    }

    /**
     * Column appended as last ORDER BY to make pagination deterministic.
     * Defaults to the model's qualified primary key for Eloquent builders;
     * must be set explicitly for plain query builders.
     */
    public function stableKey(?string $column): static
    {
        $this->stable_key = $column;
        return $this;
    }

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Process a Raccoon Tables server-side request and prepare the dataset.
     *
     * Only the indexes declared in $field_map can be filtered, sorted, grouped or
     * searched: any other index sent by the browser is rejected with a 422
     * (InvalidRequestException).
     *
     * @param  QueryBuilder|EloquentBuilder  $data_set       Base query (filters applied on top)
     * @param  Request                        $request        Incoming HTTP request
     * @param  array|null                     $field_map      Client index → definition. Each entry can be:
     *                                                         'col'                    (index == column)
     *                                                         'idx' => 'db_col'
     *                                                         'idx' => ['col1', 'col2'] (ORed in filters)
     *                                                         'idx' => fn (Builder $q, string $sign, mixed $value) => ...
     *                                                         'idx' => ['column' => ..., 'filter' => fn, 'signs' => [...]]
     * @param  array|null                     $search_fields  Field indexes searched during globalSearch
     * @param  array|null                     $aggregations   ['fieldIndex' => 'sum|avg|min|max|count'] for group agValues
     */
    public function apply($data_set, $request, ?array $field_map = null, ?array $search_fields = null, ?array $aggregations = null): void
    {
        if (!($data_set instanceof QueryBuilder || $data_set instanceof EloquentBuilder))
            throw new InvalidArgumentException('data_set must be an instance of Illuminate\Database\Query\Builder or Illuminate\Database\Eloquent\Builder');

        if (!($request instanceof Request))
            throw new InvalidArgumentException('request must be an instance of Illuminate\Http\Request');

        $this->fields = $this->normalizeFieldMap($field_map);
        $search_fields = $this->validateSearchFields($search_fields ?? []);
        $aggregations = $this->validateAggregations($aggregations ?? []);

        $this->filtered_dataset = clone $data_set;
        $this->groups = null;

        $params = $this->parseRequest($request);

        // Build phase: everything is validated here, no query is executed.
        if (!empty($params['filters']))
            $this->applyFilters($params['filters']);

        if ($params['globalSearch'] !== '' && !empty($search_fields))
            $this->applyGlobalSearch($params['globalSearch'], $search_fields);

        $group_query = !empty($params['rowGroups'])
            ? $this->buildGroupQuery($params['rowGroups'], $aggregations)
            : null;

        if (!empty($params['sort']))
            $this->applySort($params['sort']);

        $this->applyStableOrder();

        // Execution phase
        $this->total = $this->countTotal();

        if ($group_query !== null)
            $this->groups = $this->fetchGroups(...$group_query);

        $start = max(0, $params['start']);
        $limit = min(max(0, $params['limit']), $this->max_limit);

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
    // Field map
    // -------------------------------------------------------------------------

    private function normalizeFieldMap(?array $field_map): array
    {
        $fields = [];

        foreach ($field_map ?? [] as $index => $definition) {
            if (is_int($index)) {
                if (!is_string($definition) || $definition === '')
                    throw new InvalidArgumentException("field_map entry #{$index} without a key must be a column name");
                $index = $definition;
            }

            if ($definition instanceof Closure)
                $definition = ['filter' => $definition];
            elseif (is_string($definition) || (is_array($definition) && !Arr::isAssoc($definition)))
                $definition = ['column' => $definition];
            elseif (!is_array($definition))
                throw new InvalidArgumentException("field_map entry '{$index}' is not valid");

            $columns = array_values((array)($definition['column'] ?? []));
            foreach ($columns as $column)
                if (!is_string($column) || $column === '')
                    throw new InvalidArgumentException("field_map entry '{$index}' has an invalid column");

            $filter = $definition['filter'] ?? null;
            if ($filter !== null && !is_callable($filter))
                throw new InvalidArgumentException("field_map entry '{$index}': filter must be callable");

            if (empty($columns) && $filter === null)
                throw new InvalidArgumentException("field_map entry '{$index}' needs a column or a filter");

            $signs = $definition['signs'] ?? null;
            if ($signs !== null) {
                if (!is_array($signs) || array_diff($signs, self::SIGNS))
                    throw new InvalidArgumentException("field_map entry '{$index}': signs must be a subset of " . implode(' ', self::SIGNS));
                $signs = array_values($signs);
            }

            $fields[(string)$index] = ['columns' => $columns, 'filter' => $filter, 'signs' => $signs];
        }

        return $fields;
    }

    /** Look up a client-supplied index: only declared fields are accepted. */
    private function field(mixed $index, string $path): array
    {
        if ((is_string($index) || is_int($index)) && isset($this->fields[(string)$index]))
            return $this->fields[(string)$index];

        throw new InvalidRequestException([$path => 'Unknown field.']);
    }

    private function validateSearchFields(array $search_fields): array
    {
        foreach ($search_fields as $index) {
            if (!is_string($index) || !isset($this->fields[$index]))
                throw new InvalidArgumentException("search field '{$index}' is not declared in field_map");
        }
        return array_values($search_fields);
    }

    private function validateAggregations(array $aggregations): array
    {
        $valid = [];
        foreach ($aggregations as $index => $fn) {
            $fn = strtoupper((string)$fn);
            if (!in_array($fn, self::AGGREGATES, true))
                throw new InvalidArgumentException("aggregation '{$fn}' for '{$index}' is not one of sum|avg|min|max|count");
            if (!isset($this->fields[(string)$index]) || empty($this->fields[(string)$index]['columns']))
                throw new InvalidArgumentException("aggregation field '{$index}' is not declared in field_map with a column");
            $valid[(string)$index] = $fn;
        }
        return $valid;
    }

    // -------------------------------------------------------------------------
    // Request parsing
    // -------------------------------------------------------------------------

    private function parseRequest(Request $request): array
    {
        $all = $request->all();

        // GET uses 'search', POST uses 'globalSearch'
        $search = $all['globalSearch'] ?? $all['search'] ?? '';
        if (!is_scalar($search))
            throw new InvalidRequestException(['globalSearch' => 'Must be a string.']);

        return [
            'start'        => is_numeric($all['start'] ?? null) ? (int)$all['start'] : 0,
            'limit'        => is_numeric($all['limit'] ?? null) ? (int)$all['limit'] : 0,
            'sort'         => $this->decodeArrayParam($all, 'sort'),
            'filters'      => $this->decodeArrayParam($all, 'filters'),
            'rowGroups'    => $this->decodeArrayParam($all, 'rowGroups'),
            'globalSearch' => trim((string)$search),
        ];
    }

    private function decodeArrayParam(array $all, string $key): ?array
    {
        $value = $all[$key] ?? null;

        if ($value === null || $value === '') return null;
        if (is_array($value)) return $value;
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) return $decoded;
        }

        throw new InvalidRequestException([$key => 'Must be an array.']);
    }

    // -------------------------------------------------------------------------
    // Filters and search
    // -------------------------------------------------------------------------

    private function applyFilters(array $filters): void
    {
        foreach (array_values($filters) as $i => $filter) {
            if (!is_array($filter) || !array_key_exists('index', $filter) || !array_key_exists('sign', $filter))
                throw new InvalidRequestException(["filters.{$i}" => 'A filter needs index and sign.']);

            $field = $this->field($filter['index'], "filters.{$i}.index");
            $sign  = $filter['sign'];
            $value = $this->validateFilter($field, $sign, $filter['value'] ?? null, "filters.{$i}");

            $this->applyFieldFilter($this->filtered_dataset, $field, $sign, $value);
        }
    }

    /** Validate sign and value; returns the normalized value. */
    private function validateFilter(array $field, mixed $sign, mixed $value, string $path): mixed
    {
        if (!is_string($sign) || !in_array($sign, self::SIGNS, true))
            throw new InvalidRequestException(["{$path}.sign" => 'Unknown operator.']);

        if (in_array($sign, $this->disabled_signs, true) || ($field['signs'] !== null && !in_array($sign, $field['signs'], true)))
            throw new InvalidRequestException(["{$path}.sign" => 'Operator not allowed for this field.']);

        if (in_array($sign, self::VALUELESS_SIGNS, true))
            return null;

        if ($sign === 'in') {
            if (!is_array($value))
                throw new InvalidRequestException(["{$path}.value" => 'Must be a list of values.']);
            foreach ($value as $item)
                if ($item !== null && !is_scalar($item))
                    throw new InvalidRequestException(["{$path}.value" => 'Must be a list of plain values.']);
            return array_values($value);
        }

        if ($value !== null && !is_scalar($value))
            throw new InvalidRequestException(["{$path}.value" => 'Must be a plain value.']);

        if ($sign === 'regex') {
            if (!is_string($value) || $value === '')
                throw new InvalidRequestException(["{$path}.value" => 'Must be a non-empty string.']);
            if (mb_strlen($value) > $this->max_regex_length)
                throw new InvalidRequestException(["{$path}.value" => "Must not exceed {$this->max_regex_length} characters."]);
        }

        return $value;
    }

    private function applyFieldFilter($query, array $field, string $sign, mixed $value): void
    {
        // Custom filter: isolated in its own group so an orWhere inside cannot leak out.
        if ($field['filter'] !== null) {
            $filter = $field['filter'];
            $query->where(function ($sub) use ($filter, $sign, $value) {
                $filter($sub, $sign, $value);
            });
            return;
        }

        $columns = $field['columns'];

        if (count($columns) === 1) {
            $this->applyColumnFilter($query, $columns[0], $sign, $value);
            return;
        }

        // Multi-column field: OR across all mapped columns within a single filter condition
        $query->where(function ($group) use ($columns, $sign, $value) {
            foreach ($columns as $column) {
                $group->orWhere(function ($sub) use ($column, $sign, $value) {
                    $this->applyColumnFilter($sub, $column, $sign, $value);
                });
            }
        });
    }

    /** $column always comes from the server-side field map. */
    private function applyColumnFilter($query, string $column, string $sign, mixed $value): void
    {
        switch ($sign) {
            case '=': // contains
                $this->whereLike($query, $column, '%' . $this->escapeLike($query, $value) . '%');
                break;

            case '!=': // not contains
                $this->whereLike($query, $column, '%' . $this->escapeLike($query, $value) . '%', true);
                break;

            case '==': // equals exact
                $query->where($column, '=', $value);
                break;

            case '!==': // not equals
                $query->where($column, '!=', $value);
                break;

            case '>':
                $query->where($column, '>', $value);
                break;

            case '<':
                $query->where($column, '<', $value);
                break;

            case 'a_': // starts with
                $this->whereLike($query, $column, $this->escapeLike($query, $value) . '%');
                break;

            case '_a': // ends with
                $this->whereLike($query, $column, '%' . $this->escapeLike($query, $value));
                break;

            case 'regex':
                $this->whereRegex($query, $column, $value);
                break;

            case 'empty':
                $query->where(function ($sub) use ($column) {
                    $sub->whereNull($column)->orWhere($column, '=', '');
                });
                break;

            case '!empty':
                $query->whereNotNull($column)->where($column, '!=', '');
                break;

            case '+': // numeric >= 0
                $query->where($column, '>=', 0);
                break;

            case '-': // numeric < 0
                $query->where($column, '<', 0);
                break;

            case 'in':
                $query->whereIn($column, $value);
                break;

            case 'T': // boolean true
                $query->where($column, '=', true);
                break;

            case 'F': // boolean false — also match NULL
                $query->where(function ($sub) use ($column) {
                    $sub->where($column, '=', false)->orWhereNull($column);
                });
                break;
        }
    }

    private function applyGlobalSearch(string $search, array $search_fields): void
    {
        $this->filtered_dataset->where(function ($query) use ($search, $search_fields) {
            foreach ($search_fields as $index) {
                $field = $this->fields[$index];

                if ($field['filter'] !== null) {
                    $filter = $field['filter'];
                    $query->orWhere(function ($sub) use ($filter, $search) {
                        $filter($sub, '=', $search);
                    });
                    continue;
                }

                foreach ($field['columns'] as $column)
                    $this->whereLike($query, $column, '%' . $this->escapeLike($query, $search) . '%', false, 'or');
            }
        });
    }

    // -------------------------------------------------------------------------
    // Sort
    // -------------------------------------------------------------------------

    private function applySort(array $sort): void
    {
        foreach (array_values($sort) as $i => $item) {
            if (!is_array($item) || !array_key_exists('index', $item))
                throw new InvalidRequestException(["sort.{$i}" => 'A sort item needs an index.']);

            $field = $this->field($item['index'], "sort.{$i}.index");
            if (empty($field['columns']))
                throw new InvalidRequestException(["sort.{$i}.index" => 'Field is not sortable.']);

            $dir = is_string($item['dir'] ?? null) && strtolower($item['dir']) === 'desc' ? 'desc' : 'asc';

            foreach ($field['columns'] as $column)
                $this->filtered_dataset->orderBy($column, $dir);
        }
    }

    /** Append a unique key as last ORDER BY so that pages never overlap or skip rows. */
    private function applyStableOrder(): void
    {
        $base = $this->baseQuery($this->filtered_dataset);
        $key  = $this->stable_key;

        if ($key === null) {
            // Ordering by the primary key is not valid on grouped/distinct/union queries.
            if (!($this->filtered_dataset instanceof EloquentBuilder) || $base->groups || $base->distinct || $base->unions)
                return;
            $key = $this->filtered_dataset->getModel()->getQualifiedKeyName();
        }

        foreach ($base->orders ?? [] as $order) {
            if (isset($order['column']) && is_string($order['column']) && $this->sameColumn($order['column'], $key))
                return;
        }

        $this->filtered_dataset->orderBy($key);
    }

    private function sameColumn(string $a, string $b): bool
    {
        if ($a === $b) return true;
        if (str_contains($a, '.') && str_contains($b, '.')) return false;
        return Arr::last(explode('.', $a)) === Arr::last(explode('.', $b));
    }

    // -------------------------------------------------------------------------
    // Count and groups
    // -------------------------------------------------------------------------

    private function countTotal(): int
    {
        $query = clone $this->filtered_dataset;
        $base  = $query instanceof EloquentBuilder ? $query->toBase() : $query;

        // count() on a grouped/distinct/union query counts the wrong thing: count the rows of a subquery instead.
        if ($base->groups || $base->distinct || $base->havings || $base->unions) {
            $base->reorder();
            return (int)$base->newQuery()->fromSub($base, 'laraccoon_count')->count();
        }

        return (int)$base->reorder()->count();
    }

    /**
     * Build (without running) the query that computes rowGroups.
     *
     * @return array{0: QueryBuilder, 1: string[], 2: array<string, string>}
     */
    private function buildGroupQuery(array $row_groups, array $aggregations): array
    {
        $query = clone $this->filtered_dataset;
        $base  = $query instanceof EloquentBuilder ? $query->toBase() : $query;
        $base->reorder();

        $grammar = $base->getGrammar();
        $selects = [];
        $aliases = [];

        foreach (array_values($row_groups) as $pos => $index) {
            $field = $this->field($index, "rowGroups.{$pos}");
            if (empty($field['columns']))
                throw new InvalidRequestException(["rowGroups.{$pos}" => 'Field cannot be grouped.']);

            $column    = $field['columns'][0];
            $alias     = 'rg_' . $pos;
            $selects[] = $column . ' as ' . $alias; // wrapped by the grammar
            $aliases[] = $alias;
            $base->groupBy($column);
        }

        $base->select($selects);
        $base->selectRaw('count(*) as ' . $grammar->wrap('rg_amount'));

        $agg_aliases = [];
        $n = 0;
        foreach ($aggregations as $index => $fn) {
            $alias = 'agg_' . $n++;
            $base->selectRaw($fn . '(' . $grammar->wrap($this->fields[$index]['columns'][0]) . ') as ' . $grammar->wrap($alias));
            $agg_aliases[$index] = $alias;
        }

        return [$base, $aliases, $agg_aliases];
    }

    private function fetchGroups(QueryBuilder $query, array $aliases, array $agg_aliases): array
    {
        $groups = [];
        foreach ($query->get() as $row) {
            $row   = (array)$row;
            $parts = [];
            foreach ($aliases as $alias)
                $parts[] = (string)($row[$alias] ?? '');

            $entry = ['amount' => (int)($row['rg_amount'] ?? 0)];

            if (!empty($agg_aliases)) {
                $ag_values = [];
                foreach ($agg_aliases as $index => $alias)
                    $ag_values[$index] = $row[$alias] ?? null;
                $entry['agValues'] = $ag_values;
            }

            $groups[implode('/', $parts)] = $entry;
        }
        return $groups;
    }

    // -------------------------------------------------------------------------
    // SQL helpers
    // -------------------------------------------------------------------------

    private function baseQuery($query): QueryBuilder
    {
        return $query instanceof EloquentBuilder ? $query->getQuery() : $query;
    }

    private function driver($query): string
    {
        return $this->baseQuery($query)->getConnection()->getDriverName();
    }

    /** Escape LIKE wildcards so that the value is matched literally. */
    private function escapeLike($query, mixed $value): string
    {
        $e = self::LIKE_ESCAPE;
        $map = [$e => $e . $e, '%' => $e . '%', '_' => $e . '_'];
        if ($this->driver($query) === 'sqlsrv')
            $map['['] = $e . '[';

        return strtr((string)$value, $map);
    }

    private function whereLike($query, string $column, string $pattern, bool $not = false, string $boolean = 'and'): void
    {
        $sql = $this->baseQuery($query)->getGrammar()->wrap($column);
        if ($this->driver($query) === 'pgsql')
            $sql .= '::text';

        $sql .= ($not ? ' not like ' : ' like ') . "? escape '" . self::LIKE_ESCAPE . "'";

        $query->whereRaw($sql, [$pattern], $boolean);
    }

    private function whereRegex($query, string $column, string $pattern): void
    {
        $wrapped = $this->baseQuery($query)->getGrammar()->wrap($column);

        switch ($this->driver($query)) {
            case 'mysql':
            case 'mariadb':
            case 'sqlite': // needs a user-defined REGEXP function
                $query->whereRaw($wrapped . ' regexp ?', [$pattern]);
                break;
            case 'pgsql':
                $query->whereRaw($wrapped . '::text ~* ?', [$pattern]);
                break;
            default:
                throw new InvalidRequestException(['sign' => 'The regex operator is not supported by this database.']);
        }
    }

    private function isMultiArray(array $a): bool
    {
        $rv = array_filter($a, 'is_array');
        return count($rv) > 0 && count($a) === count($rv);
    }
}
