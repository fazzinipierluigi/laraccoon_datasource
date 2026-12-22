<?php

namespace Fazzinipierluigi\LaraccoonDatasource\Tests;

use Fazzinipierluigi\LaraccoonDatasource\EloquentSource;
use Fazzinipierluigi\LaraccoonDatasource\InvalidRequestException;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\DataProvider;

class ValidationTest extends TestCase
{
    public static function invalidFilters(): array
    {
        return [
            'unknown sign'           => ['name', 'LIKE', 'x'],
            'sign not a string'      => ['name', ['='], 'x'],
            'in with scalar'         => ['category', 'in', 'A'],
            'in with nested array'   => ['category', 'in', ['A', ['B']]],
            'in with object'         => ['category', 'in', [['k' => 'v']]],
            'equals with array'      => ['name', '==', ['Alpha']],
            'contains with array'    => ['name', '=', ['Alpha']],
            'greater with array'     => ['amount', '>', [1]],
            'regex with array'       => ['name', 'regex', ['.']],
            'regex too long'         => ['name', 'regex', str_repeat('a', 129)],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filter_is_rejected(string $index, mixed $sign, mixed $value): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->ids(['filters' => [['index' => $index, 'sign' => $sign, 'value' => $value]]]);
    }

    public function test_regex_max_length_is_configurable(): void
    {
        $source = (new EloquentSource())->maxRegexLength(3);
        $this->assertSame([1], $this->ids($this->filter('name', 'regex', 'pha'), null, $source));

        $this->expectException(InvalidRequestException::class);
        $this->ids($this->filter('name', 'regex', 'alph'), null, (new EloquentSource())->maxRegexLength(3));
    }

    public function test_sign_can_be_disabled_globally(): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->ids($this->filter('name', 'regex', 'a'), null, (new EloquentSource())->disableSigns(['regex']));
    }

    public function test_signs_can_be_restricted_per_field(): void
    {
        $map = ['code' => ['column' => 'code', 'signs' => ['==', 'in']]];

        $this->assertSame([3], $this->ids($this->filter('code', '==', 'a_b'), $map));

        $this->expectException(InvalidRequestException::class);
        $this->ids($this->filter('code', 'regex', '.'), $map);
    }

    public function test_closure_field_receives_sign_and_value(): void
    {
        $calls = [];
        $map = [
            'band' => function (Builder $q, string $sign, mixed $value) use (&$calls) {
                $calls[] = [$sign, $value];
                $value === 'high' ? $q->where('amount', '>=', 10) : $q->where('amount', '<', 10);
            },
        ];

        $this->assertSame([1, 4], $this->ids($this->filter('band', '==', 'high'), $map));
        $this->assertSame([['==', 'high']], $calls);
    }

    public function test_closure_field_supports_where_has_style_subqueries(): void
    {
        $map = [
            'has_sibling_in_category' => fn (Builder $q, string $sign, mixed $value) =>
                $q->whereExists(fn ($sub) => $sub->from('items as i2')
                    ->whereColumn('i2.category', 'items.category')
                    ->whereColumn('i2.id', '!=', 'items.id')),
        ];

        $this->assertSame([1, 2, 3, 4], $this->ids($this->filter('has_sibling_in_category', 'T'), $map));
    }

    public function test_closure_is_isolated_in_its_own_where_group(): void
    {
        // A closure that uses orWhere must not leak OR into the outer query.
        $map = [
            'category',
            'ab' => fn (Builder $q) => $q->where('category', 'A')->orWhere('category', 'B'),
        ];

        $this->assertSame([3, 4], $this->ids(['filters' => [
            ['index' => 'ab', 'sign' => 'T', 'value' => null],
            ['index' => 'category', 'sign' => '==', 'value' => 'B'],
        ]], $map));
    }

    public function test_closure_value_is_still_validated(): void
    {
        $this->expectException(InvalidRequestException::class);
        $this->ids($this->filter('band', '==', ['x']), ['band' => fn (Builder $q) => $q]);
    }

    public function test_closure_only_field_cannot_be_sorted_or_grouped(): void
    {
        $map = ['band' => fn (Builder $q) => $q];

        try {
            $this->ids(['sort' => [['index' => 'band', 'dir' => 'asc']]], $map);
            $this->fail('sort on closure field must be rejected');
        } catch (InvalidRequestException) {
        }

        $this->expectException(InvalidRequestException::class);
        $this->ids(['rowGroups' => ['band']], $map);
    }

    public function test_definition_with_column_and_filter(): void
    {
        $map = [
            'band' => [
                'column' => 'amount',
                'filter' => fn (Builder $q, string $sign, mixed $value) => $q->where('amount', '>=', 10),
            ],
        ];

        $this->assertSame([1, 4], $this->ids($this->filter('band', '==', 'high'), $map));

        $source = new \Fazzinipierluigi\LaraccoonDatasource\EloquentSource();
        $source->apply(Item::query(), $this->request(['sort' => [['index' => 'band', 'dir' => 'desc']]]), $map);
        $this->assertSame([4, 1, 5, 3, 2], array_column($source->getArray()['data'], 'id'));
    }

    public function test_closure_in_global_search_is_called_with_contains_sign(): void
    {
        $calls = [];
        $map = [
            'name',
            'cat' => function (Builder $q, string $sign, mixed $value) use (&$calls) {
                $calls[] = [$sign, $value];
                $q->where('category', $value);
            },
        ];

        $this->assertSame([5], $this->ids(['search' => 'C'], $map, null, ['name', 'cat']));
        $this->assertSame([['=', 'C']], $calls);
    }
}
