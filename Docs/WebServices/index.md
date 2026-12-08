# Building web services with data flows

- [Versioning web services](Versioning_web_services.md)
- [Nested data in web services](Nested_data.md)
- [Response validation](Response_validation.md)

## Routes

Routes can contain multiple static path segments, for example `/tickets/list` or
`/tickets/reports/daily`. Use the complete path in both the OpenAPI `paths` entry
and the webservice-to-flow link's `route` field. Leading slashes are optional in
the link, and flow matching is case-insensitive.

For example, `/api/dataflow/example/1.0/tickets/list` selects the `example`
service, version `1.0`, and route `/tickets/list`. Without an explicit version,
`/api/dataflow/example/tickets/list` selects the same route using the service's
version-selection rules. The published OpenAPI server URL ends at the service
and optional version, regardless of route depth.

Parameterized routes such as `/tickets/{id}` are not supported for flow selection.