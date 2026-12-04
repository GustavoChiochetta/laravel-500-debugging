<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * These tests reproduce the 3 bugs. On the buggy code they FAIL.
 * After the fixes in README.md they all pass.
 */
class OrdersEndpointTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_bug_1_page_with_guest_orders_does_not_crash(): void
    {
        Http::fake(['*' => Http::response(['rate' => 0.92])]);

        $this->getJson('/api/orders?page=8')
            ->assertOk()
            ->assertJsonPath('data.0.customer', 'Guest');
    }

    public function test_bug_2_rates_api_down_does_not_crash(): void
    {
        Http::fake(['*' => Http::response('<h1>503</h1>', 503)]);

        $this->getJson('/api/orders?page=1')
            ->assertOk()
            ->assertJsonPath('data.0.total_eur', null);
    }

    public function test_bug_3_query_count_does_not_grow_with_page_size(): void
    {
        Http::fake(['*' => Http::response(['rate' => 0.92])]);

        DB::enableQueryLog();
        $this->getJson('/api/orders?page=1')->assertOk();

        // count + select orders + select customers (+ order counts) = a fixed number, not 1 + 2 per row.
        $this->assertLessThanOrEqual(4, count(DB::getQueryLog()));
    }
}
