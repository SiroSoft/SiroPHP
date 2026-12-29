---
title: Benchmark
description: SiroPHP Benchmark reference
sidebar_position: 2
sidebar_label: Benchmark
---

# Performance Benchmarks

**Measured HTTP throughput: 81.2 req/s, #4 of 6 PHP frameworks** in the
December 2026 small-hosting benchmark (1 CPU, feature workload: CRUD/auth).
Vendor footprint in that run: **1 package, 6.1 MiB**; peak RSS 126.1 MiB
(second-lowest of the six). We do not claim top 3 — Slim, Symfony and
API Platform measured faster in this run; SiroPHP measured ahead of
Yii 3 and Laravel.

> Earlier revisions of this page quoted an averaged in-process ops/sec
> headline. That was not HTTP throughput and has been removed so this
> page matches the measured benchmark below and the project README.

---

## Measured comparison (small hosting, December 2026)

Same host, 1 CPU per stack, mixed workload (CRUD/auth), `php -S` server.
Full method and raw logs:
[siro-core/BENCHMARK.md](https://github.com/SiroSoft/siro-core/blob/main/BENCHMARK.md).

| Framework | req/s | Notes |
|---|---:|---|
| Slim 4 | 92.0 | minimal micro-framework |
| Symfony 7 (API mode) | 84.9 | |
| API Platform 4 | 84.4 | without ApiResource/Doctrine in this run |
| **SiroPHP** | **81.2** | **2nd-lowest RAM (126.1 MiB RSS); vendor = 1 package, 6.1 MiB — only Slim is lighter** |
| Yii 3 | 74.0 | |
| Laravel 12 | 58.4 | |

Caveats, because you should not trust a benchmark without them: `php -S`
server, host not perfectly quiet, one machine. Treat absolutes as
same-session comparisons, not production capacity. Reproduce it with the
harness in siro-core and tell us where we are wrong.

---

## In-process microbenchmarks (not HTTP throughput)

These measure individual operations inside one PHP process. They are
useful for spotting regressions in hot paths; they are **not** request
throughput and must not be averaged into an "ops/sec" headline.

```bash
# Run from project root
php siro benchmark
```

Or from siro-core:

```bash
php benchmark.php --quick
php benchmark.php --json
```

### Latest results (PHP 8.2.30, Linux, OPcache)

| Benchmark | Avg (ms) | Ops/sec |
|-----------|:--------:|:-------:|
| Container::make | **0.0009** | **1,076,416** |
| Response::success() | **0.0005** | **2,214,612** |
| Route dispatch (static) | **0.0042** | **239,234** |
| Route dispatch (1000 routes) | **0.0023** | O(1) |
| Middleware 5-layer | **0.0083** | **120,481** |
| Validation 5 rules | **0.0070** | **142,857** |
| Cold boot (Linux, OPcache) | **~1ms** | — |
| Cold boot (Linux, no OPcache) | **~3ms** | — |
| Cold boot (Windows, no OPcache) | **~8ms** | — |

### Routing performance

| Benchmark | Avg (ms) | Ops/sec |
|-----------|:--------:|:-------:|
| Dynamic route matching (depth-grouped) | **0.0668** | **14,971** |
| RouteMatcher depth-grouped dispatch | **0.0032** | **312,500** |

> Dynamic route matching: **14,971 ops/sec** — 17x improvement over v0.29.
> RouteMatcher uses depth-grouped matching for O(1) route lookup per depth level.

---

## Notes

- Runtime dependencies: **1** (`sirosoft/core`), per the measured vendor
  footprint above — not zero.
- With real business logic (DB queries, validation, auth), framework
  overhead is only part of request time and gaps between frameworks narrow.
