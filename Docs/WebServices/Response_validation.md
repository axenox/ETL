# Web service response validation

In the webservice facade configuration, response validation can be disabled or
skipped for large responses:

```json
{
  "validation": {
    "verbose": false,
    "response": {
      "enabled": true,
      "skip_if_larger_than_mb": 20
    }
  }
}
```

`enabled: false` disables response validation, not request validation.
`skip_if_larger_than_mb` is an integer in MiB (1 MiB = 1048576 bytes).
Negative values are treated as zero, both in the webservice and app configuration.
Responses strictly larger than this limit are still sent but are not
validated; skipped validations are logged. Responses with unknown stream sizes
are validated unless `enabled` is false. When omitted, the limit defaults to
the app configuration `FACADE.VALIDATION.RESPONSE.SKIP_IF_LARGER_THAN_MB` (20 MiB by
default). A limit of zero skips validation for any non-empty, known-size body.
