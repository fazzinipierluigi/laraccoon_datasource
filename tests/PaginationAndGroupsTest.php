<?php

namespace Fazzinipierluigi\LaraccoonDatasource\Tests;

use Fazzinipierluigi\LaraccoonDatasource\EloquentSource;
use Illuminate\Support\Facades\DB;

class PaginationAndGroupsTest extends TestCase
{
    private function source(array $params, $query = null, ?EloquentSource $source = null, ?array $aggregations = null): EloquentSource
    {
        $source ??= new EloquentSource();
        $source->apply($query ?? Item::query(), $this->request($params), $this->fieldMap(), null, $aggregations);
        return $source;
    }

    // --- limit ------------------------------------------------------------

    public function test_limit_is_capped_at_500_by_default(): void
    {
        $source = $this->source(['limit' => 10000000]);
        $this->assertSame(500, $source->getData()->getQuery()->limit);
    }

    public function test_max_limit_is_configurable(): void
    {
        $source = $this->source(['limit' => 100], null, (new EloquentSource())->maxLimit(2));
        $data = $source->getArray();
        $this->assertCount(2, $data['data']);
        $this->assertSame(5, $data['total']);
    }

    public function test_limit_below_max_is_kept(): void
    {
        $this->assertSame(3, $this->source(['limit' => 3])->getData()->getQuery()->limit);
    }

    public function test_negative_start_is_clamped(): void
    {
        $this->assertCount(2, $this->source(['limit' => 2, 'start' => -10])->getArray()['data']);
    }

    // --- stable order -------------------------------------------------------

    public function test_primary_key_is_appended_after_requested_sort(): void
    {
        $orders = $this->source(['sort' => [['index' => 'category', 'dir' => 'desc']]])->getData()->getQuery()->orders;

        $this->assertSame('category', $orders[0]['column']);
        $this->assertSame('items.id', end($orders)['column']);
    }

    public function test_pages_with_ties_are_disjoint(): void
    {
        $seen = [];
        for ($start = 0; $start < 5; $start += 2) {
            $page = $this->source(['sort' => [['index' => 'category', 'dir' => 'asc']], 'start' => $start, 'limit' => 2])->getArray()['data'];
            $seen = array_merge($seen, array_column($page, 'id'));
        }
        $this->assertSame([1, 2, 3, 4, 5], $seen);
    }

    public function test_query_builder_uses_configured_stable_key(): void
    {
        $source = $this->source(['sort' => [['index' => 'category', 'dir' => 'asc']]], DB::table('items'), (new EloquentSource())->stableKey('items.id'));
        $orders = $source->getData()->orders;
        $this->assertSame('items.id', end($orders)['column']);
    }

    public function test_stable_key_is_not_duplicated(): void
    {
        $source = $this->source([], Item::query()->orderBy('items.id', 'desc'));
        $orders = $source->getData()->getQuery()->orders;
        $this->assertCount(1, $orders);
        $this->assertSame('desc', $orders[0]['direction']);
    }

    // --- total --------------------------------------------------------------

    public function test_total_counts_filtered_rows(): void
    {
        $this->assertSame(2, $this->source($this->filter('category', '==', 'A'))->getArray()['total']);
    }

    public function test_total_with_group_by_in_base_query(): void
    {
        $query = Item::query()->select('category')->selectRaw('count(*) as n')->groupBy('category');
        $this->assertSame(3, $this->source([], $query)->getArray()['total']);
    }

    public function test_total_with_distinct_in_base_query(): void
    {
        $query = DB::table('items')->select('category')->distinct();
        $this->assertSame(3, $this->source([], $query)->getArray()['total']);
    }

    // --- groups -------------------------------------------------------------

    public function test_groups_with_aggregations(): void
    {
        $source = $this->source(
            ['rowGroups' => ['category'], 'sort' => [['index' => 'name', 'dir' => 'asc']]],
            null, null, ['amount' => 'sum']
        );

        $groups = $source->getArray()['groups'];
        $this->assertSame(2, $groups['A']['amount']);
        $this->assertEquals(5, $groups['A']['agValues']['amount']);
        $this->assertEquals(20, $groups['B']['agValues']['amount']);
        $this->assertSame(1, $groups['C']['amount']);
    }

    public function test_group_sql_wraps_identifiers_and_ignores_client_keys(): void
    {
        DB::enableQueryLog();
        $this->source(['rowGroups' => ['x" ; drop table items; --' => 'category']], null, null, ['amount' => 'avg']);

        $sql = collect(DB::getQueryLog())->pluck('query')->first(fn ($q) => str_contains($q, 'group by'));
        $this->assertStringContainsString('"category" as "rg_0"', $sql);
        $this->assertStringContainsString('avg("amount") as "agg_0"', strtolower($sql));
        $this->assertStringNotContainsString('drop', $sql);
    }

    public function test_multi_level_group_key(): void
    {
        $groups = $this->source(['rowGroups' => ['category', 'active']])->getArray()['groups'];
        $this->assertSame(['amount' => 1], $groups['A/1']);
        $this->assertSame(['amount' => 1], $groups['B/']);
    }
}
