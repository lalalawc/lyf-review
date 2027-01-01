# Live acceptance checklist (GPT 44c7219 #8/#10) -- NOT yet run

verify.sh / unit tests do NOT prove these. Run on VM + real checkout,
record date/order ids/results in README before claiming pass.

## Stock concurrency (VM, staging or low-stock SKU, restore after)
- [ ] Set one group shared stock = 1 (all 3 languages).
- [ ] Two browsers/sessions (KO + JA) add last item, checkout both:
      exactly one reserves/orders, other gets out-of-stock, stock >= 0.
- [ ] Two unpaid orders hold reservations independently (token rotate).
- [ ] Pay one -> stock deducts once in all languages; cancel/refund/
      fail the other -> reservation released, stock restored.
- [ ] Kill DB write mid-bind (or revoke UPDATE briefly in staging):
      compensation protected=true in log, sweep does not clear,
      retry binds; if protected=NO, alert -- do not sell through it.

## PayPal real transaction (small real order, refund after)
- [ ] Create + capture: charged USD == PayPal capture amount/currency/
      capture id (meta _lyf_paypal_charged_* verified_capture).
- [ ] Refund: stock + charged/refund records reconcile in PayPal.
- [ ] Express KR without PCCC blocked before PayPal order creation;
      with PCCC passes; non-KR passes without PCCC.

## Shopify PCCC (after Function deploy + activation, blockOnFailure)
- [ ] Forged cart attributes (ship_country/PCCC_provided) + KR address
      + empty native PCCC field -> blocked at completion.
- [ ] Direct /checkout, PayPal Express, Shop Pay: KR no/invalid PCCC
      blocked, valid PCCC passes, non-KR passes.
- [ ] Error message renders under PCCC field (target singular form).
- [ ] Order details shows native PCCC; staff/API scope review done.

## Production parity
- [ ] bash wp-scripts/prod-hash-compare.sh on VM: PASS.
- [ ] Snippet #9 DB export diff vs repo json: identical + active.
- [ ] CI workflow enabled in GitHub UI, first run green (incl.
      Function logic test); Shopify CLI Function build succeeds.
