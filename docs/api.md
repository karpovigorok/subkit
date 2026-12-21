# REST API

| Method | URL | Description |
|--------|-----|-------------|
| `POST` | `/api/subkit/checkout` | Create a Stripe Checkout session for the authenticated user (optional `company_id`, see [B2B usage](b2b.md)) |
| `GET`  | `/api/subkit/subscriptions/user` | List subscriptions for the authenticated user (optional `company_id`) |
| `POST` | `/api/subkit/subscriptions/{id}/cancel` | Cancel a subscription |
| `POST` | `/api/subkit/subscriptions/{id}/resume` | Resume a subscription |
| `GET`  | `/api/subkit/subscriptions/current` | The current subscription of a group (`?group=`, default `default`), its plan, a pending downgrade and the plans it can move to |
| `POST` | `/api/subkit/subscriptions/{id}/change-plan` | Change plan (`plan_code`): upgrade now, downgrade at period end |
| `GET`  | `/api/subkit/subscriptions/{id}/change-plan/preview` | What a change would charge now (`plan_code`); changes nothing |

Every endpoint acts for `$request->user()`. There is no `user_id` parameter, and unauthenticated requests get `401`, so you MUST add authentication middleware in `config/subkit.php`:

```php
'api' => [
    'middleware' => ['api', 'auth:sanctum'],
    'prefix'     => 'api/subkit',
],
```


## Plan changes

See [Changing plans](plan-changes.md) for the rules.

`GET subscriptions/current` returns `subscription`, `plan`, `pending_plan` (with `effective_at`), `requires_checkout` (true for a local demo subscription) and `upgrades` / `downgrades` (lists of `code`, `name`, `group`, `tier`, `price`, `interval`). Without a subscription it returns `subscription: null`. `subscriptions/user` still lists the whole history.

`POST subscriptions/{id}/change-plan` with `plan_code` answers:

```json
{"status": "changed", "direction": "upgrade", "plan_code": "pro", "effective_at": null}
```

`status` is `changed`, `scheduled` (a downgrade; `effective_at` is when it takes effect) or `unchanged`. A refused change (unknown plan, other group, no price, payment failed) answers `422` with `message`.

`GET subscriptions/{id}/change-plan/preview` answers `amount_due` (minor units), `currency`, `immediate` and `effective_at`.

`POST checkout` for a group where the billable already has a live paid subscription answers **`409`** with `message`, `subscription_id`, `plan_code` and `change_plan_url`; call that URL instead of subscribing again.

Both new endpoints are authorized with the `change_plan` ability, see [B2B usage](b2b.md#roles-the-ability-argument).
