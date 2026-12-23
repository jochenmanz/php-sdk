# Secrets

[index.php](index.php) reads two secrets from the store `vault`. Here the store is the file [secrets.json](secrets.json); in
production it is, for example, HashiCorp Vault or Kubernetes, and the code stays the same.

```bash
dapr run --app-id secrets --resources-path examples/secrets/components -- php examples/secrets/index.php
```

A nested value in the file has the name `database:password`. See [Secrets](../../docs/building-blocks.md#secrets).
