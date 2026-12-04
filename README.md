# Debugging a slow Laravel endpoint that sometimes returns 500

I had not debugged Laravel in production before. To answer the question
*"A Laravel endpoint is slow and sometimes returns a 500 error in production. How would you investigate and fix it?"*
honestly, I built this small app, planted 3 realistic bugs in it, and debugged them step by step.
This README is what I learned.

The app has one endpoint, `GET /api/orders?page=N`. It lists orders with the customer name and converts
each total from USD to EUR using an external exchange-rate API. It runs in production mode
(`APP_DEBUG=false`), so a 500 shows only `"Server Error"`, the same as in a real production server.

| # | Symptom | Root cause |
|---|---------|-----------|
| 1 | Page 8 always returns 500, other pages work | Guest orders have no customer: `$order->customer->name` on `null` |
| 2 | Random 500s, and some requests take 8 s | External API has no timeout and its failure is not handled |
| 3 | Endpoint is slower than it should be | N+1 queries: 42 SQL queries for 20 rows |

## Project files

| File | What it is |
|------|-----------|
| `routes/web.php` | The route: `GET /api/orders` |
| `app/Http/Controllers/OrderController.php` | The endpoint, **with the 3 bugs** |
| `app/Models/Order.php`, `app/Models/Customer.php` | Eloquent models and their relation |
| `database/migrations/2026_12_03_000000_create_customers_and_orders_tables.php` | The tables |
| `database/seeders/DatabaseSeeder.php` | 30 customers, 200 orders; orders 141-145 are guest orders |
| `fake-rates-api/index.php` | The flaky external exchange-rate API |
| `tests/Feature/OrdersEndpointTest.php` | One test per bug: they fail on the buggy code |
| `docker-compose.yml` | `app` (production mode), `dev` (development mode), `rates` (fake API) |

## Run it with Docker

Requirement: Docker. No local PHP needed.

```bash
cp .env.example .env
docker compose run --rm --no-deps app composer install
docker compose run --rm --no-deps app php artisan key:generate
docker compose run --rm --no-deps app php artisan migrate:fresh --seed --force
docker compose up -d
curl "localhost:8000/api/orders?page=1"
```

`docker-compose.yml` starts 2 containers: `app` (Laravel) and `rates`, a fake exchange-rate API that
behaves like a flaky third-party service: about 10% of calls return 503, about 10% hang for 8 seconds.

Run the tests (on the buggy code, 3 tests fail on purpose; each one reproduces a bug):

```bash
docker compose run --rm --no-deps app php artisan test
```

Open the Laravel console (`tinker`, like `rails console`):

```bash
docker compose exec app php artisan tinker
```

Stop everything with `docker compose --profile dev down`.

## Run it without Docker

Requirements: PHP 8.3+ (with `pdo_sqlite`) and Composer. On macOS: `brew install php composer`.

First-time setup:

```bash
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate:fresh --seed --force
```

Then use 3 terminal tabs:

```bash
php -S localhost:9000 fake-rates-api/index.php   # tab 1: the fake rates API
php artisan serve                                 # tab 2: the app on localhost:8000
php artisan tinker                                # tab 3: the console
```

Tests: `php artisan test`. Logs: `tail -f storage/logs/laravel.log`.

- `.env` points `RATES_URL` to `localhost:9000`. Docker overrides it with the `rates` service, so both setups work.
- The mode comes from `.env` (`production` by default). For development mode set `APP_ENV=local` and
  `APP_DEBUG=true`, then restart `serve`.
- Stop Docker first: both use port 8000.

In the rest of this README, commands are written for Docker. Without Docker, drop the
`docker compose run --rm --no-deps app` / `docker compose exec app` prefix.

## Two modes: production and development

Real debugging happens in two places, so the app runs in both:

| | Production mode | Development mode |
|---|---|---|
| URL | `localhost:8000` | `localhost:8001` |
| Start | `docker compose up -d` | `docker compose up -d dev` |
| Console | `docker compose exec app php artisan tinker` | `docker compose exec dev php artisan tinker` |
| A 500 shows | `{"message": "Server Error"}` only | The error, file, line and full stack trace |
| Where you debug | `storage/logs/laravel.log` | The response itself, `dd()`, breakpoints in tests |

Both use the same code and database, so the bugs are identical. Treat it like a real ticket:

1. **Production:** a user reports "page 8 is broken". You only see `Server Error`, so you find the cause in the log.
2. **Development:** you reproduce it on port 8001, where the full error is visible, and inspect values with `dd()`.
3. **Test:** you write a failing test, stop inside the code with a breakpoint, fix it and watch the test pass.

