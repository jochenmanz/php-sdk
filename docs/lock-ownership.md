# Symfony lock ownership

`DaprLockStore` assigns a cryptographically random ownership token to each Symfony
`Key`, stored in its state and reused for acquisition retries, refresh and release.
The optional constructor `owner` argument (including factory configuration) remains
accepted, but now prefixes that token instead of identifying the owner by itself.
The default prefix is `dapr`; hostname-based ownership is no longer used.

Independent Keys cannot intentionally share ownership through a configured owner.
Keep the acquired Key to refresh or release its lock. Delete and refresh before a
successful acquisition throw the corresponding releasing/acquiring exception without
calling Dapr. Failed acquisition does not grant ownership. Existing conflict, unlock
status and lifetime behavior is preserved. Refresh still uses Dapr's try-lock API;
its renewal behavior depends on the configured lock component.

See the [Dapr lock API](https://docs.dapr.io/reference/api/distributed_lock_api/).
