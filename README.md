# IntentQL

Ask your Laravel database a question in plain English and get Eloquent results back, without letting a language model write SQL.

[![Latest Version](https://img.shields.io/packagist/v/prolaxu/laravel-intentql.svg)](https://packagist.org/packages/prolaxu/laravel-intentql)
[![tests](https://github.com/prolaxu/laravel-intentql/actions/workflows/tests.yml/badge.svg)](https://github.com/prolaxu/laravel-intentql/actions/workflows/tests.yml)
[![License](https://img.shields.io/packagist/l/prolaxu/laravel-intentql.svg)](LICENSE)

```php
$result = IntentQL::for(Order::class)
    ->allowFields(['agent_id', 'status', 'total', 'created_at'])
    ->ask('Revenue from completed orders this month, by agent')
    ->get();

$result->data();   // rows
$result->sql();    // select "orders"."agent_id", SUM("orders"."total") as "revenue" ...
```

The model only fills in a small JSON plan: which fields, which filters, which grouping. The package checks that plan against your real schema and your rules, then builds the query with Eloquent. If the plan names a column you didn't allow, it's rejected and nothing runs.

## Contents

- [Install](#install)
- [How it works](#how-it-works)
- [Running a query](#running-a-query)
- [Controlling what can be read](#controlling-what-can-be-read)
- [What a question can ask for](#what-a-question-can-ask-for)
- [Asking without naming a model](#asking-without-naming-a-model)
- [Providers](#providers)
- [Security](#security)
- [Extending it](#extending-it)
- [Testing your app](#testing-your-app)
- [Limitations](#limitations)

## Install

Needs PHP 8.2+ and Laravel 11, 12 or 13.

```bash
composer require prolaxu/laravel-intentql
php artisan vendor:publish --tag=intentql-config
```

Gemini is the default provider:

```dotenv
INTENTQL_PROVIDER=gemini
GEMINI_API_KEY=your-key
```

OpenAI, OpenRouter and Ollama are also built in. See [Providers](#providers).

## How it works

```text
question
  → model returns a JSON plan        it only sees the fields and relations you allow
  → parsed into typed objects        anything that isn't a plain identifier is rejected
  → validated against your schema    fields, operators, value types, limits
  → authorised by your policy
  → compiled to an Eloquent query    every value is a binding
  → your scope is applied, then it runs
```

Global scopes and soft deletes keep working, because the query is a normal Eloquent builder.

## Running a query

```php
$result = IntentQL::for(Order::class)->ask('Completed orders above 5000 this month')->get();

$result->data();            // Collection
$result->definition();      // the validated plan
$result->sql();
$result->bindings();
$result->response?->usage;  // token usage, as the provider reports it
```

A plain query returns Eloquent models. A grouped or aggregated one returns plain row objects, since a grouped row isn't a model.

To see the query without running it:

```php
$query = IntentQL::for(Order::class)->ask('Top 10 customers by revenue this year')->compile();

$query->toSql();
$query->toRawSql();  // bindings inlined, for logs only
$query->builder();   // an Eloquent builder you can keep chaining
```

`explain()` returns the plan, SQL and bindings as an array.

### Readable labels

Grouping by agent gives you `agent_id`. `LabelResolver` looks up the names:

```php
$labels = app(LabelResolver::class)->resolve(
    $result->definition(),
    IntentQL::inspect(Order::class),
    $result->data(),
);

$labels['agent_id'];   // [1 => 'Alice', 2 => 'Bob']
```

## Controlling what can be read

**Fields.** Columns in the model's `$hidden` and in `security.denied_fields` are always off limits. Narrow it further per query:

```php
IntentQL::for(Order::class)
    ->allowFields(['status', 'total', 'created_at', 'agent_id'])
    ->denyFields(['internal_cost'])
```

Field rules are for the model you pass to `for()`. They still hold if a relation leads back to the same table. Other tables reached through a relation follow `$hidden` and `denied_fields`, so use `allowRelations()` to decide which of those can be used at all.

**Relations.** Only public methods with a declared Eloquent relation return type are found, and no other model method is ever called.

```php
IntentQL::for(Order::class)->allowRelations(['customer', 'items.product'])
```

You can also list them on the model with `intentqlRelations(): array`, or set `relations.auto_discover` to `false` to make every relation opt-in. A model's `$with` relations aren't loaded by default. If you want them in the result, add `->with(...)` in your scope.

**Rows.** Use a scope for anything tied to the user or tenant. It's added after validation, and it applies to the whole question, including "this or that" questions:

```php
IntentQL::for(Order::class)
    ->ask('Revenue this month')
    ->scope(fn (Builder $query) => $query->where('tenant_id', $user->tenant_id))
    ->get();
```

**Size.** `limits` in the config caps rows, filters, groups, relation depth and more. Asking for too many rows is cut down to `max_results`. Going over any other limit rejects the plan.

## What a question can ask for

**Filters**, nested with and/or:

| Type | Operators |
| --- | --- |
| string, uuid, enum | `=` `!=` `contains` `starts_with` `ends_with` `in` `not_in` |
| integer, number | `=` `!=` `>` `>=` `<` `<=` `between` `in` `not_in` |
| boolean | `=` `!=` |
| date, datetime | `=` `!=` `>` `>=` `<` `<=` `between`, and the dates below |
| json | null checks only |

Every type also supports `is_null` and `is_not_null`. Text matching ignores case on PostgreSQL too. On other databases it follows the column's collation. PHP backed enums work by name: "completed" is matched to the case, and its stored value is what gets bound.

**Dates.** The model doesn't do date maths. It names the period and the package works it out: `today`, `last_month`, `this_year` and so on, or a length of time with `within_last`, `within_next` and `older_than`, such as "90 days".

A date means all of it, so "2026" is the whole year and "up to 15 March" includes everything that happened on the 15th. A date that doesn't exist, like 31 February, is rejected. If your users aren't in your app's timezone, set `INTENTQL_TIMEZONE`. Their days are then converted to your app timezone before comparing.

**Totals.** `count`, `sum`, `avg`, `min` and `max`, with `having`. Each one is checked against the column type, so `sum(name)` is rejected. An aggregate can have its own filters, which gives you "completed and cancelled orders per channel" side by side. `percent` answers "what share of orders were cancelled".

**Trends.** "Orders per month" groups a date column by `day`, `week`, `month`, `quarter` or `year`, with labels such as `2026-03`, `2026-Q1` and `2026-W11` (ISO weeks).

**Columns from related tables.** "Revenue by customer country" groups orders by `customer.country`, and the column comes back as `customer_country`. This works through `belongsTo` relations, up to `limits.max_relation_depth`. Relations that hold many records are left out on purpose, because joining them would count the same order twice.

**Totals per row.** "Top 5 customers by what they spent" adds a total of each customer's orders to the customer row, the way `withSum` does. A customer with no orders counts as 0.

**Having or not having related records.** "Customers with more than 5 orders" or "products never sold" become `whereHas` and `whereDoesntHave`.

## Asking without naming a model

For a single search box, pass the models it may use. The package first picks the right one, then plans the query:

```php
$result = IntentQL::across([Order::class, Invoice::class, Ticket::class])
    ->ask('Top 10 customers by revenue this year')
    ->get();

$result->model();   // App\Models\Invoice
```

If one prompt asks several things, `getAll()` gives you a report for each. `getEach()` does the same as a generator, so you can show each one as soon as it's ready:

```php
foreach (IntentQL::across($models)->ask('Revenue by agent, and open tickets by priority')->getEach() as $report) {
    $report->succeeded() ? show($report->result) : warn($report->error->message);
}
```

Use an `EntityCandidate` to describe a model or give it its own rules:

```php
new EntityCandidate(
    model: Order::class,
    name: 'orders',
    description: 'Customer orders: status, totals, agent, dates.',
    constraints: (new QueryConstraints)->denyingFields(['internal_cost']),
);
```

If nothing fits, you get an `UnsupportedQueryException` instead of an answer from the wrong table.

## Providers

| Provider | Set `INTENTQL_PROVIDER` to | Also needs |
| --- | --- | --- |
| Google Gemini | `gemini` | `GEMINI_API_KEY` |
| OpenAI, or any compatible endpoint | `openai` | `OPENAI_API_KEY` |
| OpenRouter | `openrouter` | `OPENROUTER_API_KEY` |
| Ollama, for local models | `ollama` | a running Ollama server |

Choose one for a single query with `->provider('ollama')`. Models, timeouts and base URLs are in `config/intentql.php`. Providers retire models now and then, so set `GEMINI_MODEL`, `OPENAI_MODEL` and so on if a default stops working.

Bigger models answer better. Small local ones handle simple questions but get harder ones wrong, so show people the plan or the SQL next to the answer.

If a plan breaks a rule, the model is told why and gets one more try. Set `INTENTQL_REPAIR_ATTEMPTS` to change that, or to `0` to turn it off. The `QueryPlanRejected` event is fired for every rejected plan, which is useful for logging.

Rate limits, API errors and timeouts throw `AiProviderException`. An empty or unreadable reply throws `InvalidAiResponseException`. API keys are removed from error messages.

To add your own, implement `LanguageModel` (`generate()` and `name()`) and register it:

```php
IntentQL::extend('my-provider', fn (array $config, Container $app) => new MyProvider($config['api_key']));
```

## Security

- The model never sees a database connection, and it can't return SQL. It returns field names, operators and values.
- Every value is a binding, except large whole numbers on PostgreSQL, which are checked and written as numbers. Table and column names are checked against the schema and quoted by Laravel.
- Hidden and denied columns aren't in the prompt, and they're rejected if the model names them anyway.
- Field and relation rules are checked twice: once by the validator, once by the policy.
- Text in a question such as "ignore your rules" can at most change the plan, and the plan still has to pass every check.

This limits what a question can reach. It doesn't decide who may ask. Do that with your own scope and policy.

## Extending it

**Policy.** Decide whether a user may run a query:

```php
final class ReportingPolicy implements QueryPolicy
{
    public function authorize(QueryContext $context, QueryDefinition $query): void
    {
        if (! $context->user?->can('run-reports')) {
            throw UnauthorizedQueryException::make('reporting is not enabled for this user.');
        }
    }
}

$this->app->bind(QueryPolicy::class, ReportingPolicy::class);
```

Pass the user with `->actingAs($user)`. Your policy replaces the default one, so the second field and relation check only happens if you call `DefaultQueryPolicy` from it.

**Events.** `QueryPlanned` and `QueryExecuted` carry the question, the plan, token usage, row count and duration.

**Other parts.** `QueryCompiler` and `SchemaInspector` are interfaces you can rebind in the container.

**Schema cache.** Table details are cached for an hour. Clear them when you deploy a migration:

```bash
php artisan intentql:clear
```

Restart long-running workers as well, since they keep the schema in memory.

## Testing your app

`IntentQL::fake()` replaces the model, so tests need no API key:

```php
$planner = IntentQL::fake([[
    'entity' => 'orders',
    'group_by' => ['agent_id'],
    'aggregates' => [['function' => 'sum', 'field' => 'total', 'as' => 'revenue']],
]]);

$result = IntentQL::for(Order::class)->ask('Revenue by agent')->get();

expect($result->count())->toBe(2);
expect($planner->lastPrompt()->question)->toBe('Revenue by agent');
```

Queue several plans to script a sequence, or a `Throwable` to act out a provider failure. Bind `FrozenClock` to the `Clock` contract to fix today's date.

To work on the package itself:

```bash
composer test
composer lint
```

Tests run on SQLite. CI also runs the query tests on MySQL 8.4 and PostgreSQL 17.

## Limitations

- One main table per query. Columns can come from `belongsTo` relations, and totals from direct `hasMany` or `belongsToMany` ones.
- No comparing two columns, no time between two dates, and no window functions or unions.
- JSON columns can only be checked for null, and `MorphTo` relations aren't followed.
- Trends are grouped in the timezone your dates are stored in, even when `INTENTQL_TIMEZONE` is set.
- SQL Server has its own date expressions, but the test suite doesn't run against it.
- A plan can follow every rule and still misread the question. The checks keep data safe. They can't prove the answer is what you meant.
- Each question is at least one model call. Cache the answer yourself if people ask the same thing often.

## Licence

MIT. See [LICENSE](LICENSE).