### Breakpoints (like `byebug` in Rails)

Put this line where you want the code to stop:

```php
eval(\Psy\sh());
```

Then run a test that reaches that line:

```bash
docker compose run --rm --no-deps app php artisan test --filter=bug_1
```

The code pauses and opens a console. Type `$order`, `$order->customer` or `$rate` to see values, and `exit` to
continue. Remove the line when you are done.

It only works when PHP runs in your terminal (tests, `tinker`, artisan commands). A request from the browser
or `curl` does not stop: PHP's built-in web server ignores it. In the browser, use `dd($order)` on port 8001:
it prints the value and stops the request.

---

## The general method (works for any stack)

1. **Measure the problem.** Which endpoint, how often, since when? Did a deploy, a data change or a
   third-party incident happen at the same time? Check monitoring/APM (Sentry, New Relic, Datadog) if there is one.
2. **Read the logs before touching code.** A 500 in Laravel is logged with the full stack trace.
3. **Reproduce it locally** with the same input (same page, same data, same failing dependency).
4. **Write a failing test** that reproduces it. Now the bug is proven, and it cannot come back silently.
5. **Fix the root cause**, not the symptom. Keep the change small.
6. **Test passes, deploy, keep watching** the logs and the error rate for a while.

"Slow" and "sometimes 500" are often the same problem: a slow dependency hits a timeout, and the timeout becomes a 500.

## Laravel debugging toolbox

| Tool | What it is for |
|------|----------------|
| `storage/logs/laravel.log` | Every unhandled exception, with stack trace. **First place to look.** |
| `tail -f storage/logs/laravel.log` | Live view of the logs while you send requests. (`php artisan pail` does the same, but needs the PHP `pcntl` extension, which this Docker image does not have.) |
| `APP_DEBUG=true` | Shows the stack trace in the response. **Local only. Never in production**: it leaks code, config and secrets. |
| `DB::listen(...)` / `DB::enableQueryLog()` | See every SQL query and its time. Finds N+1 and slow queries. |
| `Model::preventLazyLoading()` | Laravel throws an exception when a relation is lazy-loaded, so N+1 is caught in development. |
| `php artisan tinker` | REPL inside the app: run queries and code against the real models. |
| `dd()` / `dump()` / `Log::debug()` | Quick inspection while reproducing locally. |
| `eval(\Psy\sh());` | Breakpoint with an interactive console (PsySH). Works in tests and CLI, not in browser requests. |
| Laravel Telescope / Debugbar | Request-by-request view of queries, HTTP calls, exceptions (dev/staging). |
| `php artisan route:list`, `config:clear`, `optimize:clear` | Rule out wrong routes or stale cached config after a deploy. |

---

## Bug 1: page 8 always returns 500

**Symptom.** `curl -i "localhost:8000/api/orders?page=8"` returns `500 {"message": "Server Error"}`. Pages 1-7 work.

**Find it.** The response hides the error, so read the log:

```bash
grep "production.ERROR" storage/logs/laravel.log | tail -1
```

```
production.ERROR: Attempt to read property "name" on null ... at /app/app/Http/Controllers/OrderController.php:24
```

Line 24 is `'customer' => $order->customer->name`. Some orders have no customer. Confirm with tinker:

```bash
docker compose run --rm --no-deps app php artisan tinker
> App\Models\Order::whereNull('customer_id')->pluck('id')
= [141, 142, 143, 144, 145]
```

Orders 141-145 are **guest checkout** orders (`customer_id` is nullable). They are all on page 8.
This is why it is "sometimes": only users who open that page hit it.

**Fix.** Lines 24 and 25 both follow the relation, so both need the null-safe operator `?->`:

```php
'customer' => $order->customer?->name ?? 'Guest',
'customer_order_count' => $order->customer?->orders()->count(),
```

Alternative: fix it once in the model, so every caller is covered:
`$this->belongsTo(Customer::class)->withDefault(['name' => 'Guest'])`.

**Lesson.** When a column is nullable, every place that follows the relation must handle `null`.

## Bug 2: random 500s and 8-second requests

**Symptom.** Call page 1 many times:

```bash
for i in $(seq 20); do curl -s -o /dev/null -w "%{http_code} %{time_total}s\n" "localhost:8000/api/orders?page=1"; done
```

```
200 0.017s
200 8.030s   <- slow
200 0.021s
500 0.013s   <- error
```

Same request, same data, different result. This points to something **outside** the code: an external service.

**Find it.**

```
production.ERROR: Trying to access array offset on null ... OrderController.php:20
```

Line 20:

```php
$rate = Http::get(config('services.rates.url'))->json()['rate'];
```

