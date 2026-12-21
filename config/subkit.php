<?php

use SubKit\Providers\Stripe\StripeProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    |
    | Display currency for the pricing table. Prices are stored in cents.
    | Example: code=USD, symbol=$  →  999 cents = "$9.99"
    |
    */

    'currency' => [
        'code' => env('EASY_SUB_CURRENCY_CODE', 'USD'),
        'symbol' => env('EASY_SUB_CURRENCY_SYMBOL', '$'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment Providers
    |--------------------------------------------------------------------------
    |
    | Map provider names to their adapter classes.
    | Each adapter MUST implement PaymentProviderContract.
    |
    */

    'providers' => [
        'stripe' => StripeProvider::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Web Middleware (pricing table checkout redirect)
    |--------------------------------------------------------------------------
    */

    'web' => [
        'middleware' => ['web'],
    ],

    /*
    |--------------------------------------------------------------------------
    | API Configuration
    |--------------------------------------------------------------------------
    |
    | Middleware applied to the package REST API routes.
    | Add 'auth:sanctum' or your own guard to protect these endpoints.
    |
    */

    'api' => [
        'middleware' => ['api'],
        'prefix' => 'api/subkit',
    ],

    /*
    |--------------------------------------------------------------------------
    | Billable Model
    |--------------------------------------------------------------------------
    |
    | The Eloquent model class that uses Cashier's Billable trait and
    | SubKit's HasCapabilities trait. When set, the package automatically
    | flushes the capabilities cache when a Stripe subscription webhook
    | is received (customer.subscription.created/updated/deleted).
    |
    | Example: App\Models\User::class
    |          App\Models\Team::class
    |
    */

    'billable_model' => null,

    /*
    |--------------------------------------------------------------------------
    | Free Limits (fail-closed capabilities)
    |--------------------------------------------------------------------------
    |
    | Limits returned by getCapabilities() for a billable with no usable
    | subscription (none active / trialing / past_due, or its plan is unknown).
    | Example: ['max_locations' => 1, 'can_export' => false]. Left empty, the
    | result is `['limits' => []]`, which a host may treat as "no limits".
    |
    */

    'free_limits' => [],

    /*
    |--------------------------------------------------------------------------
    | End Local Plans On Paid Subscription
    |--------------------------------------------------------------------------
    |
    | A local plan ($0, no Stripe price, e.g. a demo) is a stand-in until the
    | billable pays. When a real subscription is created, the local one is
    | ended so the billable never holds two active plans. Set to false to keep
    | both (capabilities still prefer the real subscription).
    |
    */

    'end_local_plans_on_paid' => true,

    /*
    |--------------------------------------------------------------------------
    | End Superseded Paid Subscriptions
    |--------------------------------------------------------------------------
    |
    | A safety net for "one live subscription per plan group". When a new real
    | subscription is created and the billable already has another live paid
    | one in the same group (two open checkouts, an old checkout link), the
    | older one is cancelled at the provider immediately, with no refund.
    | Switching plans on purpose goes through SubKit::changePlan() instead.
    | A subscription already set to cancel at period end is left alone.
    |
    */

    'end_superseded_paid_subscriptions' => true,

    /*
    |--------------------------------------------------------------------------
    | Sync Payment Method From Subscription
    |--------------------------------------------------------------------------
    |
    | Stripe Checkout stores the card on the subscription (default_payment_method),
    | not on the customer, so Cashier's pm_type / pm_last_four stay empty after the
    | first payment. When enabled, the card is copied from the subscription when it
    | is created or activated. Needs the billable to have Cashier's pm_* columns.
    |
    */

    'sync_payment_method_from_subscription' => true,

    /*
    |--------------------------------------------------------------------------
    | Billable Search Column
    |--------------------------------------------------------------------------
    |
    | The column used to search for subscribers when assigning private plans
    | in the Filament admin panel. Defaults to 'email' (suitable for User
    | models). Change to 'name' or another identifier if your billable model
    | is a Team, Company, or similar that lacks an email column.
    |
    | Example: 'name'  (for team/company models)
    |          'email' (default, for user models)
    |
    */

    'billable_search_column' => 'email',

    /*
    |--------------------------------------------------------------------------
    | Assignable Models
    |--------------------------------------------------------------------------
    |
    | Models that can be assigned a private plan in the Filament admin panel.
    | Keys are human-readable labels shown in the dropdown, values are the
    | fully-qualified class names.
    |
    | Example:
    |   'assignable_models' => [
    |       'User'    => App\Models\User::class,
    |       'Company' => App\Models\Company::class,
    |   ],
    |
    */

    'assignable_models' => [],

];
