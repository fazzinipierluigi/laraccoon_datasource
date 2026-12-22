<?php

namespace Fazzinipierluigi\LaraccoonDatasource\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Fixture (see TestCase):
 *  id | name  | code | amount | active | category
 *   1 | Alpha | 100% |   10   | true   | A
 *   2 | Beta  | 1000 |   -5   | false  | A
 *   3 | Gamma | a_b  |    0   | null   | B
 *   4 | Delta | axb  |   20   | true   | B
 *   5 | ''    | null |    7   | false  | C
 */
class OperatorsTest extends TestCase
{
    public static function operators(): array
    {
        return [
            'contains'                 => ['name', '=', 'ph', [1]],
            'contains escapes %'       => ['code', '=', '100%', [1]],
            'contains escapes _'       => ['code', '=', '_', [3]],
            'contains escapes !'       => ['code', '=', '!', []],
            'contains escapes \\'      => ['code', '=', '\\', []],
            'not contains escapes %'   => ['code', '!=', '100%', [2, 3, 4]],
            'equals'                   => ['name', '==', 'Beta', [2]],
            'not equals'               => ['name', '!==', 'Beta', [1, 3, 4, 5]],
            'greater than'             => ['amount', '>', 7, [1, 4]],
            'less than'                => ['amount', '<', 0, [2]],
            'starts with'              => ['code', 'a_', '100', [1, 2]],
            'starts with escapes %'    => ['code', 'a_', '100%', [1]],
            'ends with escapes _'      => ['code', '_a', '_b', [3]],
            'ends with'                => ['code', '_a', 'b', [3, 4]],
            'regex'                    => ['name', 'regex', '^(al|de)', [1, 4]],
            'empty null'               => ['code', 'empty', null, [5]],
            'empty string'             => ['name', 'empty', null, [5]],
            'not empty'                => ['name', '!empty', null, [1, 2, 3, 4]],
            'positive'                 => ['amount', '+', null, [1, 3, 4, 5]],
            'negative'                 => ['amount', '-', null, [2]],
            'in'                       => ['category', 'in', ['A', 'C'], [1, 2, 5]],
            'in empty list'            => ['category', 'in', [], []],
            'true'                     => ['active', 'T', null, [1, 4]],
            'false or null'            => ['active', 'F', null, [2, 3, 5]],
            'multi-column contains'    => ['label', '=', 'a_', [3]],
            'multi-column equals'      => ['label', '==', 'axb', [4]],
        ];
    }

    #[DataProvider('operators')]
    public function test_operator(string $index, string $sign, mixed $value, array $expected): void
    {
        $this->assertSame($expected, $this->ids($this->filter($index, $sign, $value)));
    }

    public function test_filters_are_combined_with_and(): void
    {
        $this->assertSame([1], $this->ids(['filters' => [
            ['index' => 'category', 'sign' => '==', 'value' => 'A'],
            ['index' => 'amount', 'sign' => '>', 'value' => 0],
        ]]));
    }

    public function test_global_search_escapes_like_wildcards(): void
    {
        $this->assertSame([1], $this->ids(['search' => '100%'], null, null, ['name', 'code']));
        $this->assertSame([3], $this->ids(['search' => '_'], null, null, ['name', 'code']));
    }

    public function test_global_search_ors_across_fields(): void
    {
        $this->assertSame([2, 4], $this->ids(['globalSearch' => 'ta'], null, null, ['name', 'code']));
    }
}
