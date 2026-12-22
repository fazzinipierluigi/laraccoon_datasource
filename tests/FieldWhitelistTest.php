<?php

namespace Fazzinipierluigi\LaraccoonDatasource\Tests;

use Fazzinipierluigi\LaraccoonDatasource\EloquentSource;
use Fazzinipierluigi\LaraccoonDatasource\InvalidRequestException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class FieldWhitelistTest extends TestCase
{
    private function assertRejected(array $params, ?array $field_map = null, ?array $search_fields = null): void
    {
        DB::enableQueryLog();
        try {
            $this->ids($params, $field_map, null, $search_fields);
            $this->fail('Expected InvalidRequestException');
        } catch (InvalidRequestException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertNotEmpty($e->errors());
        }
        $this->assertSame([], DB::getQueryLog(), 'No query must run for a rejected request');
    }

    public static function undeclaredIndexes(): array
    {
        return [
            'filter'       => [['filters' => [['index' => 'secret', 'sign' => '==', 'value' => 'x1']]]],
            'filter regex' => [['filters' => [['index' => "1=1) OR (1", 'sign' => 'regex', 'value' => '.']]]],
            'sort'         => [['sort' => [['index' => 'secret', 'dir' => 'asc']]]],
            'sort sql'     => [['sort' => [['index' => 'id desc, (select 1)', 'dir' => 'asc']]]],
            'row group'    => [['rowGroups' => ['secret']]],
        ];
    }

    #[DataProvider('undeclaredIndexes')]
    public function test_undeclared_index_is_rejected(array $params): void
    {
        $this->assertRejected($params);
    }

    #[DataProvider('undeclaredIndexes')]
    public function test_without_field_map_every_index_is_rejected(array $params): void
    {
        $this->assertRejected($params, []);
    }

    public function test_declared_shorthand_index_is_accepted(): void
    {
        $this->assertSame([1], $this->ids($this->filter('name', '==', 'Alpha')));
    }

    public function test_mapped_index_uses_mapped_column(): void
    {
        $this->assertSame([3], $this->ids($this->filter('nome', '==', 'Gamma'), ['nome' => 'name']));
    }

    public function test_mapped_column_name_is_not_itself_an_index(): void
    {
        $this->assertRejected($this->filter('name', '==', 'Gamma'), ['nome' => 'name']);
    }

    public function test_non_string_index_is_rejected(): void
    {
        $this->assertRejected(['filters' => [['index' => ['name'], 'sign' => '==', 'value' => 'x']]]);
    }

    public function test_malformed_filter_is_rejected(): void
    {
        $this->assertRejected(['filters' => [['index' => 'name']]]);
        $this->assertRejected(['filters' => ['not-an-object']]);
    }

    public function test_global_search_field_not_in_map_is_a_server_error(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->ids(['search' => 'x'], null, null, ['secret']);
    }

    public function test_aggregation_field_not_in_map_is_a_server_error(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $source = new EloquentSource();
        $source->apply(Item::query(), $this->request(['rowGroups' => ['category']]), $this->fieldMap(), null, ['secret' => 'sum']);
    }

    public function test_exception_renders_json_422(): void
    {
        $e = new InvalidRequestException(['filters.0.index' => ['Unknown field.']]);
        $response = $e->render();
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame(['filters.0.index' => ['Unknown field.']], $response->getData(true)['errors']);
    }
}
