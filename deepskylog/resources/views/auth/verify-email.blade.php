<x-app-layout>
    <x-slot name="title">{{ __('Resend Verification Email') }}</x-slot>
    <h1 class="sr-only">{{ __('Resend Verification Email') }}</h1>
    <x-authentication-card>
        <x-slot name="logo">
            <x-authentication-card-logo />
        </x-slot>

        <div class="mb-4 text-sm text-gray-200">
            {!! __('Before continuing, could you verify your email address by clicking on the link we just emailed to you? If you didn\'t receive the email, we will gladly send you another.') !!}
        </div>

        @if (session("status") == "verification-link-sent")
            <div class="mb-4 text-sm font-medium text-green-500">
                {{ __("A new verification link has been sent to the email address you provided in your profile settings.") }}
            </div>
        @endif

        <div class="mt-4 flex items-center justify-between">
            <form method="POST" action="{{ route("verification.send") }}">
                @csrf

                <div>
                    <x-button type="submit">
                        {!! __("Resend Verification Email") !!}
                    </x-button>
                </div>
            </form>

            <div>
                <a
                    href="{{ route("profile.show") }}"
                    class="text-sm text-gray-200 underline hover:text-gray-400"
                >
                    {{ __("Edit Profile") }}
                </a>

                <form
                    method="POST"
                    action="{{ route("logout") }}"
                    class="inline"
                >
                    @csrf

                    <button
                        type="submit"
                        class="ml-2 text-sm text-gray-200 underline hover:text-gray-400"
                    >
                        {{ __("Log Out") }}
                    </button>
                </form>
            </div>
        </div>
    </x-authentication-card>
</x-app-layout>
