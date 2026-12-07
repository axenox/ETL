# Nested data in web services

You can export and import nested data for complex objects easily using the model-driven `DataSheetToJsonApi` and `JsonApiToDataSheet` steps and custom properties in OpenAPI 3.0 specifications.

## Exporting related objects as nested arrays

`DataSheetToJsonApi` can read an array of related objects in each response row.
Bind the array's `x-relation-alias` to the relation path from the parent object
to the child object. Its `items` must be an object schema with a matching
`x-object-alias`; references to component schemas are supported.

For example, this excerpt defines a ticket with an ID, a title, and an array
of comments. Both schemas belong in `components.schemas`:

```json
{
    "components": {
        "schemas": {
            "ticket": {
                "type": "object",
                "x-object-alias": "my.App.ticket",
                "properties": {
                    "id": {
                        "type": "integer",
                        "x-attribute-alias": "id"
                    },
                    "title": {
                        "type": "string",
                        "x-attribute-alias": "title"
                    },
                    "comments": {
                        "type": "array",
                        "readOnly": true,
                        "x-relation-alias": "ticket_comment",
                        "items": {
                            "$ref": "#/components/schemas/ticket_comment"
                        }
                    }
                }
            },
            "ticket_comment": {
                "type": "object",
                "x-object-alias": "my.App.ticket_comment",
                "properties": {
                    "comment": {
                        "type": "string",
                        "x-attribute-alias": "comment"
                    },
                    "created_on": {
                        "type": "string",
                        "format": "date-time",
                        "x-attribute-alias": "created_on"
                    }
                }
            }
        }
    }
}
```

Use the actual reverse relation alias from your metamodel (including a relation
modifier if required).

Use `x-attribute-alias` for attribute values, not nested collections. Its existing
array-to-list import behavior is unchanged. The two bindings cannot be combined
on one property.

The exporter builds a Core `nested_data` template from the item properties,
loads children for the returned parents, and emits only the requested child
fields as plain JSON objects. Parents without children receive `comments: []`.
Nested arrays may themselves contain nested arrays. Scalar fields retain their
existing datasheet normalization. Calculations cannot be used as the binding
of a nested collection.

Mark response-only arrays `readOnly: true` when sharing schemas with import
routes: `JsonApiToDataSheet` excludes read-only properties from input parsing
and automatic mappings.

## Reusing object properties with allOf

Use `allOf` to extend a reusable object schema without linking every base
property again. For example, if `ticket` contains the common ticket fields,
`ticket_details` can add only its comments collection:

```json
{
    "ticket_details": {
        "type": "object",
        "x-object-alias": "my.App.ticket",
        "allOf": [
            {"$ref": "#/components/schemas/ticket"},
            {
                "type": "object",
                "properties": {
                    "comments": {
                        "type": "array",
                        "readOnly": true,
                        "x-relation-alias": "ticket_comment",
                        "items": {"$ref": "#/components/schemas/ticket_comment"}
                    }
                }
            }
        ]
    }
}
```

Set the details step's `schema_name` to `ticket_details`; list steps can
continue using `ticket`. Imports and exports collect properties from all
branches, including nested `allOf` and referenced array item schemas. Required
fields are combined, and inherited bindings and `readOnly` settings are retained.
Keep `x-object-alias` explicit on the composed component so publication can
enhance its fields and generate examples.

Composition is additive, not an override mechanism. Repeated property names
must have identical definitions; conflicting definitions, types or object
bindings produce an explicit error. `oneOf` and `anyOf` do not select fields
for automatic mappings.

The original `allOf` constraints remain active during validation. Do not put
`additionalProperties: false` on a base schema that must accept fields added
by another branch: in OpenAPI 3.0, each branch validates independently.

## Writing nested collections

`JsonApiToDataSheet` imports `x-relation-alias` collections using Core's nested
datasheet replacement logic. Remove `readOnly: true` from collections intended
for writing. Each write binding must be a direct one-to-many relation; longer
paths and forward relations remain supported only for reading.

- Omit `comments` to leave existing comments unchanged.
- Send `"comments": []` to delete the ticket's comments.
- Send `"comments": [...]` to replace the collection. Existing children absent
  from the array are deleted; supplied children are created or updated.

Bind a child ID property to the child's UID attribute to identify existing
records. For example, add `"uid": {"type": "string", "x-attribute-alias": "UID"}`
to the comment schema if its UID attribute is named `UID`. Include the UID when
updating a child and omit it for a new child. Core supplies the parent foreign
key; it does not need to appear in the item schema.

Child attribute bindings, lookups, and nested collections are mapped recursively.
Read-only child fields are ignored. Scalar-array imports still produce delimited
attribute values. Collections must be arrays of objects, not `null`; use an
empty array to clear them. Parent and child writes share a transaction and
are rolled back together if persistence fails. With `skip_invalid_rows`, this
atomicity applies to each parent row and its children.

Appending a single child without replacing the collection should use a separate
route based on the child object.

See the [testing README](../../Tests/README.md#web-services-nested-data) for
the nested read and write checks.