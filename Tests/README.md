# Testing axenox.ETL

## PHPUnit unit tests

Run from the ETL directory using the host installation's PHPUnit runner:

```powershell
phpunit --configuration phpunit.xml.dist --testsuite unit
```

For attribute-bound OpenAPI enum generation only, append
`--filter OpenAPI3ObjectSchemaTest`. These tests do not require a database.

For additive `allOf` property reuse, append `--filter OpenAPI3CompositionTest`.
These tests cover referenced and nested properties, inherited required/read-only
settings, request envelopes, and conflicting definitions without a database.

## Web services: nested data

Run these checks from the ETL directory:

```text
php Tests\Integration\DataSheetToJsonApiSubsheet.php
php Tests\Integration\JsonApiToDataSheetSubsheet.php
```

The read check requires an installed Core model and does not write any data.
The write check requires MySQL or MariaDB and writes only to connection-local
temporary tables, which are dropped afterward.

## Excel imports

Use the [Excel upload guide](../Docs/DataFlows/Excel_uploads.md) to set up and
run an import. To check for regressions after framework or library updates:

- **Test file:** Include dates in several formats (including days 1–12 to
  detect day/month swaps), date-times, time-only values, long numeric IDs (16+
  digits) stored as text, values with leading zeros, booleans (`TRUE`/`FALSE`
  and localized values such as `WAHR`), decimals, formulas, merged cells, empty
  rows, and a column not defined in the schema. Use the same data in XLSX, ODS,
  and CSV (comma-delimited and semicolon-delimited with decimal commas) if the
  import supports those formats.
- **Target table:** Store the raw value in a string column alongside the typed
  columns. This makes conversion differences visible, such as `6` vs. `6.0`,
  `1` vs. `TRUE`, and `3-Apr-26` vs. `3-Apr-2026`.
- **Tag runs:** Write `[#flow_run_uid#]` into a column through `base_data_sheet`
  to identify which upload produced each row.
- **Compare before and after:** Import the same files before and after the
  change, join the tagged rows on a business key, and compare values using a
  NULL-safe comparison (MySQL: `NOT (a.col <=> b.col)`).
- **Check the step notes first:** Row counts show where a sheet, column, or
  schema was not found.
