# Credit/payment reconciliation: additional coverage and remediation plan

The latest plan is implemented in the requested checkout. It extends the earlier remediation with validated cancellation history, correct credit restoration, shared source-refund capacity, and amount-based credit redemption. The scoped branch is `fix/credit-payment-balance-integrity`; unrelated work on `remediation/mobile-signing-viewport` is preserved.

Gateway-success/database-failure recovery and replay of an identical completed refund request are excluded at David's request. All new refund scenarios use manual refunds with `gateway_refund=false`.

## Coverage contract

The client total must agree across three independently tested entry points:

1. `ClientService::getPaidToDate()` reads a total without changing accounting.
2. `ClientService::calculatePaidToDate()` repairs an intentionally wrong cached total, changes no documents/applications, and produces the same result when repeated.
3. `CheckData::clientPaidToDateQuery()` proposes the independently expected total, performs no writes, and does not select an already correct client.

Expected totals are explicit fixture outcomes. They are not obtained from the method under test. Fixtures are synthetic and transactional; HTTP, mail and queued side effects are faked or prevented. The scanner is restricted to the fixture client.

| Additional coverage | Cases |
| --- | ---: |
| 28 linked-credit lifecycle states, each through read/repair/scan | 84 |
| Partially/fully spent linked credits, keeping/deleting the consumption payment, through all three entry points | 12 |
| Ordinary cash refunds against the uncredited portion, with the credit active/deleted and source retained/deleted | 8 |
| Stored JPY/KWD amounts through read/repair/scan | 6 |
| Partial/full cash redemption of unused linked credit, including subsequent source deletion | 16 |
| Refusal to refund cash value already spent through linked credit | 5 |
| Sequential refunds across two source payments sharing one credit budget | 7 |
| Missing, malformed, foreign, inconsistent and duplicate archived evidence | 9 |
| Restore after partial credit usage, atomic rejection with no source cash, ordinary-credit refund discrimination, client isolation, and preservation of deleted relationships | 5 |
| Implementation controls: typed origin validation/legacy compatibility, permanent cash redemption through deletion/restoration, and archived-credit restoration | 11 |
| **Additional cases** | **163** |

Together with the original 27 cases, the class contains 190 cases. The lifecycle matrix includes both source-deletion orders, repeated source deletion, repeated credit deletion/restoration, restoration before/after source deletion, one/two/three sources, repeated invoice applications on a source, partial linked credits, fractional amounts, partly paid invoices and prior ordinary cash refunds.

This is coverage of the stated lifecycle contract, not a claim that every possible payment workflow has been tested. Xdebug and PCOV are unavailable, so no line/branch coverage percentage is claimed. The stored KWD fixtures deliberately isolate reconciliation from the separately known InvoiceSum creation-rounding behavior. Browser and true multi-connection concurrency coverage are not supplied by these tests.

## Reproduced accounting problems

### 1. Cancellation evidence disappears from reconciliation

Invoice 100 -> payment 100 -> linked credit 100 -> delete credit -> delete payment leaves the correct cached total at 0. Reconciliation computes -100 because payment deletion moved the zero-amount cancellation rows into `payment.meta.deleted_applications`, while the getter only reads `paymentables`. The repair operation can overwrite a correct total, and the scanner can recommend the wrong correction.

The same problem needs to be solved for split source payments, repeated applications, fractional amounts, partly spent credits and historical evidence. Adding one special case for a fully deleted single payment is insufficient.

Relevant code: [ClientService](../app/Services/Client/ClientService.php), [DeletePaymentV2](../app/Services/Payment/DeletePaymentV2.php), [CheckData](../app/Console/Commands/CheckData.php).

### 2. Credit restoration assumes the source cash can also be restored

Restoring a linked credit reinstates its available value. When a source payment has been deleted, its original cash receipt is not reinstated. The current restore method changes credit_balance but leaves paid_to_date unchanged.

For a credit of 100 with only 60 of its source cash still restorable, the restore delta is `60 - 100 = -40`. With no source cash remaining it is -100. A negative result here represents outstanding credit without its original receipt; suppressing the negative result would hide that liability.

Relevant code: [CreditService::restoreCredit](../app/Services/Credit/CreditService.php), [CreditRepository::restore](../app/Repositories/CreditRepository.php).

### 3. An ordinary source refund can consume the entire linked credit

Invoice 100 -> payment 100 -> linked credit 60 leaves 40 of uncredited cash. Refunding 10 or 40 of that cash must leave the credit of 60 intact. The reversed-invoice refund branch instead consumes the whole credit, skips the normal client paid-to-date adjustment, and can subtract the deleted credit's balance from client.credit_balance again.

