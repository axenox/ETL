---
description: "Create model-driven OpenAPI web services using JsonApiToDataSheet and DataSheetToJsonApi"
applyTo: "**/Model/ETL/**/*.json,**/ETLPrototypes/*JsonApi*.php,**/Common/OpenAPI/**/*.php,**/Uxon/OpenAPISchema.php"
---

# Model-driven OpenAPI web services

Use `JsonApiToDataSheet` to import HTTP JSON into a business object's DataSheet
and `DataSheetToJsonApi` to read a business object into an HTTP JSON response.
These are annotated-schema prototypes, not the older `OpenApiJsonToDataSheet`
prototype. Prefer a small OpenAPI contract with explicit bindings over a second
metamodel describing the transport JSON.

The examples below are independent, anonymized fragments. `example.App.ITEM`,
`CODE`, `NAME`, and other business aliases are placeholders, not installed
objects. Replace them with verified metamodel aliases. Never copy client
schemas, identifiers, SQL, messages, examples, or business rules into reusable
documentation. Local payload models may inform the approach, not the content.

## Sources of truth

Read the implementation and UXON annotations before adding configuration:

- [JsonApiToDataSheet](../../ETLPrototypes/JsonApiToDataSheet.php)
- [DataSheetToJsonApi](../../ETLPrototypes/DataSheetToJsonApi.php)
- [Shared schema-step configuration](../../Common/AbstractAPISchemaPrototype.php)
- [Object annotations and schema enhancement](../../Common/OpenAPI/OpenAPI3ObjectSchema.php)
- [Property annotations](../../Common/OpenAPI/OpenAPI3Property.php)
- [Example generation and publication](../../Common/OpenAPI/OpenAPI3.php)
- [OpenAPI editor presets](../../Uxon/OpenAPISchema.php)
- [Web service facade](../../Facades/DataFlowFacade.php)

Some PHPdoc and presets describe older behavior. Do not assume that a preset's
response envelope, an annotated default, or a configurable inherited property
is used by the current prototype's `run()` method.

## Create and connect the model

1. Create an `axenox.ETL.webservice` with its app, unique alias, version, name,
   local URL, enabled state, and OpenAPI webservice type. Store the definition
   in `swagger_json`; facade options belong in `config_uxon`, not in the schema.
   Use the model's type selector rather than copying a type UID from another app.
2. Start from the editor's **OpenAPI 3.0.3 document**, **OpenAPI 3.0 Import**, or
   **OpenAPI 3.0 Export** preset. Define `info`, `servers`, `paths`, and
   `components.schemas`. A minimal standard document has `info.title` and
   `info.version`; the loaded service version also populates the published version.
3. Define a component object schema with `type: "object"` and
   `x-object-alias`. Bind fields explicitly. The import step's `to_object` or
   export step's `from_object` must match this alias.
4. Create an enabled DataFlow and ordered steps. **Every linked DataFlow must
   be enabled for its web service route to work.** Enabling the web service
   alone is not enough: a disabled flow causes requests to fail with
   `Webservice or data flow not enabled.` Select the prototype in the
   step's `etl_prototype` field and put its options in `etl_config_uxon`.
   Model fields such as `from_object`, `to_object`, `step_flow_sequence`,
   `disabled`, and `stop_flow_on_error` are not OpenAPI extensions.
   HTTP import input is the webservice-request context, not a permanent
   metamodel object representing every incoming JSON field.
5. Link the service to the flow through `axenox.ETL.webservice_flow`, setting
   `webservice`, `flow`, and `route`. Match the OpenAPI path. Leading slashes
   are tolerated and matching is case-insensitive, but use consistent spelling.
   Exactly one flow must match a service/path. Flow selection is by path, not
   HTTP method: two methods on the same path do not select separate flows.
6. Use the service's generated `full_url`, OpenAPI publication, and Swagger UI
   links rather than hardcoding deployment URLs. The default facade prefix is
   `api/dataflow`; Swagger UI is exposed at the service's `/swaggerui` link.
