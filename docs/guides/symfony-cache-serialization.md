# Symfony cache serialization

`DaprCachePool` writes a version 1 envelope (`codec`, base64 PHP serialized
`value`, `expiration`, and HMAC `signature`). Existing JSON payloads without
`codec` remain readable with their original JSON types; lost object state cannot
be recovered. New writes migrate entries individually. Unknown versions and
invalid payloads are misses. Expiration and Dapr TTL metadata remain in use.

The optional fourth constructor argument, `serializationKey`, enables trusted
object restoration. Supply a high entropy secret shared only by trusted cache
writers and readers, separate from the state store. Signatures bind the value,
expiration, store, prefix and cache key. Changing the secret invalidates entries.
Objects may execute serialization hooks: only trusted application values should
be saved. Do not share the secret with untrusted state writers. The existing
three argument constructor and bundle configuration remain compatible; configure
the fourth argument in a custom service definition when object caching is needed.

Without a secret, PHP object tokens are rejected before unserialization and
object saves return false. Scalars, null, binary strings and arrays are supported.
The conservative object-token check can also reject strings containing PHP object
serialization syntax. This safe default deliberately limits the PSR-6 value
contract; configure a secret for object support. Closures and other values PHP
cannot serialize are unsupported. Missing classes, corrupt data, and values
nested beyond 128 levels are misses. Legacy JSON data never invokes PHP
unserialization.

# Supported value graphs

Save rejects user-defined `__serialize`, `__sleep`, and `Serializable` hooks without invoking them: hooks can manufacture resources or nesting that property inspection cannot validate. Ordinary trusted objects, including private properties, remain supported. Graph inspection visits each object once and rejects graphs exceeding 10,000 inspected values or 128 levels of nesting. Recursive arrays are rejected by these limits. Rejected saves return false without persistence.
