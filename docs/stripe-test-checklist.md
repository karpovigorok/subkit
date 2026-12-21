# Stripe test-mode checklist: plan changes

A manual run against Stripe **test mode** for what the automated tests cannot prove (they mock Stripe). Use a workbench or staging app, never live keys. Mark each line when done and write down what you saw where the expectation says "record".

## Setup

1. In Stripe (test mode) use the product **Pincluster Dev** with its three monthly prices: **Starter** $19 (`price_1UoOFlDoB5T4DzjMov1nUPpa`), **Pro Plan** $49 (`price_1UoOGkDoB5T4DzjMUMnMfqrZ`), **Business** $149 (`price_1UoOHMDoB5T4DzjM8wQ1RFIv`). None has a trial; for scenario 13 add a trial on the plan in SubKit (`trial_days`) or create a fourth price.
2. In the admin create the plans with the same `group` (default) and `tier` 1 / 2 / 3, and put each Price id in **Provider Prices**. Business also lets you try a two-step jump (Starter → Business) and a downgrade across two tiers.
3. Forward webhooks: `stripe listen --forward-to http://localhost:<port>/stripe/webhook`. Put the printed `whsec_…` into `STRIPE_WEBHOOK_SECRET`.
4. For anything that depends on time (scenario 8) create the customer on a **Test Clock**: `stripe test_helpers test_clocks create --frozen-time <unix>`, then create the customer with that clock and advance it from the Dashboard or `stripe test_helpers test_clocks advance`.
5. Cards: `4242 4242 4242 4242` succeeds; `4000 0000 0000 0341` attaches but the charge is declined; `4000 0025 0000 3155` needs 3-D Secure.

After every scenario look at: the `subscriptions` row, `subkit_scheduled_plan_changes`, the `stripe listen` log, and the subscription (and its schedule) in the Dashboard.

## Scenarios

| # | Do | Expect | Done |
|---|----|--------|------|
| 1 | Checkout Starter with `4242` | Row with `type = default`; `pm_type` / `pm_last_four` filled. **Record whether `default_payment_method` arrives in `customer.subscription.created` or only in a later `updated`.** | [x] 2026-12-21 |
| 2 | `GET api/subkit/subscriptions/{id}/change-plan/preview?plan_code=pro` | `amount_due` equals the upcoming invoice in Stripe; the proration lines are recognised (`proration` or `parent.subscription_item_details.proration`) | [x] 2026-12-21 |
| 3 | Upgrade Starter → Pro | Invoice created at once, price swapped, `SubscriptionPlanChanged` (`from` starter, `to` pro, `upgrade`), limits of Pro | [x] 2026-12-21 |
| 4 | Upgrade with the `…0341` card as default | Stripe subscription unchanged (`error_if_incomplete`), user sees an error, no half state in the DB | [ ] postponed |
| 5 | Upgrade with the 3DS card | Error message; Stripe subscription unchanged and not stuck in `incomplete` (SCA is not supported yet) | [ ] postponed |
| 6 | Downgrade Pro → Starter | A schedule with two phases exists in Stripe; row in `subkit_scheduled_plan_changes`; widget says "Changes to Starter on …"; subscription still Pro | [x] 2026-12-21 |
| 7 | "Keep current plan" | Schedule released, row deleted, `subscription_schedule.released` / `canceled` handled | [x] 2026-12-21 |
| 8 | Downgrade, then advance the Test Clock past the period end | Price is Starter, `SubscriptionPlanChanged` (`downgrade`), row deleted, schedule completed, **no refund and no proration lines**, next invoice at the Starter price | [x] 2026-12-21 |
| 9 | Downgrade, then upgrade | Schedule released first, upgrade succeeds, pending row deleted | [x] 2026-12-21 |
| 10 | Cancel at period end, then change plan | Cancellation lifted and plan changed | [x] 2026-12-21 |
| 11 | Open two checkouts of the same group, pay both | The older subscription is cancelled at once without a refund; one live subscription; one `SubscriptionPlanChanged` with `subkit_replaced_by` | [ ] postponed |
| 12 | Checkout while already subscribed in the group | Form: back with an error. API: `409` with `change_plan_url` | [ ] postponed |
| 13 | Upgrade inside a trial (Pro Trial) | No invoice | [ ] postponed |
| 14 | Demo ($0) plan, then pay | The demo subscription ends | [ ] postponed |
| 15 | `stripe events resend <id>` for a `customer.subscription.updated` | Replay is harmless: no duplicate events, no errors | [ ] postponed |

## Record for each failing line

- What you did, what you expected, what happened.
- The webhook payload (`previous_attributes.items` for 3, 6 and 8; the whole `subscription_schedule.*` event for 6 and 7).
- The Stripe error from `storage/logs/laravel.log`, if any.

Parts most likely to need a fix: the phase structure in `StripeSchedules::scheduleChange`, the proration lines in `previewPlanChange`, and the `previous_attributes` shape read by `WebhookEventDispatcher`.
