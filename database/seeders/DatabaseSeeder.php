<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Order;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * 30 customers, 200 orders (10 pages of 20).
     * Orders 141-145 are guest orders (no customer): they are all on page 8.
     */
    public function run(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            Customer::create(['name' => "Customer $i"]);
        }

        for ($i = 1; $i <= 200; $i++) {
            Order::create([
                'customer_id' => ($i >= 141 && $i <= 145) ? null : (($i - 1) % 30) + 1,
                'total' => 10 + ($i * 3.7) % 190,
            ]);
        }
    }
}