7. Export through the app's configured DataFlow installer. The model layout
   separates flows/steps, webservices/route links, and optional upload links
   under `Model/ETL/Flows`, `Model/ETL/WebServices`, and `Model/ETL/Uploads`.
   Retain the owning app's naming and version-folder conventions.

OpenAPI describes the contract; it does not create flow steps or route links,
schedule execution, or grant access. Configure authentication and authorization
through the platform. A `security` declaration alone is not an access policy.

## Minimal import contract

This complete schema fragment accepts a list of items and creates or updates
them by their business code:

```json
{
  "openapi": "3.0.3",
  "info": {"title": "Example items", "version": "1.0"},
  "servers": [],
  "paths": {
    "/items": {
      "post": {
        "requestBody": {
          "required": true,
          "content": {
            "application/json": {
              "schema": {
                "type": "array",
                "x-object-alias": "example.App.ITEM",
                "items": {"$ref": "#/components/schemas/Item"}
              }
            }
          }
        },
        "responses": {"200": {"description": "Import completed"}}
      }
    }
  },
  "components": {
    "schemas": {
      "Item": {
        "type": "object",
        "x-object-alias": "example.App.ITEM",
        "x-object-uid": "code",
        "x-object-label": "name",
        "x-update-if-matching-attributes": ["CODE"],
        "required": ["code", "name"],
        "additionalProperties": false,
        "properties": {
          "code": {"type": "string", "x-attribute-alias": "CODE"},
          "name": {"type": "string", "x-attribute-alias": "NAME"}
        }
      }
    }
  }
}
```

For a step whose `to_object` is the item object:

```json
{
  "schema_name": "Item",
  "skip_invalid_rows": false,
  "bypass_data_authorization_point": false
}
```

Send `Content-Type: application/json` and, for example,
`[{"code":"A1","name":"Sample"}]`. The importer requires an HTTP task and
logged JSON content. Missing/non-JSON content is logged and skipped with zero
processed rows; it is not an alternate import format. Use the exact media type
when testing, because request-schema lookup uses the content-type header.

Single objects and one-level named object/list wrappers are also possible.
Bind the data container to the correct object. Keep import envelopes shallow:
the current route parser does not provide general arbitrary-depth extraction.

## What the importer automates

The current processing order is:

1. Load the request and the enhanced, reference-resolved API schema.
2. Extract the route's data and create a temporary input object/DataSheet with
   columns named after API properties. No persistent transport object is needed.
3. Parse accepted fields, ignoring `readOnly` fields. Bound scalar arrays become
   delimited attribute values; bound JSON objects become JSON strings. Nested
   relation collections are handled separately as child DataSheets.
4. Start row tracking using `x-object-uid`, then run `from_data_checks`.
5. Generate attribute mappings and lookup mappings from annotations. Append
   `properties_to_data_sheet_mapper` mappings last, at the root input only.
6. Merge `base_data_sheet` columns and evaluate their formulas.
7. Apply `output_mappers` in order, then run `to_data_checks` on their result.
8. Determine matching keys, split creates from updates by default, and persist
   through Core DataSheets with transactions and object behaviors.
9. Record step results, notes, and processed-row counts in the flow run.

`output_mappers` run **before saving**, not after persistence. Their input uses
mapped attribute names, whereas the initial mapper and `from_data_checks` use
API property names. If all rows are removed or fail to write, the step fails.

### Import step properties

