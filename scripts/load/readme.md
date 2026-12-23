# Load and endurance tests

Run these before a release. They use a real Dapr without Docker, take from seconds to a few minutes each, and are not part of
the checks of a pull request. They need `ext-pcntl` and `ext-posix`, and a folder with the binaries `daprd`, `placement`,
`scheduler` (from the [releases of Dapr](https://github.com/dapr/dapr/releases)) and `redis-server`.

```bash
export DAPR_BIN=~/dapr-bin LOAD_DIR=/tmp/dapr-php-load   # LOAD_DIR is emptied by `start` and holds all logs
scripts/load/stack.sh start
php scripts/load/run.php topic n=20000
scripts/load/stack.sh stop
```

`run.php` starts the worker, creates the load, and compares the counters that every handler keeps in Redis with what was asked
for. It ends with exit code 1 if anything was lost or doubled without a reason. `worker-<kind>.log` shows the memory of the
worker: it must level off.

| Before a release | What must hold |
| --- | --- |
| `topic n=20000`, `actor n=20000 callers=64 c=64`, `workflow n=2000 callers=64 c=16`, `configuration n=20000` | Memory levels off, nothing is lost |
| `idle seconds=300 method=topic` (or `actor`, `workflow`, `configuration`) | Memory and CPU of a quiet stream |
| `handler n=50000`, `group n=4000` | Memory of one process that serves callbacks, and of `Concurrent::all()` |
| `topic n=10000 work=state kill=daprd,redis,worker`, the same for `actor` and `workflow` | Every event handled, no confirmed actor write lost, every workflow completed with the right result |
| `topic n=10000 work=0.05 kill=worker signal=TERM every=5` | Nothing is doubled: a stopped worker finishes and confirms its events |
| `topic n=20 size=5000000`, `workflow n=1 c=8 method=Blobs steps=3 size=3000000` | Messages of several MB |
| `workflow n=1 c=32 method=FanOut steps=2000`, `workflow n=1 steps=2500 seconds=900` | Many activities, and a history of 10,000 events |

Options: `n` units, `c` concurrency of the worker, `callers` of the driver, `work` of a handler (`none`, `state` for a call to
the sidecar, seconds to wait, or `block:` and seconds to block), `kill` a list of victims in turn, `every` so many seconds,
`signal` for the worker, `web` for the number of PHP workers to dispatch to over HTTP (another victim for `kill`), and `stall`, the seconds without progress after which a test gives up.