The expected refund rule is to return uncredited cash first, then redeem only the necessary unused linked credit. Credit already spent on another invoice cannot also be returned as cash without reversing that application. Multiple source payments must share this budget; each source cannot independently claim the same uncredited cash or available credit.

Relevant code: [RefundPayment::adjustInvoices](../app/Services/Payment/RefundPayment.php), [refund capacity validation](../app/Http/ValidationRules/Payment/ValidRefundableRequest.php).

## Remediation sequence

### Step 1: establish one cancellation-history reader

Add a small domain helper for the existing credit/payment services to read current cancellation evidence and retained evidence from deleted payments. Keep the existing live relationship behavior; do not resurrect paymentable rows to make a sum work.

- Scope containing payments and referenced credits to the same client and company.
- Validate the containing payment ID, application identity, credit identity, monetary values and record shape before using archived data.
- Deduplicate an identical application identity across repeated evidence. Refuse conflicting duplicates rather than summing them.
- Distinguish positive credit applications, ordinary invoice refunds, deletion cancellations and permanent cash redemption of credit.
- Use decimal arithmetic and the client's currency precision.
- Load only the relevant client's evidence and avoid a database-wide scan or a new per-credit query loop.
- Refuse automatic repair when required historical evidence is absent or inconsistent. Preserve the existing cache and report the account for review.

### Step 2: preserve cancellation origin and reversal state

`payment.meta.credit_cancellations` records the credit ID, reason and reversal state by persisted application ID. The existing deletion archive retains the original monetary rows alongside this metadata. Repository migrations do not define a paymentables.settings column, so the implementation uses the existing payment metadata without adding a migration.

A deletion cancellation is relevant while that cancellation remains effective; restoring a credit reverses it. A genuine cash redemption permanently retires credit value and must survive restoration/deletion of the source payment. Do not decide that every zero-amount row has the same meaning, or reactivate an old cancellation just because the credit is deleted again.

Keep original monetary evidence intact and retain explicit reversal information alongside it. This is a focused extension of the existing evidence, not a replacement ledger or a broad gateway refactor.

### Step 3: correct restoration deltas atomically

Within the existing client/credit/payment transaction and lock order:

1. Reload the credit and identify both its available balance and the cancellation amounts being reversed. The cancellation history determines reinstated liability; the current available balance determines credit_balance.
2. Reverse cancellation adjustments only on eligible live source payments.
3. Record the reversal of archived cancellation evidence without restoring the deleted source payment.
4. Increase credit_balance by the available credit reinstated.
5. Change paid_to_date by `cash_restored - credit_reinstated`.
6. Retain the repository's existing no-op behavior for a credit that is already restored.

Restoring an archived credit does not repeat deletion accounting: archiving never removed its available balance. Both ordinary and linked archived credits have dedicated controls.

Maintain atomic rejection where an attempted credit deletion has no reconcilable refundable source capacity. Rejection must leave all client, credit, payment and application values unchanged.

### Step 4: correct reversed-invoice cash refunds

Replace the unconditional linked-credit exhaustion in `RefundPayment::adjustInvoices()` with an amount-based allocation:

1. Determine the shared remaining uncredited cash and unused linked-credit capacity under the existing locks.
2. Reject a refund that would also return value already spent through a credit application.
3. Apply the cash refund to uncredited cash first; keep the linked credit unchanged for that portion.
4. For any remaining valid amount, retire only that amount of unused credit and retain explicit redemption evidence.
5. Adjust the client's paid_to_date for the actual remaining accounting contribution. Keep the reversed invoice closed.
6. Never decrement client.credit_balance for a credit that is already deleted.
7. Use the same capacity calculation in request validation and the locked service path.

No gateway recovery or completed-request replay changes belong in this step.

### Step 5: make all reconciliation entry points consume the same evidence

Update `getPaidToDate()` and its credit-consistency check to include validated live/retained cancellation history and legitimate cash redemption of credit. A redeemed credit and a credit applied to another invoice must remain distinguishable.

Keep `calculatePaidToDate()` and CheckData on that shared definition. An ambiguous account must be reported without modifying its total. A correct account must not be recommended for repair. Recalculation must never alter document balances, resurrect deleted rows or rewrite the retained source amounts.

### Step 6: verify the completed remediation

