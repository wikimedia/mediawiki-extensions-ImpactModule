# Batch outgoing HTTP at a shared transport, not inside each API client

## Status

Accepted (2026-10-01)

## Context and Problem Statement

[Rule 1 of 0001](0001-rules-for-accepting-metrics.md) requires every metric to be computable on a
cold cache inside a web request, and all metrics together to stay within roughly a second. Metrics
reach their data through external APIs, and every such request is a network round trip that counts
against that budget.

The first implementation spent that budget badly.
[`MetricComputer`](../../src/Metrics/MetricComputer.php) computed each metric to completion before
starting the next, so every AQS-backed metric waited for the previous one's request to return.
`AqsClient::AQS_TIMEOUT` is five seconds, so the worst case grew with the number of metrics rather
than staying at the cost of the slowest one.
[T434881](https://phabricator.wikimedia.org/T434881) records the problem.

That was fixed by giving [`AqsClient`](../../src/Aqs/AqsClient.php) a collect-then-flush mode.
`startCollecting()` makes an endpoint access register its URL and return the value an HTTP 404
produces, so a caller runs to completion without doing any I/O; `flushCollected()` then fetches
everything registered through `MultiHttpClient::runMulti()` and memoizes the results. Metrics
declare what they need by implementing
[`IPrefetchingMetric`](../../src/Metrics/Metric/IPrefetchingMetric.php), and `MetricComputer` runs
that declaration pass before computing anything. A render with two AQS-backed metrics now costs
roughly the slower of the two requests instead of their sum.

Rule 3 of 0001 expects more than one external API, naming both AQS and the [Data
Gateway](https://wikitech.wikimedia.org/wiki/Data_Gateway). Adding a second typed client is
therefore a question of when, not whether, and the current arrangement does not extend to it. The
batching lives inside `AqsClient`, which also implements
[`IPrefetcher`](../../src/Prefetch/IPrefetcher.php). A second client implementing the same interface
would give `MetricComputer` two things to flush, each performing its own `runMulti()`. Requests
would run in parallel within a backend and sequentially across backends, so two clients with a
five-second timeout each would restore a ten-second worst case. The problem T434881 describes would
come back one level up.

A second cost is duplication. The parts of collect-then-flush that are easy to get wrong -
memoizing failures so a failed request is not quietly retried one at a time afterwards, skipping
requests that are already memoized, collapsing duplicate declarations into one request - would be
written again, and independently, in every client.

## Decision Outcome

Batching moves out of the typed clients and into a single shared transport service, which is the
only implementation of `IPrefetcher`. Typed clients such as `AqsClient` sit on top of it and keep
what is theirs: base URLs, path construction, response parsing and their own error types. A single
declaration pass therefore produces a single batch covering every backend.

1. **One collect pass, one flush, one batch**: `MetricComputer` knows about one prefetcher
   regardless of how many backends exist, and everything declared in a pass goes out together
   rather than being grouped by which client asked for it (see _Notes_ on how that interacts with
   timeouts).
2. **The shared transport never throws domain errors**: it memoizes a transport-level failure value
   and hands it back to whichever client asked. `AqsClient` converts that to `AqsError`; another
   client converts it to whatever suits it. This keeps failure memoization written once, and keeps
   a failure attached to the individual request that caused it, so rule 5 of 0001 continues to
   hold: one failing endpoint degrades one metric, not the page.
3. **Clients keep URL construction and response parsing**: the transport deals in requests and
   responses and has no knowledge of endpoints, which is what lets it serve unrelated backends.
4. **A request made while collecting returns "no data", and callers must not treat that as an
   error**: a collecting pass exists to discover what is wanted, and its results are discarded. A
   client whose no-data value is not `null` must map it, and must not throw. `AqsClient` satisfies
   this already, because an HTTP 404 from AQS means the same thing.
5. **Cache keys are derived from the whole request**, not from the URL alone, so that clients
   needing headers or request bodies can share the transport without colliding.

### Alternatives considered

* **Keep batching in each client and merge at flush time.** A coordinator would collect pending
  request maps from every client, issue one `runMulti()`, and hand responses back. This also yields
  a single batch, and lets each client keep its own caching policy. It was not chosen because every
  client still reimplements the memo and the failure handling, which is the part worth writing
  once. It remains the fallback if two backends turn out to need genuinely different caching
  semantics.
* **A transparent decorator over `HttpRequestFactory`.** Clients would keep calling
  `create()->execute()` and the decorator would defer during a collecting pass. This does not work:
  `MWHttpRequest::execute()` returns a `StatusValue` synchronously and callers read it immediately,
  so deferring means either returning a value to be backfilled later or returning something that is
  not an `MWHttpRequest`. Recorded here so it is not rediscovered.

## Notes

* `MultiHttpClient::runMulti()` takes `reqTimeout` in its options rather than per request, so one
  batch means one timeout. A batch therefore takes the longest budget any of its requests asked
  for. Grouping by budget instead was considered and rejected: `runMulti()` does not return until
  every request in a batch has finished, so the caller waits for the slowest request whichever
  budget the batch carries, and running a batch per budget would make it wait for them in turn -
  strictly worse. The cost of taking the longest is that a request can outlive the budget it asked
  for; curl could enforce one per request, since `CURLOPT_TIMEOUT_MS` is set per handle, but
  `MultiHttpClient` reads it from the batch options rather than from the request, so that is not
  something a caller can ask for today.
* A single collector makes it possible to flush more than once, for a request whose URL depends on
  an earlier response. Nothing needs that today, and nothing should be built for it yet, but the
  shared transport does not foreclose it whereas per-client batching does.
* The declaration pass consults the per-metric `WANObjectCache` before asking anything to declare,
  and leaves out metrics whose result is already there; without that, a warm render would fetch data
  only for `MetricComputer` to serve the cached value and never look at it. That is a property of
  the declaration pass rather than of this decision, and moving the batching neither fixes nor
  worsens it.
* Concentrating every outgoing request in one place also gives T434881 somewhere to measure from.
  How much of the budget goes to how many requests, against which backend, is currently unknown:
  [T434234](https://phabricator.wikimedia.org/T434234) was closed as invalid in favour of tracking
  the time rather than measuring it in advance, and that tracking does not exist yet.
