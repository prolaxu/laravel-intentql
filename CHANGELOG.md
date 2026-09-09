# Changelog

All notable changes to `prolaxu/laravel-intentql` are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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

[0.1.0]: https://github.com/prolaxu/laravel-intentql/releases/tag/v0.1.0
