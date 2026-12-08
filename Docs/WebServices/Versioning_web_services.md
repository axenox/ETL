# Versioning web services

## Selecting a version in the URL

Put the version after the webservice name and before the operation path:

```text
/api/dataflow/example/3.1/tickets/details
/api/dataflow/example/3.*/tickets/details
/api/dataflow/example/3.1.*/tickets/details
```

An exact version selects that release. A wildcard selects the highest matching
configured version: `3.*` matches `3.1`, `3.2`, and later v3 releases, but not v4;
`3.1.*` stays within v3.1. A standalone `*`, or omitting the version segment,
selects the latest configured version. No matching version produces a routing error.

Use the same selector when fetching metadata, for example
`/api/dataflow/example/3.*/openapi.json`. The published OpenAPI server URL retains
the requested selector so that subsequent operations use the same version range.
This range is resolved for each request; pin an exact version if requests must
continue using the same release after newer versions are added.

## Creating a new service version

1. Copy the webservice. This will also copy all routes, but will not copy the linked flows
2. If you want to change a flow, copy it and give it a new version. Flows, that do not need to be changed can ramain-as-si

## TODOs