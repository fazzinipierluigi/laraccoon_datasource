# Laraccoon Datasource

Laravel library that processes server-side requests from the [Raccoon Tables](https://github.com/fazzinipierluigi/raccoon-tables) JavaScript plugin and returns the expected response format.

Supports Laravel 9, 10, 11, 12, and 13.

## Features

- [x] Filtering (all Raccoon Tables operators)
- [x] Sorting (multi-sort)
- [x] Pagination (`start` / `limit`)
- [x] Global search
- [x] Row grouping with counts and optional aggregations
- [x] Whitelist of fields: only indexes declared in the field map are accepted
- [x] Custom filters (closures) per field
- [x] Configurable page size cap, stable pagination order, correct totals on grouped/distinct queries

## Installation

```bash
composer require fazzinipierluigi/laraccoon_datasource
```

## Basic usage

```php
use Fazzinipierluigi\LaraccoonDatasource\EloquentSource;

public function index(Request $request)
{
    $users = \App\Models\User::where('is_admin', 0);

    $source = new EloquentSource();
    $source->apply($users, $request, ['name', 'email', 'created_at']);
    return $source->getResponse();
}
```

## Method signature

```php
$source->apply(
    $data_set,       // Eloquent\Builder or Query\Builder
    $request,        // Illuminate\Http\Request
    $field_map,      // optional — maps client field index → DB column(s)
    $search_fields,  // optional — field indexes included in globalSearch
    $aggregations    // optional — ['fieldIndex' => 'sum|avg|min|max|count'] for group agValues
);
```

## Field map

The field map is the **whitelist** of what the browser may filter, sort, group and search.
Any `index` not declared in it is rejected with a `422` (`InvalidRequestException`) before any query runs.
Without a field map, no filter, sort or group is accepted (pagination still works).

Each entry can be:

```php
$field_map = [
    'name',                                                // index == column
    'creation_date'    => 'created_at',                    // index → column
    'fiscal_reference' => ['users.tax_code', 'users.vat'], // OR match on both columns
    'cvss_band'        => fn (Builder $q, string $sign, mixed $value) =>  // custom filter
        $q->whereIn('cvss_band', (array)$value),
    'status' => [                                          // full definition
        'column' => 'status',                              // used for sort / group (optional if 'filter' is set)
        'filter' => fn (Builder $q, string $sign, mixed $value) =>
            $q->whereHas('management', fn ($m) => $m->where('status', $value)),
        'signs'  => ['==', 'in'],                          // operators allowed on this field
    ],
];

$source->apply($users, $request, $field_map);
```

Custom filters:
- receive the operator and the value already validated (known sign, plain value, list of plain values for `in`);
- are wrapped in their own `where (...)` group, so an `orWhere` inside cannot leak into the rest of the query;
- in the global search they are called with sign `=` and the search text;
- a field with only a closure (no `column`) cannot be sorted or grouped (`422`).

Column names are only ever taken from the field map and are always quoted by the query grammar.

## Configuration

```php
$source = (new EloquentSource())
    ->maxLimit(500)            // max rows per page, the client `limit` is clamped (default 500)
    ->maxRegexLength(128)      // max length of a `regex` value (default 128)
    ->disableSigns(['regex'])  // operators rejected for every field
    ->stableKey('items.id');   // tiebreak column, see below
```

**Stable order.** After the requested sort the model's qualified primary key is appended, so rows with equal
values never get duplicated or skipped between pages. For a plain `Query\Builder` (no model) set
`stableKey()` explicitly. The tiebreak is skipped on grouped, distinct or union queries unless `stableKey()` is set.

**Total.** When the base query has `groupBy`, `distinct`, `having` or unions, `total` is computed by counting the
rows of a subquery, so it matches the number of rows the grid can page through.

## Errors

Invalid requests throw `Fazzinipierluigi\LaraccoonDatasource\InvalidRequestException` (an `HttpException` with
status 422). Laravel renders it as `{"message": "...", "errors": {"filters.0.index": ["Unknown field."]}}`.
Rejected: undeclared fields, unknown or disallowed operators, non-scalar values, `in` without a list of plain
values, `regex` longer than the limit, malformed `filters`/`sort`/`rowGroups`.

Configuration mistakes on the server side (search fields or aggregation fields not declared in the field map,
unknown aggregate function) throw `InvalidArgumentException`.

## Global search

Pass an array of field indexes to search when the `globalSearch` / `search` parameter is present. Each field must be declared in `$field_map`; its DB column(s) are ORed together. `%` and `_` in the search text are matched literally.

```php
$source->apply($users, $request, $field_map, ['name', 'email', 'fiscal_reference']);
```

## Custom row transform

```php
return $source->getResponse(function ($row) {
    return [
        'username'         => $row->username,
        'fiscal_reference' => $row->is_company ? $row->vat : $row->tax_code,
        'creation_date'    => $row->created_at->format('d/m/Y'),
    ];
});
```

## Group aggregations

When `rowGroups` is active the response includes a `groups` map. Pass `$aggregations` to have the server compute per-group sums/averages. Grouped and aggregated fields must be declared in `$field_map` with a column.

```php
$source->apply($employees, $request, $field_map, null, [
    'salary' => 'sum',
    'bonus'  => 'sum',
    'age'    => 'avg',
]);
```

Response:
```json
{
  "data": [...],
  "total": 284,
  "groups": {
    "Engineering": { "amount": 142, "agValues": { "salary": 9230000, "bonus": 1420000, "age": 34.2 } },
    "Marketing":   { "amount": 87,  "agValues": { "salary": 4350000, "bonus": 522000,  "age": 31.7 } }
  }
}
```

## Supported filter operators

| `sign`   | Behavior |
|----------|----------|
| `=`      | Contains (LIKE `%value%`, wildcards in the value are escaped) |
| `!=`     | Not contains |
| `==`     | Equals exact |
| `!==`    | Not equals |
| `>`      | Greater than |
| `<`      | Less than |
| `a_`     | Starts with |
| `_a`     | Ends with |
| `regex`  | REGEXP (MySQL/MariaDB/SQLite), `~*` (PostgreSQL); length-limited, can be disabled |
| `empty`  | IS NULL or empty string |
| `!empty` | IS NOT NULL and not empty string |
| `+`      | Numeric >= 0 |
| `-`      | Numeric < 0 |
| `in`     | whereIn (value must be a list of plain values) |
| `T`      | Boolean true |
| `F`      | Boolean false or NULL |

An unknown operator is rejected with a `422`.

## Upgrading from 1.x

- `$field_map` is now a whitelist: indexes not declared in it are rejected (`422`). List plain columns with the
  shorthand `['name', 'email']`.
- `$search_fields` and `$aggregations` must reference fields declared in `$field_map`.
- `limit` is capped (default 500, `maxLimit()`).
- Unknown operators and malformed values return `422` instead of being ignored.
- `%` and `_` in LIKE-based filters and in the global search are matched literally.
- The primary key is appended to the sort for Eloquent queries.

## Tests

```bash
composer install
composer test
```
