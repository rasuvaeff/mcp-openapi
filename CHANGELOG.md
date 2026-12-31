# Changelog

## 0.2.1 — 2026-12-31

- **Changed:** requires `rasuvaeff/openapi-contract` ^1.0. The bridge and its API
  are unchanged.
- **Fixed:** a document with an `x-*` field inside `responses` whose value is not
  an object is accepted; the field was read as a response and refused.

## 0.2.0 — 2026-12-28

- **Added:** `rasuvaeff/openapi-contract` ^0.21: an OpenAPI 3.2 document that
  declares streams (`itemSchema`) or multipart bodies read by position is accepted (#12).
- **Changed:** an allow-listed operation whose required request body has no
  `application/json` (a form, multipart, a stream) is refused with
  `InvalidSpecException` when the server is built. It was registered without a
  `body` argument before, and every call was sent without the body.
- **Fixed:** a response of `application/jsonl`, `application/x-ndjson`,
  `application/ndjson`, `application/json-seq`, `*+json-seq` or `text/event-stream`
  is always text. A stream of one JSON line was decoded before, so the type of the
  result depended on the number of items.

## 0.1.4 — 2026-12-27

- **Added:** OpenAPI 3.2 documents, on `rasuvaeff/openapi-contract` ^0.20. The
  `query` operation of a path and those under `additionalOperations` can be
  allow-listed; an operation with an `in: querystring` parameter is refused with
  `InvalidSpecException`. `safeMethodsOnly` still allows `GET` only.

## 0.1.3 — 2026-11-25

- **Added:** `OpenApiConfiguratorResolver`: the interpretation of the `openapi` params,
  moved here from `rasuvaeff/yii3-mcp` (#5).

## 0.1.2 — 2026-11-24

- **Fixed:** a dry run works on the stateless era for an operation with an output
  schema: the preview is text content on every revision. The SDK took it as
  `structuredContent` there and refused it (#3).

## 0.1.1 — 2026-11-24

- **Fixed:** a float path or query argument keeps every digit; it followed the
  `precision` ini before, so `-1.5636843559396638` was sent as `-1.5636843559397`
  (#1). A non-finite float is an invalid argument.

## 0.1.0 — 2026-11-23

- Initial package: the OpenAPI bridge extracted from `rasuvaeff/yii3-mcp`,
  under `Rasuvaeff\Mcp\OpenApi`.
- **Changed:** documents are compiled by `rasuvaeff/openapi-contract`. Differences
  from the 5.x bridge, for the selected operations only:
  - recursive schemas are bridged (5.x refused the whole document);
  - a keyword beside a `$ref` that the target also declares is combined through
    `allOf` instead of replacing the target's;
  - a response schema too large to inline is not advertised as `outputSchema`;
  - a broken operation that is not selected no longer refuses the document;
  - refused now: a document that is not OpenAPI 3.0/3.1 (including a missing
    `openapi`), an external `$ref`, a path parameter that is not `required: true` or
    not in the path template, a malformed parameter (5.x skipped it), an invalid
    schema in any request or response of the operation;
  - header parameters named `Accept`, `Authorization` and `Content-Type` are ignored,
    as OpenAPI prescribes (5.x refused the operation);
  - in OpenAPI 3.0 the request body of GET, HEAD and DELETE is ignored.
- **Added:** agent skill `rasuvaeff-mcp-openapi` in `resources/skills`.