| Property | Use |
| --- | --- |
| `schema_name` | Select the component schema by name. Use explicitly when multiple schemas bind the same object. Its `x-object-alias` must match the step object. Without a valid explicit selection, lookup falls back to the object alias. |
| `skip_invalid_rows` | Default `false`. `true` applies mapping/writing row by row, records failures, and keeps successful rows. Each parent and its nested children share their write transaction. It does not override request validation or a stopping data check. |
| `properties_to_data_sheet_mapper` | Add Core DataSheetMapper mapping collections after automatic mappings. `from` and formula inputs refer to API property names. From/to objects are fixed by the step. The older `mapper` setter is an alias; prefer the descriptive name. |
| `output_mappers` | Array of sequential Core mappers applied before checks and persistence. Use for unpivoting, filtering, derived values, or further lookups. Defaults to the step's to-object on both sides unless configured otherwise. |
| `base_data_sheet` | Add server-controlled/default columns and formulas. Existing populated mapped columns take precedence; an entirely empty mapped column can be replaced by a base column. This is not a per-cell fallback mechanism or an import row filter. |
| `update_if_matching_attributes` | Attribute aliases whose combined values identify an existing record. An explicitly nonempty list takes precedence over schema matching keys. A supplied UID alone does not configure root upsert matching. |
| `update_if_matching_attributes_via_behavior` | Default `false`: split creates/updates using a duplicates matcher. `true`: add a temporary `PreventDuplicatesBehavior` configured to update matches. |
| `bypass_data_authorization_point` | Set `false` explicitly to retain data authorization. `true` temporarily bypasses it; use only with an intentional, reviewed integration policy. Do not rely on an omitted value or the annotation's default. |
| `from_data_checks` | Array of `DataCheckWithStepNote` checks on parsed API-property columns before mapping. |
| `to_data_checks` | Checks on mapped/output-mapped attributes immediately before writing. |

Matching keys must be stable and unambiguous. Updates affect the mapped data;
do not describe this as a generic HTTP PATCH implementation. Without matching
keys the step takes the create path, subject to existing object behaviors.
For imports it temporarily suppresses timestamp conflict checking and, when
step-level matching is active, existing duplicate prevention; normal completion
restores the modified behavior settings.

## Minimal export contract

Reuse the `Item` component above and add this operation under `/items`:

```json
{
  "get": {
    "parameters": [
      {"name": "limit", "in": "query", "required": true, "schema": {"type": "integer", "minimum": 1, "maximum": 1000}},
      {"name": "offset", "in": "query", "schema": {"type": "integer", "minimum": 0}}
    ],
    "responses": {
      "200": {
        "description": "Items",
        "content": {
          "application/json": {
            "schema": {
              "type": "array",
              "items": {"$ref": "#/components/schemas/Item"}
            }
          }
        }
      }
    }
  }
}
```

For an export step whose `from_object` is the item object:

```json
{
  "schema_name": "Item",
  "row_limit": "[#~parameter:limit#]",
  "row_offset": "[#~parameter:offset#]",
  "base_data_sheet": {
    "sorters": [{"attribute_alias": "CODE", "direction": "ASC"}]
  }
}
```

Declare any client-controlled parameters in OpenAPI and validate bounds.
A parameter's OpenAPI `default` is not a substitute for configuring the step's
fallback. `row_limit` is unlimited when unset/null; do not accidentally expose
an unbounded query. A dynamic `row_limit` uses the same placeholder syntax,
but enforce any required maximum separately rather than assuming it is capped.

### What the exporter automates

- Creates a base DataSheet for `from_object`, applies pagination and filters,
  and disables total-row counting.
- Adds a UID sorter when no explicit sorter exists and the object has a UID.
  Use a stable, preferably unique ordering for reliable pagination.
- Selects columns from bound properties or calculations. Reads relation arrays
  with nested-data templates and automatically loads necessary join keys.
- Removes automatically loaded columns not requested by the schema.
- Normalizes scalar values with their DataSheet data types and projects nested
  records to plain arrays containing only selected child fields.
- Writes JSON and `application/json` into the webservice-request record; the
  facade sends that body to the caller. An empty result is a JSON list `[]`.

This step reads the business data source; it does not serialize the previous
step's in-memory return value. Filter by persisted run/request identifiers if
an import-then-export flow should return only data from the current request.
Both prototypes are non-incremental; pagination is not automatic iteration.

