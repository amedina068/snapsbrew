@php
  $inputClass = 'mt-2 block w-full rounded-lg border-[3px] border-atomic-ink bg-atomic-cream px-4 py-3 font-sans text-atomic-ink placeholder-atomic-ink/40 focus:outline-hidden focus:ring-0 focus-visible:outline-solid focus-visible:outline-[3px] focus-visible:outline-offset-2 focus-visible:outline-atomic-coral';
  $labelClass = 'block font-display text-sm uppercase tracking-wide text-atomic-ink';
@endphp

<x-auth-layout>
  <x-slot name="title">Reset password</x-slot>

  <x-auth.split
    kicker="open 24 hours"
    headline="Your marketing kitchen never closes."
    footer="rendered in seconds, every time"
  >
    <h1 class="mt-10 font-display text-4xl tracking-tight text-atomic-ink sm:text-5xl">{{ __('Reset Password') }}</h1>
    <p class="mt-3 text-lg text-atomic-ink/70">Type a new password for your account.</p>

    <x-auth-validation-errors class="mt-6" :errors="$errors" />

    <form method="POST" action="{{ route('password.update') }}" class="mt-8 space-y-6">
      @csrf

      <input type="hidden" name="token" value="{{ $request->route('token') }}">

      <div>
        <label for="email" class="{{ $labelClass }}">Email address</label>
        <input id="email" name="email" type="email" autocomplete="email" value="{{ old('email', $request->email) }}" required autofocus class="{{ $inputClass }}">
      </div>

      <div>
        <label for="password" class="{{ $labelClass }}">Password</label>
        <input id="password" name="password" type="password" autocomplete="new-password" required class="{{ $inputClass }}">
      </div>

      <div>
        <label for="password_confirmation" class="{{ $labelClass }}">{{ __('Confirm Password') }}</label>
        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required class="{{ $inputClass }}">
      </div>

      <p class="text-sm text-atomic-ink/70">
        {{ __('The new password ends your other sessions, revokes all your API tokens and disconnects your OAuth applications. Then create a new token for each integration that uses one. Your signed URL keys continue to work.') }}
      </p>

      <button type="submit" class="flex w-full items-center justify-center gap-2 rounded-full border-[3px] border-atomic-ink bg-atomic-coral-dk px-7 py-3.5 font-sans text-lg font-bold text-atomic-cream shadow-atomic transition hover:translate-x-[3px] hover:translate-y-[3px] hover:bg-atomic-coral-deep hover:shadow-[3px_3px_0_0_#211d1a] focus-visible:outline-solid focus-visible:outline-[3px] focus-visible:outline-offset-2 focus-visible:outline-atomic-ink">
        {{ __('Reset Password') }}
      </button>
    </form>

    <p class="mt-6 text-sm text-atomic-ink/70">
      <a href="/login" class="font-bold text-atomic-coral-dk underline decoration-[3px] underline-offset-4 hover:text-atomic-coral">Back to sign in</a>
    </p>
  </x-auth.split>
</x-auth-layout>
