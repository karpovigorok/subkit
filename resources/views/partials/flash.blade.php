{{-- Result of a plan change: the success message or the reason it was refused. --}}
@php($planError = session('errors')?->first('plan'))
@if (session('success'))
    <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('success') }}</div>
@endif
@if ($planError)
    <div role="alert" class="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{{ $planError }}</div>
@endif