### Export step properties and response shaping

| Property | Use |
| --- | --- |
| `schema_name` | Component schema selection, with the same object-match requirement as import. |
| `base_data_sheet` | Core DataSheet UXON for filters, sorters, aggregators, and additional query configuration. Only schema-selected response fields are emitted. |
| `row_limit` | Integer/null or a placeholder-backed value. Null/unset means no limit. |
| `row_offset` | Integer/null or placeholder-backed value; starts at zero. |
| `filters` | Legacy separate condition-group setter. Prefer `base_data_sheet.filters`; the separate setter assumes a base sheet exists and overrides its filters. |

Use `x-calculation` for response formulas on the business object, including
related attributes and aggregations. `x-lookup` is an import mapping, not an
export transformation. The exporter does not call the importer's mappers or
its `from_data_checks`/`to_data_checks` processing.

`x-placeholder` is recognized by the response-body builder on structural
properties, for example `{"type":"integer","x-placeholder":"[#~parameter:offset#]"}`.
It is not a per-row attribute binding. The builder casts integer/boolean values
and treats empty values as null, so zero/false-like values need explicit testing.
Currently `DataSheetToJsonApi` builds from the selected object's component
schema, not directly from the route's full response envelope. Use the simple
list response above unless a wrapped shape has been verified end to end.
Do not assume the export preset's pagination envelope is emitted automatically.
Likewise, do not assume multiple export steps concatenate or recursively merge
arbitrary response bodies correctly.

## Best practices

### Allow paging on reading services

