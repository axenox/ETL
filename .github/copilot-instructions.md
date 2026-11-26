# AI instructions for the ETL and DataFlow extension for the ExFace no-code platform

This package contains the `axenox.ETL` app, which adds a background processing via step-based DataFlows to the ExFace
no-code platoform (also called Power UI in its enterprise version). While initially designed for ETL processes,
DataFlows have evolved into a general-purpose background processing framework, which is used in different situations:

- Scheduled processes for ETL or heavy calculations
- Web services, that trigger DataFlows to process their HTTP requests
- File uploads, that trigger DataFlows to import data from the uploaded files

This package does not aim to be as powerful as full-featured ETL tools like Microsoft SSRS or Talend - instead it
focuses on good integration with the ExFace platform, similar configuration and being very easy to use for a typical
app designer. It chooses simple configuration for most typical cases over performance and advanced features.

## The platform

The platform core is available in `vendor/exface/core`. All [core instructions](../../../exface/core/.github/copilot-instructions.md) apply to this package as well!

Always follow our [PHP](../../../exface/Core/Docs/developer_docs/code_conventions/PHP/Conventions.md) guidelines when writing code.

## Documentation

Documentation for this app is available in the `Docs` folder. This documentation is primarily for app designers. All 
developer-oriented docs need to be placed in `Docs/Development`. Keep it up to date. Always follow the 
[core documentation instructions](../../../exface/core/.github/instructions/documentation.instructions.md).