# Changelog

All notable changes to `prolaxu/laravel-intentql` are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] - 2026-12-20

### Security

- A caller's `scope()` and any relation filter now apply to every branch of a plan
  whose top-level filters are joined with "or". Before this, they only applied to the
  last condition, so a tenant scope could return rows belonging to other tenants.
  **If you use `scope()` to separate users or tenants, please update.**
- Field rules set with `allowFields()` and `denyFields()` now hold when a relation path
  leads back to the same table, such as `customer.orders` from `Order`.
- Relations in a model's `$with` are no longer loaded into results, because that skipped
  the relation and field rules. Add `->with(...)` in your scope if you want them.

### Added

- Columns from related tables, such as `customer.country`, in select, filters, grouping,
  sorting, aggregates and trends. Follows `belongsTo` relations only, so totals are never
  counted twice.
- Totals over related records for each row, such as what each customer spent
- Filters on a single aggregate, and a `percent` aggregate
- `within_last`, `within_next` and `older_than`, which take a length such as "90 days"
- Whole months and years as dates: "2026-03" and "2025"
- A filter or total written on a related field, such as `tags.name`, is moved to the relation
  when it can only mean one thing
- A rejected plan is sent back to the model once with the reasons. See
  `planner.repair_attempts` and the `QueryPlanRejected` event.
- Laravel 13 support
- `php artisan intentql:clear`
- `QueryResult::$response` now holds the model response, including token usage
- CI runs on Laravel 11, 12 and 13, and runs the query tests on MySQL and PostgreSQL

### Changed

- The default model for Gemini and OpenRouter is now Gemini 3.5 Flash-Lite. Google has closed
  `gemini-2.5-flash` to new users, so a fresh install failed on its first question. If you
  set `GEMINI_MODEL` or published the config file, change it there.
- The output limit for Gemini and OpenRouter is 8,192 tokens, which leaves room for models
  that think before they answer
- The planner instructions are rewritten, and the schema is sent as compact JSON
- Ollama now gets a 16,384 token context by default. Its own default was small enough to
  cut off the reply on bigger schemas.
- Dates must be written as year, month, day. "15/03/2026" and words such as "yesterday"
  are rejected as values instead of being guessed.

### Fixed

- Parts of a plan in the wrong place were skipped without a word, so a condition could go
  missing and the answer was wrong. They are now reported, and the model gets to correct them.
- A date that doesn't exist, such as "2026-02-31", is rejected. It used to become 3 March.
- A bare year such as "2025" was read as 20:25 today.
- "Customers without more than 5 orders" ignored the number.
- "Highest first" put rows with no value at the top on PostgreSQL.
- Values too large for a column, `distinct` counts with no field, and text with null bytes
  now give an answer or a validation error instead of a database error.
- A date without a time now means the whole day on a datetime column. "Up to 15 March"
  used to stop at midnight and miss everything on the 15th.
- Dates are converted to the application timezone before comparing when
  `dates.timezone` is set to a different one.
- `clearSchemaCache()` with no model now clears every cached model. It used to clear only
  the ones already loaded in the same process, so it did nothing in a deploy script.
- `contains`, `starts_with` and `ends_with` ignore case on PostgreSQL.
- Week and quarter trends on SQL Server, where every week of a year got the same label.
- Week labels on SQLite now use ISO weeks, the same as the other databases.

## [0.1.0] - 2026-09-10

First public release.

Turns natural-language prompts into safe, validated Laravel queries. The language
model plans; it never writes SQL and never sees a database connection.

### Added

**Query engine**
- Typed, immutable query IR with nested AND/OR filter trees
- Aggregates (`count`, `sum`, `avg`, `min`, `max`) validated against field types
- `HAVING`, expanded to the aggregate expression rather than an alias, since alias
  references in `HAVING` are a MySQL extension rather than portable SQL
- Date buckets (`day`, `week`, `month`, `quarter`, `year`) so a trend is expressible,
  with per-driver expressions for MySQL, PostgreSQL, SQLite and SQL Server
- Relative date operators resolved through an injectable clock, never by the model
- Relation filters compiled to `whereHas` / `whereDoesntHave`, including counts
- Compilation onto the Eloquent builder, so global scopes and soft deletes still apply

**Planning**
- `LanguageModel` contract with Gemini, OpenAI-compatible, OpenRouter and Ollama
  providers, plus a `FakeLanguageModel` for consumer tests
- Entity routing: a prompt that names no data source is routed to one from a
  catalogue, and split into independent tasks when it asks several questions
- The current date is supplied to the planner, so ranges running "till today" end
  at today rather than at a period boundary
- Foreign key columns are annotated with the relation they carry, so grouping
  "by pipeline" uses `pipeline_id` instead of declining

**Schema**
- Metadata merged from the database (columns, types, indexes, foreign keys) and the
  model (casts, fillable, hidden, soft deletes, relations)
- Members of a PHP backed enum cast are exposed to the planner by name, and the
  stored value is what gets bound
- MySQL `tinyint(1)` read as boolean, matching how `BOOL` is stored
- Conservative relation discovery: only public, parameterless methods declaring a
  supported `Relation` return type; no other model method is ever invoked
- Versioned metadata cache, stored as plain arrays rather than serialized objects
- `LabelResolver` turns foreign keys in a result into readable names

**Safety**
- Field, operator, value, aggregate, relation and limit validation against narrowed
  metadata, with a separate policy layer on top
- Allow and deny lists applied twice: to the schema the planner sees, and to the
  plan it returns
- Every value bound; the only raw fragments are compiler-assembled from an enum, a
  grammar-quoted identifier and a placeholder
- `LIKE` uses `ESCAPE '!'` so wildcards inside values stay literal on every driver
- Configurable structural limits, and an implicit `select *` is refused when field
  restrictions are in force

[0.2.0]: https://github.com/prolaxu/laravel-intentql/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/prolaxu/laravel-intentql/releases/tag/v0.1.0
