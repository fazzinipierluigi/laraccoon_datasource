<?php

namespace Fazzinipierluigi\LaraccoonDatasource\Tests;

use Fazzinipierluigi\LaraccoonDatasource\EloquentSource;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('items', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->string('code')->nullable();
            $t->integer('amount')->nullable();
            $t->boolean('active')->nullable();
            $t->string('category')->nullable();
            $t->string('secret')->nullable();
        });

        DB::table('items')->insert([
            ['id' => 1, 'name' => 'Alpha', 'code' => '100%', 'amount' => 10,  'active' => true,  'category' => 'A', 'secret' => 'x1'],
            ['id' => 2, 'name' => 'Beta',  'code' => '1000', 'amount' => -5,  'active' => false, 'category' => 'A', 'secret' => 'x2'],
            ['id' => 3, 'name' => 'Gamma', 'code' => 'a_b',  'amount' => 0,   'active' => null,  'category' => 'B', 'secret' => 'x3'],
            ['id' => 4, 'name' => 'Delta', 'code' => 'axb',  'amount' => 20,  'active' => true,  'category' => 'B', 'secret' => ''],
            ['id' => 5, 'name' => '',      'code' => null,   'amount' => 7,   'active' => false, 'category' => 'C', 'secret' => null],
        ]);

        // SQLite has no REGEXP function by default: register one for the tests.
        $pdo = DB::connection()->getPdo();
        $regexp = fn ($pattern, $value) => $value !== null && preg_match('/' . str_replace('/', '\/', $pattern) . '/i', $value) ? 1 : 0;
        if ($pdo instanceof \Pdo\Sqlite)
            $pdo->createFunction('REGEXP', $regexp, 2);
        else
            $pdo->sqliteCreateFunction('REGEXP', $regexp, 2);
    }

    /** Field map used by most tests: `secret` is deliberately not exposed. */
    protected function fieldMap(): array
    {
        return [
            'name',
            'code',
            'amount',
            'active',
            'category',
            'label' => ['name', 'code'],
        ];
    }

    protected function request(array $params): Request
    {
        foreach (['filters', 'sort', 'rowGroups'] as $k)
            if (isset($params[$k]) && is_array($params[$k]))
                $params[$k] = json_encode($params[$k]);

        return Request::create('/', 'GET', $params + ['limit' => 100]);
    }

    /** Run a request and return the sorted list of ids in the response. */
    protected function ids(array $params, ?array $field_map = null, ?EloquentSource $source = null, ?array $search_fields = null): array
    {
        $source ??= new EloquentSource();
        $source->apply(Item::query(), $this->request($params), $field_map ?? $this->fieldMap(), $search_fields);
        $ids = array_column($source->getArray()['data'], 'id');
        sort($ids);
        return $ids;
    }

    protected function filter(string $index, string $sign, mixed $value = null): array
    {
        return ['filters' => [['index' => $index, 'sign' => $sign, 'value' => $value]]];
    }
}
