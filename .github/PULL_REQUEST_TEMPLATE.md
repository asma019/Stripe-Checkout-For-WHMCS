# Summary

<!-- What this changes, and why. One or two sentences is plenty. -->

Closes #

## Type of change

- [ ] Bug fix
- [ ] New feature or option
- [ ] Security fix
- [ ] Documentation
- [ ] Refactor with no behaviour change

## Does this touch the payment path?

- [ ] No, it cannot affect what a customer is charged or when an invoice is credited
- [ ] Yes, and I explain the reasoning below

<!--
If yes, say how these still hold:
  - a payment is credited only when a signed Stripe event matches a Checkout
    Session this module created, for the amount and currency it recorded
  - crediting stays single-shot under duplicate, out-of-order and concurrent
    delivery from the return page, the webhook and the reconciler
  - the charged amount still comes from the current WHMCS invoice balance,
    never from client input
  - sandbox and live events still cannot cross
-->

## How it was tested

<!--
Be specific. For anything on the payment path, a sandbox payment is the
minimum. Say which methods and currencies you tried.
-->

- [ ] `php -l` passes on every changed file
- [ ] Sandbox payment, same currency
- [ ] Sandbox payment, converted currency
- [ ] Duplicate or replayed webhook
- [ ] Refund, full or partial
- [ ] Health check shows no new failures
- [ ] Not applicable, and I say why below

## Checklist

- [ ] No Stripe keys, webhook secrets, customer data or site URLs in the diff, including in comments and examples
- [ ] New settings are validated and clamped in `Config`, with safe defaults
- [ ] New customer-facing text is generic, with the detail going to the logs
- [ ] New log entries carry no secrets, and go through `Logger::event`
- [ ] Schema changes are additive and handled by `PaymentStore::ensureSchema`
- [ ] `CHANGELOG.md` updated
- [ ] README updated if behaviour or options changed
