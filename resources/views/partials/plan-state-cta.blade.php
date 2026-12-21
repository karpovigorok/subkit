{{--
    Call to action of a plan card for a billable that already pays for a plan of this group.
    Expects: $plan, $planState, $buttonClass, $mutedClass; optional $wrapperClass.
--}}
@php
    $state = $planState['state'];
    $date = isset($planState['effective_at']) ? $planState['effective_at']->format('M j, Y') : null;
    $confirm = $state === 'upgrade'
        ? __('subkit::messages.plan_change.confirm_upgrade', ['plan' => $plan->name])
        : __('subkit::messages.plan_change.confirm_downgrade', ['plan' => $plan->name]);
@endphp

@if ($state !== 'unavailable')
    <div class="{{ $wrapperClass ?? '' }}">
        @if ($state === 'current')
            <span class="{{ $mutedClass }}" aria-disabled="true">{{ __('subkit::messages.plan_change.current') }}</span>
            @if (! empty($planState['pending_plan']))
                <p class="mt-2 text-center text-xs opacity-70">
                    {{ __('subkit::messages.plan_change.pending_note', ['plan' => $planState['pending_plan'], 'date' => $date ?? '']) }}
                </p>
            @endif
        @elseif ($state === 'scheduled')
            <span class="{{ $mutedClass }}" aria-disabled="true">{{ __('subkit::messages.plan_change.scheduled', ['date' => $date ?? '']) }}</span>
        @else
            <form action="{{ route('subkit.manage.change-plan', ['id' => $planState['subscription_id']]) }}" method="POST"
                  onsubmit="return confirm(@js($confirm))">
                @csrf
                <input type="hidden" name="plan_code" value="{{ $plan->code }}">
                <button type="submit" class="cursor-pointer {{ $buttonClass }}">
                    {{ $state === 'upgrade' ? __('subkit::messages.plan_change.upgrade') : __('subkit::messages.plan_change.downgrade') }}
                </button>
            </form>
        @endif
    </div>
@endif