Expose both `limit` and `offset` query parameters on list-reading operations,
and connect them to `DataSheetToJsonApi`'s `row_limit` and `row_offset` as shown
in the [minimal export contract](#minimal-export-contract). Declaring parameters
in OpenAPI alone does not apply pagination to the DataSheet.

- Validate `limit` as an integer greater than zero with an explicit maximum
  appropriate for the service; the example uses 1000. Require it unless the
  flow supplies a verified, bounded fallback. Missing limits otherwise allow
  unbounded reads; an OpenAPI `default` alone does not supply that fallback.
- Validate `offset` as a nonnegative integer. It is the number of records to
  skip, not a page number; omission starts at zero.
- Use a deterministic ordering with a unique tie-breaker, normally the UID.
  Keep the ordering and filters unchanged between page requests. An explicit
  nonunique sorter is not automatically extended with a UID sorter.
- For example, request `/items?limit=100&offset=0`, then
  `/items?limit=100&offset=100`. Increase the offset by the requested limit and
  stop when a page contains fewer records than that limit. An exactly full
  last page requires one more request returning `[]`.
- Explain that offset paging is not a snapshot: concurrent inserts, updates,
  and deletions can shift records between requests.
- Do not promise total counts or pagination metadata unless implemented and
  tested. The exporter disables automatic counting and does not automatically
  construct a pagination envelope.
- Test the first page, subsequent pages, an offset beyond the end, omitted
  parameters, and rejected zero/negative/oversized/noninteger values. Verify
  the HTTP result and actual row count, not just the stored configuration.

### Keep contracts explicit and safe

- Prefer one reusable component schema per metaobject within each OpenAPI JSON
  document. Reference it across routes and share it between imports and exports,
  using `readOnly` for response-only fields rather than creating separate schemas.
  Multiple schemas with the same `x-object-alias` remain supported, but use them
  only in exceptional cases where genuinely different contracts are necessary.
  Explain the reason and set `schema_name` explicitly on affected steps.
- Publish only necessary fields. Review generated presets, dynamic properties,
  and examples before exposing them; use synthetic example values.
- Keep authorization enabled unless an integration explicitly requires a
  reviewed bypass. Apply caller-supplied filters through DataSheet conditions,
  not raw SQL interpolation.
- Use stable business keys for imports and make lookup failures visible.
  Choose whole-batch versus partial success deliberately and document it.
- Mark response-only fields `readOnly`. Document nested collection replacement
  clearly, especially the difference between omission and an empty array.
- Version breaking contract changes and verify the published schema against
  real request/response bodies, including empty results and failure cases.

## Custom OpenAPI properties

Keep extension names and alias capitalization exact. Object bindings use
namespaced aliases; attribute and relation bindings are relative to that object.
API property names can differ from metamodel names.

### Object-schema annotations

| Extension | Meaning |
| --- | --- |
| `x-object-alias` | Business object represented by an object schema or data container. Required for automatic object selection and mapping. |
| `x-update-if-matching-attributes` | Root import matching keys, expressed as **attribute aliases**, not API property names. Used when step-level keys are empty. |
| `x-object-uid` | One API property name or an array of property names identifying the input row for tracking/error attribution. Not the upsert-key configuration. |
| `x-object-label` | API property name representing a human-readable label. Not an attribute alias. |
| `x-excel-sheet` | Companion Excel importer worksheet selection. Not used to parse JSON requests. |

### Property annotations

| Extension | Meaning |
| --- | --- |
| `x-attribute-alias` | Bind to an attribute value. Exports can use related paths such as `CATEGORY__NAME` and aggregate expressions such as `item_line__AMOUNT:SUM`. Use `x-calculation` for formulas. Scalar-array import retains list conversion. |
| `x-calculation` | Import: calculate from temporary input/API columns before assigning to `x-attribute-alias`. Export: calculate from business-object columns. Contexts differ; avoid sharing a formula blindly between both directions. |
| `x-lookup` | Core `LookupMapping` UXON resolving input values to another object's value. Define `lookup_object_alias`, `lookup_column`, and `matches`; configure missing/ambiguous-match handling intentionally. |
| `x-relation-alias` | Bind an array of objects to a nested relation collection. Requires an object `items` schema whose `x-object-alias` matches the relation's end object. |
| `x-custom-attribute` | Declare a temporary custom attribute with `alias`, `data_address`, and `data_type` for export needs, including source-specific expressions. Not a database migration or a replacement for an ordinary persistent attribute. Verify the binding/query with the actual data source. |
| `x-attribute-group-alias` | Property template expanded from an attribute group, for example `~CUSTOM`. The template node disappears and generated properties use attribute aliases as names. |
| `x-properties-from-data` | Property template expanded from a Core DataSheet query. The **first column** supplies generated property names; other columns can fill template placeholders. |
| `x-excel-column` | Companion Excel column name. Can use template placeholders/formulas during property generation; it does not rename JSON properties. |
| `x-placeholder` | Structural response value rendered from flow/task placeholders, subject to the response-shaping limitations above. |
| `x-foreign-key` | Metadata produced by metamodel schema generation for relation attributes. Does not perform a lookup or persist a relation by itself. |
| `x-error-messages` | Published explanatory metadata generated from lookup error comments. Not an independent validation rule. |

`readOnly`, `required`, `nullable`, `additionalProperties`, `enum`, `format`,
`example`, and `description` are standard OpenAPI/schema properties, not custom
automation. In OpenAPI 3.0 use `type: "string", format: "date"` for a date,
not `type: "date"` or `type: "int"`. `required` contains API property names;
`nullable` allows null, not omission. Unbound extra fields are not automatically
persisted just because `additionalProperties` allows them.

### Lookup and calculation examples

Resolve a category code into a foreign-key attribute:

```json
{
  "categoryCode": {
    "type": "string",
    "x-attribute-alias": "CATEGORY",
    "x-lookup": {
      "lookup_object_alias": "example.App.CATEGORY",
      "lookup_column": "UID",
      "matches": [{"from": "categoryCode", "lookup": "CODE"}],
      "if_not_found": "error_cumulative"
    }
  }
}
```

Without `x-lookup.to`, the looked-up value replaces the value assigned to
`x-attribute-alias`. With an explicit `to` naming a separate attribute, the
original input can also be retained in the bound attribute. Match expressions
reference API input columns; multiple `matches` describe a composite lookup.
Optional properties automatically receive optional missing-column handling
unless explicitly overridden. For a custom error, use `if_not_found_error`
with the owning app's message configuration; never copy client message codes.

An import date calculation uses the incoming property name:

```json
{
  "dateText": {
    "type": "string",
    "x-attribute-alias": "DATE",
    "x-calculation": "=Date(dateText)"
  }
}
```

An export calculation instead uses object attributes, for example
`"x-calculation": "=Concatenate(CODE, ' ', NAME)"`.

### Nested collections

Object schemas can reuse base properties through `allOf`, including `$ref`
branches and nested array item schemas. Keep `x-object-alias` explicit on
composed component schemas for enhancement and example generation. Import/export
mapping combines inherited properties and required fields without changing
read-only settings. Composition is additive: repeated property definitions must
be identical, and conflicting types or object bindings fail explicitly.
Do not close an extensible base with `additionalProperties: false`; OpenAPI 3.0
validates each `allOf` branch independently. `oneOf`/`anyOf` are not mapping
alternatives.

```json
{
  "lines": {
    "type": "array",
    "readOnly": true,
    "x-relation-alias": "item_line",
    "items": {
      "type": "object",
      "x-object-alias": "example.App.ITEM_LINE",
      "properties": {
        "uid": {"type": "string", "x-attribute-alias": "UID"},
        "text": {"type": "string", "x-attribute-alias": "TEXT"}
      }
    }
  }
}
```

The actual relation alias may need a modifier. Export supports nested relation
paths recursively and emits `[]` for parents without children. Do not combine
`x-relation-alias` with `x-attribute-alias` or `x-calculation`.

For writes, remove `readOnly` and use a **direct one-to-many** relation. Supplying
the array replaces the collection: omitted children are deleted, supplied
children are created/updated. A child UID identifies an existing child; Core
supplies the parent foreign key. Omitting the collection leaves it unchanged;
`[]` clears it; `null` is not a replacement collection. Child mappings and
lookups run recursively, but root custom mappings do not run on every child.
Nested writes cannot combine the collection binding with `x-lookup`.
Use a separate child-object route to append without replacing.

See [Nested data](../../Docs/WebServices/Nested_data.md).

## Schema and documentation automations

### Editor-generated object presets

Name a component node after an object alias and open **Presets** for that node.
The OpenAPI UXON editor searches matching metaobjects and offers:

- **Meta objects for export (all attributes)**: generated type/binding metadata,
  examples, and `readOnly: true` on non-editable attributes.
- **Meta objects for import (editable attributes)**: only editable attributes
  of writable objects; filtered `required` remains a JSON list.

Generated presets are starting points, not public contracts. Review required
fields, read-only/system fields, relation IDs, privacy, and example values.
The editor combines standard OpenAPI options with extension annotations and
uses the nearest `x-object-alias` for metamodel suggestions.

### Attribute-group and data-driven properties

```json
{
  "customFields": {
    "x-attribute-group-alias": "~CUSTOM",
    "x-excel-column": "[#alias#]"
  }
}
```

Group expansion currently includes writable attributes, even when used for
export. It infers missing types and sets attribute-derived binding, description,
and nullability. Attribute UXON properties such as `[#alias#]` are placeholders;
formula-valued template options are evaluated after substitution. Do not
assume this generator exports every read-only attribute or updates the schema's
`required` array for you.

For free-form property generation:

```json
{
  "dynamicFields": {
    "type": "string",
    "description": "[#DESCRIPTION#]",
    "x-properties-from-data": {
      "object_alias": "example.App.FIELD_DEFINITION",
      "columns": [
        {"attribute_alias": "CODE"},
        {"attribute_alias": "DESCRIPTION"}
      ]
    }
  }
}
```

This query produces one property per row, named from `CODE`. Generated names
must be unique and compatible with DataSheet column naming. Generation alone
does not define persistence: add bindings or custom mappers for unbound fields.
For a wide set of dynamic columns, a useful pattern is to preserve them through
the initial mapper, unpivot them into name/value rows with `output_mappers`,
then resolve the field name and convert the value in a subsequent mapper.
Avoid reading missing values back from the database after a filter removes
all rows (`read_missing_from_data: false` where appropriate).

### Automatic enum enrichment

Scalar `x-attribute-alias` properties without an explicit `enum` receive the
attribute datatype's enum values when the declared JSON type matches.
Descriptions gain a Markdown value/label list. Explicit enums are preserved;
array/object properties and mismatched scalar types are not enriched.
This documents stored values; it is not universal conversion of display
labels into values. Review the published schema, including generated fields.

### Automatic and manual examples

For each bound object schema, publication attempts to generate
`<Schema>_Required` and `<Schema>_Full` examples, adds references to matching
route content, and fills missing property examples from the Full example.
Required filtering includes required custom attributes as well as schema
requirements. Explicit property examples take precedence over sampled data.
Route matching resolves schema references, including array `items` references.
Generated examples are added alongside manual named examples, such as an empty
list result; an authored example with the same name is preserved. A media-type
`example` (singular) is left alone rather than combined with `examples`.

Additional generators belong in `components.examples`, for example:

```json
{
  "VisibleRequired": {
    "x-attribute-group-alias": "~VISIBLE",
    "x-required-for-api": true
  },
  "ManualItem": {
    "value": [{"code": "A1", "name": "Sample"}]
  }
}
```

Here `x-attribute-group-alias` filters example attributes rather than expanding
properties; `x-required-for-api` selects required (`true`) or optional (`false`)
fields. Reference manual examples explicitly from operation media-type
`examples`, using `{"$ref":"#/components/examples/ManualItem"}`.

The generator may sample real business data and cache it for up to one hour.
Do not publish sampled client data without review. Use synthetic explicit
examples; scrambling is not a privacy guarantee. Generation failures are
logged and may leave a working schema without generated examples.

App-level example/UI options in `axenox.ETL.config.json`:

| Option | Meaning |
| --- | --- |
| `API_EXAMPLES.SUFFIX.REQUIRED` | Required-example suffix, normally `Required`. |
| `API_EXAMPLES.SUFFIX.FULL` | Full-example suffix, normally `Full`. |
| `API_EXAMPLES.SAMPLE_COUNT` | Optional sample size; implementation fallback is 40. |
| `API_EXAMPLES.SCRAMBLE` | Scramble example values; normally `false`. |
| `SWAGGER_UI.ALLOW_TRY_IT_OUT` | List of HTTP methods allowed in Swagger UI's interactive tester. This is not authorization. |

### Publication and optional metamodel information

Publication resolves references, enhances bound schemas, inserts the service
version, and prepends local server URLs from `SERVER.BASE_URLS`.
It strips internal `x-custom-attribute`, `x-lookup`, `x-properties-from-data`,
and `x-calculation` configuration (and legacy internal address/calculation
extensions). Other annotations can remain visible: never hide confidential
content in an arbitrary `x-` field.

The publication middleware also recognizes the exact legacy component name
`Metamodel Informationen`. Its properties name metaobjects whose schemas are
generated, including relation references among listed objects. This is optional
metamodel documentation, not automatic route creation. Avoid exposing the
entire internal model when a small explicit contract is sufficient.

## Flow metadata, checks, validation, and reusable patterns

Shared step options also include `note_on_success`, `note_on_failure`,
`if_duplicates_detected`, `error_grouping_threshold`, `timeout`, and `profiler`.
Notes use `StepNote` UXON, for example
`{"message":"Import completed","message_type":"success"}`.
`if_duplicates_detected` controls **tracking** duplicates (`error`,
`disable_tracker`, `ignore`), not database upsert policy. Error grouping
defaults to 5. Timeout is in seconds; inspect effective `STEP_RUN.TIMEOUT`
because the constructor's app configuration can override step UXON.
Profiler options configure the existing flow profiler, not an API response.

Inherited `flow_run_uid_attribute` and `step_run_uid_attribute` setters exist,
but these prototypes do not automatically fill audit columns merely because
the setters are configured. Use explicit base-sheet formulas for import:

```json
{
  "base_data_sheet": {
    "columns": [
      {"attribute_alias": "IMPORT_RUN", "formula": "='[#flow_run_uid#]'"},
      {"attribute_alias": "IMPORTED_ON", "formula": "=Now()"}
    ]
  }
}
```

Supported step placeholders include `[#flow_run_uid#]`, `[#step_run_uid#]`,
`[#last_run_uid#]`, scalar `[#last_run_<result-property>#]` values, and task
parameters `[#~parameter:<name>#]`. Parameter placeholders are not SQL
sanitization. Use DataSheet filters rather than interpolating input into SQL.

Data checks describe **invalid** conditions: a matching row fails the check.
Use `DataCheckWithStepNote` options such as `stop_on_check_failed`,
`remove_invalid_rows`, and `is_valid_alias` deliberately; merely marking an
invalid row does not establish a downstream exclusion filter.

The facade logs requests, runs the linked flow, and validates requests/responses
against the published contract. With no exporter-produced body, it can use the
operation's `responses.200.content.application/json.examples.defaultResponse.value`
as a response template. A normal example named differently is not this fallback,
and an OpenAPI response description alone does not generate JSON.

Response-validation options belong in the webservice's `config_uxon`:

```json
{
  "validation": {
    "verbose": false,
    "response": {"enabled": true, "skip_if_larger_than_mb": 20}
  }
}
```

Disabling response validation does not disable request validation. The size
threshold is an integer in MiB; only strictly larger known-size bodies are
skipped, with logging. See [Response validation](../../Docs/WebServices/Response_validation.md).
Do not use disabled validation to disguise a wrong response shape.

Reusable approaches observed in local payload models:

- Direct annotated import into the business object, with composite lookups and
  stable matching keys.
- Import into a staging object with run/request metadata, followed by separate
  validation/transfer steps. Restrict transfer to the current run to avoid
  accidentally reprocessing older staging rows.
- Share a schema between JSON and `ExcelApiToDataSheet` imports, adding
  `x-excel-sheet` and `x-excel-column`. Configure the upload-to-flow link and
  Excel service/schema selection separately. `[#upload_uid#]` is an Excel
  input placeholder, not a generic JSON-import placeholder.
- Generate dynamic fields from master data, then unpivot/filter/map them into
  ordinary business records before writing.
- Use separate related-object/link-object routes when nested replacement is
  unsuitable, ordering imports so referenced records exist first.

Version contracts deliberately. Copying a webservice copies its routes but
does not copy linked flows. Reuse unchanged flows and create new flow versions
only where processing changes. See [Versioning web services](../../Docs/WebServices/Versioning_web_services.md).

## Verification checklist

- Verify aliases, data types, writable attributes, and actual relation paths.
- Check service/path/flow links. Verify that both the web service and every
  linked DataFlow are enabled; test each HTTP method.
- Validate the enhanced/published schema, not only the stored JSON.
- Test one create, one matched update, missing optional fields, invalid input,
  and failed/ambiguous lookups. Inspect request and step notes.
- For row skipping, verify partial results and the all-failed case; do not
  mistake a completed HTTP request for a fully successful batch.
- For export, assert the exact body shape, selected fields, empty list,
  pagination bounds/order, scalar types, and authorization filtering.
- For nested writes, test omission, empty replacement, child updates/deletions,
  and parent/child rollback on persistence failure.
- Review generated examples and published metadata for confidential content.
- Keep changes limited to the owning app's model and directly related docs;
  never modify client models just to obtain reusable examples.