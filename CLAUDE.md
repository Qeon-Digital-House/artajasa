# CLAUDE.md — rrq/artajasa

Laravel package for the ArtaJasa New Gate bersamaPayment API, used by
`rrq-topup` for PLN and BPJS bills. Usage and config: `README.md`. The full
integration design (flow, recovery, sandbox results, open questions for AJ)
lives in `rrq-topup/docs/artajasa.md`.

## Layout

```
src/
  Client.php                 signed HTTP client, transId (STAN/RRN in Redis), one envelope per call
  ArtaJasaServiceProvider.php  config merge/publish, Client singleton
  ResponseCode.php           verdict: success / failed / suspect
  TermId.php                 buyer mobile number → transId.termId
  Events/RequestCompleted.php fired after every call (no headers)
  Billers/                   Biller + PlnPostpaid, PlnNonTaglis, PlnPrepaid, BpjsKesehatan; Billers::fromProviderCode()
config/artajasa.php
tests/                       PHPUnit + Testbench; FakeRedis for the counters
```

## Rules

- **Protocol only.** No database, no orders, no queues, no app classes. What
  the host does with a verdict is the host's business.
- **Sign the exact bytes sent.** The body is JSON-encoded once and that string
  is both signed and sent (`withBody`). Never let the HTTP client re-encode.
- **A payment that got no clear answer is a suspect, never a failure.** Only a
  code that definitely refuses may fail a payment (`ResponseCode`).
- **The client never throws** to its caller; it returns the envelope.
- **No secrets** in code, tests or docs. Tests use made-up keys.
- **Headers stay out of events and logs**: a signature can be replayed with its
  timestamp.
- billInfo is read by spec field name first (`Biller::value()`); add the
  spec's names to `fieldNames()` for a new biller.
- Release with a **tag** (`vX.Y.Z`); the host requires `^1.0`, not `dev-main`.

## Tests

```bash
docker compose run --rm php vendor/bin/phpunit
```