- Run all 190 regression cases on the original checkout's MySQL connection, with early stopping disabled.
- Run the 32 established payment/credit compatibility tests again after application changes.
- Require zero assertion failures and unexpected exceptions; review failures by scenario family rather than treating a test count as proof of correctness.
- Review the diff against the repository's naming/scope rules and preserve unrelated branch work.
- Validate a fixture-client dry run of the repair selection before any historical repair. No bulk customer correction is authorized by this plan.
- Record any remaining browser/concurrency limits explicitly. Do not reintroduce the two scenarios excluded by David as merge gates for this task.

## Implemented validation

The current implementation passes **190 distinct regression cases, 2,264 assertions**, plus **32 established payment/credit cases, 331 assertions**, on the original checkout's MySQL `db-ninja-01` connection. There are no failures or errors in those results.

The full run covered 188 regression cases. A final 32-case restoration run repeated the affected restore paths and added the two archive controls after the archive/deletion distinction was corrected. The combined report contains 190 unique cases, replacing repeated case results rather than double-counting them. The compatibility run then passed all 32 cases.

Current reports under `/home/david/Downloads/credit-payment-resolution/validation/`:

- `mysql-latest-plan-combined-junit.xml`: 190 distinct regression results.
- `mysql-latest-plan-regressions-junit.xml`: full 188-case run.
- `mysql-latest-plan-restoration-junit.xml`: final 32-case restoration run.
- `mysql-latest-plan-compatibility-junit.xml`: established 32-case compatibility run.
- `latest-plan-implementation-results.json`: branch and validation summary.

Cancellation creation explicitly captures the auto-incrementing application ID before recording metadata. Complete legacy deletion archives remain readable; malformed, missing or conflicting required evidence causes a refusal to repair rather than a guessed total. Cash-redemption evidence remains distinct from reversible credit-deletion adjustments.

No bulk historical repair, browser execution or true concurrent-connection validation ran. The gateway-recovery and completed-request-replay scenarios remain outside this task as requested. Stored-amount currency tests do not establish that every document-creation rounding path is repaired.

## Before implementation: recorded failures

The final results are **179 distinct cases: 63 passed, 112 assertion failures, 4 reconciliation exceptions; 1,442 assertions**. The original 27 cases all pass. The four exceptions occur when valid cash-redemption sequences are rejected by the existing credit-consistency check; they are not database connectivity failures.

The main run executed 172 cases on MySQL in the requested checkout. The final seven sequential-refund cases were added afterwards and executed separately. No application code changed between these runs. Their combined report contains each case once; this is not a claim that one PHPUnit invocation ran all 179.

| Test group | Passed | Failed | Exceptions |
| --- | ---: | ---: | ---: |
| Original regression cases | 27 | 0 | 0 |
| Linked-credit lifecycle matrix | 26 | 58 | 0 |
| Used linked credits and source/consumption deletion | 6 | 6 | 0 |
| Cash refunds of uncredited value | 0 | 8 | 0 |
| JPY/KWD retained cancellation evidence | 0 | 6 | 0 |
| Cash redemption of unused linked credit | 0 | 12 | 4 |
| Refusal to refund already-spent credit | 0 | 5 | 0 |
| Sequential refunds sharing a credit budget | 0 | 7 | 0 |
| Restoration after partial credit usage | 0 | 1 | 0 |
| Archived evidence validation | 0 | 9 | 0 |
| Rejection, discrimination, isolation and retained-relationship controls | 4 | 0 | 0 |

Reports are under `/home/david/Downloads/credit-payment-resolution/validation/`:

- `expanded-lifecycle-results.json`: exact counts, scope and per-method outcomes.
- `mysql-expanded-lifecycle-combined-junit.xml`: all 179 distinct results.
- `mysql-expanded-lifecycle-junit.xml` and `mysql-sequential-redemption-junit.xml`: original run reports.
- `lifecycle-coverage.csv`: every named case and its outcome.

The runs used the checkout's cached MySQL `db-ninja-01` connection. Early stopping was disabled in a temporary PHPUnit configuration without changing the repository configuration. Reproduce the complete current class with:

```bash
cd ~/Development/invoiceninja
./vendor/bin/phpunit --filter CreditPaymentBalanceRegressionTest \
  -c /home/david/Downloads/credit-payment-resolution/validation/phpunit-mysql-full.xml \
  --do-not-cache-result tests/Feature/Payments/CreditPaymentBalanceRegressionTest.php
```

These failing reports record the pre-remediation baseline. They are superseded by the implemented validation above. No bulk customer repair or live gateway refund ran.