Two problems on one line:

- When the rates API returns 503 (an HTML page), `->json()` is `null`, and `null['rate']` throws: **500**.
- There is no timeout. When the API hangs for 8 s, our request hangs for 8 s. Laravel's HTTP client waits
  30 s by default. Under load, slow requests fill the PHP workers and the whole site gets slow.

To reproduce each case every time:

```bash
FORCE=fail docker compose up -d rates   # every rates call returns 503
FORCE=slow docker compose up -d rates   # every rates call hangs 8 s
docker compose up -d rates              # back to random
```

Without Docker: `FORCE=fail php -S localhost:9000 fake-rates-api/index.php`.

See what the API returns when it fails, in tinker:

```php
$r = Http::get(config('services.rates.url'));
$r->status()   // 503
$r->json()     // null: the body is HTML, not JSON
```

**Fix.** Short timeout, a retry, and handle failure: the list still works, only the EUR value is missing.
Replace line 20 with `$rate = $this->eurRate();`, add `use Illuminate\Http\Client\ConnectionException;` and
`use Illuminate\Support\Facades\Log;` at the top, and add this method to the controller:

```php
private function eurRate(): ?float
{
    try {
        $response = Http::timeout(2)->retry(2, 200, throw: false)->get(config('services.rates.url'));
    } catch (ConnectionException $e) {
        Log::warning('Rates API timeout', ['error' => $e->getMessage()]);
        return null;
    }

    if ($response->failed()) {
        Log::warning('Rates API error', ['status' => $response->status()]);
        return null;
    }

    return $response->json('rate');
}
```

```php
'total_eur' => $rate === null ? null : round($order->total * $rate, 2),
```

**Better next step.** An exchange rate does not change every second: cache it
(`Cache::remember('usd_eur_rate', 600, ...)`) so most requests do not call the API at all.

**Lesson.** Every external call needs a timeout and a plan for when it fails.

## Bug 3: N+1 queries make it slow

**Symptom.** The endpoint is slower than it should be. Nothing is in the error log, so look at the SQL.

Quickest check, in tinker (it does the same work as the controller):

```php
DB::enableQueryLog();
$orders = App\Models\Order::orderBy('id')->paginate(20);
$orders->each(fn ($o) => [$o->customer?->name, $o->customer?->orders()->count()]);
count(DB::getQueryLog())   // 42
```

To see it on real requests, add this to `AppServiceProvider::boot()` temporarily and watch the log:

```php
\Illuminate\Support\Facades\DB::listen(fn ($q) => \Illuminate\Support\Facades\Log::debug($q->sql, ['ms' => $q->time]));
```

One request to page 1 logs **42 queries** for 20 rows:

```
select count(*) as aggregate from "orders"
select * from "orders" order by "id" asc limit 20 offset 0
select * from "customers" where "customers"."id" = ? limit 1                 <- x20
select count(*) as aggregate from "orders" where "orders"."customer_id" = ?  <- x20
```

That is **1 + 1 + 2 per row**: the N+1 problem. `$order->customer` and `$order->customer->orders()->count()`
run a new query for each row. With SQLite on a laptop it is fast. With a real database over the network
(1-5 ms per query) and bigger pages it gets slow.

**Fix.** Eager load the relation and the count:

```php
$orders = Order::with(['customer' => fn ($q) => $q->withCount('orders')])
    ->orderBy('id')
    ->paginate(20);
```

```php
'customer_order_count' => $order->customer?->orders_count,   // loaded by withCount: no extra query
```

Now it is **3 queries**, whatever the page size.

**Prevent it.** In `AppServiceProvider::boot()`:

```php
\Illuminate\Database\Eloquent\Model::preventLazyLoading(! app()->isProduction());
```

In development, any lazy-loaded relation now throws an exception, so N+1 is found before it ships.

Other common causes of a slow endpoint, checked the same way (log the SQL and its time):
a missing index (`EXPLAIN` the slow query), loading too many rows without pagination, or heavy work
that should run in a queued job.

---

## Check the fixes

All 3 bugs are in the same endpoint, which is why it was both slow and sometimes returned 500.
After applying the 3 fixes:

```bash
docker compose run --rm --no-deps app php artisan test
```

```
✓ bug 1 page with guest orders does not crash
✓ bug 2 rates api down does not crash
✓ bug 3 query count does not grow with page size
Tests: 5 passed
```

The tests are in [`tests/Feature/OrdersEndpointTest.php`](tests/Feature/OrdersEndpointTest.php). They use
`Http::fake()` to simulate the external API, so they do not depend on the fake service being up.
